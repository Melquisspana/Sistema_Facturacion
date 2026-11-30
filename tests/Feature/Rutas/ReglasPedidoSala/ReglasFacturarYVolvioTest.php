<?php

namespace Tests\Feature\Rutas\ReglasPedidoSala;

use App\Enums\EstadoDte;
use App\Enums\EstadoPedidoSala;
use App\Facades\Ajustes;
use App\Models\Dte;
use App\Models\PedidoSala;
use App\Models\PedidoSalaEnvio;
use App\Services\Rutas\FacturarPedido;
use App\Services\Rutas\PedidosFabrica;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Parte 1 del 30/11/2026: pruebas que fijan las reglas de HOY del pedido de sala, antes de
 * juntarlas en un solo módulo (partes 2 y 3). No cambian nada de la aplicación. Lo marcado
 * «posible error» se dejó como funciona hoy para que alguien lo decida.
 *
 * Acá, lo que hace la oficina desde «Llegó de pedidos»: «Facturar» y «Volvió a la fábrica», por
 * rol y en cada estado. Facturar va por partes y «Volvió» en un pedido mandado en parte cierra
 * todo: eso NO cambia en la parte 3. Ya tenían su prueba y no se repiten: lo que lleva el CCF
 * (precios, OC, decimales, sin precio), el borrador abierto, el doble toque, la tienda nueva y
 * la sala borrada (FacturarPedidoTest, TiendaNuevaTest), y el motivo, la auditoría, el CCF
 * aceptado o en borrador y que la fábrica ya no lo ve (VolvioALaFabricaTest). Datos inventados.
 */
class ReglasFacturarYVolvioTest extends TestCase
{
    use EscenarioPedidoSala;
    use RefreshDatabase;

    private const CREADO = 'Borrador CCF creado con lo que llegó de pedidos. Revisalo con la OC y bajá lo que no pide.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->actingAs($this->oficina);
    }

    private function facturar(PedidoSala $pedido): TestResponse
    {
        return $this->post(route('facturacion.pedidos.facturar', $pedido));
    }

    private function volvio(PedidoSala $pedido): TestResponse
    {
        return $this->from(route('facturacion.llego-de-fabrica'))
            ->patch(route('facturacion.pedidos.volvio', $pedido), ['motivo' => 'La sala no lo recibió']);
    }

    /** @return array<int, float> [producto_id => cantidad] */
    private function enElCcf(Dte $dte): array
    {
        return $dte->lineas()->orderBy('producto_id')->pluck('cantidad', 'producto_id')->map(fn ($c) => (float) $c)->all();
    }

    private function en(EstadoPedidoSala $estado, string $sala): PedidoSala
    {
        return $this->llevarA($this->pedido(sala: $this->nuevaSala($sala)), $estado);
    }

    // ══════════════════════════════ facturar

    /**
     * Factura quien tiene `dte.gestionar` y ve el pedido: Facturación y el administrador. El
     * vendedor, el jefe de vendedores, Jefatura y la PC de pedidos: 403, sin crear nada.
     */
    public function test_quien_factura_segun_el_rol(): void
    {
        foreach (self::ROLES as $i => $rol) {
            $pedido = $this->en(EstadoPedidoSala::Enviado, 'Sala Factura '.$i);
            $this->actingAs($rol === 'facturacion' ? $this->oficina : $this->usuario($rol, ficha: in_array($rol, ['vendedor', 'jefe_vendedores'], true)));

            if (in_array($rol, ['facturacion', 'administrador'], true)) {
                $this->facturar($pedido)->assertSessionHasNoErrors()->assertSessionHas('status', self::CREADO);
                $this->assertNotNull($this->enviosDe($pedido)->sole()->dte_id, $rol);

                continue;
            }
            $this->facturar($pedido)->assertForbidden();
            $this->assertNull($this->enviosDe($pedido)->sole()->dte_id, $rol);
        }
        $this->assertSame(2, Dte::count());
    }

    /**
     * Se factura lo que salió y no se facturó: en parte, mandado o el resto que espera en
     * «Terminados». Sin nada que haya salido (pendiente, en «Terminados», «No se trae», anulado
     * o que volvió): «Todavía no se despachó nada».
     *
     * El aviso «Este pedido está anulado.» (FacturarPedidoTest) solo sale si un pedido anulado
     * guarda un envío vigente, cosa que hoy ningún camino deja: el vendedor y la oficina solo
     * anulan sin envíos.
     */
    public function test_facturar_segun_el_estado(): void
    {
        $pedidos = [];
        foreach (EstadoPedidoSala::cases() as $i => $estado) {
            $pedidos[$estado->value] = $this->en($estado, 'Sala Estado '.$i);
        }
        $pedidos['listo con un envío'] = $this->listoResto($this->pedido(sala: $this->nuevaSala('Sala Resto')));

        foreach ($pedidos as $caso => $pedido) {
            $respuesta = $this->facturar($pedido);
            if (in_array($caso, ['parcial', 'enviado', 'listo con un envío'], true)) {
                $dte = Dte::query()->whereKey($pedido->envios()->whereNull('anulado_en')->value('dte_id'))->firstOrFail();
                $respuesta->assertSessionHasNoErrors()->assertRedirect(route('facturacion.edit', $dte));
                $this->assertSame([EstadoDte::Borrador, $pedido->cliente_sucursal_id], [$dte->estado, $dte->cliente_sucursal_id], $caso);
                $this->assertEquals($caso === 'enviado' ? [$this->galleta->id => 10.0, $this->canilla->id => 5.0] : [$this->galleta->id => 10.0], $this->enElCcf($dte), $caso);

                continue;
            }
            $respuesta->assertSessionHasErrors(['pedido' => FacturarPedido::NADA]);
        }
        $this->assertSame(3, Dte::count());
        $this->assertSame(0, PedidoSalaEnvio::query()->porFacturar()->count());
    }

    /**
     * Facturar va por partes: con la primera parte ya facturada (CCF aceptado), lo que sale
     * después se factura en otro CCF, solo con lo nuevo.
     */
    public function test_facturar_va_por_partes(): void
    {
        $pedido = $this->llevarA($this->pedido(), EstadoPedidoSala::Parcial);
        $this->facturar($pedido)->assertSessionHasNoErrors();
        $primero = Dte::sole();
        $primero->update(['estado' => EstadoDte::Aceptado->value]);

        // Con todo facturado y nada nuevo, no hay qué facturar.
        $this->facturar($pedido)->assertSessionHasErrors(['pedido' => FacturarPedido::YA_FACTURADO]);

        $this->mandarConServicio($pedido, [$this->canilla->id => '5'], sigue: false);
        $this->facturar($pedido)->assertSessionHasNoErrors();

        $segundo = Dte::query()->whereKeyNot($primero->id)->sole();
        $this->assertEquals([$this->galleta->id => 10.0], $this->enElCcf($primero->refresh()));
        $this->assertEquals([$this->canilla->id => 5.0], $this->enElCcf($segundo));
        $this->assertSame([$primero->id, $segundo->id], $pedido->envios()->orderBy('numero')->pluck('dte_id')->all());
        $this->assertSame(EstadoPedidoSala::Enviado, $pedido->refresh()->estado);
    }

    /** La sala que después dejó de sacar pedidos o se desactivó: lo que ya salió se factura igual. */
    public function test_facturar_con_la_sala_sin_pedidos_o_desactivada(): void
    {
        $sinPedidos = $this->llevarA($this->pedido(), EstadoPedidoSala::Enviado);
        Ajustes::guardarComoSistema('pedidos.salas_sin_pedidos', [(string) $this->sala->id]);
        $desactivada = $this->llevarA($this->pedido(sala: $this->otraSala), EstadoPedidoSala::Enviado);
        $this->otraSala->update(['activo' => false]);

        $this->facturar($sinPedidos)->assertSessionHasNoErrors()->assertSessionHas('status', self::CREADO);
        $this->facturar($desactivada)->assertSessionHasNoErrors()->assertSessionHas('status', self::CREADO);
        $this->assertSame(2, Dte::count());
    }

    /**
     * El pedido web se factura por la tienda, nunca como CCF.
     *
     * Posible error: sin sala (como llega de la tienda), «Facturar» dice que la sala «ya no está
     * en Clientes (la borraron)», en vez del aviso de pedido web. Con la sala que le puso la
     * oficina (P8), sí dice que es un pedido web.
     */
    public function test_el_pedido_web_no_se_factura_como_ccf(): void
    {
        $web = $this->pedidoWeb();
        $this->envioAMano($web, '2');
        $web->update(['estado' => EstadoPedidoSala::Enviado]);

        $this->facturar($web)->assertSessionHasErrors(['pedido' => FacturarPedido::SALA_BORRADA]);
        $web->update(['cliente_sucursal_id' => $this->sala->id]);
        $this->facturar($web)->assertSessionHasErrors(['pedido' => FacturarPedido::PEDIDO_WEB]);
        $this->assertSame(0, Dte::count());
    }

    // ══════════════════════════════ volvió a la fábrica

    /**
     * «Volvió a la fábrica» lo marcan los que facturan: Facturación y el administrador. El
     * vendedor, el jefe de vendedores, Jefatura y la PC de pedidos: 403.
     */
    public function test_quien_marca_que_volvio_segun_el_rol(): void
    {
        foreach (self::ROLES as $i => $rol) {
            $pedido = $this->en(EstadoPedidoSala::Enviado, 'Sala Volvio '.$i);
            $this->actingAs($rol === 'facturacion' ? $this->oficina : $this->usuario($rol, ficha: in_array($rol, ['vendedor', 'jefe_vendedores'], true)));

            if (in_array($rol, ['facturacion', 'administrador'], true)) {
                $this->volvio($pedido)->assertSessionHasNoErrors();
                $this->assertSame(EstadoPedidoSala::Volvio, $pedido->refresh()->estado, $rol);

                continue;
            }
            $this->volvio($pedido)->assertForbidden();
            $this->assertSame(EstadoPedidoSala::Enviado, $pedido->refresh()->estado, $rol);
        }
    }

    /**
     * Vuelve lo que salió y no se facturó: en parte, mandado o el resto en «Terminados». En un
     * pedido mandado en parte (o su resto en «Terminados») cierra TODO: lo que faltaba no queda
     * pendiente ni vuelve a la fábrica. Sin nada que haya salido, el aviso; anulado, el suyo;
     * marcado ya, lo dice sin error.
     */
    public function test_volvio_segun_el_estado(): void
    {
        $pedidos = [];
        foreach (EstadoPedidoSala::cases() as $i => $estado) {
            $pedidos[$estado->value] = $this->en($estado, 'Sala Estado '.$i);
        }
        $pedidos['listo con un envío'] = $this->listoResto($this->pedido(sala: $this->nuevaSala('Sala Resto')));

        foreach ($pedidos as $caso => $pedido) {
            $antes = $pedido->estado;
            $respuesta = $this->volvio($pedido);
            match ($caso) {
                'parcial', 'enviado', 'listo con un envío' => $respuesta->assertSessionHasNoErrors()
                    ->assertSessionHas('status', 'El pedido de «'.$pedido->nombreSala().'» quedó cerrado: volvió a la fábrica.'),
                'registrado', 'listo', 'no_se_trae' => $respuesta->assertSessionHasErrors(['pedido' => PedidosFabrica::VOLVIO_SIN_ENVIOS]),
                'anulado' => $respuesta->assertSessionHasErrors(['pedido' => PedidosFabrica::ANULADO]),
                'volvio' => $respuesta->assertSessionHasNoErrors()->assertSessionHas('status', 'Ese pedido ya estaba marcado: volvió a la fábrica.'),
            };

            $pedido->refresh();
            $cierra = in_array($caso, ['parcial', 'enviado', 'listo con un envío'], true);
            $this->assertSame($cierra ? EstadoPedidoSala::Volvio : $antes, $pedido->estado, $caso);
            if ($cierra) {
                $this->assertSame(0, $pedido->envios()->whereNull('anulado_en')->count(), $caso);
                $this->assertSame(0, $pedido->lineas()->whereNotNull('va_borrador')->count(), $caso);
                $this->assertFalse($this->fabrica->can('mandar', $pedido), $caso);
                $this->assertFalse($this->fabrica->can('reabrir', $pedido), $caso);
            }
        }

        // Lo que faltaba de los mandados en parte no le queda a la fábrica.
        $this->actingAs($this->fabrica)->post(route('fabrica.pedidos.mandar', $pedidos['parcial']), [
            'clave' => (string) Str::uuid(), 'version' => $this->version($pedidos['parcial']),
            'cantidades' => [$this->linea($pedidos['parcial'], $this->canilla) => '5'],
        ])->assertSessionHasErrors(['pedido' => PedidosFabrica::CERRADO]);
        $this->assertFalse(app(PedidosFabrica::class)->porMandar()->whereKey([$pedidos['parcial']->id, $pedidos['listo con un envío']->id])->exists());
    }
}

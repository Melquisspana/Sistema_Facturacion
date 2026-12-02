<?php

namespace Tests\Feature\Rutas\ReglasPedidoSala;

use App\Enums\EstadoPedidoSala;
use App\Enums\EstadoSalidaRuta;
use App\Models\ClienteSucursal;
use App\Models\PedidoSala;
use App\Models\PersonalRuta;
use App\Services\Rutas\PedidosFabrica;
use App\Services\Rutas\PedidosSala;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Parte 1 del 30/11/2026: pruebas que fijan las reglas del pedido de sala, antes de juntarlas
 * en un solo módulo (partes 2 y 3). Lo marcado «parte 3 (P#)» es lo que Melqui dio vuelta el
 * 30/11/2026 y ya pide lo nuevo; lo que en la parte 1 era «posible error», también.
 *
 * Acá, lo del vendedor: sacar el pedido, corregirlo y anularlo. Lo que ya tenía su prueba no
 * se repite: el detalle de la auditoría, las validaciones del formulario, las cantidades
 * exageradas, el doble toque y la tienda nueva (PedidosSalaTest, SacarPedidoSinSalidaTest,
 * TiendaNuevaTest, SalasSinPedidosTest). Datos inventados.
 */
class ReglasVendedorTest extends TestCase
{
    use EscenarioPedidoSala;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->actingAs($this->vendedor);
    }

    /** @param  array<int, string>  $cantidades  [producto_id => cantidad] */
    private function sacar(?ClienteSucursal $sala = null, array $cantidades = []): TestResponse
    {
        return $this->post(route('rutas.sacar-pedido.store', $sala ?? $this->sala), [
            'cantidades' => $cantidades ?: [$this->galleta->id => '10', $this->canilla->id => '5'],
        ]);
    }

    /** Saca el pedido por la pantalla, como quien esté conectado, y lo devuelve. */
    private function sacado(ClienteSucursal $sala): PedidoSala
    {
        $this->sacar($sala)->assertSessionHasNoErrors();

        return PedidoSala::query()->where('cliente_sucursal_id', $sala->id)->orderByDesc('id')->firstOrFail();
    }

    private function corregir(PedidoSala $pedido, string $galletas = '8'): TestResponse
    {
        return $this->put(route('rutas.sacar-pedido.update', $pedido), [
            'cantidades' => [$this->galleta->id => $galletas, $this->canilla->id => '5'],
        ]);
    }

    private function anular(PedidoSala $pedido): TestResponse
    {
        return $this->patch(route('rutas.sacar-pedido.anular', $pedido));
    }

    /**
     * Lee la base cada vez.
     *
     * @phpstan-impure
     */
    private function galletas(PedidoSala $pedido): string
    {
        return (string) $pedido->lineas()->where('producto_id', $this->galleta->id)->value('cantidad');
    }

    // ══════════════════════════════ sacar

    /**
     * Sacan pedido el vendedor y el jefe de vendedores (su ficha nace con el usuario), Jefatura y
     * el administrador (su ficha se arma la primera vez que entran a «Sacar pedido»). Facturación
     * y la PC de pedidos no tienen el permiso: 403, también con la URL a mano.
     */
    public function test_quien_saca_pedido_segun_el_rol(): void
    {
        foreach (self::ROLES as $i => $rol) {
            $usuario = $this->usuario($rol, ficha: in_array($rol, ['vendedor', 'jefe_vendedores'], true));
            $sala = $this->nuevaSala('Sala Inventada '.$i);
            $this->actingAs($usuario);

            if (in_array($rol, ['facturacion', 'fabrica'], true)) {
                $this->get(route('rutas.sacar-pedido.index'))->assertForbidden();
                $this->get(route('rutas.sacar-pedido.create', $sala))->assertForbidden();
                $this->sacar($sala)->assertForbidden();
                $this->assertSame(0, PedidoSala::where('cliente_sucursal_id', $sala->id)->count(), $rol);

                continue;
            }

            $this->get(route('rutas.sacar-pedido.index'))->assertOk();
            $this->get(route('rutas.sacar-pedido.create', $sala))->assertOk();
            $this->sacar($sala)->assertSessionHasNoErrors()->assertRedirect(route('rutas.sacar-pedido.index'))
                ->assertSessionHas('status', fn (string $m) => str_starts_with($m, 'Pedido de «Sala Inventada '.$i.'» guardado.'));
            $pedido = PedidoSala::where('cliente_sucursal_id', $sala->id)->sole();
            $this->assertSame(PersonalRuta::where('user_id', $usuario->id)->value('id'), $pedido->sacado_por_id, $rol);
            $this->assertSame(EstadoPedidoSala::Registrado, $pedido->estado, $rol);
        }
    }

    /**
     * Una sala con un pedido vigente de hoy no recibe otro, esté como esté en la fábrica, lo haya
     * sacado quien sea. El aviso dice quién lo sacó. «No se trae» y «Volvió» van aparte (P7).
     */
    public function test_la_sala_con_un_pedido_de_hoy_no_recibe_otro_segun_el_estado(): void
    {
        $frenan = [EstadoPedidoSala::Registrado, EstadoPedidoSala::Parcial, EstadoPedidoSala::Listo, EstadoPedidoSala::Enviado];
        foreach ($frenan as $i => $estado) {
            $sala = $this->nuevaSala('Sala Frena '.$i);
            $this->actingAs($this->companero);
            $this->llevarA($this->sacado($sala), $estado);

            $this->actingAs($this->vendedor);
            $this->sacar($sala)->assertSessionHasErrors(['lineas' => 'El pedido de «Sala Frena '.$i.'» ya lo sacó hoy Ana Ficticia.']);
            $this->assertSame(1, PedidoSala::where('cliente_sucursal_id', $sala->id)->count(), $estado->value);
        }

        // Anulado no frena: la sala se saca de nuevo.
        $sala = $this->nuevaSala('Sala Anulada');
        $this->actingAs($this->companero);
        $this->llevarA($this->sacado($sala), EstadoPedidoSala::Anulado);
        $this->actingAs($this->vendedor);
        $this->sacar($sala)->assertSessionHasNoErrors();
        $this->assertSame(1, PedidoSala::vigentes()->where('cliente_sucursal_id', $sala->id)->count());
    }

    /**
     * Desde la sala: el suyo y corregible lo abre para corregir; el de otro, a la búsqueda con el
     * aviso. Al abrirla y al guardar, el mismo texto: quién lo sacó (avisos del vendedor, parte 3).
     */
    public function test_abrir_la_sala_que_ya_tiene_pedido_de_hoy(): void
    {
        $pedido = $this->sacado($this->sala);
        $this->get(route('rutas.sacar-pedido.create', $this->sala))->assertRedirect(route('rutas.sacar-pedido.edit', $pedido));
        $this->sacar()->assertSessionHasErrors(['lineas' => 'El pedido de «Súper Ficticio Centro» ya está sacado. Si cambió algo, corregilo.']);

        $deOtro = 'El pedido de «Súper Ficticio Centro» ya lo sacó hoy Carlos Inventado.';
        $this->actingAs($this->companero);
        $this->get(route('rutas.sacar-pedido.create', $this->sala))->assertRedirect(route('rutas.sacar-pedido.index'))->assertSessionHas('error', $deOtro);
        $this->llevarA($pedido, EstadoPedidoSala::Parcial);
        $this->get(route('rutas.sacar-pedido.create', $this->sala))->assertRedirect(route('rutas.sacar-pedido.index'))->assertSessionHas('error', $deOtro);
        $this->sacar()->assertSessionHasErrors(['lineas' => $deOtro]);
    }

    /**
     * El pedido de otro día frena solo si es del viaje del vendedor que todavía suma pedidos. Con
     * «No, vuelvo» (el viaje ya no suma), la sala se saca de nuevo en un viaje nuevo.
     */
    public function test_un_pedido_de_otro_dia_frena_solo_en_el_viaje_que_sigue_sumando(): void
    {
        $ayer = $this->sacado($this->sala);
        $this->travelTo('2026-12-01 09:00:00');

        $this->sacar()->assertSessionHasErrors(['lineas' => 'El pedido de «Súper Ficticio Centro» ya está sacado. Si cambió algo, corregilo.']);
        // Otro vendedor, otro viaje: el de ayer no lo frena.
        $this->actingAs($this->companero);
        $this->sacar()->assertSessionHasNoErrors();
        $this->assertSame(2, PedidoSala::count());

        // Y el vendedor que terminó su viaje («No, vuelvo») tampoco, aunque sea su sala de ayer.
        $this->anular(PedidoSala::query()->whereKeyNot($ayer->id)->sole())->assertSessionHasNoErrors();
        $this->actingAs($this->vendedor);
        $this->post(route('rutas.mi-salida.terminar-dia', $ayer->salida), ['sigue' => '0'])->assertSessionHasNoErrors();
        $this->sacar()->assertSessionHasNoErrors();
        $nuevo = PedidoSala::vigentes()->whereKeyNot($ayer->id)->sole();
        $this->assertNotSame($ayer->salida_ruta_id, $nuevo->salida_ruta_id);
    }

    /**
     * P7 (30/11/2026): un pedido que «No se trae» o que volvió a la fábrica nunca frena sacar
     * otro para esa sala, en ninguna pantalla: ni al abrirla, ni al guardar, ni en la tienda
     * nueva repetida, y la sala no lleva la insignia «Pedido sacado». Si la sala lo quiere, se
     * saca otro. (A la oficina, lo mismo: ReglasOficinaTest.)
     */
    public function test_p7_no_se_trae_y_volvio_no_frenan_al_vendedor_ni_en_la_tienda_nueva(): void
    {
        // parte 3 (P7): «No se trae» de hoy ya no frena.
        $this->actingAs($this->companero);
        $this->llevarA($this->sacado($this->sala), EstadoPedidoSala::NoSeTrae);
        $this->actingAs($this->vendedor);
        $this->get(route('rutas.sacar-pedido.index', ['q' => 'Ficticio Centro']))->assertOk()->assertSee('Súper Ficticio Centro')->assertDontSee('Pedido sacado');
        $this->get(route('rutas.sacar-pedido.create', $this->sala))->assertOk();
        $this->sacar()->assertSessionHasNoErrors();
        $this->assertSame(2, PedidoSala::where('cliente_sucursal_id', $this->sala->id)->count());

        // parte 3 (P7): lo que volvió, tampoco.
        $this->actingAs($this->companero);
        $this->llevarA($this->sacado($this->otraSala), EstadoPedidoSala::Volvio);
        $this->actingAs($this->vendedor);
        $this->get(route('rutas.sacar-pedido.index', ['q' => 'Inventada Norte']))->assertOk()->assertSee('Tienda Inventada Norte')->assertDontSee('Pedido sacado');
        $this->get(route('rutas.sacar-pedido.create', $this->otraSala))->assertOk();
        $this->sacar($this->otraSala)->assertSessionHasNoErrors();
        $this->assertSame(2, PedidoSala::where('cliente_sucursal_id', $this->otraSala->id)->count());

        // parte 3 (P7): la tienda nueva que volvió tampoco frena la del mismo nombre ese día.
        $this->post(route('rutas.sacar-pedido.tienda-nueva.store'), [
            'sala_nueva_nombre' => 'Tienda La Prueba', 'cantidades' => [$this->galleta->id => '4'],
        ])->assertSessionHasNoErrors();
        $tienda = PedidoSala::query()->whereNull('cliente_sucursal_id')->sole();
        $this->mandarTodo($tienda);
        app(PedidosFabrica::class)->volvioALaFabrica($tienda, 'La tienda estaba cerrada', $this->oficina);
        $this->assertSame(EstadoPedidoSala::Volvio, $tienda->refresh()->estado);
        $this->post(route('rutas.sacar-pedido.tienda-nueva.store'), [
            'sala_nueva_nombre' => 'Tienda La Prueba', 'cantidades' => [$this->galleta->id => '4'],
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, PedidoSala::query()->whereNull('cliente_sucursal_id')->count());
    }

    /**
     * P7: la insignia «Pedido sacado» del buscador mira lo mismo que el freno: el pedido de hoy o
     * el del viaje del vendedor que todavía suma pedidos, aunque sea de otro día.
     */
    public function test_p7_la_insignia_mira_el_viaje_que_sigue_sumando(): void
    {
        $this->sacado($this->sala);
        $this->travelTo('2026-12-01 09:00:00');

        $this->get(route('rutas.sacar-pedido.index', ['q' => 'Ficticio Centro']))->assertOk()->assertSee('Pedido sacado');
        $this->sacar()->assertSessionHasErrors('lineas');
        $this->actingAs($this->companero)->get(route('rutas.sacar-pedido.index', ['q' => 'Ficticio Centro']))->assertOk()
            ->assertSee('Súper Ficticio Centro')->assertDontSee('Pedido sacado');
    }

    // ══════════════════════════════ corregir y anular

    /**
     * Quien lo sacó lo corrige y lo anula solo mientras está pendiente. Con la fábrica ya metida
     * (en parte, en «Terminados», mandado, «No se trae» o «Volvió») recibe el aviso de su motivo,
     * el mismo en «Tus pedidos de hoy», al abrir el pedido, al abrir la sala y al guardar con la
     * pantalla vieja (avisos del vendedor, parte 3); anulado ya no es suyo: 403.
     */
    public function test_corregir_y_anular_segun_el_estado(): void
    {
        foreach (EstadoPedidoSala::cases() as $i => $estado) {
            $pedido = $this->llevarA($this->sacado($this->nuevaSala('Sala Estado '.$i)), $estado);
            $sala = 'Sala Estado '.$i;

            if ($estado === EstadoPedidoSala::Registrado) {
                $this->get(route('rutas.sacar-pedido.edit', $pedido))->assertOk();
                $this->corregir($pedido)->assertSessionHasNoErrors()->assertRedirect(route('rutas.sacar-pedido.index'))
                    ->assertSessionHas('status', 'Pedido de «'.$sala.'» corregido.');
                $this->assertSame('8.0000', $this->galletas($pedido));
                $this->anular($pedido)->assertRedirect(route('rutas.sacar-pedido.index'))
                    ->assertSessionHas('status', 'Pedido de «'.$sala.'» anulado. Si hace falta, sacalo de nuevo.');
                $this->assertSame(EstadoPedidoSala::Anulado, $pedido->refresh()->estado);

                continue;
            }
            if ($estado === EstadoPedidoSala::Anulado) {
                $this->get(route('rutas.sacar-pedido.edit', $pedido))->assertForbidden();
                $this->corregir($pedido)->assertForbidden();
                $this->anular($pedido)->assertForbidden();
                $this->assertSame('10.0000', $this->galletas($pedido));

                continue;
            }

            // El «posible error» de la parte 1: lo que volvió ya no dice «en despacho».
            $aviso = match ($estado) {
                EstadoPedidoSala::Volvio => 'Volvió a la fábrica: si la sala lo quiere, sacá otro pedido.',
                EstadoPedidoSala::NoSeTrae => 'No se trae: si la sala lo quiere, sacá otro pedido.',
                EstadoPedidoSala::Listo => 'Terminado en la fábrica, espera que lo traigan: si cambió algo, avisá a la oficina.',
                default => 'Ya está en despacho: si cambió algo, avisá a la oficina.',
            };
            $this->get(route('rutas.sacar-pedido.index'))->assertOk()->assertSeeInOrder([$sala, $aviso]);
            $this->get(route('rutas.sacar-pedido.edit', $pedido))->assertRedirect(route('rutas.sacar-pedido.index'))->assertSessionHas('error', $aviso);
            // Lo que volvió o no se trae no frena sacar otro (P7); lo demás, al abrir la sala, el mismo aviso.
            in_array($estado, [EstadoPedidoSala::Volvio, EstadoPedidoSala::NoSeTrae], true)
                ? $this->get(route('rutas.sacar-pedido.create', $pedido->sala))->assertOk()
                : $this->get(route('rutas.sacar-pedido.create', $pedido->sala))->assertRedirect(route('rutas.sacar-pedido.index'))->assertSessionHas('error', $aviso);
            $this->corregir($pedido)->assertSessionHasErrors(['lineas' => $aviso]);
            $this->anular($pedido)->assertSessionHasErrors(['lineas' => $aviso]);
            $this->assertSame('10.0000', $this->galletas($pedido), $estado->value);
            $this->assertSame($estado, $pedido->refresh()->estado);
        }
    }

    /**
     * Corrige y anula solo quien lo sacó, con cualquiera de los roles que sacan. Nadie más: ni el
     * jefe de vendedores, ni Jefatura, ni el administrador (no hay permiso que pase por encima de
     * «lo sacó él»); Facturación y la PC de pedidos ni siquiera entran.
     */
    public function test_corregir_y_anular_segun_el_rol(): void
    {
        $pedido = $this->sacado($this->sala);
        foreach (self::ROLES as $rol) {
            $this->actingAs($this->usuario($rol, ficha: ! in_array($rol, ['facturacion', 'fabrica'], true)));
            $this->get(route('rutas.sacar-pedido.edit', $pedido))->assertForbidden();
            $this->corregir($pedido)->assertForbidden();
            $this->anular($pedido)->assertForbidden();
        }
        $this->assertSame('10.0000', $this->galletas($pedido));
        $this->assertSame(EstadoPedidoSala::Registrado, $pedido->refresh()->estado);

        // Cada uno corrige y anula el que sacó él.
        foreach (['jefe_vendedores', 'jefatura', 'administrador'] as $i => $rol) {
            $usuario = $this->usuario($rol, ficha: true);
            $this->actingAs($usuario);
            $suyo = $this->sacado($this->nuevaSala('Sala Propia '.$i));
            $this->corregir($suyo)->assertSessionHasNoErrors();
            $this->assertSame('8.0000', $this->galletas($suyo), $rol);
            $this->anular($suyo)->assertSessionHasNoErrors();
            $this->assertSame(EstadoPedidoSala::Anulado, $suyo->refresh()->estado, $rol);
        }
    }

    /** Con el viaje del pedido ya cerrado (finalizado o cancelado), el vendedor no lo toca: 403. */
    public function test_con_el_viaje_cerrado_ya_no_corrige_ni_anula(): void
    {
        foreach ([EstadoSalidaRuta::Finalizada, EstadoSalidaRuta::Cancelada] as $i => $cierre) {
            $pedido = $this->sacado($this->nuevaSala('Sala Viaje '.$i));
            $pedido->salida->update(['estado' => $cierre]);

            $this->get(route('rutas.sacar-pedido.edit', $pedido))->assertForbidden();
            $this->corregir($pedido)->assertForbidden();
            $this->anular($pedido)->assertForbidden();
            $this->assertSame(EstadoPedidoSala::Registrado, $pedido->refresh()->estado, $cierre->value);
            $this->assertSame('10.0000', $this->galletas($pedido));
        }
    }

    /**
     * Ya sacó el de otra sala: desde ahí lo corrige la oficina. El siguiente anulado no cuenta
     * (el primero vuelve a ser suyo); el siguiente que ya salió de la fábrica, sí.
     */
    public function test_despues_de_sacar_el_siguiente_ya_no_corrige_ni_anula(): void
    {
        $primero = $this->sacado($this->sala);
        $segundo = $this->sacado($this->otraSala);

        $this->corregir($primero)->assertForbidden();
        $this->anular($primero)->assertForbidden();
        $this->get(route('rutas.sacar-pedido.edit', $primero))->assertRedirect(route('rutas.sacar-pedido.index'))
            ->assertSessionHas('error', 'Ya sacaste el pedido de otra sala: este lo corrige la oficina.');

        $this->anular($segundo)->assertSessionHasNoErrors();
        $this->corregir($primero)->assertSessionHasNoErrors();
        $this->assertSame('8.0000', $this->galletas($primero));

        $this->llevarA($this->sacado($this->nuevaSala('Sala Tercera')), EstadoPedidoSala::Enviado);
        $this->corregir($primero, '7')->assertForbidden();
        $this->assertSame('8.0000', $this->galletas($primero));
    }

    /**
     * La sala que se desactivó después de sacar el pedido: corregirlo vuelve a guardar el pedido
     * de una sala que ya no se ofrece y se frena con el aviso; anularlo, sí se puede.
     */
    public function test_sala_desactivada_no_se_corrige_pero_se_anula(): void
    {
        $pedido = $this->sacado($this->sala);
        $this->sala->update(['activo' => false]);

        $this->corregir($pedido)->assertSessionHasErrors(['lineas' => PedidosSala::SALA_DESACTIVADA]);
        $this->assertSame('10.0000', $this->galletas($pedido));
        $this->anular($pedido)->assertSessionHasNoErrors()->assertRedirect(route('rutas.sacar-pedido.index'));
        $this->assertSame(EstadoPedidoSala::Anulado, $pedido->refresh()->estado);
    }

    /**
     * El pedido web no lo sacó ningún vendedor: no lo corrige ni lo anula, 403 en todo (el
     * «posible error» de la parte 1 daba «Escribí el nombre de la tienda.»).
     */
    public function test_el_pedido_web_no_lo_corrige_ni_lo_anula_el_vendedor(): void
    {
        $web = $this->pedidoWeb('2');

        $this->get(route('rutas.sacar-pedido.edit', $web))->assertForbidden();
        $this->corregir($web)->assertForbidden();
        $this->put(route('rutas.sacar-pedido.update', $web), [
            'sala_nueva_nombre' => 'Tienda Web Inventada', 'cantidades' => [$this->galleta->id => '1'],
        ])->assertForbidden();
        $this->anular($web)->assertForbidden();
        $this->assertSame(EstadoPedidoSala::Registrado, $web->refresh()->estado);
        $this->assertSame('2.0000', $this->galletas($web));
        $this->assertNull($web->sala_nueva_nombre);
    }
}

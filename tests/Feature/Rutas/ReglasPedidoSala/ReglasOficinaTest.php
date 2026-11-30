<?php

namespace Tests\Feature\Rutas\ReglasPedidoSala;

use App\Enums\EstadoPedidoSala;
use App\Enums\EstadoPedidoWeb;
use App\Enums\EstadoSalidaRuta;
use App\Enums\OrigenPedidoSala;
use App\Facades\Ajustes;
use App\Models\ClienteSucursal;
use App\Models\PedidoSala;
use App\Models\PedidoSalaEnvio;
use App\Models\PedidoWeb;
use App\Models\Producto;
use App\Models\SalidaRuta;
use App\Services\Rutas\PedidosFabrica;
use App\Services\Rutas\PedidosOficina;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Parte 1 del 30/11/2026: pruebas que fijan las reglas de HOY del pedido de sala, antes de
 * juntarlas en un solo módulo (partes 2 y 3). No cambian nada de la aplicación. Lo marcado
 * «cambia en la parte 3 (P#)» es una diferencia que Melqui ya decidió dar vuelta; lo marcado
 * «posible error» se dejó como funciona hoy para que alguien lo decida.
 *
 * Acá, la oficina: corregir (la sala y las cantidades) y anular, en cada estado. Quién puede
 * (Facturación, el jefe de vendedores y el administrador; no Jefatura, ni el vendedor, ni la PC
 * de pedidos), la versión vieja, el CCF aceptado o en borrador, el motivo, la auditoría y el
 * «Terminados» que cambia de cantidad ya tienen su prueba en OficinaCorrigePedidosTest y
 * ListoParaSalirRecorridoTest: no se repiten. Datos inventados.
 */
class ReglasOficinaTest extends TestCase
{
    use EscenarioPedidoSala;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->actingAs($this->oficina);
    }

    /**
     * @param  array<int, string>  $cantidades  [producto_id => cantidad]
     * @param  array<string, mixed>  $extra
     */
    private function corregir(PedidoSala $pedido, array $cantidades = [], array $extra = []): TestResponse
    {
        $porLinea = [];
        foreach ($cantidades as $producto => $cantidad) {
            $porLinea[$this->linea($pedido, Producto::findOrFail($producto))] = $cantidad;
        }

        return $this->put(route('rutas.pedidos.corregir.guardar', $pedido), $extra + [
            'version' => $this->version($pedido), 'motivo' => 'El vendedor se equivocó.', 'cantidades' => $porLinea,
        ]);
    }

    private function anular(PedidoSala $pedido): TestResponse
    {
        return $this->patch(route('rutas.pedidos.anular.guardar', $pedido), [
            'version' => $this->version($pedido), 'motivo' => 'La sala no pidió nada.',
        ]);
    }

    /**
     * Lee la base cada vez.
     *
     * @phpstan-impure
     */
    private function cantidad(PedidoSala $pedido, Producto $producto): ?string
    {
        $cantidad = $pedido->lineas()->where('producto_id', $producto->id)->value('cantidad');

        return $cantidad === null ? null : (string) $cantidad;
    }

    // ══════════════════════════════ corregir

    /**
     * Las cantidades se corrigen mientras el pedido está por mandar y nunca por debajo de lo que
     * ya salió; cerrado (mandado o «No se trae») ya no. Anulado o que volvió: ni se abre (403).
     */
    public function test_corregir_las_cantidades_segun_el_estado(): void
    {
        foreach (EstadoPedidoSala::cases() as $i => $estado) {
            $pedido = $this->llevarA($this->pedido(sala: $this->nuevaSala('Sala Estado '.$i)), $estado);
            $sala = 'Sala Estado '.$i;
            $galleta = 'cantidades.'.$this->linea($pedido, $this->galleta);

            match ($estado) {
                EstadoPedidoSala::Registrado => $this->corregir($pedido, [$this->galleta->id => '8'])->assertSessionHasNoErrors()
                    ->assertRedirect(route('rutas.pedidos.show', $pedido))->assertSessionHas('status', 'Pedido corregido: «'.$sala.'».'),
                // Salieron las 10 galletas: las canillas que faltan, sí; las galletas no bajan de 10.
                EstadoPedidoSala::Parcial => [
                    $this->corregir($pedido, [$this->galleta->id => '9'])
                        ->assertSessionHasErrors([$galleta => 'De Galleta de prueba ya se mandó 10: no puede quedar en menos.']),
                    $this->corregir($pedido, [$this->canilla->id => '3'])->assertSessionHasNoErrors(),
                ],
                // La caja en «Terminados» con otra cantidad deja de estar lista.
                EstadoPedidoSala::Listo => $this->corregir($pedido, [$this->galleta->id => '8'])->assertSessionHasNoErrors(),
                EstadoPedidoSala::Enviado, EstadoPedidoSala::NoSeTrae => $this->corregir($pedido, [$this->galleta->id => '8'])
                    ->assertSessionHasErrors([$galleta => 'El pedido ya está cerrado: la cantidad de Galleta de prueba ya no se corrige.']),
                EstadoPedidoSala::Anulado, EstadoPedidoSala::Volvio => [
                    $this->get(route('rutas.pedidos.corregir', $pedido))->assertForbidden(),
                    $this->corregir($pedido, [$this->galleta->id => '8'])->assertForbidden(),
                ],
            };

            $pedido->refresh();
            $esperado = [
                'registrado' => [EstadoPedidoSala::Registrado, '8.0000', '5.0000'],
                'parcial' => [EstadoPedidoSala::Parcial, '10.0000', '3.0000'],
                'listo' => [EstadoPedidoSala::Registrado, '8.0000', '5.0000'],
                'enviado' => [EstadoPedidoSala::Enviado, '10.0000', '5.0000'],
                'no_se_trae' => [EstadoPedidoSala::NoSeTrae, '10.0000', '5.0000'],
                'anulado' => [EstadoPedidoSala::Anulado, '10.0000', '5.0000'],
                'volvio' => [EstadoPedidoSala::Volvio, '10.0000', '5.0000'],
            ][$estado->value];
            $this->assertSame($esperado, [$pedido->estado, $this->cantidad($pedido, $this->galleta), $this->cantidad($pedido, $this->canilla)], $estado->value);
        }
        $this->assertSame(3, Activity::where('description', PedidosOficina::AUDITORIA_CORRIGE)->count());
    }

    /**
     * La sala equivocada se cambia en cualquier estado vigente, también cerrado: el estado no
     * cambia. Anulado o que volvió: 403. «Terminados» va aparte (P5).
     */
    public function test_cambiar_la_sala_segun_el_estado(): void
    {
        foreach (EstadoPedidoSala::cases() as $i => $estado) {
            if ($estado === EstadoPedidoSala::Listo) {
                continue;
            }
            $pedido = $this->llevarA($this->pedido(sala: $this->nuevaSala('Sala Antes '.$i)), $estado);
            $antes = $pedido->cliente_sucursal_id;
            $nueva = $this->nuevaSala('Sala Después '.$i);

            $respuesta = $this->corregir($pedido, extra: ['cliente_sucursal_id' => $nueva->id]);

            $pedido->refresh();
            if (in_array($estado, [EstadoPedidoSala::Anulado, EstadoPedidoSala::Volvio], true)) {
                $respuesta->assertForbidden();
                $this->assertSame($antes, $pedido->cliente_sucursal_id, $estado->value);

                continue;
            }
            $respuesta->assertSessionHasNoErrors()->assertSessionHas('status', 'Pedido corregido: «Sala Después '.$i.'».');
            $this->assertSame($nueva->id, $pedido->cliente_sucursal_id, $estado->value);
            $this->assertSame($estado, $pedido->estado);
        }
    }

    /**
     * Cambiar solo la sala de una caja que está en «Terminados» la deja en «Terminados», con lo
     * que tenía, y sale para la sala nueva.
     */
    public function test_p5_cambiar_la_sala_de_una_caja_en_terminados_la_deja_en_terminados(): void
    {
        // cambia en la parte 3 (P5)
        $pedido = $this->llevarA($this->pedido(), EstadoPedidoSala::Listo);

        $this->corregir($pedido, extra: ['cliente_sucursal_id' => $this->otraSala->id])->assertSessionHasNoErrors();

        $pedido->refresh();
        $this->assertSame(EstadoPedidoSala::Listo, $pedido->estado);
        $this->assertSame($this->otraSala->id, $pedido->cliente_sucursal_id);
        $this->assertSame(['10.0000', '5.0000'], $pedido->lineas()->orderBy('id')->pluck('va_borrador')->map(fn ($c) => (string) $c)->all());
        $this->actingAs($this->fabrica)->get(route('fabrica.pedidos.index', ['ver' => 'para-mandar']))->assertOk()
            ->assertSee('Terminados (1)')->assertSee('Tienda Inventada Norte');
        $this->post(route('fabrica.pedidos.mandar-caja', $pedido), ['clave' => (string) Str::uuid(), 'version' => $this->version($pedido)])
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'Salió el pedido de Tienda Inventada Norte.');
    }

    /**
     * Con un envío ya facturado, la oficina no corrige nada: ni lo que falta mandar, ni la sala,
     * ni anula. (La PC de pedidos sí sigue mandando, cerrando y deshaciendo otro envío de hoy:
     * ReglasFabricaTest.)
     */
    public function test_p6_con_un_envio_facturado_la_oficina_no_toca_lo_que_falta(): void
    {
        // cambia en la parte 3 (P6)
        $pedido = $this->llevarA($this->pedido(), EstadoPedidoSala::Parcial);
        $this->facturarEnvio(PedidoSalaEnvio::sole());

        $this->corregir($pedido, [$this->canilla->id => '3'])->assertSessionHasErrors(['pedido' => PedidosOficina::FACTURADO]);
        $this->corregir($pedido, extra: ['cliente_sucursal_id' => $this->otraSala->id])->assertSessionHasErrors(['pedido' => PedidosOficina::FACTURADO]);
        $this->anular($pedido)->assertSessionHasErrors(['pedido' => PedidosOficina::FACTURADO]);

        $pedido->refresh();
        $this->assertSame([EstadoPedidoSala::Parcial, $this->sala->id, '5.0000'], [$pedido->estado, $pedido->cliente_sucursal_id, $this->cantidad($pedido, $this->canilla)]);
    }

    /**
     * Lo que falta y no va: la PC de pedidos lo cierra con «No mandar lo que falta» y el faltante
     * queda (la «F» en la hoja, «Mandar lo que faltó» en «Hechos»); la oficina bajando lo pedido a
     * lo mandado lo hace desaparecer (sin «F» y sin nada que reabrir). El correo diario no se mira
     * acá: lo está cambiando otro trabajo.
     */
    public function test_p4_no_mandar_lo_que_falta_deja_el_faltante_y_la_oficina_lo_borra(): void
    {
        // cambia en la parte 3 (P4)
        $fabrica = $this->pedido();
        $oficina = $this->pedido(sala: $this->otraSala);
        foreach ([$fabrica, $oficina] as $pedido) {
            $this->mandarConServicio($pedido, [$this->galleta->id => '6', $this->canilla->id => '5'], sigue: true);
        }

        $this->actingAs($this->fabrica)->patch(route('fabrica.pedidos.cerrar', $fabrica), ['version' => $this->version($fabrica), 'motivo' => 'No hay galletas'])
            ->assertSessionHas('status', 'Lo que falta del pedido de Súper Ficticio Centro no se manda.');
        $this->actingAs($this->oficina)->corregir($oficina, [$this->galleta->id => '6'])->assertSessionHasNoErrors();

        $fabrica->refresh();
        $oficina->refresh();
        $this->assertSame([EstadoPedidoSala::Enviado, EstadoPedidoSala::Enviado], [$fabrica->estado, $oficina->estado]);
        $this->assertSame(['10.0000', '6.0000'], [$this->cantidad($fabrica, $this->galleta), $this->cantidad($oficina, $this->galleta)]);
        $cargar = fn (PedidoSala $p) => PedidoSala::with('lineas.envioLineasVigentes')->findOrFail($p->id);
        $this->assertTrue($cargar($fabrica)->faltaAlgo());
        $this->assertFalse($cargar($oficina)->faltaAlgo());

        $this->get(route('rutas.pedidos.hoja', $fabrica))->assertOk()->assertSee('aria-label="Faltó"', false);
        $this->get(route('rutas.pedidos.hoja', $oficina))->assertOk()->assertDontSee('aria-label="Faltó"', false);

        $this->assertTrue($this->fabrica->can('reabrir', $cargar($fabrica)));
        $this->assertFalse($this->fabrica->can('reabrir', $cargar($oficina)));
        $this->actingAs($this->fabrica)->get(route('fabrica.pedidos.index', ['ver' => 'hechos']))->assertOk()
            ->assertSee(route('fabrica.pedidos.reabrir', $fabrica), false)
            ->assertDontSee(route('fabrica.pedidos.reabrir', $oficina), false);
        $this->patch(route('fabrica.pedidos.reabrir', $oficina))->assertForbidden();
        $this->patch(route('fabrica.pedidos.reabrir', $fabrica))->assertSessionHasNoErrors();
        $this->assertSame(EstadoPedidoSala::Parcial, $fabrica->refresh()->estado);
    }

    /**
     * Lo que volvió a la fábrica sigue contando como el pedido de la sala para la oficina: no
     * le mueve otro pedido de ese día. (Al vendedor no lo frena: ReglasVendedorTest.)
     */
    public function test_p7_lo_que_volvio_frena_a_la_oficina_al_mover_otro_pedido_a_esa_sala(): void
    {
        // cambia en la parte 3 (P7)
        $this->llevarA($this->pedido(sala: $this->otraSala), EstadoPedidoSala::Volvio);
        $pedido = $this->pedido();

        $this->corregir($pedido, extra: ['cliente_sucursal_id' => $this->otraSala->id])->assertSessionHasErrors([
            'cliente_sucursal_id' => '«Tienda Inventada Norte» ya tiene su pedido del 30/11/2026, de Carlos Inventado. Si es el mismo, anulá uno de los dos.',
        ]);
        $this->assertSame($this->sala->id, $pedido->refresh()->cliente_sucursal_id);
    }

    /**
     * La oficina corrige el pedido web (las cantidades) y le pone sala, como a cualquiera. Con
     * esa sala, el pedido web cuenta como el pedido del día de la sala: el vendedor ya no saca
     * el suyo («ya lo sacó hoy otro vendedor»).
     */
    public function test_p8_la_oficina_corrige_un_pedido_web_y_le_pone_sala(): void
    {
        // cambia en la parte 3 (P8)
        $web = $this->pedidoWeb('2');

        $this->get(route('rutas.pedidos.corregir', $web))->assertOk();
        $this->corregir($web, [$this->galleta->id => '3'], ['cliente_sucursal_id' => $this->sala->id])->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Pedido corregido: «Pedido web · Compradora I.».');

        $web->refresh();
        $this->assertSame([OrigenPedidoSala::Web, $this->sala->id, '3.0000'], [$web->origen, $web->cliente_sucursal_id, $this->cantidad($web, $this->galleta)]);
        $this->actingAs($this->vendedor)->post(route('rutas.sacar-pedido.store', $this->sala), ['cantidades' => [$this->galleta->id => '4']])
            ->assertSessionHasErrors(['lineas' => 'El pedido de «Súper Ficticio Centro» ya lo sacó hoy otro vendedor.']);
    }

    // ══════════════════════════════ la sala nueva

    /** La sala nueva pasa las reglas de sacar pedido, cada una con su aviso. */
    public function test_la_sala_nueva_pasa_las_reglas_de_sacar_pedido_con_su_aviso(): void
    {
        $pedido = $this->pedido();
        $inactiva = $this->nuevaSala('Sala Cerrada Inventada', ['activo' => false]);
        $bodega = $this->nuevaSala('Bodega Inventada');
        Ajustes::guardarComoSistema('pedidos.salas_sin_pedidos', [(string) $bodega->id]);
        $this->pedido([$this->canilla->id => '3'], $this->otraSala);

        $this->corregir($pedido, extra: ['cliente_sucursal_id' => $inactiva->id])->assertSessionHasErrors(['cliente_sucursal_id' => 'Elegí una sala activa.']);
        $this->corregir($pedido, extra: ['cliente_sucursal_id' => $bodega->id])
            ->assertSessionHasErrors(['cliente_sucursal_id' => 'En «Bodega Inventada» no se sacan pedidos: elegí otra sala.']);
        $this->corregir($pedido, extra: ['cliente_sucursal_id' => $this->otraSala->id])->assertSessionHasErrors([
            'cliente_sucursal_id' => '«Tienda Inventada Norte» ya tiene su pedido del 30/11/2026, de Carlos Inventado. Si es el mismo, anulá uno de los dos.',
        ]);
        $this->assertSame($this->sala->id, $pedido->refresh()->cliente_sucursal_id);
    }

    /** El de otro día también frena si va en el mismo viaje, esté como esté el viaje. */
    public function test_la_sala_nueva_con_un_pedido_del_mismo_viaje_de_otro_dia(): void
    {
        $viaje = SalidaRuta::create(['ruta_id' => $this->ruta->id, 'fecha_inicio' => '2026-11-28', 'estado' => EstadoSalidaRuta::Finalizada]);
        $this->pedido([$this->canilla->id => '3'], $this->otraSala, ['fecha' => '2026-11-28', 'salida_ruta_id' => $viaje->id]);
        $pedido = $this->pedido(extra: ['salida_ruta_id' => $viaje->id]);
        $otroViaje = $this->pedido(sala: $this->nuevaSala('Sala de Otro Viaje'));

        $this->corregir($pedido, extra: ['cliente_sucursal_id' => $this->otraSala->id])->assertSessionHasErrors([
            'cliente_sucursal_id' => '«Tienda Inventada Norte» ya tiene su pedido del 28/11/2026, de Carlos Inventado. Si es el mismo, anulá uno de los dos.',
        ]);
        // Sin viaje en común y de otro día: pasa.
        $this->corregir($otroViaje, extra: ['cliente_sucursal_id' => $this->otraSala->id])->assertSessionHasNoErrors();
        $this->assertSame($this->otraSala->id, $otroViaje->refresh()->cliente_sucursal_id);
    }

    /** La tienda nueva no cambia de sala acá: se enlaza con «Dar de alta la tienda». Sus cantidades, sí. */
    public function test_la_tienda_nueva_no_cambia_de_sala_al_corregir(): void
    {
        $tienda = $this->pedido(extra: ['cliente_sucursal_id' => null, 'ruta_id' => null, 'sala_nueva_nombre' => 'Tienda Nueva Inventada']);

        $this->corregir($tienda, extra: ['cliente_sucursal_id' => $this->otraSala->id])
            ->assertSessionHasErrors(['cliente_sucursal_id' => 'La tienda nueva se enlaza a su sala con «Dar de alta la tienda».']);
        $this->assertNull($tienda->refresh()->cliente_sucursal_id);
        $this->corregir($tienda, [$this->galleta->id => '7'])->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Pedido corregido: «Tienda Nueva Inventada (tienda nueva)».');
    }

    /**
     * Su propia sala, desactivada o entre las que no sacan pedidos, no frena: las cantidades se
     * siguen corrigiendo.
     */
    public function test_la_sala_propia_desactivada_o_sin_pedidos_no_frena(): void
    {
        $desactivada = $this->pedido();
        $this->sala->update(['activo' => false]);
        $sinPedidos = $this->pedido(sala: $this->otraSala);
        Ajustes::guardarComoSistema('pedidos.salas_sin_pedidos', [(string) $this->otraSala->id]);

        foreach ([$desactivada, $sinPedidos] as $pedido) {
            $this->corregir($pedido, [$this->galleta->id => '8'])->assertSessionHasNoErrors();
            $this->assertSame('8.0000', $this->cantidad($pedido, $this->galleta));
        }
    }

    // ══════════════════════════════ anular

    /**
     * Se anula sin envíos vigentes: pendiente, en «Terminados» sin haber salido nada, o «No se
     * trae». Con algo que salió, el aviso de corregir. Anulado o que volvió: 403.
     */
    public function test_anular_segun_el_estado(): void
    {
        foreach (EstadoPedidoSala::cases() as $i => $estado) {
            $pedido = $this->llevarA($this->pedido(sala: $this->nuevaSala('Sala Anular '.$i)), $estado);

            match ($estado) {
                EstadoPedidoSala::Registrado, EstadoPedidoSala::Listo, EstadoPedidoSala::NoSeTrae => $this->anular($pedido)
                    ->assertSessionHasNoErrors()->assertRedirect(route('rutas.pedidos.show', $pedido))
                    ->assertSessionHas('status', 'Pedido de «Sala Anular '.$i.'» anulado.'),
                EstadoPedidoSala::Parcial, EstadoPedidoSala::Enviado => $this->anular($pedido)->assertSessionHasErrors(['pedido' => PedidosOficina::CON_ENVIO]),
                EstadoPedidoSala::Anulado, EstadoPedidoSala::Volvio => [
                    $this->get(route('rutas.pedidos.anular', $pedido))->assertForbidden(),
                    $this->anular($pedido)->assertForbidden(),
                ],
            };

            $esperado = match ($estado) {
                EstadoPedidoSala::Registrado, EstadoPedidoSala::Listo, EstadoPedidoSala::NoSeTrae => EstadoPedidoSala::Anulado,
                default => $estado,
            };
            $pedido->refresh();
            $this->assertSame($esperado, $pedido->estado, $estado->value);
            // Anulado deja de armarse: nada queda «Armando».
            $this->assertTrue($pedido->estado !== EstadoPedidoSala::Anulado || $pedido->armando_desde === null, $estado->value);
        }

        // El resto de un pedido que salió en parte, aunque esté en «Terminados»: tampoco.
        $resto = $this->listoResto($this->pedido(sala: $this->nuevaSala('Sala Resto')));
        $this->anular($resto)->assertSessionHasErrors(['pedido' => PedidosOficina::CON_ENVIO]);
        $this->assertSame(EstadoPedidoSala::Listo, $resto->refresh()->estado);
    }

    /**
     * El pedido web también lo anula la oficina, sin envíos.
     *
     * Posible error: el pedido de la tienda web (ya pagado y facturado por la tienda) queda como
     * estaba; nadie le avisa a la tienda ni al cliente.
     */
    public function test_la_oficina_anula_un_pedido_web(): void
    {
        $web = $this->pedidoWeb();

        $this->anular($web)->assertSessionHasNoErrors();

        $this->assertSame(EstadoPedidoSala::Anulado, $web->refresh()->estado);
        $this->assertSame(EstadoPedidoWeb::Facturado, PedidoWeb::query()->where('pedido_sala_id', $web->id)->sole()->estado);
        $this->assertFalse(app(PedidosFabrica::class)->porMandar()->whereKey($web->id)->exists());
    }

    /** La sala que la oficina le pone a un pedido no puede ser una que no existe. */
    public function test_la_sala_tiene_que_existir(): void
    {
        $pedido = $this->pedido();
        $this->corregir($pedido, extra: ['cliente_sucursal_id' => ClienteSucursal::max('id') + 100])
            ->assertSessionHasErrors(['cliente_sucursal_id' => 'Elegí una sala activa.']);
        $this->corregir($pedido, extra: ['cliente_sucursal_id' => 'otra'])->assertSessionHasErrors(['cliente_sucursal_id' => 'Elegí una sala de la lista.']);
        $this->assertSame($this->sala->id, $pedido->refresh()->cliente_sucursal_id);
    }
}

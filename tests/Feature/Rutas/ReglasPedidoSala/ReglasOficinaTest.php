<?php

namespace Tests\Feature\Rutas\ReglasPedidoSala;

use App\Enums\EstadoDte;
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
use App\Models\User;
use App\Services\Rutas\PedidosFabrica;
use App\Services\Rutas\PedidosOficina;
use App\Services\Rutas\ResumenDiarioPedidos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Parte 1 del 30/11/2026: pruebas que fijan las reglas del pedido de sala, antes de juntarlas
 * en un solo módulo (partes 2 y 3). Lo marcado «parte 3 (P#)» es lo que Melqui dio vuelta el
 * 30/11/2026 y ya pide lo nuevo; lo que en la parte 1 era «posible error», también.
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
     * P5 (30/11/2026): cualquier cambio de la oficina, también solo el de la sala, saca la caja de
     * «Terminados»: la fábrica la revisa e imprime el papel nuevo, con la sala nueva. Lo marcado
     * queda como estaba.
     */
    public function test_p5_cambiar_solo_la_sala_saca_la_caja_de_terminados(): void
    {
        // parte 3 (P5): ya no queda en «Terminados» con el papel de la sala vieja.
        $pedido = $this->llevarA($this->pedido(), EstadoPedidoSala::Listo);

        $this->corregir($pedido, extra: ['cliente_sucursal_id' => $this->otraSala->id])->assertSessionHasNoErrors();

        $pedido->refresh();
        $this->assertSame([EstadoPedidoSala::Registrado, $this->otraSala->id], [$pedido->estado, $pedido->cliente_sucursal_id]);
        $this->assertSame(['10.0000', '5.0000'], $pedido->lineas()->orderBy('id')->pluck('va_borrador')->map(fn ($c) => (string) $c)->all());
        $log = Activity::where('description', PedidosOficina::AUDITORIA_CORRIGE)->sole();
        $this->assertSame([EstadoPedidoSala::Listo->value, EstadoPedidoSala::Registrado->value], [$log->properties['estado_anterior'], $log->properties['estado_nuevo']]);
        $this->actingAs($this->fabrica)->get(route('fabrica.pedidos.index', ['ver' => 'para-mandar']))->assertOk()
            ->assertDontSee('Terminados (1)')->assertSee('Tienda Inventada Norte');
        $this->post(route('fabrica.pedidos.mandar-caja', $pedido), ['clave' => (string) Str::uuid(), 'version' => $this->version($pedido)])
            ->assertSessionHasErrors(['pedido' => PedidosFabrica::NO_ESTA_PARA_MANDAR]);
        // La fábrica la revisa e imprime el papel nuevo: vuelve a «Terminados».
        $this->patch(route('fabrica.pedidos.listo', $pedido), ['listo' => '1', 'papel' => '1', 'version' => $this->version($pedido)])
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'El pedido de Tienda Inventada Norte quedó en «Terminados».');
    }

    /**
     * P6 (30/11/2026): lo facturado no se toca, pero lo que todavía no salió sí se corrige. Con un
     * envío en un CCF (aceptado o en borrador), la oficina corrige y cierra lo que falta; la sala
     * (va en el CCF) y anular, no. Cerrado y facturado, ya no queda nada que corregir. (La PC de
     * pedidos, con la misma regla: ReglasFabricaTest.)
     */
    public function test_p6_con_un_envio_facturado_la_oficina_corrige_lo_que_no_salio(): void
    {
        // parte 3 (P6): la frena solo lo que ya está en un CCF.
        $pedido = $this->llevarA($this->pedido(), EstadoPedidoSala::Parcial);
        $this->facturarEnvio(PedidoSalaEnvio::sole());

        $this->get(route('rutas.pedidos.show', $pedido))->assertOk()
            ->assertSee(route('rutas.pedidos.corregir', $pedido), false)->assertDontSee(route('rutas.pedidos.anular', $pedido), false);
        $this->get(route('rutas.pedidos.corregir', $pedido))->assertOk()->assertSee(PedidosOficina::FACTURADO)->assertDontSee('Buscar sala');
        $this->corregir($pedido, [$this->canilla->id => '3'])->assertSessionHasNoErrors();
        $this->corregir($pedido, extra: ['cliente_sucursal_id' => $this->otraSala->id])->assertSessionHasErrors(['pedido' => PedidosOficina::FACTURADO]);
        $this->anular($pedido)->assertSessionHasErrors(['pedido' => PedidosOficina::FACTURADO]);

        $pedido->refresh();
        $this->assertSame([EstadoPedidoSala::Parcial, $this->sala->id, '3.0000'], [$pedido->estado, $pedido->cliente_sucursal_id, $this->cantidad($pedido, $this->canilla)]);

        // «Aunque sea en borrador»: lo mismo.
        $borrador = $this->llevarA($this->pedido(sala: $this->nuevaSala('Sala Borrador')), EstadoPedidoSala::Parcial);
        $this->facturarEnvio($this->enviosDe($borrador)->sole(), EstadoDte::Borrador);
        $this->corregir($borrador, [$this->canilla->id => '4'])->assertSessionHasNoErrors();
        $this->corregir($borrador, extra: ['cliente_sucursal_id' => $this->otraSala->id])->assertSessionHasErrors(['pedido' => PedidosOficina::EN_BORRADOR]);
        $this->assertSame(['4.0000', 'Sala Borrador'], [$this->cantidad($borrador, $this->canilla), $borrador->refresh()->nombreSala()]);

        // Cerrado con lo que falta y facturado: nada más que corregir.
        $this->patch(route('rutas.pedidos.no-mandar.guardar', $pedido), ['version' => $this->version($pedido), 'motivo' => 'No hay canillas'])->assertSessionHasNoErrors();
        $this->get(route('rutas.pedidos.show', $pedido))->assertOk()->assertSee(PedidosOficina::FACTURADO)
            ->assertDontSee(route('rutas.pedidos.corregir', $pedido), false);
        $this->corregir($pedido, extra: ['cliente_sucursal_id' => $this->otraSala->id])->assertSessionHasErrors(['pedido' => PedidosOficina::FACTURADO]);
        $this->assertSame([EstadoPedidoSala::Enviado, $this->sala->id], [$pedido->refresh()->estado, $pedido->cliente_sucursal_id]);
    }

    /**
     * Lo que falta y no va (P4, 30/11/2026): «No mandar lo que falta» de la oficina queda igual
     * que el de la PC de pedidos. Lo pedido no baja: el faltante queda a la vista («pidió 10,
     * llegó 6, faltó 4», con su «F»), sale en «Cerrados con faltantes» y en el correo del día con
     * su motivo, y la fábrica lo reabre con «Mandar lo que faltó».
     */
    public function test_p4_no_mandar_lo_que_falta_desde_la_oficina_deja_el_faltante_como_la_fabrica(): void
    {
        // parte 3 (P4): la oficina tiene su propio «No mandar lo que falta», con la regla de la fábrica.
        $fabrica = $this->pedido();
        $oficina = $this->pedido(sala: $this->otraSala);
        foreach ([$fabrica, $oficina] as $pedido) {
            $this->mandarConServicio($pedido, [$this->galleta->id => '6', $this->canilla->id => '5'], sigue: true);
        }

        $this->actingAs($this->fabrica)->patch(route('fabrica.pedidos.cerrar', $fabrica), ['version' => $this->version($fabrica), 'motivo' => 'No hay galletas'])
            ->assertSessionHas('status', 'Lo que falta del pedido de Súper Ficticio Centro no se manda.');
        $this->actingAs($this->oficina)->get(route('rutas.pedidos.show', $oficina))->assertOk()
            ->assertSee(route('rutas.pedidos.no-mandar', $oficina), false);
        $this->get(route('rutas.pedidos.no-mandar', $oficina))->assertOk()->assertSee('Pidió 10 · llegó 6 · falta 4');
        $this->patch(route('rutas.pedidos.no-mandar.guardar', $oficina), ['version' => $this->version($oficina), 'motivo' => 'No hay galletas'])
            ->assertSessionHasNoErrors()->assertRedirect(route('rutas.pedidos.show', $oficina))
            ->assertSessionHas('status', 'Lo que falta del pedido de «Tienda Inventada Norte» no se manda.');

        $cargar = fn (PedidoSala $p) => PedidoSala::with('lineas.envioLineasVigentes')->findOrFail($p->id);
        foreach (['Súper Ficticio Centro' => $fabrica, 'Tienda Inventada Norte' => $oficina] as $sala => $pedido) {
            $this->assertSame([EstadoPedidoSala::Enviado, '10.0000'], [$pedido->refresh()->estado, $this->cantidad($pedido, $this->galleta)], $sala);
            $this->assertTrue($cargar($pedido)->faltaAlgo(), $sala);
            $this->assertTrue($this->fabrica->can('reabrir', $cargar($pedido)), $sala);
            $this->get(route('rutas.pedidos.hoja', $pedido))->assertOk()
                ->assertSeeInOrder(['Galleta de prueba', '10', '6', 'aria-label="Faltó"', '4'], false);
        }
        $this->assertSame([$fabrica->id => 'No hay galletas', $oficina->id => 'No hay galletas'], app(PedidosFabrica::class)->motivosDeCierre([$fabrica->id, $oficina->id]));
        $correo = app(ResumenDiarioPedidos::class)->contenido(Carbon::parse(self::HOY), now()->addMinute())['salas'];
        foreach (['Súper Ficticio Centro', 'Tienda Inventada Norte'] as $sala) {
            $this->assertSame('No hay galletas', $correo[$sala]['cerrados'][0]['motivo'], $sala);
            $this->assertSame([['Galleta de prueba', '4']], array_map(fn (array $p) => [$p['nombre'], $p['cantidad']], $correo[$sala]['cerrados'][0]['productos']), $sala);
        }

        $this->actingAs($this->fabrica)->get(route('fabrica.pedidos.index', ['ver' => 'hechos']))->assertOk()
            ->assertSee(route('fabrica.pedidos.reabrir', $fabrica), false)
            ->assertSee(route('fabrica.pedidos.reabrir', $oficina), false);
        $this->patch(route('fabrica.pedidos.reabrir', $oficina))->assertSessionHasNoErrors();
        $this->assertSame(EstadoPedidoSala::Parcial, $oficina->refresh()->estado);
    }

    /**
     * P4: el «No mandar lo que falta» de la oficina tiene los permisos de «Corregir» y la regla de
     * la fábrica. Solo con algo ya mandado y lo demás por mandar (el resto en «Terminados»
     * también); sin nada mandado es «Anular»; cerrado, ya está. El motivo es obligatorio.
     */
    public function test_p4_quien_y_cuando_no_manda_lo_que_falta_la_oficina(): void
    {
        $pedido = $this->llevarA($this->pedido(), EstadoPedidoSala::Parcial);
        $cerrar = fn (PedidoSala $p, string $motivo = 'No hay canillas') => $this->patch(route('rutas.pedidos.no-mandar.guardar', $p), ['version' => $this->version($p), 'motivo' => $motivo]);

        foreach (['vendedor', 'jefatura', 'fabrica'] as $rol) {
            $this->actingAs($this->usuario($rol, ficha: $rol !== 'fabrica'));
            $this->get(route('rutas.pedidos.no-mandar', $pedido))->assertForbidden();
            $cerrar($pedido)->assertForbidden();
        }
        $this->actingAs($this->oficina);
        $cerrar($pedido, '')->assertSessionHasErrors(['motivo' => 'Escribí por qué no se manda lo que falta.']);
        $this->assertSame(EstadoPedidoSala::Parcial, $pedido->refresh()->estado);

        $pendiente = $this->pedido(sala: $this->nuevaSala('Sala Pendiente'));
        $this->get(route('rutas.pedidos.show', $pendiente))->assertOk()->assertDontSee(route('rutas.pedidos.no-mandar', $pendiente), false);
        $this->get(route('rutas.pedidos.no-mandar', $pendiente))->assertRedirect(route('rutas.pedidos.show', $pendiente))
            ->assertSessionHas('error', PedidosOficina::NADA_SALIO);
        $cerrar($pendiente)->assertSessionHasErrors(['pedido' => PedidosOficina::NADA_SALIO]);
        $mandado = $this->llevarA($this->pedido(sala: $this->nuevaSala('Sala Mandada')), EstadoPedidoSala::Enviado);
        $cerrar($mandado)->assertSessionHasErrors(['pedido' => PedidosFabrica::CERRADO]);

        $resto = $this->listoResto($this->pedido(sala: $this->nuevaSala('Sala Resto')));
        $cerrar($resto)->assertSessionHasNoErrors();
        $cerrar($pedido)->assertSessionHasNoErrors();
        $this->assertSame([EstadoPedidoSala::Enviado, EstadoPedidoSala::Enviado, EstadoPedidoSala::Registrado, EstadoPedidoSala::Enviado],
            [$resto->refresh()->estado, $pedido->refresh()->estado, $pendiente->refresh()->estado, $mandado->refresh()->estado]);
        $this->assertSame(2, Activity::where('description', PedidosFabrica::AUDITORIA_LO_QUE_FALTA)->where('causer_id', $this->oficina->id)->count());
    }

    /**
     * P7 (30/11/2026): lo que volvió a la fábrica y lo que «No se trae» no cuentan como el pedido
     * de la sala, en ninguna pantalla: la oficina le mueve otro pedido de ese día. (Al vendedor,
     * lo mismo: ReglasVendedorTest.)
     */
    public function test_p7_lo_que_volvio_o_no_se_trae_no_frena_a_la_oficina_al_mover_otro_pedido(): void
    {
        // parte 3 (P7): la misma regla que el vendedor.
        $this->llevarA($this->pedido(sala: $this->otraSala), EstadoPedidoSala::Volvio);
        $noSeTrae = $this->nuevaSala('Sala No Se Trae');
        $this->llevarA($this->pedido(sala: $noSeTrae), EstadoPedidoSala::NoSeTrae);
        $pedido = $this->pedido();

        $this->corregir($pedido, extra: ['cliente_sucursal_id' => $this->otraSala->id])->assertSessionHasNoErrors();
        $this->assertSame($this->otraSala->id, $pedido->refresh()->cliente_sucursal_id);
        $this->corregir($pedido, extra: ['cliente_sucursal_id' => $noSeTrae->id])->assertSessionHasNoErrors();
        $this->assertSame($noSeTrae->id, $pedido->refresh()->cliente_sucursal_id);
    }

    /**
     * P7: tampoco frenan al enlazar los demás pedidos de una tienda nueva a su sala. El que va en
     * el mismo viaje que un pedido de la sala que volvió se enlaza igual.
     */
    public function test_p7_lo_que_volvio_no_frena_enlazar_la_tienda_nueva(): void
    {
        $viaje = SalidaRuta::create(['ruta_id' => $this->ruta->id, 'fecha_inicio' => self::HOY, 'estado' => EstadoSalidaRuta::EnCurso]);
        $this->llevarA($this->pedido(sala: $this->otraSala, extra: ['salida_ruta_id' => $viaje->id, 'fecha' => '2026-11-29']), EstadoPedidoSala::Volvio);
        $tienda = ['cliente_sucursal_id' => null, 'ruta_id' => null, 'sala_nueva_nombre' => 'Tienda Nueva Inventada'];
        $abierto = $this->pedido(extra: $tienda);
        $enElViaje = $this->pedido(extra: $tienda + ['salida_ruta_id' => $viaje->id, 'fecha' => '2026-11-28']);

        $this->post(route('facturacion.pedidos.tienda.enlazar', $abierto), ['cliente_sucursal_id' => $this->otraSala->id])->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn (string $s) => str_contains($s, 'También quedó enlazado 1 pedido más') && ! str_contains($s, 'No se enlazaron'));
        $this->assertSame([$this->otraSala->id, $this->otraSala->id], [$abierto->refresh()->cliente_sucursal_id, $enElViaje->refresh()->cliente_sucursal_id]);
    }

    /**
     * P8 (30/11/2026): los pedidos web no se corrigen desde «Corregir» de la oficina: se
     * resuelven en «Pedidos web», como ya dice la fábrica. El aviso claro en el detalle, al abrir
     * «Corregir» y al guardar. Sin sala, no frena al vendedor.
     */
    public function test_p8_la_oficina_no_corrige_un_pedido_web(): void
    {
        // parte 3 (P8): ni las cantidades ni la sala.
        $web = $this->pedidoWeb('2');

        $this->get(route('rutas.pedidos.show', $web))->assertOk()->assertSee(PedidosOficina::PEDIDO_WEB)
            ->assertDontSee(route('rutas.pedidos.corregir', $web), false)->assertDontSee(route('rutas.pedidos.anular', $web), false);
        $this->get(route('rutas.pedidos.corregir', $web))->assertRedirect(route('rutas.pedidos.show', $web))
            ->assertSessionHas('error', PedidosOficina::PEDIDO_WEB);
        $this->corregir($web, [$this->galleta->id => '3'], ['cliente_sucursal_id' => $this->sala->id])
            ->assertSessionHasErrors(['pedido' => 'Los pedidos web se resuelven en Pedidos web.']);

        $web->refresh();
        $this->assertSame([OrigenPedidoSala::Web, null, '2.0000'], [$web->origen, $web->cliente_sucursal_id, $this->cantidad($web, $this->galleta)]);
        $this->assertSame(0, Activity::where('description', PedidosOficina::AUDITORIA_CORRIGE)->count());
        $this->actingAs($this->vendedor)->post(route('rutas.sacar-pedido.store', $this->sala), ['cantidades' => [$this->galleta->id => '4']])
            ->assertSessionHasNoErrors();
    }

    /**
     * El aviso P8 del detalle lleva a «Pedidos web» (02/12/2026), solo para quien la puede
     * abrir (`dte.ver`). El jefe de vendedores corrige pedidos en la oficina pero no ve
     * Facturación: el mismo aviso, sin enlace.
     */
    public function test_p8_el_aviso_lleva_a_pedidos_web_solo_a_quien_la_abre(): void
    {
        $web = $this->pedidoWeb('2');
        $enlace = route('facturacion.pedidos-web.index');

        $this->get(route('rutas.pedidos.show', $web))->assertOk()
            ->assertSeeInOrder([PedidosOficina::PEDIDO_WEB, 'href="'.$enlace.'"', 'Ir a Pedidos web'], false);

        $jefe = User::factory()->create(['activo' => true])->assignRole('jefe_vendedores');
        $this->actingAs($jefe)->get(route('rutas.pedidos.show', $web))->assertOk()
            ->assertSee(PedidosOficina::PEDIDO_WEB)->assertDontSee($enlace, false)->assertDontSee('Ir a Pedidos web');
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
     * El pedido web, ya pagado y facturado por la tienda, no lo anula la oficina (el «posible
     * error» de la parte 1, P8): se resuelve en «Pedidos web». Sigue por mandar.
     */
    public function test_la_oficina_no_anula_un_pedido_web(): void
    {
        $web = $this->pedidoWeb();

        $this->get(route('rutas.pedidos.anular', $web))->assertRedirect(route('rutas.pedidos.show', $web))
            ->assertSessionHas('error', PedidosOficina::PEDIDO_WEB);
        $this->anular($web)->assertSessionHasErrors(['pedido' => PedidosOficina::PEDIDO_WEB]);

        $this->assertSame(EstadoPedidoSala::Registrado, $web->refresh()->estado);
        $this->assertSame(EstadoPedidoWeb::Facturado, PedidoWeb::query()->where('pedido_sala_id', $web->id)->sole()->estado);
        $this->assertTrue(app(PedidosFabrica::class)->porMandar()->whereKey($web->id)->exists());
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

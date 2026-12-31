<?php

namespace Tests\Feature\Facturacion;

use App\Enums\EstadoPedidoSala;
use App\Models\Cliente;
use App\Models\ClienteSucursal;
use App\Models\Dte;
use App\Models\Empresa;
use App\Models\Establecimiento;
use App\Models\OrdenCompraRecibida;
use App\Models\PedidoSala;
use App\Models\PersonalRuta;
use App\Models\Producto;
use App\Models\PuntoVenta;
use App\Models\Ruta;
use App\Models\UnidadMedida;
use App\Models\User;
use App\Services\Ppq\GmailClient;
use App\Services\Rutas\FacturarPedido;
use App\Services\Rutas\OrdenDelPedido;
use App\Support\Dte\ComparacionOrdenCompra;
use App\Support\Dte\ReglaOrdenCompra;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Cobros\GmailClientDeImportacion;
use Tests\Feature\Ordenes\OrdenCompraParserTest;
use Tests\TestCase;

/**
 * La orden de compra que llegó por correo contra el pedido (Melqui, 30/12/2026): en «Llegó de
 * pedidos» y en la ficha del pedido se ve si es igual o qué cambia; si la sala la mandó mal,
 * «Esperar orden nueva» la descarta y se puede deshacer. Salas, productos, códigos y órdenes
 * inventados.
 */
class OrdenContraPedidoTest extends TestCase
{
    use RefreshDatabase;

    private User $oficina;

    private PersonalRuta $persona;

    private Ruta $ruta;

    private Producto $cocada;

    private Producto $mani;

    private Producto $turron;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-30 09:00:00');
        OrdenCompraRecibida::olvidarInstalacion();

        $this->oficina = User::factory()->create(['activo' => true])->assignRole('facturacion');
        $this->persona = PersonalRuta::create(['nombre' => 'Vendedor de prueba', 'user_id' => $this->oficina->id]);
        $this->ruta = Ruta::create(['nombre' => 'Zona de prueba']);

        $empresa = Empresa::create(['razon_social' => 'Empresa de prueba', 'ambiente' => '00', 'activo' => true]);
        $estab = Establecimiento::create(['empresa_id' => $empresa->id, 'codigo' => 'M001', 'nombre' => 'Casa', 'activo' => true]);
        PuntoVenta::create(['establecimiento_id' => $estab->id, 'codigo' => 'P001', 'nombre' => 'Caja', 'activo' => true]);

        UnidadMedida::create(['codigo' => '59', 'nombre' => 'Unidad', 'abreviatura' => 'u', 'activo' => true]);
        $this->cocada = $this->producto('Cocada de prueba', '7400000000011', '1.25', 1);
        $this->mani = $this->producto('Maní de prueba', '7400000000028', '2.00', 2);
        $this->turron = $this->producto('Turrón de prueba', '7400000000035', '1.10', 3);

        $this->actingAs($this->oficina);
    }

    private function producto(string $nombre, string $barra, string $precio, int $posicion): Producto
    {
        return Producto::factory()->create(['nombre' => $nombre, 'codigo_barra' => $barra, 'precio_unitario' => $precio, 'posicion_oc' => $posicion]);
    }

    private function sala(string $codigo, bool $exigeOc = true): ClienteSucursal
    {
        return Cliente::factory()->contribuyente()->create(['nombre' => 'Cliente de prueba '.$codigo, 'requiere_orden_compra' => $exigeOc])
            ->sucursales()->create(['nombre' => 'Sala de prueba '.$codigo, 'codigo' => $codigo, 'ruta_id' => $this->ruta->id]);
    }

    /**
     * Un pedido con lo que pidió y, si ya salió, un envío con lo que llegó (sin `$llego`, todo).
     *
     * @param  list<array{0: Producto, 1: int}>  $pidio
     * @param  list<array{0: Producto, 1: int}>|null  $llego  null = lo que pidió; [] = todavía no salió nada
     */
    private function pedido(ClienteSucursal $sala, array $pidio, ?array $llego = null, ?string $oc = null): PedidoSala
    {
        $pedido = PedidoSala::create([
            'cliente_sucursal_id' => $sala->id, 'ruta_id' => $this->ruta->id, 'sacado_por_id' => $this->persona->id,
            'registrado_por' => $this->oficina->id, 'fecha' => now()->toDateString(), 'numero_orden_compra' => $oc,
            'estado' => $llego === [] ? EstadoPedidoSala::Registrado : EstadoPedidoSala::Enviado,
        ]);
        foreach ($pidio as [$producto, $cantidad]) {
            $pedido->lineas()->create(['producto_id' => $producto->id, 'cantidad' => $cantidad]);
        }
        if ($llego !== []) {
            $envio = $pedido->envios()->create(['numero' => 1, 'clave' => (string) Str::uuid(), 'fecha' => now()->toDateString(), 'registrado_por' => $this->oficina->id]);
            foreach ($llego ?? $pidio as [$producto, $cantidad]) {
                $envio->lineas()->create(['pedido_sala_linea_id' => $pedido->lineas()->where('producto_id', $producto->id)->value('id'), 'cantidad' => $cantidad]);
            }
        }

        return $pedido;
    }

    /** @param  list<array{0: Producto, 1: int}>|null  $lineas  null = llegó, pero no se leyeron sus productos */
    private function orden(ClienteSucursal $sala, string $numero, ?array $lineas): OrdenCompraRecibida
    {
        $lineas = $lineas === null ? null : array_map(fn (array $l) => [
            'codigo' => $l[0]->codigo_barra, 'articulo' => 'ARTICULO CORT', 'cantidad' => $l[1].'.000',
            'precio' => $precio = number_format((float) $l[0]->precio_unitario, 4, '.', ''), 'total' => bcmul((string) $l[1], $precio, 2),
        ], $lineas);

        return OrdenCompraRecibida::create([
            'numero' => $numero, 'sala_codigo' => $sala->codigo, 'cliente_sucursal_id' => $sala->id, 'fecha_creacion' => now()->toDateString(),
            'total' => $lineas === null ? null : array_reduce($lineas, fn (string $suma, array $l) => bcadd($suma, $l['total'], 2), '0'),
            'lineas' => $lineas, 'pdf_path' => 'ppq/ordenes-compra/x.pdf', 'pdf_hash' => hash('sha256', $numero),
            'gmail_message_id' => 'm-'.$numero, 'estado' => OrdenCompraRecibida::LEIDA,
        ]);
    }

    private function lista(): TestResponse
    {
        return $this->actingAs($this->oficina)->get(route('facturacion.llego-de-fabrica'))->assertOk();
    }

    /** @return array<string, list<int>> [grupo => N.º de pedido], sin los vacíos, en el orden de la pantalla */
    private function grupos(TestResponse $lista): array
    {
        return $lista->viewData('grupos')->filter(fn ($g) => $g['pedidos']->isNotEmpty())
            ->mapWithKeys(fn ($g) => [$g['clave'] => $g['pedidos']->pluck('id')->all()])->all();
    }

    public function test_la_orden_igual_al_pedido_lo_dice_y_se_factura_como_siempre(): void
    {
        $sala = $this->sala('0101');
        $pedido = $this->pedido($sala, [[$this->cocada, 15], [$this->mani, 4]]);
        $this->orden($sala, '26120101000001', [[$this->mani, 4], [$this->cocada, 15]]);

        $lista = $this->lista()->assertSee('OC lista')->assertSee('Igual al pedido')
            ->assertDontSee('Orden distinta')->assertDontSee('Facturar así')->assertDontSee('Esperar orden nueva');

        $this->assertSame(['para_facturar' => [$pedido->id]], $this->grupos($lista));
        $this->assertTrue($lista->viewData('oc')[$pedido->id]['directo']);
    }

    public function test_la_orden_distinta_sale_primero_y_dice_que_cambia_con_los_dos_montos(): void
    {
        $igual = $this->pedido($salaIgual = $this->sala('0101'), [[$this->mani, 4]]);
        $this->orden($salaIgual, '26120101000001', [[$this->mani, 4]]);
        // La sala pidió 15 cocadas y 4 de maní; la orden trae 3 cocadas y un turrón que nadie pidió.
        $sala = $this->sala('0102');
        $pedido = $this->pedido($sala, [[$this->cocada, 15], [$this->mani, 4]]);
        $this->orden($sala, '26120102000002', [[$this->cocada, 3], [$this->turron, 2]]);

        $lista = $this->lista();

        $this->assertSame(['distinta' => [$pedido->id], 'para_facturar' => [$igual->id]], $this->grupos($lista));
        $lista->assertSeeInOrder([
            'Orden distinta al pedido', 'Sala de prueba 0102', 'Orden distinta', '26120102000002', 'La orden no es igual al pedido: cambian 3 productos',
            'Cocada de prueba: orden 3, pedido 15.', 'Maní de prueba: orden 0, pedido 4.', 'Turrón de prueba: orden 2, pedido 0.',
            // 3 × 1.25 + 2 × 1.10 y 15 × 1.25 + 4 × 2.00.
            '$5.95', '$26.75', 'Facturar así', 'Esperar orden nueva',
            'Para facturar (OC lista)', 'Sala de prueba 0101', 'Igual al pedido',
        ]);
        // «Facturar así» hace lo mismo que «Facturar»: va directo al borrador, con esa orden.
        $this->post(route('facturacion.pedidos.facturar', $pedido), ['numero_orden_compra' => '26120102000002', 'directo' => '1'])
            ->assertSessionHasNoErrors()->assertRedirectContains('/editar');
        // Con el borrador abierto ya no se compara acá: lo hace el editor, con lo que lleva el CCF.
        $this->assertNull($this->lista()->assertDontSee('Orden distinta')->viewData('oc')[$pedido->id]['comparacion']);
    }

    public function test_alcanza_con_que_sea_igual_a_lo_que_llego_o_a_lo_que_se_pidio(): void
    {
        // La fábrica mandó 12 de las 15 y la orden trae 12: es lo que se va a facturar.
        $menos = $this->pedido($salaMenos = $this->sala('0101'), [[$this->cocada, 15]], [[$this->cocada, 12]]);
        $this->orden($salaMenos, '26120101000001', [[$this->cocada, 12]]);
        // Mandó 12 y la orden trae las 15 pedidas: también está bien, lo que faltó ya se ve en la fila.
        $todo = $this->pedido($salaTodo = $this->sala('0102'), [[$this->cocada, 15]], [[$this->cocada, 12]]);
        $this->orden($salaTodo, '26120102000002', [[$this->cocada, 15]]);
        // Ni una ni otra: se muestra contra lo pedido.
        $ninguna = $this->pedido($salaNinguna = $this->sala('0103'), [[$this->cocada, 15]], [[$this->cocada, 12]]);
        $this->orden($salaNinguna, '26120103000003', [[$this->cocada, 3]]);

        $lista = $this->lista()->assertSee('Cocada de prueba: orden 3, pedido 15.');

        $this->assertSame(['distinta' => [$ninguna->id], 'para_facturar' => [$menos->id, $todo->id]], $this->grupos($lista));
    }

    public function test_si_no_se_leyeron_los_productos_pide_revisarla_y_la_fila_queda_como_hoy(): void
    {
        $sala = $this->sala('0101');
        $pedido = $this->pedido($sala, [[$this->cocada, 15]]);
        $this->orden($sala, '26120101000001', null);

        $lista = $this->lista()->assertSee('No se pudieron leer los productos de la orden: al facturar, abrila con «Ver CCF y orden».')
            ->assertSee('OC lista')->assertDontSee('Igual al pedido')->assertDontSee('Facturar así');

        $this->assertSame(['para_facturar' => [$pedido->id]], $this->grupos($lista));
    }

    /**
     * Dos pedidos de la sala y una sola orden: puede ser de cualquiera. La fila sigue «Revisar
     * OC», pero ya se ve de cuál es, y desde el otro no se descarta la orden que sí va.
     */
    public function test_con_otro_pedido_sin_oc_se_ve_de_cual_es_la_orden_y_no_se_descarta_desde_el_que_no_es(): void
    {
        $sala = $this->sala('0101');
        $suyo = $this->pedido($sala, [[$this->cocada, 15]]);
        $otro = $this->pedido($sala, [[$this->mani, 4]]);
        $this->orden($sala, '26120101000001', [[$this->cocada, 15]]);

        $lista = $this->lista()->assertSee(FacturarPedido::OC_DE_OTRO_PEDIDO)->assertSee('Revisar OC')
            ->assertSee('Igual al pedido')->assertSee('Maní de prueba: orden 0, pedido 4.')->assertDontSee('Esperar orden nueva');

        $this->assertSame(['esperando_oc' => [$suyo->id, $otro->id]], $this->grupos($lista));
    }

    public function test_no_hace_consultas_por_cada_fila(): void
    {
        $consultas = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->lista()->assertSee('Igual al pedido');
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $fila = function (string $codigo): void {
            $this->pedido($sala = $this->sala($codigo), [[$this->cocada, 15], [$this->mani, 4]]);
            $this->orden($sala, '2612'.$codigo.'000001', [[$this->cocada, 15], [$this->mani, 4]]);
        };

        $fila('0101');
        $this->lista();
        $conUna = $consultas();
        foreach (['0102', '0103', '0104', '0105'] as $codigo) {
            $fila($codigo);
        }

        $this->assertSame($conUna, $consultas());
    }

    private function esperar(PedidoSala $pedido, OrdenCompraRecibida $orden): TestResponse
    {
        return $this->from(route('facturacion.llego-de-fabrica'))->patch(route('facturacion.pedidos.orden.esperar', [$pedido, $orden]));
    }

    private function volverAUsar(PedidoSala $pedido, OrdenCompraRecibida $orden): TestResponse
    {
        return $this->from(route('facturacion.llego-de-fabrica'))->patch(route('facturacion.pedidos.orden.usar', [$pedido, $orden]));
    }

    public function test_esperar_orden_nueva_la_descarta_y_se_puede_volver_a_usar(): void
    {
        $sala = $this->sala('0101');
        $pedido = $this->pedido($sala, [[$this->cocada, 15]]);
        $orden = $this->orden($sala, '26120101000001', [[$this->cocada, 3]]);
        $this->lista()->assertSee(route('facturacion.pedidos.orden.esperar', [$pedido, $orden]), false);

        $this->travel(5)->minutes();
        $this->esperar($pedido, $orden)->assertRedirect(route('facturacion.llego-de-fabrica'))->assertSessionHasNoErrors()->assertSessionHas('status');

        $this->assertSame(OrdenCompraRecibida::DESCARTADA, $orden->refresh()->estado);
        $this->assertSame('26120101000001', $orden->numero);
        $lista = $this->lista()->assertSeeInOrder(['Esperando OC', 'Descartaste la orden', '26120101000001', 'Volver a usarla'])
            ->assertDontSee('Facturar así');
        $this->assertSame(['esperando_oc' => [$pedido->id]], $this->grupos($lista));
        $this->assertSame([], $lista->viewData('oc')[$pedido->id]['propuestas']);
        // Tampoco se ofrece en el formulario ni en ningún otro lado.
        $this->assertSame([], OrdenCompraRecibida::pendientesPorSucursal());
        $this->assertSame(0, OrdenCompraRecibida::sinFacturar()->count());
        // Queda en la bitácora de los dos, con quién.
        $delPedido = Activity::where('log_name', 'pedido_sala')->where('subject_id', $pedido->id)->sole();
        $this->assertSame([$orden->id, '26120101000001'], [$delPedido->properties['orden_id'], $delPedido->properties['numero']]);
        $this->assertTrue($delPedido->causer->is($this->oficina));
        $this->assertSame(1, Activity::where('log_name', 'orden_compra')->where('subject_id', $orden->id)->count());

        // Repetir el toque no rompe ni repite nada.
        $this->esperar($pedido, $orden)->assertSessionHasNoErrors()->assertSessionHas('status', 'Esa orden ya estaba descartada.');
        $this->assertSame(2, Activity::whereIn('log_name', ['pedido_sala', 'orden_compra'])->count());

        $this->volverAUsar($pedido, $orden)->assertSessionHasNoErrors()->assertSessionHas('status', 'Se vuelve a usar la orden 26120101000001.');
        $this->assertSame(OrdenCompraRecibida::LEIDA, $orden->refresh()->estado);
        $this->assertSame(['distinta' => [$pedido->id]], $this->grupos($this->lista()->assertDontSee('Descartaste la orden')));
        $this->volverAUsar($pedido, $orden)->assertSessionHasNoErrors()->assertSessionHas('status', 'Esa orden ya se estaba usando.');
        $this->assertSame(4, Activity::whereIn('log_name', ['pedido_sala', 'orden_compra'])->count());
    }

    public function test_cuando_cae_la_orden_nueva_se_compara_otra_vez(): void
    {
        $sala = $this->sala('0101');
        $pedido = $this->pedido($sala, [[$this->cocada, 15]]);
        $this->esperar($pedido, $this->orden($sala, '26120101000001', [[$this->cocada, 3]]));

        $this->orden($sala, '26120101000002', [[$this->cocada, 15]]);

        $lista = $this->lista()->assertSee('26120101000002')->assertSee('Igual al pedido');
        $this->assertSame(['para_facturar' => [$pedido->id]], $this->grupos($lista));
        $this->assertTrue($lista->viewData('oc')[$pedido->id]['directo']);
    }

    public function test_si_el_numero_lo_anoto_el_vendedor_se_le_quita_al_pedido_y_al_deshacer_vuelve(): void
    {
        $sala = $this->sala('0101');
        $pedido = $this->pedido($sala, [[$this->cocada, 15]], oc: '2612-0101-000001');
        $orden = $this->orden($sala, '26120101000001', [[$this->cocada, 3]]);

        $this->esperar($pedido, $orden)->assertSessionHasNoErrors();
        $this->assertNull($pedido->refresh()->numero_orden_compra);
        $this->assertSame(['esperando_oc' => [$pedido->id]], $this->grupos($this->lista()));

        $this->volverAUsar($pedido, $orden)->assertSessionHasNoErrors();
        $this->assertSame('2612-0101-000001', $pedido->refresh()->numero_orden_compra);

        // Descartada, y alguien vuelve a anotar ese número en el pedido: se compara igual y se le puede quitar otra vez.
        $this->esperar($pedido, $orden);
        $pedido->refresh()->update(['numero_orden_compra' => '26120101000001']);
        $this->assertSame(['distinta' => [$pedido->id]], $this->grupos($this->lista()));
        $this->esperar($pedido, $orden)->assertSessionHasNoErrors();
        $this->assertNull($pedido->refresh()->numero_orden_compra);

        // Con otra OC ya anotada, deshacer no la pisa.
        $pedido->update(['numero_orden_compra' => '26120101000009']);
        $this->volverAUsar($pedido, $orden)->assertSessionHasNoErrors();
        $this->assertSame('26120101000009', $pedido->refresh()->numero_orden_compra);
    }

    /** La sala no pide OC, pero mandó una mala y se espera la nueva: no se va sin OC de un toque. */
    public function test_la_sala_que_no_pide_oc_tambien_queda_esperando_la_nueva(): void
    {
        $sala = $this->sala('0101', exigeOc: false);
        $pedido = $this->pedido($sala, [[$this->cocada, 15]]);
        $this->esperar($pedido, $this->orden($sala, '26120101000001', [[$this->cocada, 3]]));

        $lista = $this->lista()->assertSee('Se espera la orden nueva.')->assertDontSee('La sala no pide OC.');

        $this->assertSame(['esperando_oc' => [$pedido->id]], $this->grupos($lista));
        $this->assertFalse($lista->viewData('oc')[$pedido->id]['directo']);
    }

    public function test_solo_quien_factura_y_ve_el_pedido_descarta_o_vuelve_a_usar_una_orden(): void
    {
        $sala = $this->sala('0101');
        $pedido = $this->pedido($sala, [[$this->cocada, 15]]);
        $orden = $this->orden($sala, '26120101000001', [[$this->cocada, 3]]);

        foreach (['fabrica', 'vendedor', 'contabilidad', 'jefatura'] as $rol) {
            $usuario = User::factory()->create(['activo' => true])->assignRole($rol);
            $this->actingAs($usuario)->patch(route('facturacion.pedidos.orden.esperar', [$pedido, $orden]))->assertForbidden();
            $orden->update(['estado' => OrdenCompraRecibida::DESCARTADA]);
            $this->actingAs($usuario)->patch(route('facturacion.pedidos.orden.usar', [$pedido, $orden]))->assertForbidden();
            $this->assertSame(OrdenCompraRecibida::DESCARTADA, $orden->refresh()->estado, $rol);
            $orden->update(['estado' => OrdenCompraRecibida::LEIDA]);
        }
        // Factura, pero no ve los pedidos.
        $sinPedidos = User::factory()->create(['activo' => true]);
        $sinPedidos->givePermissionTo(['dte.ver', 'dte.gestionar']);
        $this->actingAs($sinPedidos)->patch(route('facturacion.pedidos.orden.esperar', [$pedido, $orden]))->assertForbidden();
        $this->assertSame(OrdenCompraRecibida::LEIDA, $orden->refresh()->estado);
        $this->assertSame(0, Activity::whereIn('log_name', ['pedido_sala', 'orden_compra'])->count());

        // Contabilidad ve qué cambia, sin los botones.
        $contabilidad = User::factory()->create(['activo' => true])->assignRole('contabilidad');
        $this->actingAs($contabilidad)->get(route('facturacion.llego-de-fabrica'))->assertOk()
            ->assertSee('Cocada de prueba: orden 3, pedido 15.')->assertDontSee('Facturar así')->assertDontSee('Esperar orden nueva');
    }

    public function test_no_se_descarta_una_orden_con_ccf_ni_la_de_otra_sala(): void
    {
        $sala = $this->sala('0101');
        $pedido = $this->pedido($sala, [[$this->cocada, 15]]);
        $orden = $this->orden($sala, '26120101000001', [[$this->cocada, 3]]);
        $otra = $this->orden($this->sala('0102'), '26120102000002', [[$this->cocada, 3]]);

        $this->esperar($pedido, $otra)->assertSessionHasErrors('orden');
        $this->assertSame(OrdenCompraRecibida::LEIDA, $otra->refresh()->estado);
        // Ni una «sin leer»: todavía no se sabe qué orden es.
        $otra->update(['cliente_sucursal_id' => $sala->id, 'numero' => null, 'estado' => OrdenCompraRecibida::SIN_LEER]);
        $this->esperar($pedido, $otra)->assertSessionHasErrors('orden');
        $this->assertSame(OrdenCompraRecibida::SIN_LEER, $otra->refresh()->estado);

        $this->post(route('facturacion.pedidos.facturar', $pedido), ['numero_orden_compra' => $orden->numero, 'directo' => '1'])->assertSessionHasNoErrors();
        $this->esperar($pedido, $orden)->assertSessionHasErrors('orden');
        $this->assertSame(OrdenCompraRecibida::LEIDA, $orden->refresh()->estado);

        // Eliminado ese borrador, sí.
        Dte::sole()->delete();
        $this->esperar($pedido, $orden)->assertSessionHasNoErrors();
        $this->assertSame(OrdenCompraRecibida::DESCARTADA, $orden->refresh()->estado);
    }

    public function test_solo_se_vuelve_a_usar_la_de_esa_sala_descartada_despues_del_pedido_y_sin_ccf(): void
    {
        $sala = $this->sala('0101');
        $primero = $this->pedido($sala, [[$this->cocada, 15]]);
        $orden = $this->orden($sala, '26120101000001', [[$this->cocada, 3]]);
        $this->esperar($primero, $orden);
        $primero->envios()->update(['anulado_en' => now()]);

        // Un pedido sacado después, y el de otra sala: no la ofrecen ni la aceptan.
        $this->travel(1)->days();
        $despues = $this->pedido($sala, [[$this->mani, 4]]);
        $deOtra = $this->pedido($this->sala('0102'), [[$this->mani, 4]]);
        $this->lista()->assertDontSee('Descartaste la orden');
        foreach ([$despues, $deOtra] as $pedido) {
            $this->volverAUsar($pedido, $orden)->assertSessionHasErrors('orden');
        }

        // Su número se escribió a mano en un CCF: se compara y se imprime como cualquiera, pero ya no se vuelve a ofrecer.
        $this->post(route('facturacion.pedidos.facturar', $despues), ['numero_orden_compra' => $orden->numero])->assertSessionHasNoErrors();
        $dte = Dte::sole();
        $this->assertTrue(OrdenCompraRecibida::deCcf($dte)->is($orden));
        $this->assertSame(ComparacionOrdenCompra::DISTINTA, ReglaOrdenCompra::comparacion($dte)->estado);
        $primero->envios()->update(['anulado_en' => null]);
        $this->lista()->assertDontSee('Volver a usarla');
        $this->volverAUsar($primero, $orden)->assertSessionHasErrors('orden');
        $this->assertSame(OrdenCompraRecibida::DESCARTADA, $orden->refresh()->estado);
    }

    public function test_la_ficha_del_pedido_dice_lo_mismo_y_tiene_los_mismos_botones(): void
    {
        $sala = $this->sala('0101');
        $pedido = $this->pedido($sala, [[$this->cocada, 15]]);
        $orden = $this->orden($sala, '26120101000001', [[$this->cocada, 3]]);
        $ficha = fn () => $this->actingAs($this->oficina)->get(route('rutas.pedidos.show', $pedido))->assertOk();

        $ficha()->assertSeeInOrder(['La orden no es igual al pedido', 'Cocada de prueba: orden 3, pedido 15.', '$3.75', '$18.75', 'Facturar así', 'Esperar orden nueva', 'Llegó por correo', '26120101000001'])
            ->assertSee(route('facturacion.pedidos.orden.esperar', [$pedido, $orden]), false);

        $this->from(route('rutas.pedidos.show', $pedido))->patch(route('facturacion.pedidos.orden.esperar', [$pedido, $orden]))
            ->assertRedirect(route('rutas.pedidos.show', $pedido));
        $ficha()->assertSee('Descartaste la orden')->assertSee('Volver a usarla')->assertDontSee('Facturar así');

        // Igual al pedido: lo dice con su número y, si trae mal otra cosa (un precio), también se puede esperar la nueva.
        $nueva = $this->orden($sala, '26120101000002', [[$this->cocada, 15]]);
        $ficha()->assertSeeInOrder(['Orden de compra', '26120101000002', 'Igual al pedido', 'Esperar orden nueva'])
            ->assertSee(route('facturacion.pedidos.orden.esperar', [$pedido, $nueva]), false)
            ->assertDontSee('Facturar así');

        // Quien ve el pedido y no factura no ve nada de esto.
        $vendedores = User::factory()->create(['activo' => true]);
        $vendedores->givePermissionTo(['rutas.ver', 'rutas.pedidos.ver']);
        $this->actingAs($vendedores)->get(route('rutas.pedidos.show', $pedido))->assertOk()
            ->assertDontSee('Igual al pedido')->assertDontSee('Esperar orden nueva')->assertDontSee('Volver a usarla');
    }

    public function test_en_el_formulario_cada_orden_dice_si_es_igual_o_distinta_del_pedido(): void
    {
        $sala = $this->sala('0101');
        $pedido = $this->pedido($sala, [[$this->cocada, 15]]);
        $this->orden($sala, '26120101000001', [[$this->cocada, 3]]);
        $this->orden($sala, '26120101000002', [[$this->cocada, 15]]);
        $this->orden($sala, '26120101000003', null);

        $this->get(route('facturacion.create-ccf', ['pedido' => $pedido->id]))->assertOk()
            ->assertViewHas('ordenesPorSala', fn (array $ordenes) => array_column($ordenes[$sala->id], 'contra_pedido', 'numero') === [
                '26120101000003' => 'No se pudieron leer sus productos: revisala',
                '26120101000002' => 'Igual al pedido',
                '26120101000001' => 'Distinta del pedido',
            ])
            ->assertSee('x-text="orden.contra_pedido"', false);

        // Sin pedido, la lista de siempre.
        $this->get(route('facturacion.create-ccf'))->assertOk()
            ->assertViewHas('ordenesPorSala', fn (array $ordenes) => ! array_key_exists('contra_pedido', $ordenes[$sala->id][0]));
    }

    /**
     * De punta a punta con el correo: la sala manda la orden mal, se espera la nueva y la
     * corregida llega con el MISMO número. `$antes`: la corregida ya había caído (quedó «sin
     * leer») cuando se toca «Esperar orden nueva».
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_la_corregida_con_el_mismo_numero_se_lee_y_se_compara(bool $antes): void
    {
        Storage::fake((string) config('dte.storage.disk', 'local'));
        $dulce = $this->producto('Dulce de prueba', '7400000000017', '1.04', 4);
        $caramelo = $this->producto('Caramelo de prueba', '7400000000024', '2.50', 5);
        $sala = $this->sala('0932');
        $pedido = $this->pedido($sala, [[$dulce, 10], [$caramelo, 5]]);
        $mala = OrdenCompraParserTest::pdf(str_replace('DULCE DE PRUEBA :: 1 | 10 | 10 ', 'DULCE DE PRUEBA :: 1 | 3 | 3 ', OrdenCompraParserTest::texto('261209320017265')));
        $corregida = OrdenCompraParserTest::pdf(OrdenCompraParserTest::texto('261209320017265'));
        $llegan = fn (array $correos) => $this->app->instance(GmailClient::class, new GmailClientDeImportacion([array_keys($correos)],
            array_map(fn (string $pdf) => [['filename' => 'orden.pdf', 'mime' => 'application/pdf', 'data' => $pdf]], $correos)));

        $llegan(['m1' => $mala]);
        $this->artisan('ordenes:sincronizar')->assertSuccessful();
        $orden = OrdenCompraRecibida::sole();
        $this->lista()->assertSee('Dulce de prueba: orden 3, pedido 10.');
        if ($antes) {
            $llegan(['m1' => $mala, 'm2' => $corregida]);
            $this->artisan('ordenes:sincronizar')->assertSuccessful();
            $this->assertSame(OrdenCompraRecibida::SIN_LEER, OrdenCompraRecibida::where('gmail_message_id', 'm2')->sole()->estado);
        }

        $this->travel(5)->minutes();
        $this->esperar($pedido, $orden)->assertSessionHasNoErrors();
        $this->lista()->assertSee('Volver a usarla');
        $llegan(['m1' => $mala, 'm2' => $corregida]);
        $this->artisan('ordenes:sincronizar')->assertSuccessful();

        $lista = $this->lista()->assertSee('261209320017265')->assertSee('Igual al pedido')->assertDontSee('Volver a usarla');
        $this->assertSame(['para_facturar' => [$pedido->id]], $this->grupos($lista));
        $this->volverAUsar($pedido, $orden)->assertSessionHasErrors('orden');
        $this->esperar($pedido, $orden)->assertSessionHasNoErrors()->assertSessionHas('status', 'Esa orden ya estaba descartada.');
        $this->assertSame([null, OrdenCompraRecibida::DESCARTADA], [$orden->refresh()->numero, $orden->estado]);
    }

    /**
     * La orden es la de otro pedido de la sala (es igual): desde el que no es, tampoco se ofrece
     * descartarla en su ficha, mirando la lista por día ni con el otro todavía por mandar.
     */
    #[TestWith(['ficha'])]
    #[TestWith(['lista del día'])]
    #[TestWith(['el otro por mandar'])]
    public function test_la_orden_igual_a_otro_pedido_de_la_sala_no_se_ofrece_descartar_desde_ningun_lado(string $donde): void
    {
        $sala = $this->sala('0101');
        $this->travelTo('2026-12-29 09:00:00');
        $suyo = $this->pedido($sala, [[$this->cocada, 15]], $donde === 'el otro por mandar' ? [] : null);
        $this->travelTo('2026-12-30 09:00:00');
        $otro = $this->pedido($sala, [[$this->mani, 4]]);
        $orden = $this->orden($sala, '26120101000001', [[$this->cocada, 15]]);

        $pagina = $this->get(match ($donde) {
            'ficha' => route('rutas.pedidos.show', $otro),
            'lista del día' => route('facturacion.llego-de-fabrica', ['fecha' => '2026-12-30']),
            default => route('facturacion.llego-de-fabrica'),
        })->assertOk()->assertSee('Maní de prueba: orden 0, pedido 4.');

        $pagina->assertDontSee(route('facturacion.pedidos.orden.esperar', [$otro, $orden]), false);
    }

    /** Todas las «sin leer» de la sala, aunque alguna ya no tenga su marca de «ya intentada» (Cache::forget da false). */
    public function test_al_descartar_se_vuelven_a_intentar_todas_las_sin_leer_de_la_sala(): void
    {
        $sala = $this->sala('0101');
        $pedido = $this->pedido($sala, [[$this->cocada, 15]]);
        $orden = $this->orden($sala, '26120101000001', [[$this->cocada, 3]]);
        foreach (['26120101000002', '26120101000003'] as $numero) {
            $sinLeer = $this->orden($sala, $numero, null);
            $sinLeer->update(['numero' => null, 'estado' => OrdenCompraRecibida::SIN_LEER]);
        }
        Cache::forever($sinLeer->marcaRelectura(), 'ya intentada');

        $this->esperar($pedido, $orden)->assertSessionHasNoErrors();

        $this->assertNull(Cache::get($sinLeer->marcaRelectura()));
    }

    /** Dos personas con la lista abierta: una descarta la orden y la otra toca «Facturar» en la suya, sin recargar. */
    public function test_facturar_de_una_lista_vieja_no_usa_la_orden_que_otro_descarto(): void
    {
        $sala = $this->sala('0101');
        $pedido = $this->pedido($sala, [[$this->cocada, 15]]);
        $orden = $this->orden($sala, '26120101000001', [[$this->cocada, 15]]);
        $this->assertTrue($this->lista()->viewData('oc')[$pedido->id]['directo']);
        $this->esperar($pedido, $orden)->assertSessionHasNoErrors();

        $this->post(route('facturacion.pedidos.facturar', $pedido), ['numero_orden_compra' => $orden->numero, 'directo' => '1'])
            ->assertRedirect(route('facturacion.create-ccf', ['pedido' => $pedido->id]))->assertSessionHasErrors(['numero_orden_compra' => FacturarPedido::OC_DESCARTADA]);
        $this->assertSame(0, Dte::count());

        // Si le vuelven a anotar ese número, la fila va al formulario: ahí se escribe a mano y sí pasa.
        $pedido->update(['numero_orden_compra' => $orden->numero]);
        $this->assertFalse($this->lista()->viewData('oc')[$pedido->id]['directo']);
        $this->post(route('facturacion.pedidos.facturar', $pedido), ['numero_orden_compra' => $orden->numero])->assertSessionHasNoErrors();
        $this->assertSame($orden->numero, Dte::sole()->numero_orden_compra);
    }

    /** Ya descartada, el vendedor la anota en un pedido que se sacó después y se le quita: también se puede deshacer. */
    public function test_quitarla_de_un_pedido_posterior_al_descarte_tambien_se_deshace(): void
    {
        $sala = $this->sala('0101');
        $orden = $this->orden($sala, '26120101000001', [[$this->cocada, 3]]);
        $this->esperar($this->pedido($sala, [[$this->cocada, 15]]), $orden)->assertSessionHasNoErrors();

        $this->travel(1)->days();
        $despues = $this->pedido($sala, [[$this->mani, 4]], oc: '26120101000001');
        $this->travel(5)->minutes();
        $this->esperar($despues, $orden)->assertSessionHasNoErrors();
        $this->assertNull($despues->refresh()->numero_orden_compra);

        $this->lista()->assertSee(route('facturacion.pedidos.orden.usar', [$despues, $orden]), false);
        $this->volverAUsar($despues, $orden)->assertSessionHasNoErrors();
        $this->assertSame('26120101000001', $despues->refresh()->numero_orden_compra);
    }

    /** «Volver a usarla» sale en los dos pedidos de la sala: se toque donde se toque, el número vuelve al que lo tenía. */
    public function test_deshacer_desde_otro_pedido_de_la_sala_devuelve_el_numero_al_que_lo_tenia(): void
    {
        $sala = $this->sala('0101');
        $suyo = $this->pedido($sala, [[$this->cocada, 15]], oc: '26120101000001');
        $otro = $this->pedido($sala, [[$this->mani, 4]]);
        $orden = $this->orden($sala, '26120101000001', [[$this->cocada, 3]]);
        $this->esperar($suyo, $orden)->assertSessionHasNoErrors();
        $this->lista()->assertSee(route('facturacion.pedidos.orden.usar', [$otro, $orden]), false);

        $this->volverAUsar($otro, $orden)->assertSessionHasNoErrors();

        $this->assertSame(OrdenCompraRecibida::LEIDA, $orden->refresh()->estado);
        $this->assertSame('26120101000001', $suyo->refresh()->numero_orden_compra);
        $this->assertNull($otro->refresh()->numero_orden_compra);
        // Queda en la bitácora de los dos pedidos.
        $this->assertSame([$suyo->id, $otro->id], Activity::where('log_name', 'pedido_sala')->where('description', OrdenDelPedido::VOLVIO_A_USAR)->orderBy('subject_id')->pluck('subject_id')->all());
    }
}

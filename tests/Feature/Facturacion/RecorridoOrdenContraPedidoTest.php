<?php

namespace Tests\Feature\Facturacion;

use App\Enums\EstadoDte;
use App\Enums\EstadoPedidoSala;
use App\Enums\TipoImpuesto;
use App\Models\Cliente;
use App\Models\ClienteSucursal;
use App\Models\Correlativo;
use App\Models\Dte;
use App\Models\OrdenCompraRecibida;
use App\Models\PedidoSala;
use App\Models\PersonalRuta;
use App\Models\Producto;
use App\Models\Ruta;
use App\Models\User;
use App\Services\Dte\DtePdfService;
use App\Services\Dte\PreflightEmisionProduccion;
use App\Services\Ppq\GmailClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\PreparaEmisorDte;
use Tests\Feature\Cobros\GmailClientDeImportacion;
use Tests\Feature\Ordenes\OrdenCompraParserTest;
use Tests\TestCase;

/**
 * De punta a punta, como lo usa la oficina: la orden cae por correo (PDF ficticio), se compara
 * en «Llegó de pedidos», se espera otra o se factura así, se corrige en el editor, se genera y
 * se imprime con su orden. Todo por las pantallas; salas, productos, códigos y números
 * inventados.
 */
class RecorridoOrdenContraPedidoTest extends TestCase
{
    use PreparaEmisorDte;
    use RefreshDatabase;

    private User $oficina;

    private PersonalRuta $persona;

    private ClienteSucursal $sala;

    private Producto $cocada;

    private Producto $mani;

    private Producto $turron;

    /** @var array<string, string> [correo => PDF] lo que hay en la etiqueta de Gmail */
    private array $correos = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-30 09:00:00');
        Storage::fake((string) config('dte.storage.disk', 'local'));
        OrdenCompraRecibida::olvidarInstalacion();
        $this->seedCatalogosDte();
        ['estab' => $estab, 'pv' => $pv] = $this->crearEmisorDte();
        foreach (['00', '01'] as $ambiente) {
            Correlativo::create(['tipo_dte' => '03', 'establecimiento_id' => $estab->id, 'punto_venta_id' => $pv->id, 'ambiente' => $ambiente, 'ultimo_numero' => 0, 'activo' => true]);
        }

        $this->oficina = User::factory()->create(['activo' => true])->assignRole('facturacion');
        $this->persona = PersonalRuta::create(['nombre' => 'Vendedor de prueba', 'user_id' => $this->oficina->id]);
        $cliente = Cliente::factory()->contribuyente()->create(['nombre' => 'Cliente de prueba', 'requiere_orden_compra' => true, 'descuento_global_default' => 5]);
        $this->sala = ClienteSucursal::factory()->create(['cliente_id' => $cliente->id, 'nombre' => 'Sala de prueba', 'codigo' => '0932', 'ruta_id' => Ruta::create(['nombre' => 'Zona de prueba'])->id]);
        [$this->cocada, $this->mani, $this->turron] = array_map(fn (array $p) => Producto::factory()->create([
            'nombre' => $p[0], 'codigo_barra' => $p[1], 'precio_unitario' => $p[2], 'tipo_impuesto' => TipoImpuesto::Gravado->value,
        ]), [['Cocada de prueba', '7400000000011', '1.25'], ['Maní de prueba', '7400000000028', '2.00'], ['Turrón de prueba', '7400000000035', '1.10']]);

        $this->actingAs($this->oficina);
    }

    /** @param  list<array{0: Producto, 1: int}>  $lineas  lo pedido, y lo que llegó en un envío */
    private function pedido(array $lineas): PedidoSala
    {
        $pedido = PedidoSala::create([
            'cliente_sucursal_id' => $this->sala->id, 'ruta_id' => $this->sala->ruta_id, 'sacado_por_id' => $this->persona->id,
            'registrado_por' => $this->oficina->id, 'fecha' => now()->toDateString(), 'estado' => EstadoPedidoSala::Enviado,
        ]);
        $envio = $pedido->envios()->create(['numero' => 1, 'clave' => (string) Str::uuid(), 'fecha' => now()->toDateString(), 'registrado_por' => $this->oficina->id]);
        foreach ($lineas as [$producto, $cantidad]) {
            $envio->lineas()->create(['pedido_sala_linea_id' => $pedido->lineas()->create(['producto_id' => $producto->id, 'cantidad' => $cantidad])->id, 'cantidad' => $cantidad]);
        }

        return $pedido;
    }

    /**
     * Cae un correo con la orden en PDF y corre la sincronización de cada diez minutos.
     *
     * @param  list<array{0: Producto, 1: int, 2?: string}>  $lineas  producto, cantidad y, si no es el nuestro, su precio
     */
    private function caeLaOrden(string $numero, array $lineas): OrdenCompraRecibida
    {
        $texto = OrdenCompraParserTest::texto($numero, $this->sala->codigo, '30-12-2026', '31-12-2026');
        $renglones = array_map(function (array $l) {
            $precio = number_format((float) ($l[2] ?? $l[0]->precio_unitario), 4, '.', '');

            return "0 | {$l[0]->codigo_barra} | ARTICULO CORT | {$l[1]} | {$l[1]} | {$precio} | 0.0000 | 0.0000 | ".bcmul((string) $l[1], $precio, 4);
        }, $lineas);
        $id = 'm'.(count($this->correos) + 1);
        $this->correos[$id] = OrdenCompraParserTest::pdf(substr($texto, 0, (int) strpos($texto, "\n0 | "))."\n".implode("\n", $renglones));
        $this->app->instance(GmailClient::class, new GmailClientDeImportacion([array_keys($this->correos)],
            array_map(fn (string $pdf) => [['filename' => 'orden.pdf', 'mime' => 'application/pdf', 'data' => $pdf]], $this->correos)));
        $this->artisan('ordenes:sincronizar')->assertSuccessful();

        $orden = OrdenCompraRecibida::where('gmail_message_id', $id)->sole();
        $this->assertCount(count($lineas), $orden->lineas);

        return $orden;
    }

    private function lista(): TestResponse
    {
        return $this->get(route('facturacion.llego-de-fabrica'))->assertOk();
    }

    /** El grupo de la lista donde está el pedido. */
    private function grupo(PedidoSala $pedido): ?string
    {
        return $this->lista()->viewData('grupos')->first(fn ($g) => $g['pedidos']->contains('id', $pedido->id))['clave'] ?? null;
    }

    /** El botón «Facturar» o «Facturar así» de la fila, que va directo al borrador. */
    private function facturar(PedidoSala $pedido, string $numero): Dte
    {
        $antes = Dte::count();
        $this->post(route('facturacion.pedidos.facturar', $pedido), ['numero_orden_compra' => $numero, 'directo' => '1'])
            ->assertSessionHasNoErrors()->assertRedirect(route('facturacion.edit', $dte = Dte::latest('id')->first()));
        $this->assertSame($antes + 1, Dte::count());

        return $dte;
    }

    private function paginas(string $pdf): int
    {
        return (new Fpdi)->setSourceFile(StreamReader::createByString($pdf));
    }

    private function assertImprimeConSuOrden(Dte $dte): void
    {
        $this->get(route('facturacion.show', $dte))->assertOk()->assertSee('Imprimir CCF y orden');
        $soloCcf = $this->paginas(app(DtePdfService::class)->bytes($dte->refresh()));
        $this->assertSame($soloCcf + 1, $this->paginas($this->get(route('facturacion.imprimir', $dte))->assertOk()->getContent()));
        $this->assertSame($soloCcf, $this->paginas($this->get(route('facturacion.pdf', $dte))->assertOk()->getContent()));
    }

    /** El caso que pasó: la orden trae 3 donde el pedido lleva 15 y le faltan dos productos enteros. */
    public function test_la_orden_mal_hecha_se_espera_la_buena_y_se_factura_sin_pasos_de_mas(): void
    {
        $pedido = $this->pedido([[$this->cocada, 15], [$this->mani, 4], [$this->turron, 6]]);
        $this->assertSame('esperando_oc', $this->grupo($pedido));

        $this->travel(1)->hours();
        $mala = $this->caeLaOrden('261209320000001', [[$this->cocada, 3]]);
        $this->assertSame('distinta', $this->grupo($pedido));
        $this->lista()->assertSeeInOrder(['Orden distinta al pedido', 'Orden distinta', 'Cocada de prueba: orden 3, pedido 15.',
            'Maní de prueba: orden 0, pedido 4.', 'Turrón de prueba: orden 0, pedido 6.', '$3.75', '$33.35', 'Facturar así', 'Esperar orden nueva']);

        $this->from(route('facturacion.llego-de-fabrica'))->patch(route('facturacion.pedidos.orden.esperar', [$pedido, $mala]))
            ->assertRedirect(route('facturacion.llego-de-fabrica'))->assertSessionHasNoErrors();
        $this->assertSame('esperando_oc', $this->grupo($pedido));
        $this->lista()->assertSee('Se espera la orden nueva.')->assertSee('Volver a usarla');

        $this->travel(2)->hours();
        $buena = $this->caeLaOrden('261209320000002', [[$this->turron, 6], [$this->cocada, 15], [$this->mani, 4]]);
        $this->assertSame('para_facturar', $this->grupo($pedido));
        $this->lista()->assertSee('OC lista')->assertSee('Igual al pedido')->assertDontSee('Facturar así');

        $dte = $this->facturar($pedido, $buena->numero);
        $this->get(route('facturacion.edit', $dte))->assertOk()->assertSee('La orden es igual a este CCF')->assertDontSee('Facturar así');
        $this->post(route('facturacion.generar', $dte))->assertSessionHasNoErrors()->assertRedirect(route('facturacion.show', $dte));
        $this->assertSame(EstadoDte::Generado, $dte->refresh()->estado);
        $this->assertSame('261209320000002', $dte->numero_orden_compra);

        $this->assertImprimeConSuOrden($dte);
        $this->assertSame('facturados', $this->grupo($pedido));
        $this->assertSame(OrdenCompraRecibida::DESCARTADA, $mala->refresh()->estado);
    }

    /** Poca diferencia: se factura así y, en el editor, se baja la cantidad hasta que queda igual. */
    public function test_facturar_asi_no_genera_sin_confirmar_y_al_bajar_la_cantidad_pasa_solo(): void
    {
        $pedido = $this->pedido([[$this->cocada, 15], [$this->mani, 4]]);
        $orden = $this->caeLaOrden('261209320000001', [[$this->cocada, 12], [$this->mani, 4]]);
        $this->assertSame('distinta', $this->grupo($pedido));
        $dte = $this->facturar($pedido, $orden->numero);

        $this->from(route('facturacion.edit', $dte))->post(route('facturacion.generar', $dte))
            ->assertRedirect(route('facturacion.edit', $dte))->assertSessionHasErrors('generar');
        $this->assertSame(EstadoDte::Borrador, $dte->refresh()->estado);

        $linea = $dte->lineas->firstWhere('producto_id', $this->cocada->id);
        foreach ([[13, false], [12, true], [11, false], [12, true]] as [$cantidad, $igual]) {
            $panel = $this->patchJson(route('facturacion.lineas.update', [$dte, $linea]), ['cantidad' => $cantidad])->assertOk()->json('resumen_html');
            $this->assertSame($igual, str_contains($panel, 'La orden es igual a este CCF'), "con {$cantidad}");
            $this->assertSame(! $igual, str_contains($panel, 'Facturar así'), "con {$cantidad}");
        }
        $this->post(route('facturacion.generar', $dte))->assertSessionHasNoErrors()->assertRedirect(route('facturacion.show', $dte));
        $this->assertSame(EstadoDte::Generado, $dte->refresh()->estado);
        $this->assertImprimeConSuOrden($dte);
    }

    /** Emitir en producción (firma y Hacienda simuladas): sin confirmar no sale; confirmando sale, con bitácora y su orden. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_emitir_en_produccion_con_diferencia_pide_confirmar(bool $confirma): void
    {
        config(['dte.firma.enabled' => true, 'dte.firma.mock' => true, 'dte.transmision.mock' => true]);
        $pf = Mockery::mock(PreflightEmisionProduccion::class);
        $pf->shouldReceive('evaluar')->andReturn(['puede' => true, 'checks' => [], 'faltantes' => []]);
        $pf->shouldReceive('resumen')->andReturn(['proximo_numero' => 1]);
        $this->app->instance(PreflightEmisionProduccion::class, $pf);
        $pedido = $this->pedido([[$this->cocada, 15]]);
        $orden = $this->caeLaOrden('261209320000001', [[$this->cocada, 12]]);
        $dte = $this->facturar($pedido, $orden->numero);
        DB::table('dtes')->where('id', $dte->id)->update(['ambiente' => '01']);
        $admin = User::factory()->create(['activo' => true])->assignRole('administrador');

        $this->actingAs($admin)->from(route('facturacion.show', $dte))->post(route('facturacion.generar-transmitir-produccion', $dte),
            ['barrera_conta' => 1, 'confirmacion_emision' => 'EMITIR PRODUCCION'] + ($confirma ? ['confirmar_avisos_oc' => 1] : []));

        $registro = Activity::where('description', 'Generó el CCF confirmando los avisos de la orden de compra')->get();
        if (! $confirma) {
            $this->assertSame(EstadoDte::Borrador, $dte->refresh()->estado);
            $this->assertStringContainsString('Cocada de prueba: orden 12, CCF 15.', (string) session('error'));
            $this->assertCount(0, $registro);

            return;
        }
        $this->assertSame(EstadoDte::Aceptado, $dte->refresh()->estado);
        $this->assertContains('Cocada de prueba: orden 12, CCF 15.', $registro->sole()->properties['avisos']);
        $this->assertImprimeConSuOrden($dte);
    }

    /** Las cantidades son iguales y el precio no: la lista lo da por igual, el editor frena y dice los dos precios. */
    public function test_con_otro_precio_la_lista_dice_igual_y_el_editor_pide_confirmar(): void
    {
        $pedido = $this->pedido([[$this->cocada, 15]]);
        $orden = $this->caeLaOrden('261209320000001', [[$this->cocada, 15, '1.20']]);
        $this->assertSame('para_facturar', $this->grupo($pedido));

        $dte = $this->facturar($pedido, $orden->numero);

        $this->get(route('facturacion.edit', $dte))->assertOk()->assertSeeInOrder(['La orden no es igual a este CCF', 'cambia el precio', '$1.20', '$1.25']);
        $this->post(route('facturacion.generar', $dte))->assertSessionHasErrors('generar');
        $this->post(route('facturacion.generar', $dte), ['confirmar_avisos_oc' => 1])->assertSessionHasNoErrors();
        $this->assertSame(EstadoDte::Generado, $dte->refresh()->estado);
    }

    /** Se facturó con la orden mala, se elimina el borrador, se descarta y con la nueva se vuelve a facturar. */
    public function test_borrar_el_borrador_deja_descartar_la_orden_y_volver_a_facturar(): void
    {
        $pedido = $this->pedido([[$this->cocada, 15]]);
        $mala = $this->caeLaOrden('261209320000001', [[$this->cocada, 3]]);
        $dte = $this->facturar($pedido, $mala->numero);
        $esperar = fn () => $this->from(route('rutas.pedidos.show', $pedido))->patch(route('facturacion.pedidos.orden.esperar', [$pedido, $mala]));
        $esperar()->assertSessionHasErrors('orden');
        $this->get(route('rutas.pedidos.show', $pedido))->assertOk()->assertSee('eliminá primero ese borrador')->assertDontSee('Esperar orden nueva');

        $this->delete(route('facturacion.destroy', $dte))->assertSessionHasNoErrors();
        $this->assertSame('distinta', $this->grupo($pedido));
        $esperar()->assertSessionHasNoErrors()->assertRedirect(route('rutas.pedidos.show', $pedido));

        $buena = $this->caeLaOrden('261209320000001', [[$this->cocada, 15]]);
        $this->assertSame([$buena->id, null], [OrdenCompraRecibida::where('numero', '261209320000001')->sole()->id, $mala->refresh()->numero]);
        $nuevo = $this->facturar($pedido, $buena->numero);
        $this->post(route('facturacion.generar', $nuevo))->assertSessionHasNoErrors();
        $this->assertSame(EstadoDte::Generado, $nuevo->refresh()->estado);
        $this->assertImprimeConSuOrden($nuevo);
    }

    /** Cae otra con el mismo número y la primera era igual: la lista, la ficha y el editor lo dicen, y se puede esperar la nueva. */
    public function test_llega_otra_orden_con_el_mismo_numero_y_ya_no_dice_solo_igual(): void
    {
        $pedido = $this->pedido([[$this->cocada, 15]]);
        $primera = $this->caeLaOrden('261209320000001', [[$this->cocada, 15]]);
        $this->lista()->assertSee('Igual al pedido')->assertDontSee('Llegó otra orden')->assertDontSee('Esperar orden nueva');
        $dte = $this->facturar($pedido, $primera->numero);

        $this->travel(1)->hours();
        $segunda = $this->caeLaOrden('261209320000001', [[$this->cocada, 10]]);
        $this->assertSame(OrdenCompraRecibida::SIN_LEER, $segunda->estado);
        $this->get(route('facturacion.edit', $dte))->assertOk()->assertSeeInOrder(['Llegó otra orden con este mismo número', 'La orden es igual a este CCF']);
        $panel = $this->patchJson(route('facturacion.lineas.update', [$dte, $dte->lineas->sole()]), ['cantidad' => 10])->assertOk()->json('resumen_html');
        $this->assertStringContainsString('Llegó otra orden con este mismo número', $panel);

        $this->delete(route('facturacion.destroy', $dte))->assertSessionHasNoErrors();
        $this->lista()->assertSeeInOrder(['Igual al pedido', 'Llegó otra orden con este mismo número', 'Facturar', 'Esperar orden nueva']);
        $this->get(route('rutas.pedidos.show', $pedido))->assertOk()->assertSee('Llegó otra orden con este mismo número')->assertSee('Esperar orden nueva');

        $this->patch(route('facturacion.pedidos.orden.esperar', [$pedido, $primera]))->assertSessionHasNoErrors();
        $this->travel(10)->minutes();
        $this->artisan('ordenes:sincronizar')->assertSuccessful();
        $this->assertSame(['261209320000001', OrdenCompraRecibida::LEIDA], [$segunda->refresh()->numero, $segunda->estado]);
        $this->lista()->assertSee('Cocada de prueba: orden 10, pedido 15.')->assertDontSee('Llegó otra orden');
    }

    /** Un borrador hecho a mano con la orden descartada retiene su número: al eliminarlo, la corregida se lee sola. */
    public function test_la_corregida_que_cae_con_un_borrador_abierto_se_lee_al_eliminarlo(): void
    {
        $pedido = $this->pedido([[$this->cocada, 15]]);
        $mala = $this->caeLaOrden('261209320000001', [[$this->cocada, 3]]);
        $this->patch(route('facturacion.pedidos.orden.esperar', [$pedido, $mala]))->assertSessionHasNoErrors();
        $this->post(route('facturacion.pedidos.facturar', $pedido), ['numero_orden_compra' => $mala->numero])->assertSessionHasNoErrors();

        $corregida = $this->caeLaOrden('261209320000001', [[$this->cocada, 15]]);
        $this->artisan('ordenes:sincronizar')->assertSuccessful();
        $this->assertSame([null, OrdenCompraRecibida::SIN_LEER], [$corregida->refresh()->numero, $corregida->estado]);

        $this->delete(route('facturacion.destroy', Dte::sole()))->assertSessionHasNoErrors();
        $this->artisan('ordenes:sincronizar')->assertSuccessful();
        $this->assertSame(['261209320000001', OrdenCompraRecibida::LEIDA], [$corregida->refresh()->numero, $corregida->estado]);
        $this->assertSame('para_facturar', $this->grupo($pedido));
    }

    /**
     * «Emitir en producción» abierto con la sala sin código: la casilla confirma eso. Si con la
     * página abierta cae una orden distinta, no sale a Hacienda sin que se vea.
     */
    public function test_emitir_en_produccion_no_confirma_una_orden_que_cayo_con_la_pagina_abierta(): void
    {
        config(['dte.firma.enabled' => true, 'dte.firma.mock' => true, 'dte.transmision.mock' => true]);
        $pf = Mockery::mock(PreflightEmisionProduccion::class);
        $pf->shouldReceive('evaluar')->andReturn(['puede' => true, 'checks' => [], 'faltantes' => []]);
        $pf->shouldReceive('resumen')->andReturn(['proximo_numero' => 1]);
        $this->app->instance(PreflightEmisionProduccion::class, $pf);
        $this->post(route('facturacion.pedidos.facturar', $this->pedido([[$this->cocada, 15]])), ['numero_orden_compra' => '261209320000001'])->assertSessionHasNoErrors();
        $dte = Dte::sole();
        DB::table('dtes')->where('id', $dte->id)->update(['ambiente' => '01']);
        $this->sala->update(['codigo' => null]);
        $this->actingAs(User::factory()->create(['activo' => true])->assignRole('administrador'));
        $this->get(route('facturacion.show', $dte))->assertOk()->assertSee('name="confirmar_avisos_oc" value="numero"', false);

        $this->sala->codigo = '0932';
        $this->caeLaOrden('261209320000001', [[$this->cocada, 3]]);
        $this->from(route('facturacion.show', $dte))->post(route('facturacion.generar-transmitir-produccion', $dte),
            ['barrera_conta' => 1, 'confirmacion_emision' => 'EMITIR PRODUCCION', 'confirmar_avisos_oc' => 'numero']);

        $this->assertStringContainsString('Cocada de prueba: orden 3, CCF 15.', (string) session('error'));
        $this->assertSame(EstadoDte::Borrador, $dte->refresh()->estado);
        $this->get(route('facturacion.show', $dte))->assertOk()->assertSee('name="confirmar_avisos_oc" value="1"', false);
    }

    /** «Duplicar» un CCF rechazado: la copia lleva la misma orden y también se compara. */
    public function test_la_copia_de_un_ccf_rechazado_tambien_se_compara_con_su_orden(): void
    {
        $pedido = $this->pedido([[$this->cocada, 15]]);
        $orden = $this->caeLaOrden('261209320000001', [[$this->cocada, 12]]);
        $dte = $this->facturar($pedido, $orden->numero);
        $this->post(route('facturacion.generar', $dte), ['confirmar_avisos_oc' => 1])->assertSessionHasNoErrors();
        DB::table('dtes')->where('id', $dte->id)->update(['estado' => EstadoDte::Rechazado->value]);

        $this->post(route('facturacion.duplicar', $dte))->assertSessionHasNoErrors();
        $copia = Dte::latest('id')->first();
        $this->assertNotSame($dte->id, $copia->id);
        $this->get(route('facturacion.edit', $copia))->assertOk()->assertSee('La orden no es igual a este CCF');
        $this->post(route('facturacion.generar', $copia))->assertSessionHasErrors('generar');
        $this->assertSame(EstadoDte::Borrador, $copia->refresh()->estado);
        // El rechazado sigue imprimiéndose con su orden.
        $this->get(route('facturacion.imprimir', $dte))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    /** CCF a mano, sin pedido: la orden trae un código dos veces y uno que no es nuestro; el CCF, un producto sin código. */
    public function test_un_ccf_a_mano_se_compara_con_codigos_repetidos_ajenos_y_sin_codigo(): void
    {
        $sinCodigo = Producto::factory()->create(['nombre' => 'Dulce suelto', 'codigo_barra' => null, 'precio_unitario' => '1.00', 'tipo_impuesto' => TipoImpuesto::Gravado->value]);
        $ajeno = new Producto(['codigo_barra' => '7499999999999', 'precio_unitario' => '3.00']);
        $orden = $this->caeLaOrden('261209320000001', [[$this->cocada, 10], [$ajeno, 2], [$this->cocada, 5]]);

        $this->post(route('facturacion.store-ccf'), [
            'tipo_dte' => '03', 'cliente_id' => $this->sala->cliente_id, 'cliente_sucursal_id' => $this->sala->id, 'numero_orden_compra' => '2612-0932-0000001',
        ])->assertSessionHasNoErrors();
        $dte = Dte::sole();
        $this->assertTrue(OrdenCompraRecibida::deCcf($dte)->is($orden));
        $agregar = fn (Producto $p, int $cantidad) => $this->postJson(route('facturacion.productos.cantidad', [$dte, $p]), ['cantidad' => $cantidad])->assertOk()->json('resumen_html');
        $agregar($this->cocada, 15);
        $panel = $agregar($sinCodigo, 4);

        // Las 15 cocadas cuadran sumando los dos renglones: solo salen el que no es nuestro y el que no tiene código.
        $this->assertStringContainsString('La orden no es igual a este CCF', $panel);
        $this->assertStringContainsString('ARTICULO CORT', $panel);
        $this->assertStringContainsString('No tiene código de barras en el sistema', $panel);
        $this->post(route('facturacion.generar', $dte))->assertSessionHasErrors('generar');
        $error = session('errors')->first('generar');
        $this->assertStringContainsString('ARTICULO CORT: orden 2, CCF 0.', $error);
        $this->assertStringNotContainsString('Cocada de prueba', $error);

        $this->post(route('facturacion.generar', $dte), ['confirmar_avisos_oc' => 1])->assertSessionHasNoErrors();
        $this->assertSame(EstadoDte::Generado, $dte->refresh()->estado);
        $this->assertImprimeConSuOrden($dte);
    }

    /** El número escrito a mano que no llegó por correo: una línea gris, genera como siempre e imprime solo el CCF. */
    public function test_un_numero_que_no_llego_por_correo_no_frena_y_se_imprime_solo(): void
    {
        $pedido = $this->pedido([[$this->cocada, 15]]);
        $this->caeLaOrden('261209320000001', [[$this->cocada, 3]]);
        $this->post(route('facturacion.pedidos.facturar', $pedido), ['numero_orden_compra' => '261209320000009'])->assertSessionHasNoErrors();
        $dte = Dte::sole();

        $this->get(route('facturacion.edit', $dte))->assertOk()->assertSee('La orden 261209320000009 no llegó por correo: no se pudo comparar.')->assertDontSee('Facturar así');
        $this->post(route('facturacion.generar', $dte))->assertSessionHasNoErrors();
        $this->assertSame(EstadoDte::Generado, $dte->refresh()->estado);
        $this->get(route('facturacion.show', $dte))->assertOk()->assertDontSee('Imprimir CCF y orden');
        $this->assertSame($this->paginas(app(DtePdfService::class)->bytes($dte)), $this->paginas($this->get(route('facturacion.imprimir', $dte))->assertOk()->getContent()));
    }

    /** Dos envíos: el primero se factura contra una orden que trae todo; al llegar el resto, su OC ya tiene un CCF y no se descarta. */
    public function test_con_dos_envios_el_resto_no_va_directo_ni_descarta_la_orden_ya_facturada(): void
    {
        $pedido = $this->pedido([[$this->cocada, 15]]);
        $pedido->envios()->sole()->lineas()->update(['cantidad' => 10]);
        $orden = $this->caeLaOrden('261209320000001', [[$this->cocada, 15]]);
        $this->assertSame('para_facturar', $this->grupo($pedido));
        $dte = $this->facturar($pedido, $orden->numero);
        $this->post(route('facturacion.generar', $dte))->assertSessionHasErrors('generar');
        $this->post(route('facturacion.generar', $dte), ['confirmar_avisos_oc' => 1])->assertSessionHasNoErrors();

        $envio = $pedido->envios()->create(['numero' => 2, 'clave' => (string) Str::uuid(), 'fecha' => now()->toDateString(), 'registrado_por' => $this->oficina->id]);
        $envio->lineas()->create(['pedido_sala_linea_id' => $pedido->lineas()->sole()->id, 'cantidad' => 5]);

        $this->assertSame('esperando_oc', $this->grupo($pedido));
        $fila = $this->lista()->assertSee('Esa OC ya tiene un CCF.')->assertDontSee('Esperar orden nueva')->viewData('oc')[$pedido->id];
        $this->assertFalse($fila['directo']);
        $this->patch(route('facturacion.pedidos.orden.esperar', [$pedido, $orden]))->assertSessionHasErrors('orden');

        // Cae otra orden por el resto: en el formulario dice que es la igual.
        $delResto = $this->caeLaOrden('261209320000002', [[$this->cocada, 5]]);
        $this->get(route('facturacion.create-ccf', ['pedido' => $pedido->id]))->assertOk()
            ->assertViewHas('ordenesPorSala', fn (array $o) => array_column($o[$this->sala->id], 'contra_pedido', 'numero') === [$delResto->numero => 'Igual al pedido']);
        $this->post(route('facturacion.pedidos.facturar', $pedido), ['numero_orden_compra' => $delResto->numero])->assertSessionHasNoErrors();
        $this->post(route('facturacion.generar', $segundo = Dte::latest('id')->first()))->assertSessionHasNoErrors();
        $this->assertSame(EstadoDte::Generado, $segundo->refresh()->estado);
    }

    /** Invalidado o rechazado: la orden y el pedido vuelven a la lista comparados, y el CCF viejo se sigue imprimiendo con su orden. */
    #[TestWith(['invalidado'])]
    #[TestWith(['rechazado'])]
    public function test_con_el_ccf_invalidado_o_rechazado_el_pedido_vuelve_a_compararse(string $estado): void
    {
        $pedido = $this->pedido([[$this->cocada, 15]]);
        $orden = $this->caeLaOrden('261209320000001', [[$this->cocada, 12]]);
        $dte = $this->facturar($pedido, $orden->numero);
        $this->post(route('facturacion.generar', $dte), ['confirmar_avisos_oc' => 1])->assertSessionHasNoErrors();
        DB::table('dtes')->where('id', $dte->id)->update(['estado' => $estado]);

        $this->assertSame('distinta', $this->grupo($pedido));
        $this->assertImprimeConSuOrden($dte);
        $this->patch(route('facturacion.pedidos.orden.esperar', [$pedido, $orden]))->assertSessionHasNoErrors();
        $this->assertSame('esperando_oc', $this->grupo($pedido));
        $this->patch(route('facturacion.pedidos.orden.usar', [$pedido, $orden]))->assertSessionHasNoErrors();
        $this->assertNotSame($dte->id, $this->facturar($pedido, $orden->numero)->id);
    }

    /** «Volvió a la fábrica» con la orden descartada: el pedido se cierra y el próximo de la sala no carga con esa orden. */
    public function test_volvio_a_la_fabrica_despues_de_descartar_no_ensucia_el_pedido_siguiente(): void
    {
        $pedido = $this->pedido([[$this->cocada, 15]]);
        $mala = $this->caeLaOrden('261209320000001', [[$this->cocada, 3]]);
        $this->travel(1)->hours();
        $this->patch(route('facturacion.pedidos.orden.esperar', [$pedido, $mala]))->assertSessionHasNoErrors();
        $this->patch(route('facturacion.pedidos.volvio', $pedido), ['motivo' => 'La sala no lo recibió'])->assertSessionHasNoErrors();
        $this->assertNull($this->grupo($pedido));
        $this->get(route('rutas.pedidos.show', $pedido))->assertOk()->assertDontSee('Volver a usarla')->assertDontSee('Esperar orden nueva');

        $this->travel(1)->days();
        $siguiente = $this->pedido([[$this->mani, 4]]);
        $this->assertSame('esperando_oc', $this->grupo($siguiente));
        $this->lista()->assertDontSee('261209320000001');
        $buena = $this->caeLaOrden('261209320000002', [[$this->mani, 4]]);
        $this->assertSame('para_facturar', $this->grupo($siguiente));
        $this->assertSame($buena->numero, $this->facturar($siguiente, $buena->numero)->numero_orden_compra);
    }

    /** La factura (01) no lleva orden de compra: ni se compara ni pide nada, aunque la sala tenga una mala. */
    public function test_la_factura_no_cambia(): void
    {
        $this->caeLaOrden('261209320000001', [[$this->cocada, 3]]);
        Correlativo::create(['tipo_dte' => '01'] + Correlativo::where('ambiente', '00')->sole()->only(['establecimiento_id', 'punto_venta_id', 'ambiente']) + ['ultimo_numero' => 0, 'activo' => true]);
        $this->post(route('facturacion.store-factura'), ['tipo_dte' => '01', 'cliente_id' => $this->sala->cliente_id, 'cliente_sucursal_id' => $this->sala->id, 'numero_orden_compra' => '261209320000001'])->assertSessionHasNoErrors();
        $dte = Dte::sole();
        $this->assertNull($dte->numero_orden_compra);
        $this->postJson(route('facturacion.productos.cantidad', [$dte, $this->cocada]), ['cantidad' => 15])->assertOk();

        $this->get(route('facturacion.edit', $dte))->assertOk()->assertDontSee('Facturar así')->assertDontSee('no llegó por correo');
        $this->post(route('facturacion.generar', $dte))->assertSessionHasNoErrors();
        $this->assertSame(EstadoDte::Generado, $dte->refresh()->estado);
        $this->get(route('facturacion.show', $dte))->assertOk()->assertDontSee('Imprimir CCF y orden');
        $this->get(route('facturacion.imprimir', $dte))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    /** «Refacturar» un CCF del mes pasado que salió confirmando: el nuevo lleva la misma orden y vuelve a pedir confirmar. */
    public function test_el_ccf_nuevo_de_refacturar_tambien_se_compara_con_la_orden(): void
    {
        $admin = User::factory()->create(['activo' => true])->assignRole('administrador');
        $pedido = $this->pedido([[$this->cocada, 15]]);
        $orden = $this->caeLaOrden('261209320000001', [[$this->cocada, 12]]);
        $x = $this->facturar($pedido, $orden->numero);
        $this->post(route('facturacion.generar', $x), ['confirmar_avisos_oc' => 1])->assertSessionHasNoErrors();
        DB::table('dtes')->where('id', $x->id)->update([
            'estado' => 'aceptado', 'sello_recepcion' => '2026SELLOPRUEBA'.Str::upper(Str::random(25)), 'fecha_procesamiento_mh' => now(),
        ]);
        $this->travelTo('2027-01-04 09:00:00');

        $this->actingAs($admin)->from(route('facturacion.show', $x))->post(route('facturacion.refacturar', $x), [
            'ccf_nuevo' => 'duplicar', 'motivo_refacturacion' => 'El cliente no pudo registrar el CCF del mes pasado.',
        ])->assertSessionHasNoErrors();

        $y = Dte::where('tipo_dte', '03')->latest('id')->first();
        $this->assertNotSame($x->id, $y->id);
        $this->get(route('facturacion.edit', $y))->assertOk()->assertSee('La orden no es igual a este CCF')->assertSee('Facturar así');
        $this->post(route('facturacion.generar', $y))->assertSessionHasErrors('generar');
        $this->post(route('facturacion.generar', $y), ['confirmar_avisos_oc' => 1])->assertSessionHasNoErrors();
        $this->assertSame(EstadoDte::Generado, $y->refresh()->estado);
        $this->assertImprimeConSuOrden($y);
        // La nota de crédito que anula el viejo no lleva orden: se genera e imprime sola.
        $nc = Dte::where('tipo_dte', '05')->sole();
        $this->get(route('facturacion.show', $nc))->assertOk()->assertDontSee('Imprimir CCF y orden');
        $this->get(route('facturacion.imprimir', $nc))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    /** Doble toque en cada botón: un solo borrador, un solo CCF y un solo aviso en la bitácora. */
    public function test_el_doble_toque_no_duplica_nada(): void
    {
        $pedido = $this->pedido([[$this->cocada, 15]]);
        $orden = $this->caeLaOrden('261209320000001', [[$this->cocada, 12]]);
        foreach (['facturacion.pedidos.orden.esperar', 'facturacion.pedidos.orden.usar'] as $ruta) {
            $this->patch(route($ruta, [$pedido, $orden]))->assertSessionHasNoErrors();
            $this->patch(route($ruta, [$pedido, $orden]))->assertSessionHasNoErrors();
        }
        $this->assertSame(2, Activity::where('log_name', 'orden_compra')->where('subject_id', $orden->id)->count());

        $dte = $this->facturar($pedido, $orden->numero);
        $this->post(route('facturacion.pedidos.facturar', $pedido), ['numero_orden_compra' => $orden->numero]);
        $this->assertSame(1, Dte::count());

        $this->post(route('facturacion.generar', $dte), ['confirmar_avisos_oc' => 1])->assertSessionHasNoErrors();
        $control = $dte->refresh()->numero_control;
        $this->post(route('facturacion.generar', $dte), ['confirmar_avisos_oc' => 1]);
        $this->assertSame([$control, EstadoDte::Generado], [$dte->refresh()->numero_control, $dte->estado]);
        $this->assertSame(1, Correlativo::where(['tipo_dte' => '03', 'ambiente' => '00'])->sole()->ultimo_numero);
    }
}

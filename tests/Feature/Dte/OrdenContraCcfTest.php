<?php

namespace Tests\Feature\Dte;

use App\Enums\EstadoDte;
use App\Enums\TipoDte;
use App\Enums\TipoImpuesto;
use App\Models\Cliente;
use App\Models\ClienteSucursal;
use App\Models\Correlativo;
use App\Models\Dte;
use App\Models\Establecimiento;
use App\Models\OrdenCompraRecibida;
use App\Models\Producto;
use App\Models\PuntoVenta;
use App\Models\User;
use App\Services\Dte\ContingenciaService;
use App\Services\Dte\DteBorradorService;
use App\Services\Dte\PreflightEmisionProduccion;
use App\Support\Dte\ReglaOrdenCompra;
use App\Support\HoraNegocio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\PreparaEmisorDte;
use Tests\TestCase;

/**
 * La orden de compra que llegó por correo contra las líneas del CCF: si no son iguales, el
 * editor y la ficha lo muestran producto por producto y no se genera ni se emite sin
 * confirmarlo; al corregir las cantidades, el aviso se va solo. Órdenes, salas, productos y
 * códigos inventados.
 */
class OrdenContraCcfTest extends TestCase
{
    use PreparaEmisorDte;
    use RefreshDatabase;

    private Establecimiento $estab;

    private PuntoVenta $pv;

    private Cliente $cliente;

    private ClienteSucursal $sala;

    private Producto $cocada;

    private Producto $mani;

    private Producto $turron;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['administrador', 'facturacion', 'jefatura', 'contabilidad'] as $rol) {
            Role::findOrCreate($rol, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        OrdenCompraRecibida::olvidarInstalacion();
        $this->seedCatalogosDte();
        ['estab' => $this->estab, 'pv' => $this->pv] = $this->crearEmisorDte();
        Correlativo::create([
            'tipo_dte' => '03', 'establecimiento_id' => $this->estab->id, 'punto_venta_id' => $this->pv->id,
            'ambiente' => '00', 'ultimo_numero' => 0, 'activo' => true,
        ]);

        $this->cliente = Cliente::factory()->contribuyente()->create(['requiere_orden_compra' => true, 'descuento_global_default' => 5]);
        $this->sala = ClienteSucursal::factory()->create(['cliente_id' => $this->cliente->id, 'codigo' => '0123', 'nombre' => 'Sala de prueba']);
        $this->cocada = $this->producto('Cocada de prueba', '7400000000011', '1.25');
        $this->mani = $this->producto('Maní de prueba', '7400000000028', '0.87');
        $this->turron = $this->producto('Turrón de prueba', '7400000000035', '1.10');

        $this->actingAs(User::factory()->create()->assignRole('facturacion'));
    }

    private function producto(string $nombre, ?string $barra, string $precio): Producto
    {
        return Producto::factory()->create(['nombre' => $nombre, 'codigo_barra' => $barra, 'precio_unitario' => $precio, 'tipo_impuesto' => TipoImpuesto::Gravado->value]);
    }

    /** Un número con la forma que lleva la orden este mes para la sala 0123. */
    private function numero(): string
    {
        return HoraNegocio::hoy()->format('ym').'0123456789';
    }

    /** @param  list<array{0: Producto, 1: int, 2?: string}>|null  $lineas  producto, cantidad y, si no es el nuestro, su precio */
    private function llegaLaOrden(?array $lineas, ?string $numero = null): OrdenCompraRecibida
    {
        $lineas = $lineas === null ? null : array_map(fn (array $l) => [
            'codigo' => $l[0]->codigo_barra, 'articulo' => 'ARTICULO CORT', 'cantidad' => $l[1].'.000',
            'precio' => $precio = number_format((float) ($l[2] ?? $l[0]->precio_unitario), 4, '.', ''),
            'total' => bcmul((string) $l[1], $precio, 2),
        ], $lineas);
        $numero ??= $this->numero();

        return OrdenCompraRecibida::create([
            'numero' => $numero, 'sala_codigo' => '0123', 'cliente_sucursal_id' => $this->sala->id, 'fecha_creacion' => HoraNegocio::fechaHoy(),
            'total' => $lineas === null ? null : array_reduce($lineas, fn (string $suma, array $l) => bcadd($suma, $l['total'], 2), '0'),
            'lineas' => $lineas, 'pdf_path' => 'ppq/ordenes-compra/x.pdf', 'pdf_hash' => hash('sha256', $numero),
            'gmail_message_id' => 'm-'.$numero, 'estado' => OrdenCompraRecibida::LEIDA,
        ]);
    }

    /** @param  list<array{0: Producto, 1: int}>  $lineas */
    private function borrador(array $lineas, ?string $numero = null): Dte
    {
        $borradores = app(DteBorradorService::class);
        $dte = $borradores->crearBorrador([
            'tipo_dte' => TipoDte::CreditoFiscal, 'cliente_id' => $this->cliente->id, 'cliente_sucursal_id' => $this->sala->id,
            'establecimiento_id' => $this->estab->id, 'punto_venta_id' => $this->pv->id, 'numero_orden_compra' => $numero ?? $this->numero(),
        ]);
        foreach ($lineas as [$producto, $cantidad]) {
            $borradores->agregarLineaDesdeProducto($dte, $producto, $cantidad);
        }

        return $dte->refresh();
    }

    public function test_si_la_orden_es_igual_lo_dice_y_genera_sin_pasos_de_mas(): void
    {
        $this->llegaLaOrden([[$this->mani, 20], [$this->cocada, 12]]);
        $dte = $this->borrador([[$this->cocada, 12], [$this->mani, 20]]);

        // El CCF lleva 5 % de descuento: el total a pagar no es el de la orden y no se compara con él.
        $this->assertNotSame('32.40', $dte->total_pagar);
        $this->get(route('facturacion.edit', $dte))->assertOk()
            ->assertSee('La orden es igual a este CCF')
            ->assertDontSee('Facturar así');
        $this->post(route('facturacion.generar', $dte))->assertRedirect(route('facturacion.show', $dte));

        $this->assertSame(EstadoDte::Generado, $dte->refresh()->estado);
        $this->assertSame(0, Activity::where('description', 'Generó el CCF confirmando los avisos de la orden de compra')->count());
    }

    public function test_si_es_distinta_muestra_que_cambia_y_no_genera_sin_confirmar(): void
    {
        $this->llegaLaOrden([[$this->cocada, 3], [$this->turron, 3]]);
        $dte = $this->borrador([[$this->cocada, 15], [$this->mani, 20]]);

        $this->get(route('facturacion.edit', $dte))->assertOk()
            ->assertSee('La orden no es igual a este CCF')
            ->assertSeeInOrder(['Cocada de prueba', '3', '15', 'Maní de prueba', '0', '20', 'Turrón de prueba', '3', '0'])
            ->assertSee('La orden no es igual a este CCF: cambian 3 productos')
            // El nombre es el nuestro, no el cortado que trae la orden.
            ->assertDontSee('ARTICULO CORT')
            ->assertSeeInOrder(['$7.05', '$36.15'])
            ->assertSee('Facturar así')
            ->assertDontSee('La orden es igual a este CCF')
            // El bloque de arriba es solo para la forma del número, y ese está bien.
            ->assertDontSee('Revisé la orden: generar igual');

        $this->from(route('facturacion.edit', $dte))->post(route('facturacion.generar', $dte))
            ->assertRedirect(route('facturacion.edit', $dte))->assertSessionHasErrors('generar');
        $error = session('errors')->first('generar');
        foreach (['Cocada de prueba: orden 3, CCF 15.', 'Maní de prueba: orden 0, CCF 20.', 'Turrón de prueba: orden 3, CCF 0.', '«Facturar así»'] as $dice) {
            $this->assertStringContainsString($dice, $error);
        }
        $this->assertSame(EstadoDte::Borrador, $dte->refresh()->estado);
    }

    public function test_facturar_asi_genera_y_queda_en_la_bitacora_que_cambiaba(): void
    {
        $this->llegaLaOrden([[$this->cocada, 3]]);
        $dte = $this->borrador([[$this->cocada, 15]]);

        $this->post(route('facturacion.generar', $dte), ['confirmar_avisos_oc' => 1])->assertRedirect(route('facturacion.show', $dte));

        $this->assertSame(EstadoDte::Generado, $dte->refresh()->estado);
        $registro = Activity::where('description', 'Generó el CCF confirmando los avisos de la orden de compra')->sole();
        $this->assertSame($dte->id, $registro->subject_id);
        $this->assertSame([
            'La orden de compra no es igual a este CCF.',
            'Cocada de prueba: orden 3, CCF 15.',
            'La orden suma $3.75 y este CCF $18.75, sin IVA y antes del descuento.',
        ], $registro->properties['avisos']);
    }

    public function test_al_corregir_la_cantidad_el_aviso_se_va_solo_y_genera_sin_confirmar(): void
    {
        $this->llegaLaOrden([[$this->cocada, 12]]);
        $dte = $this->borrador([[$this->cocada, 15]]);
        $cambiar = fn (int $cantidad) => $this->patchJson(route('facturacion.lineas.update', [$dte, $dte->lineas->first()]), ['cantidad' => $cantidad])
            ->assertOk()->json('resumen_html');

        $panel = $cambiar(14);
        $this->assertStringContainsString('La orden no es igual a este CCF', $panel);
        $this->assertStringContainsString('Facturar así', $panel);
        $this->assertStringNotContainsString('Generar documento', $panel);

        $panel = $cambiar(12);
        $this->assertStringContainsString('La orden es igual a este CCF', $panel);
        $this->assertStringNotContainsString('Facturar así', $panel);
        $this->assertStringContainsString('Generar documento', $panel);

        $this->post(route('facturacion.generar', $dte))->assertRedirect(route('facturacion.show', $dte));
        $this->assertSame(EstadoDte::Generado, $dte->refresh()->estado);
    }

    public function test_con_las_mismas_cantidades_y_otro_precio_muestra_los_dos_precios(): void
    {
        $this->llegaLaOrden([[$this->cocada, 12, '1.31']]);
        $dte = $this->borrador([[$this->cocada, 12]]);

        $this->get(route('facturacion.edit', $dte))->assertOk()->assertSeeInOrder(['Cocada de prueba', '$1.31', '$1.25']);
        $this->post(route('facturacion.generar', $dte))->assertSessionHasErrors('generar');
        $this->assertStringContainsString('Cocada de prueba: precio en la orden $1.31, en el CCF $1.25.', session('errors')->first('generar'));
    }

    public function test_si_no_se_leyeron_sus_productos_pide_revisarla_y_confirmar(): void
    {
        $this->llegaLaOrden(null);
        $dte = $this->borrador([[$this->cocada, 12]]);

        $this->get(route('facturacion.edit', $dte))->assertOk()
            ->assertSee('No se pudieron leer los productos de la orden')
            // Para revisarla hay que poder abrirla.
            ->assertSee(route('facturacion.pdf-con-orden', $dte))
            ->assertSee('Facturar así');
        $this->post(route('facturacion.generar', $dte))->assertSessionHasErrors('generar');
        $this->assertSame(EstadoDte::Borrador, $dte->refresh()->estado);

        $this->post(route('facturacion.generar', $dte), ['confirmar_avisos_oc' => 1])->assertSessionHasNoErrors();
        $this->assertSame(EstadoDte::Generado, $dte->refresh()->estado);
    }

    public function test_si_la_orden_no_llego_por_correo_lo_dice_y_no_frena(): void
    {
        $dte = $this->borrador([[$this->cocada, 12]]);

        $this->get(route('facturacion.edit', $dte))->assertOk()
            ->assertSee('La orden '.$this->numero().' no llegó por correo: no se pudo comparar.')
            ->assertDontSee('Facturar así');
        $this->post(route('facturacion.generar', $dte))->assertRedirect(route('facturacion.show', $dte));
        $this->assertSame(EstadoDte::Generado, $dte->refresh()->estado);
    }

    public function test_la_orden_que_llega_con_el_editor_abierto_frena_igual_al_generar(): void
    {
        $dte = $this->borrador([[$this->cocada, 12]]);
        $this->get(route('facturacion.edit', $dte))->assertOk()->assertDontSee('Facturar así');
        $this->llegaLaOrden([[$this->cocada, 3]]);

        $this->post(route('facturacion.generar', $dte))->assertSessionHasErrors('generar');
        $this->assertSame(EstadoDte::Borrador, $dte->refresh()->estado);
    }

    /**
     * «Revisé la orden: generar igual» habla solo del número: no confirma la diferencia de los
     * productos, esté a la vista o haya caído la orden con la página abierta.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_confirmar_el_numero_no_confirma_los_productos(bool $aLaVista): void
    {
        $this->sala->update(['codigo' => null]);
        $dte = $this->borrador([[$this->cocada, 15]]);
        if ($aLaVista) {
            $this->llegaLaOrden([[$this->cocada, 3]]);
        }
        $this->get(route('facturacion.edit', $dte))->assertOk()
            ->assertSeeInOrder(['name="confirmar_avisos_oc" value="numero"', 'Revisé la orden: generar igual'], false);
        if (! $aLaVista) {
            $this->llegaLaOrden([[$this->cocada, 3]]);
        }

        $this->post(route('facturacion.generar', $dte), ['confirmar_avisos_oc' => 'numero'])->assertSessionHasErrors('generar');
        $this->assertStringContainsString('Cocada de prueba: orden 3, CCF 15.', session('errors')->first('generar'));
        $this->assertStringContainsString('«Facturar así»', session('errors')->first('generar'));
        $this->assertSame(EstadoDte::Borrador, $dte->refresh()->estado);

        // Con la orden igual, lo del número alcanza.
        $this->patchJson(route('facturacion.lineas.update', [$dte, $dte->lineas->first()]), ['cantidad' => 3])->assertOk();
        $this->post(route('facturacion.generar', $dte), ['confirmar_avisos_oc' => 'numero'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoDte::Generado, $dte->refresh()->estado);
    }

    /** El «Generar» de arriba se apaga y se prende con el del panel: distinta, se genera solo con «Facturar así». */
    public function test_el_generar_de_arriba_tambien_espera_que_se_decida_sobre_la_orden(): void
    {
        $this->llegaLaOrden([[$this->cocada, 12]]);
        $dte = $this->borrador([[$this->cocada, 15]]);

        $this->get(route('facturacion.edit', $dte))->assertOk()
            ->assertSeeInOrder(['data-generar-btn disabled', 'Falta decidir sobre la orden de compra: mirá su aviso.'], false);
        foreach ([[14, true], [12, false]] as [$cantidad, $bloqueado]) {
            $this->patchJson(route('facturacion.lineas.update', [$dte, $dte->lineas->first()]), ['cantidad' => $cantidad])
                ->assertOk()->assertJsonPath('generar_bloqueado', $bloqueado);
        }
        $this->get(route('facturacion.edit', $dte))->assertOk()->assertDontSee('data-generar-btn disabled', false);
    }

    public function test_un_numero_mal_escrito_y_una_orden_distinta_salen_cada_uno_en_su_lugar(): void
    {
        // La sala perdió su código: es de la forma, y va arriba. La diferencia va en el panel.
        $this->llegaLaOrden([[$this->cocada, 3]]);
        $dte = $this->borrador([[$this->cocada, 15]]);
        $this->sala->update(['codigo' => null]);

        $respuesta = $this->get(route('facturacion.edit', $dte))->assertOk()
            ->assertSee('no tiene cargado su código de sala')
            ->assertSee('Revisé la orden: generar igual')
            ->assertSee('La orden no es igual a este CCF');
        $this->assertSame(1, count($respuesta->viewData('avisosOc')));

        $this->post(route('facturacion.generar', $dte))->assertSessionHasErrors('generar');
        $error = session('errors')->first('generar');
        $this->assertStringContainsString('no tiene cargado su código de sala', $error);
        $this->assertStringContainsString('Cocada de prueba: orden 3, CCF 15.', $error);
    }

    public function test_sin_que_el_cliente_exija_orden_tambien_se_compara_la_que_llego(): void
    {
        $this->cliente->update(['requiere_orden_compra' => false]);
        $this->llegaLaOrden([[$this->cocada, 3]]);
        $dte = $this->borrador([[$this->cocada, 15]]);

        $this->post(route('facturacion.generar', $dte))->assertSessionHasErrors('generar');

        // Y si no llegó ninguna, no se dice nada: sus órdenes nunca vienen por correo.
        $otro = $this->borrador([[$this->cocada, 15]], 'PEDIDO-7');
        $this->get(route('facturacion.edit', $otro))->assertOk()->assertDontSee('no llegó por correo');
    }

    public function test_un_producto_sin_codigo_de_barras_lo_dice(): void
    {
        $this->llegaLaOrden([[$this->cocada, 12]]);
        $dte = $this->borrador([[$this->cocada, 12], [$this->producto('Dulce suelto', null, '1.00'), 4]]);

        $this->get(route('facturacion.edit', $dte))->assertOk()->assertSee('No tiene código de barras en el sistema');
        $this->post(route('facturacion.generar', $dte))->assertSessionHasErrors('generar');
    }

    /** El panel dice que no tiene código en el sistema: se le carga en Productos y, al volver al borrador, ya se compara. */
    public function test_al_cargarle_el_codigo_de_barras_al_producto_el_borrador_lo_compara(): void
    {
        $suelto = $this->producto('Dulce suelto', null, '1.00');
        $dte = $this->borrador([[$this->cocada, 12], [$suelto, 4]]);
        $suelto->update(['codigo_barra' => '7400000000042']);
        $this->llegaLaOrden([[$this->cocada, 12], [$suelto, 4]]);

        $this->get(route('facturacion.edit', $dte))->assertOk()
            ->assertDontSee('No tiene código de barras en el sistema')->assertSee('La orden es igual a este CCF');
    }

    public function test_en_contingencia_tampoco_se_genera_sin_confirmar(): void
    {
        config(['dte.contingencia.enabled' => true]);
        app(ContingenciaService::class)->activar(1, null, 'manual', null);
        $this->llegaLaOrden([[$this->cocada, 3]]);
        $dte = $this->borrador([[$this->cocada, 15]]);

        $this->post(route('facturacion.generar', $dte))->assertSessionHasErrors('generar');
        $this->assertSame(EstadoDte::Borrador, $dte->refresh()->estado);
    }

    public function test_la_ficha_del_borrador_lista_los_avisos_uno_por_renglon_para_emitir(): void
    {
        $pf = Mockery::mock(PreflightEmisionProduccion::class);
        $pf->shouldReceive('evaluar')->andReturn(['puede' => true, 'checks' => [], 'faltantes' => []]);
        $pf->shouldReceive('resumen')->andReturn(['proximo_numero' => 1]);
        $this->app->instance(PreflightEmisionProduccion::class, $pf);
        $this->llegaLaOrden([[$this->cocada, 3], [$this->turron, 3]]);
        $dte = $this->borrador([[$this->cocada, 15]]);
        DB::table('dtes')->where('id', $dte->id)->update(['ambiente' => '01']);

        $this->actingAs(User::factory()->create()->assignRole('administrador'))->get(route('facturacion.show', $dte))->assertOk()
            ->assertSee('<li>Cocada de prueba: orden 3, CCF 15.</li>', false)
            ->assertSee('<li>Turrón de prueba: orden 3, CCF 0.</li>', false)
            ->assertSee('name="confirmar_avisos_oc" value="1"', false);
    }

    public function test_un_ccf_ya_generado_no_vuelve_a_pedir_nada_en_su_ficha(): void
    {
        $this->llegaLaOrden([[$this->cocada, 3]]);
        $dte = $this->borrador([[$this->cocada, 15]]);
        $this->post(route('facturacion.generar', $dte), ['confirmar_avisos_oc' => 1]);

        $this->get(route('facturacion.show', $dte))->assertOk()->assertDontSee('no es igual a este CCF');
    }

    /**
     * La orden cayó con el CCF ya generado: «Imprimir» la saca con él, así que la ficha dice qué
     * cambia, sin frenar nada.
     */
    public function test_la_orden_que_llega_despues_de_generar_avisa_en_la_ficha_si_es_distinta(): void
    {
        $dte = $this->borrador([[$this->cocada, 15]]);
        $this->post(route('facturacion.generar', $dte))->assertSessionHasNoErrors();
        $ficha = fn () => $this->get(route('facturacion.show', $dte))->assertOk();

        $this->travel(10)->minutes();
        $orden = $this->llegaLaOrden([[$this->cocada, 3]]);
        $ficha()->assertSee('Imprimir CCF y orden')->assertSeeInOrder(['llegó por correo después de generar este CCF', 'Cocada de prueba: orden 3, CCF 15.', '$3.75', '$18.75']);
        $orden->update(['lineas' => null]);
        $ficha()->assertSee('No se pudieron leer sus productos: comparala vos');

        // Igual, no hay nada que decir; invalidado, tampoco.
        $orden->delete();
        $orden = $this->llegaLaOrden([[$this->cocada, 15]]);
        $ficha()->assertSee('Imprimir CCF y orden')->assertDontSee('después de generar este CCF');
        $orden->delete();
        $this->llegaLaOrden([[$this->cocada, 3]]);
        DB::table('dtes')->where('id', $dte->id)->update(['estado' => EstadoDte::Invalidado->value]);
        $ficha()->assertDontSee('después de generar este CCF');
    }

    public function test_una_factura_o_una_nota_con_ese_numero_no_se_comparan(): void
    {
        $this->llegaLaOrden([[$this->cocada, 3]]);
        $dte = $this->borrador([[$this->cocada, 15]]);

        $this->assertNotSame([], ReglaOrdenCompra::avisos($dte));
        foreach ([TipoDte::Factura, TipoDte::NotaCredito] as $tipo) {
            $this->assertSame([], ReglaOrdenCompra::avisos($dte->replicate()->forceFill(['tipo_dte' => $tipo])));
        }
    }
}

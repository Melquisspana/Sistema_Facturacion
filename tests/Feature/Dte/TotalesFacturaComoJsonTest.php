<?php

namespace Tests\Feature\Dte;

use App\Enums\TipoDte;
use App\Enums\TipoImpuesto;
use App\Models\Cliente;
use App\Models\Correlativo;
use App\Models\Dte;
use App\Models\Producto;
use App\Models\User;
use App\Services\Dte\DteBorradorService;
use App\Services\Dte\DteGeneracionService;
use App\Services\Dte\DtePdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\PreparaEmisorDte;
use Tests\TestCase;

/**
 * Los totales que se ven de una Factura (01), en el PDF y en la pantalla, salen de los
 * mismos números que el JSON. En la Factura los precios llevan IVA: la venta gravada se
 * muestra con IVA, como `resumen.totalGravada` (suma de los ítems), y la base gravada neta
 * es la de después del descuento y sin IVA.
 */
class TotalesFacturaComoJsonTest extends TestCase
{
    use PreparaEmisorDte;
    use RefreshDatabase;

    private array $emisor;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        foreach (['administrador', 'facturacion', 'jefatura', 'contabilidad'] as $rol) {
            Role::findOrCreate($rol, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seedCatalogosDte();
        $this->emisor = $this->crearEmisorDte();
        Correlativo::create([
            'tipo_dte' => '01', 'establecimiento_id' => $this->emisor['estab']->id,
            'punto_venta_id' => $this->emisor['pv']->id, 'ambiente' => '00',
            'ultimo_numero' => 0, 'activo' => true,
        ]);
    }

    /** Factura con una línea gravada de $113.00 (IVA incluido) y, si se pide, el % de descuento del cliente. */
    private function factura(float $descuento = 0): Dte
    {
        $borradores = app(DteBorradorService::class);
        $cliente = $descuento > 0
            ? Cliente::factory()->contribuyente()->create(['descuento_global_default' => $descuento, 'correo' => 'fe@cliente.example.com'])
            : null;
        $dte = $borradores->crearBorrador([
            'tipo_dte' => TipoDte::Factura,
            'cliente_id' => $cliente?->id,
            'establecimiento_id' => $this->emisor['estab']->id,
            'punto_venta_id' => $this->emisor['pv']->id,
        ]);
        $producto = Producto::factory()->create(['nombre' => 'Dulce de prueba', 'precio_unitario' => 113.00, 'tipo_impuesto' => TipoImpuesto::Gravado->value]);
        $borradores->agregarLineaDesdeProducto($dte, $producto, cantidad: 1);

        return $dte->refresh();
    }

    /** @return array<string, mixed> resumen del JSON generado */
    private function resumenJson(Dte $dte): array
    {
        app(DteGeneracionService::class)->generar($dte);
        $dte = Dte::query()->findOrFail($dte->id);

        return json_decode((string) Storage::disk('local')->get($dte->json_generado_path), true)['resumen'];
    }

    /** @return array<string, string> filas «etiqueta => monto» del bloque de totales del PDF */
    private function totalesPdf(Dte $dte): array
    {
        $html = app(DtePdfService::class)->html(Dte::query()->findOrFail($dte->id));
        preg_match_all('#<td class="k">((?:(?!</td>).)*)</td>\s*<td class="v">((?:(?!</td>).)*)</td>#s', $html, $m);

        return array_combine(array_map(fn ($k) => trim(strip_tags($k)), $m[1]), array_map('trim', $m[2]));
    }

    /** @return array<string, string> filas «etiqueta => monto» de la tarjeta de totales de la pantalla */
    private function totalesPantalla(Dte $dte): array
    {
        $html = $this->actingAs(User::factory()->create()->assignRole('facturacion'))
            ->get(route('facturacion.show', $dte))->assertOk()->getContent();
        preg_match_all('#<dt[^>]*>((?:(?!</dt>).)*)</dt>\s*<dd[^>]*>((?:(?!</dd>).)*)</dd>#s', $html, $m);

        return array_combine(array_map(fn ($k) => trim(strip_tags($k)), $m[1]), array_map('trim', $m[2]));
    }

    /** Toda factura de la tienda web: el PDF decía «Ventas gravadas $100.00 · Sumas de ventas $113.00». */
    public function test_el_pdf_muestra_la_venta_gravada_con_iva_como_el_json(): void
    {
        $dte = $this->factura();
        $resumen = $this->resumenJson($dte);
        $this->assertEquals(113.00, $resumen['totalGravada']);

        $pdf = $this->totalesPdf($dte);

        $this->assertSame('$113.00', $pdf['Ventas gravadas']);
        $this->assertSame('$113.00', $pdf['Sumas de ventas']);
        $this->assertSame('$113.00', $pdf['Monto total de la operación']);
    }

    /** Con 10 % de descuento: $113.00 − $11.30 = $101.70, que es base $90.00 + IVA $11.70. */
    public function test_con_descuento_el_pdf_y_la_pantalla_cuadran_con_el_json(): void
    {
        $dte = $this->factura(descuento: 10);
        $this->assertSame('90.00', $dte->total_gravado);
        $this->assertSame('11.70', $dte->iva);
        $this->assertSame('101.70', $dte->total_pagar);

        $pantalla = $this->totalesPantalla($dte);
        $this->assertSame('$113.00', $pantalla['Venta gravada']);
        $this->assertSame('$113.00', $pantalla['Subtotal bruto']);
        $this->assertSame('$90.00', $pantalla['Base gravada neta']); // antes $78.70
        $this->assertSame('$11.70', $pantalla['IVA 13%']);

        $resumen = $this->resumenJson($dte);
        $pdf = $this->totalesPdf($dte);
        $this->assertSame('$'.number_format($resumen['totalGravada'], 2), $pdf['Ventas gravadas']);
        $this->assertSame('$113.00', $pdf['Ventas gravadas']);
        $this->assertSame('$113.00', $pdf['Sumas de ventas']);
        $this->assertSame('$'.number_format($resumen['subTotal'], 2), $pdf['Sub-total']);
        $this->assertSame('$101.70', $pdf['Sub-total']);
        $this->assertSame('$101.70', $pdf['Monto total de la operación']);
    }
}

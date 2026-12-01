<?php

namespace Tests\Feature\Dte;

use App\Enums\TipoDte;
use App\Enums\TipoImpuesto;
use App\Models\Cliente;
use App\Models\Correlativo;
use App\Models\Dte;
use App\Models\Producto;
use App\Services\Dte\DteBorradorService;
use App\Services\Dte\DteGeneracionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\PreparaEmisorDte;
use Tests\TestCase;

/**
 * Normativa 2.0, Anexo IV (docs/dte/MATRIZ_VALIDACIONES_HACIENDA_2_0.md):
 *  - 123-125: totalNoSuj, totalExenta y totalGravada son la suma de los ítems.
 *  - 139: subTotal = suma de operaciones − descuentos globales.
 *  - 150: FE, montoTotalOperacion = subTotal + tributos (null en FE);
 *         FEX, montoTotalOperacion = gravado − descuento + seguro + flete + tributos (0 %).
 * El descuento global va aparte (descuGravada, descuExenta), nunca restado dentro del total.
 */
class ResumenJsonCuadraConItemsTest extends TestCase
{
    use PreparaEmisorDte;
    use RefreshDatabase;

    private array $emisor;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seedCatalogosDte();
        $this->emisor = $this->crearEmisorDte();
        foreach (['01', '11'] as $tipo) {
            Correlativo::create([
                'tipo_dte' => $tipo, 'establecimiento_id' => $this->emisor['estab']->id,
                'punto_venta_id' => $this->emisor['pv']->id, 'ambiente' => '00',
                'ultimo_numero' => 0, 'activo' => true,
            ]);
        }
    }

    /**
     * @param  array<int, array{0: float, 1: TipoImpuesto, 2: int}>  $lineas  [precio, impuesto, cantidad]
     * @return array{dte: Dte, json: array<string, mixed>}
     */
    private function generar(TipoDte $tipo, Cliente $cliente, array $lineas, array $extra = []): array
    {
        $borradores = app(DteBorradorService::class);
        $dte = $borradores->crearBorrador(array_merge([
            'tipo_dte' => $tipo,
            'cliente_id' => $cliente->id,
            'establecimiento_id' => $this->emisor['estab']->id,
            'punto_venta_id' => $this->emisor['pv']->id,
        ], $extra));
        foreach ($lineas as $i => [$precio, $impuesto, $cantidad]) {
            $producto = Producto::factory()->create(['nombre' => 'Producto '.($i + 1), 'precio_unitario' => $precio, 'tipo_impuesto' => $impuesto->value]);
            $borradores->agregarLineaDesdeProducto($dte, $producto, cantidad: $cantidad);
        }
        app(DteGeneracionService::class)->generar($dte->refresh());
        $dte = Dte::query()->findOrFail($dte->id);
        $this->assertNotNull($dte->json_generado_path, 'El documento debe generarse (esquema válido).');

        return ['dte' => $dte, 'json' => json_decode((string) Storage::disk('local')->get($dte->json_generado_path), true)];
    }

    /** @param  array<string, mixed>  $json */
    private function sumaItems(array $json, string $campo): float
    {
        return round(array_sum(array_column($json['cuerpoDocumento'], $campo)), 2);
    }

    /**
     * D1. Línea gravada de $11.30 y línea exenta de $10.00, con 10 % de descuento: el total
     * ($19.17) ya estaba bien, pero el JSON mandaba totalExenta 9.00 (los ítems suman 10.00)
     * y subTotal 18.17 contra montoTotalOperacion 19.17: el descuento del exento se restaba
     * dos veces.
     */
    public function test_factura_con_exento_y_descuento_global_cuadra_con_los_items(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create(['descuento_global_default' => 10, 'correo' => 'fe@cliente.example.com']);
        ['dte' => $dte, 'json' => $json] = $this->generar(TipoDte::Factura, $cliente, [
            [11.30, TipoImpuesto::Gravado, 1],
            [10.00, TipoImpuesto::Exento, 1],
        ]);
        $r = $json['resumen'];

        // El total a pagar no cambia.
        $this->assertEquals('19.17', $dte->total_pagar);
        $this->assertEquals(19.17, $r['totalPagar']);

        // 123-125: suma de los ítems.
        $this->assertEquals($this->sumaItems($json, 'ventaGravada'), $r['totalGravada']);
        $this->assertEquals($this->sumaItems($json, 'ventaExenta'), $r['totalExenta']);
        $this->assertEquals($this->sumaItems($json, 'ventaNoSuj'), $r['totalNoSuj']);
        $this->assertEquals(11.30, $r['totalGravada']);
        $this->assertEquals(10.0, $r['totalExenta']);
        $this->assertEquals(21.30, $r['subTotalVentas']);

        // El descuento global va aparte, una sola vez.
        $this->assertEquals(1.13, $r['descuGravada']);
        $this->assertEquals(1.0, $r['descuExenta']);
        $this->assertEquals(2.13, $r['totalDescu']);

        // 139 y 150: subTotal = 21.30 − 2.13 = 19.17 = montoTotalOperacion (sin tributos en FE).
        $this->assertEquals(19.17, $r['subTotal']);
        $this->assertEquals($r['subTotal'], $r['montoTotalOperacion']);
    }
}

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
 * De punta a punta: al generar un CCF, el JSON oficial lleva los ítems en el orden de la
 * posición guardada en cada producto, con numItem 1..n. Datos inventados; nada sale a la red.
 */
class DteGeneracionOrdenOcJsonTest extends TestCase
{
    use PreparaEmisorDte;
    use RefreshDatabase;

    public function test_el_json_del_ccf_sigue_la_posicion_de_cada_producto(): void
    {
        Storage::fake('local');
        $this->seedCatalogosDte();
        ['estab' => $estab, 'pv' => $pv] = $this->crearEmisorDte();
        Correlativo::create([
            'tipo_dte' => '03', 'establecimiento_id' => $estab->id, 'punto_venta_id' => $pv->id,
            'ambiente' => '00', 'ultimo_numero' => 0, 'activo' => true,
        ]);

        $borradores = app(DteBorradorService::class);
        $dte = $borradores->crearBorrador([
            'tipo_dte' => TipoDte::CreditoFiscal,
            'establecimiento_id' => $estab->id,
            'punto_venta_id' => $pv->id,
            'cliente_id' => Cliente::factory()->contribuyente()->create()->id,
        ]);

        // Se agregan revueltos: sin posición, la 2 y la 1.
        foreach ([['Alfajor de prueba', null], ['Cocada de prueba', 2], ['Turrón de prueba', 1]] as [$nombre, $posicion]) {
            $producto = Producto::factory()->create([
                'nombre' => $nombre, 'posicion_oc' => $posicion,
                'precio_unitario' => 1, 'tipo_impuesto' => TipoImpuesto::Gravado->value,
            ]);
            $borradores->agregarLineaDesdeProducto($dte, $producto, cantidad: 1);
        }

        app(DteGeneracionService::class)->generar($dte->refresh());
        $json = json_decode((string) Storage::disk('local')->get(Dte::query()->findOrFail($dte->id)->json_generado_path), true);

        $this->assertSame(
            [[1, 'Turrón de prueba'], [2, 'Cocada de prueba'], [3, 'Alfajor de prueba']],
            array_map(fn (array $item) => [$item['numItem'], $item['descripcion']], $json['cuerpoDocumento']),
        );
    }
}

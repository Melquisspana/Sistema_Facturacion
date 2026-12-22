<?php

namespace Tests\Feature\Dte;

use App\Enums\TipoDte;
use App\Enums\TipoImpuesto;
use App\Models\ActividadEconomica;
use App\Models\Cliente;
use App\Models\ClienteSucursal;
use App\Models\Correlativo;
use App\Models\Dte;
use App\Models\Pais;
use App\Models\Producto;
use App\Models\UnidadMedida;
use App\Services\Dte\DteBorradorService;
use App\Services\Dte\DteGeneracionService;
use App\Support\Ubicacion\UbicacionCoherenteFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\PreparaEmisorDte;
use Tests\TestCase;

/**
 * El JSON completo que se le manda a Hacienda por un documento con todos sus datos bien,
 * uno por tipo, comparado letra por letra con el guardado en tests/Fixtures/dte. Las
 * limpiezas de datos rechazables (dirección vacía, teléfono corto, código largo, etiqueta
 * corta, NIT con guiones) no pueden mover nada de estos documentos.
 *
 * Los archivos se guardaron con el código de antes de esas limpiezas. Si uno cambia porque
 * Hacienda pide otra cosa, se vuelve a guardar a mano y se revisa la diferencia.
 */
class JsonDeUnDocumentoNormalNoCambiaTest extends TestCase
{
    use PreparaEmisorDte;
    use RefreshDatabase;

    private const CODIGO_CCF = 'A0000000-0000-4000-8000-000000000003';

    private const CODIGO = 'A0000000-0000-4000-8000-000000000001';

    /** @return array<string, array{0: string}> */
    public static function documentos(): array
    {
        return [
            'factura 01' => ['01'],
            'crédito fiscal 03' => ['03'],
            'nota de crédito 05 v3' => ['05-v3'],
            'nota de crédito 05 v4' => ['05-v4'],
            'exportación 11' => ['11'],
        ];
    }

    #[DataProvider('documentos')]
    public function test_el_json_de_un_documento_normal_es_identico_al_guardado(string $caso): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-15 16:30:00', 'UTC')); // 10:30 en El Salvador
        $this->seedCatalogosDte();
        ['estab' => $estab, 'pv' => $pv] = $this->crearEmisorDte();
        foreach (['01', '03', '05', '11'] as $tipo) {
            Correlativo::create(['tipo_dte' => $tipo, 'establecimiento_id' => $estab->id, 'punto_venta_id' => $pv->id, 'ambiente' => '00', 'ultimo_numero' => 40, 'activo' => true]);
        }

        $dte = match ($caso) {
            '01' => $this->generar(TipoDte::Factura, $this->contribuyente(), codigo: self::CODIGO),
            '03' => $this->ccf(self::CODIGO),
            '05-v3' => $this->notaDeCredito(3),
            '05-v4' => $this->notaDeCredito(4),
            '11' => $this->generar(TipoDte::FacturaExportacion, $this->exterior(), [
                'tipo_item_expor' => 1, 'recinto_fiscal' => '01', 'tipo_regimen' => 'EX-1',
                'regimen' => '1000.000', 'cod_incoterms' => '09', 'flete' => 5, 'seguro' => 2,
            ], self::CODIGO),
        };

        $this->assertSame(
            str_replace("\r\n", "\n", trim((string) file_get_contents(base_path('tests/Fixtures/dte/normal-'.$caso.'.json')))),
            Storage::disk('local')->get($dte->json_generado_path),
        );
    }

    private function contribuyente(): Cliente
    {
        return Cliente::factory()->contribuyente()->create([
            'nombre' => 'Cliente de prueba, S.A. de C.V.', 'nombre_comercial' => 'Cliente de prueba',
            'num_documento' => '0614-010101-101-1', 'nrc' => '1234567',
            'actividad_economica_id' => ActividadEconomica::where('codigo', '10730')->value('id'),
            'direccion' => 'Calle de prueba 1', 'complemento_direccion' => 'Local 5',
            'telefono' => '2100-1111', 'correo' => 'cliente@example.com',
            'etiqueta_orden_compra' => 'Orden',
        ]);
    }

    private function exterior(): Cliente
    {
        return Cliente::factory()->exportacion()->create([
            'nombre' => 'Cliente del exterior de prueba', 'nombre_comercial' => 'Exterior de prueba',
            'num_documento' => 'P-123456', 'pais_id' => Pais::where('codigo', 'GT')->value('id'),
            'actividad_economica_id' => ActividadEconomica::where('codigo', '10730')->value('id'),
            'direccion' => 'Avenida de prueba 2', 'telefono' => '+502 2200-3333', 'correo' => 'exterior@example.com',
        ]);
    }

    private function ccf(string $codigo): Dte
    {
        $cliente = $this->contribuyente();
        $sala = ClienteSucursal::factory()->create([
            'cliente_id' => $cliente->id, 'nombre' => 'Sala de prueba Norte', 'direccion' => 'Kilómetro 5 de prueba',
            ...UbicacionCoherenteFactory::tercia(), 'telefono' => '2500-9999', 'correo' => 'sala@example.com',
        ]);

        return $this->generar(TipoDte::CreditoFiscal, $cliente, ['cliente_sucursal_id' => $sala->id, 'numero_orden_compra' => 'OC-000123'], $codigo);
    }

    private function notaDeCredito(int $version): Dte
    {
        $ccf = $this->aceptarCcf($this->ccf(self::CODIGO_CCF));
        config(['dte.json.versiones.05' => $version]);
        $nc = app(DteBorradorService::class)->crearNotaCredito($ccf);
        app(DteBorradorService::class)->acreditarLinea($nc, $ccf->lineas()->first(), cantidad: 4);

        return $this->cerrar($nc, self::CODIGO);
    }

    private function generar(TipoDte $tipo, Cliente $cliente, array $extra = [], string $codigo = self::CODIGO): Dte
    {
        $dte = app(DteBorradorService::class)->crearBorrador(array_merge([
            'tipo_dte' => $tipo, 'cliente_id' => $cliente->id,
            'establecimiento_id' => Correlativo::query()->value('establecimiento_id'),
            'punto_venta_id' => Correlativo::query()->value('punto_venta_id'),
        ], $extra));
        app(DteBorradorService::class)->agregarLineaDesdeProducto($dte, Producto::factory()->create([
            'nombre' => 'Producto de prueba', 'codigo' => 'DUL-1', 'codigo_barra' => '7400000000017', 'precio_unitario' => 10,
            'unidad_medida_id' => UnidadMedida::where('codigo', '59')->value('id'), 'tipo_impuesto' => TipoImpuesto::Gravado->value,
        ]), cantidad: 10);

        return $this->cerrar($dte, $codigo);
    }

    /** Con el código de generación fijo: es lo único del JSON que sale al azar. */
    private function cerrar(Dte $dte, string $codigo): Dte
    {
        $dte->update(['codigo_generacion' => $codigo]);
        app(DteGeneracionService::class)->generar($dte);

        return $dte->refresh();
    }
}

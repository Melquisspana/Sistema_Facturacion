<?php

namespace Tests\Feature\Dte;

use App\Enums\TipoDte;
use App\Models\Cliente;
use App\Models\Dte;
use App\Models\Establecimiento;
use App\Models\Producto;
use App\Models\PuntoVenta;
use App\Models\User;
use App\Services\Dte\DteBorradorService;
use App\Services\Dte\DteGeneracionService;
use Database\Seeders\DatosInicialesNegritaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\RepresentacionPdfDte;
use Tests\TestCase;

/**
 * Al generar un CCF se ordenan las líneas según la orden de compra (OrdenProductosOc, con
 * la posición guardada en cada producto) y se reasigna numero_linea/numItem 1..n en ese
 * orden; PDF y JSON quedan iguales y los totales no cambian. La reordenación es la que
 * ejecuta DteGeneracionService::generar() sobre el borrador antes de transicionar; se
 * prueba aquí de forma aislada porque el armado del JSON oficial exige catálogos MH
 * (catalogos_mh) que no se seedean en tests.
 */
class DteGeneracionOrdenOcTest extends TestCase
{
    use RefreshDatabase;
    use RepresentacionPdfDte;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['administrador', 'facturacion', 'jefatura', 'contabilidad'] as $rol) {
            Role::findOrCreate($rol, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(DatosInicialesNegritaSeeder::class);

        // Productos inventados, con su posición en la orden de compra guardada en el
        // producto (`posicion_oc`); el de posición vacía va al final.
        foreach (self::PRODUCTOS as $barra => [$nombre, , $posicion]) {
            Producto::factory()->create([
                'nombre' => $nombre, 'codigo_barra' => (string) $barra, 'posicion_oc' => $posicion, 'precio_unitario' => '1.00',
            ]);
        }
    }

    /** código de barra => [nombre, cantidad, posición], en el orden REVUELTO en que se agregan. */
    private const PRODUCTOS = [
        '2000000002170' => ['Merengue de prueba', 5, 17],
        '2000000002095' => ['Cocada de prueba', 10, 9],
        '2000000002019' => ['Turrón de prueba Ñandú', 3, 1],
        '2000000002187' => ['Mezcla de prueba', 2, null],
        '2000000002026' => ['Pastel de prueba', 4, 2],
    ];

    private const ORDEN_ESPERADO = [
        'Turrón de prueba Ñandú', // 1
        'Pastel de prueba',       // 2
        'Cocada de prueba',       // 9
        'Merengue de prueba',     // 17
        'Mezcla de prueba',       // sin posición → al final
    ];

    private function borrador(TipoDte $tipo = TipoDte::CreditoFiscal): Dte
    {
        $cliente = Cliente::factory()->contribuyente()->create();
        $estab = Establecimiento::where('codigo', 'M001')->firstOrFail();
        $pv = PuntoVenta::where('codigo', 'P001')->firstOrFail();

        return app(DteBorradorService::class)->crearBorrador([
            'tipo_dte' => $tipo,
            'cliente_id' => $cliente->id,
            'establecimiento_id' => $estab->id,
            'punto_venta_id' => $pv->id,
            'numero_orden_compra' => 'OC-ORDEN-1',
        ]);
    }

    private function add(Dte $dte, string $barra, int $cant): void
    {
        $p = Producto::where('codigo_barra', $barra)->firstOrFail();
        app(DteBorradorService::class)->establecerCantidadProducto($dte, $p, $cant);
    }

    /** CCF con productos agregados en orden REVUELTO (no OC). */
    private function ccfRevuelto(TipoDte $tipo = TipoDte::CreditoFiscal): Dte
    {
        $dte = $this->borrador($tipo);
        foreach (self::PRODUCTOS as $barra => [, $cantidad]) {
            $this->add($dte, (string) $barra, $cantidad);
        }

        return $dte->refresh();
    }

    public function test_reordena_lineas_en_orden_oc(): void
    {
        $dte = $this->ccfRevuelto();

        app(DteGeneracionService::class)->reordenarLineasSegunOc($dte);
        $dte->refresh()->load('lineas');

        $this->assertSame(self::ORDEN_ESPERADO, $dte->lineas->pluck('descripcion')->all());
    }

    public function test_numero_linea_numitem_queda_secuencial_1_a_n(): void
    {
        $dte = $this->ccfRevuelto();

        app(DteGeneracionService::class)->reordenarLineasSegunOc($dte);
        $dte->refresh()->load('lineas');

        // numero_linea es la fuente de numItem en el JSON y del orden en el PDF.
        $this->assertSame(range(1, 5), $dte->lineas->pluck('numero_linea')->map(fn ($n) => (int) $n)->all());
    }

    public function test_impresion_pdf_lista_productos_en_orden_oc(): void
    {
        $dte = $this->ccfRevuelto();
        app(DteGeneracionService::class)->reordenarLineasSegunOc($dte);

        $dte->refresh();
        $this->assertImprimeElPdf($dte, User::factory()->create()->assignRole('facturacion'));

        // El orden de las líneas se comprueba sobre la representación real.
        $html = $this->htmlDelPdf($dte);
        $desde = 0;
        foreach (self::ORDEN_ESPERADO as $texto) {
            $posicion = strpos($html, $texto, $desde);
            $this->assertNotFalse($posicion, "«{$texto}» no aparece después de la línea anterior: el orden de la OC no se respetó.");
            $desde = $posicion + strlen($texto);
        }
    }

    public function test_los_totales_no_cambian_al_reordenar(): void
    {
        $dte = $this->ccfRevuelto();
        $antes = [
            'gravado' => $dte->total_gravado,
            'descuento' => $dte->total_descuento,
            'iva' => $dte->iva,
            'iva_retenido' => $dte->iva_retenido,
            'total' => $dte->total_pagar,
        ];

        app(DteGeneracionService::class)->reordenarLineasSegunOc($dte);
        $dte->refresh();

        $this->assertSame($antes['gravado'], $dte->total_gravado);
        $this->assertSame($antes['descuento'], $dte->total_descuento);
        $this->assertSame($antes['iva'], $dte->iva);
        $this->assertSame($antes['iva_retenido'], $dte->iva_retenido);
        $this->assertSame($antes['total'], $dte->total_pagar);
    }

    public function test_no_reordena_documentos_que_no_son_ccf(): void
    {
        // Una factura (01) conserva el orden de inserción (la OC solo aplica al CCF).
        $dte = $this->ccfRevuelto(TipoDte::Factura);
        $ordenInsercion = $dte->lineas->sortBy('numero_linea')->pluck('descripcion')->values()->all();

        app(DteGeneracionService::class)->reordenarLineasSegunOc($dte);
        $dte->refresh()->load('lineas');

        $this->assertSame($ordenInsercion, $dte->lineas->pluck('descripcion')->all());
        $this->assertNotSame(self::ORDEN_ESPERADO, $dte->lineas->pluck('descripcion')->all());
    }

    public function test_el_numitem_sigue_el_numero_de_la_ficha_aunque_otro_producto_se_llame_igual(): void
    {
        $dte = $this->ccfRevuelto();
        // Sin código de barras y con el nombre de otro (que tiene el 9): manda su 18.
        $homonimo = Producto::factory()->create(['nombre' => 'Cocada de prueba', 'codigo_barra' => null, 'posicion_oc' => 18, 'precio_unitario' => '1.00']);
        app(DteBorradorService::class)->establecerCantidadProducto($dte, $homonimo, 1);

        app(DteGeneracionService::class)->reordenarLineasSegunOc($dte->refresh());
        $dte->refresh()->load('lineas');

        $this->assertSame(
            ['2000000002019', '2000000002026', '2000000002095', '2000000002170', null, '2000000002187'],
            $dte->lineas->pluck('codigo_barra')->all(),
        );
        $this->assertSame(range(1, 6), $dte->lineas->pluck('numero_linea')->map(fn ($n) => (int) $n)->all());
    }

    public function test_sin_ninguna_posicion_el_ccf_sale_por_nombre_con_numitem_1_a_n(): void
    {
        $dte = $this->ccfRevuelto();
        Producto::all()->each->update(['posicion_oc' => null]);

        app(DteGeneracionService::class)->reordenarLineasSegunOc($dte);
        $dte->refresh()->load('lineas');

        $this->assertSame(
            ['Cocada de prueba', 'Merengue de prueba', 'Mezcla de prueba', 'Pastel de prueba', 'Turrón de prueba Ñandú'],
            $dte->lineas->pluck('descripcion')->all(),
        );
        $this->assertSame(range(1, 5), $dte->lineas->pluck('numero_linea')->map(fn ($n) => (int) $n)->all());
    }
}

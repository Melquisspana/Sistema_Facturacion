<?php

namespace Tests\Feature\Dte;

use App\Enums\TipoDte;
use App\Models\Cliente;
use App\Models\Correlativo;
use App\Models\Dte;
use App\Models\Empresa;
use App\Models\Establecimiento;
use App\Models\Exportacion;
use App\Models\ExportacionCliente;
use App\Models\Producto;
use App\Models\PuntoVenta;
use App\Models\User;
use App\Services\Dte\DteBorradorService;
use App\Services\Exportaciones\CrearFexDesdeExportacionService;
use Database\Seeders\CatalogosMhSeeder;
use Database\Seeders\CatalogosMhTablaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Editor de borrador FEX: origen desde la Lista de Empaque, etiquetas Cajas /
 * Precio por caja, y edición de líneas libres (sin producto de catálogo).
 * No cambia el editor de CCF/NC/Factura.
 */
class DteExportacionEditorLineaLibreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogosMhSeeder::class);
        $this->seed(CatalogosMhTablaSeeder::class);
        foreach (['administrador', 'facturacion', 'jefatura'] as $rol) {
            Role::findOrCreate($rol, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function usuario(): User
    {
        return User::factory()->create()->assignRole('facturacion');
    }

    private function fexDesdeLista(): Dte
    {
        $empresa = Empresa::create(['razon_social' => 'Dulces La Negrita', 'ambiente' => '00', 'activo' => true]);
        $estab = Establecimiento::create(['empresa_id' => $empresa->id, 'codigo' => 'M001', 'nombre' => 'Casa Matriz', 'activo' => true]);
        $pv = PuntoVenta::create(['establecimiento_id' => $estab->id, 'codigo' => 'P001', 'nombre' => 'Caja 1', 'activo' => true]);
        Correlativo::create(['tipo_dte' => '11', 'establecimiento_id' => $estab->id, 'punto_venta_id' => $pv->id, 'ambiente' => '00', 'ultimo_numero' => 0, 'activo' => true]);

        $clienteDte = Cliente::factory()->exportacion()->create();
        $clienteExpo = ExportacionCliente::create(['nombre' => 'IMPORTADOR NORTE LLC', 'cliente_id' => $clienteDte->id, 'activo' => true]);
        $lista = Exportacion::create([
            'exportacion_cliente_id' => $clienteExpo->id,
            'cliente_nombre' => $clienteExpo->nombre,
            'exportador_nombre' => 'Dulces La Negrita',
            'fecha' => '2026-07-17',
            'estado' => 'aprobada',
        ]);
        $lista->items()->create([
            'nombre_es' => 'Producto de ejemplo 85 g', 'nombre_en' => 'Example product 85 g',
            'unidad' => 'Bolsa', 'unidades_por_caja' => 144, 'cantidad_cajas' => 10, 'precio_caja' => 18.00,
            'gramos_por_unidad' => 85, 'onzas_por_unidad' => 3.00,
            'peso_neto_caja_kg' => 12, 'peso_bruto_caja_kg' => 13, 'peso_neto_caja_lb' => 26, 'peso_bruto_caja_lb' => 28,
        ]);

        return app(CrearFexDesdeExportacionService::class)->crear($lista);
    }

    public function test_editor_fex_muestra_origen_lista_de_empaque(): void
    {
        $dte = $this->fexDesdeLista();

        $this->actingAs($this->usuario())
            ->get(route('facturacion.edit', $dte))
            ->assertOk()
            ->assertSee('Lista de Empaque')
            ->assertSee(route('facturacion.listas.show', $dte->exportacionOrigen), false);
    }

    public function test_editor_fex_muestra_etiqueta_cajas_y_precio_por_caja(): void
    {
        $dte = $this->fexDesdeLista();

        $this->actingAs($this->usuario())
            ->get(route('facturacion.edit', $dte))
            ->assertOk()
            ->assertSee('Cajas')
            ->assertSee('Precio por caja')
            ->assertSee('/ caja', false);
    }

    public function test_editor_fex_permite_agregar_linea_libre(): void
    {
        $dte = $this->fexDesdeLista();

        $this->actingAs($this->usuario())
            ->post(route('facturacion.lineas-libres.store', $dte), [
                'descripcion' => 'Producto de ejemplo 2',
                'unidad_codigo' => '99',
                'cantidad' => 5,
                'precio_unitario' => 20,
            ])
            ->assertRedirect();

        $this->assertSame(2, $dte->lineas()->count());
        $this->assertDatabaseHas('dte_lineas', ['dte_id' => $dte->id, 'descripcion' => 'Producto de ejemplo 2', 'producto_id' => null]);
    }

    public function test_editor_fex_permite_editar_descripcion_y_precio_de_linea_libre(): void
    {
        $dte = $this->fexDesdeLista();
        $linea = $dte->lineas->first();

        $this->actingAs($this->usuario())
            ->patch(route('facturacion.lineas.update', [$dte, $linea]), [
                'descripcion' => 'Producto de ejemplo 85 g (corregido)',
                'precio_unitario' => 19.50,
                'cantidad' => 10,
            ])
            ->assertRedirect();

        $linea->refresh();
        $this->assertSame('Producto de ejemplo 85 g (corregido)', $linea->descripcion);
        $this->assertSame('19.500000', $linea->precio_unitario);
    }

    /**
     * Un número con notación científica («1e3», «1E5000») es un monto mal escrito: se rechaza
     * en ese campo y no se guarda nada. Antes las cuentas exactas (BCMath) daban error 500.
     *
     * @return array<string, array{string, string}>
     */
    public static function valoresConExponente(): array
    {
        return [
            'cantidad, exponente chico' => ['cantidad', '1e3'],
            'cantidad, exponente enorme' => ['cantidad', '1E5000'],
            'precio, exponente chico' => ['precio_unitario', '1e3'],
            'precio, exponente negativo enorme' => ['precio_unitario', '1e-5000'],
            'precio, exponente enorme' => ['precio_unitario', '1E5000'],
        ];
    }

    #[DataProvider('valoresConExponente')]
    public function test_linea_libre_con_exponente_se_rechaza_sin_guardar_nada(string $campo, string $valor): void
    {
        $dte = $this->fexDesdeLista();
        $datos = ['descripcion' => 'Dulce de prueba', 'unidad_codigo' => '99', 'cantidad' => 5, 'precio_unitario' => 20];
        $datos[$campo] = $valor;

        $this->actingAs($this->usuario())
            ->from(route('facturacion.edit', $dte))
            ->post(route('facturacion.lineas-libres.store', $dte), $datos)
            ->assertRedirect(route('facturacion.edit', $dte))
            ->assertSessionHasErrors($campo);

        $this->assertSame(1, $dte->lineas()->count());
    }

    /** @return array<string, array{string, string}> */
    public static function preciosConExponenteAlEditar(): array
    {
        return [
            'precio, exponente chico' => ['precio_unitario', '1e3'],
            'precio, exponente con signo' => ['precio_unitario', '1.5E+3'],
            'descuento, exponente chico' => ['descuento_monto', '1e1'],
        ];
    }

    #[DataProvider('preciosConExponenteAlEditar')]
    public function test_editar_linea_libre_con_exponente_se_rechaza_sin_cambiarla(string $campo, string $valor): void
    {
        $dte = $this->fexDesdeLista();
        $linea = $dte->lineas->first();
        $antes = $linea->only(['precio_unitario', 'descuento_monto']);

        $this->actingAs($this->usuario())
            ->from(route('facturacion.edit', $dte))
            ->patch(route('facturacion.lineas.update', [$dte, $linea]), [$campo => $valor, 'cantidad' => 10])
            ->assertRedirect(route('facturacion.edit', $dte))
            ->assertSessionHasErrors($campo);

        $this->assertSame($antes, $linea->refresh()->only(['precio_unitario', 'descuento_monto']));
    }

    public function test_editar_linea_libre_con_un_precio_normal_sigue_entrando(): void
    {
        $dte = $this->fexDesdeLista();
        $linea = $dte->lineas->first();

        $this->actingAs($this->usuario())
            ->patch(route('facturacion.lineas.update', [$dte, $linea]), ['precio_unitario' => '18.75', 'cantidad' => 10])
            ->assertSessionHasNoErrors();

        $this->assertSame('18.750000', $linea->refresh()->precio_unitario);
    }

    public function test_editar_linea_libre_no_modifica_la_lista_de_empaque(): void
    {
        $dte = $this->fexDesdeLista();
        $linea = $dte->lineas->first();
        $item = $dte->exportacionOrigen->items->first();

        app(DteBorradorService::class)->actualizarLinea($linea, ['descripcion' => 'Cambiado solo en la FEX', 'precio_unitario' => 99, 'cantidad' => (int) $linea->cantidad]);

        $item->refresh();
        $this->assertSame('Producto de ejemplo 85 g', $item->nombre_es);
        $this->assertEquals(18.00, (float) $item->precio_caja);
    }

    // ---------- Regresión: CCF no cambia ----------

    public function test_ccf_no_muestra_etiquetas_ni_formulario_de_linea_libre(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create();
        $empresa = Empresa::create(['razon_social' => 'Dulces La Negrita', 'ambiente' => '00', 'activo' => true]);
        $estab = Establecimiento::create(['empresa_id' => $empresa->id, 'codigo' => 'M001', 'nombre' => 'Casa Matriz', 'activo' => true]);
        $pv = PuntoVenta::create(['establecimiento_id' => $estab->id, 'codigo' => 'P001', 'nombre' => 'Caja 1', 'activo' => true]);
        Correlativo::create(['tipo_dte' => '03', 'establecimiento_id' => $estab->id, 'punto_venta_id' => $pv->id, 'ambiente' => '00', 'ultimo_numero' => 0, 'activo' => true]);

        $dte = app(DteBorradorService::class)->crearBorrador([
            'tipo_dte' => TipoDte::CreditoFiscal,
            'cliente_id' => $cliente->id,
            'establecimiento_id' => $estab->id,
            'punto_venta_id' => $pv->id,
        ]);
        $producto = Producto::factory()->create(['precio_unitario' => 10]);
        app(DteBorradorService::class)->agregarLineaDesdeProducto($dte, $producto, cantidad: 2);

        $this->actingAs($this->usuario())
            ->get(route('facturacion.edit', $dte))
            ->assertOk()
            ->assertDontSee('Agregar línea libre')
            ->assertDontSee('Precio por caja')
            ->assertDontSee('Lista de Empaque');
    }
}

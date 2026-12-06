<?php

namespace Tests\Feature\Clientes;

use App\Enums\TipoCliente;
use App\Enums\TipoDte;
use App\Models\ActividadEconomica;
use App\Models\Cliente;
use App\Models\Correlativo;
use App\Models\Dte;
use App\Models\DteEnvio;
use App\Models\Empresa;
use App\Models\Establecimiento;
use App\Models\Exportacion;
use App\Models\ExportacionCliente;
use App\Models\Pais;
use App\Models\PuntoVenta;
use App\Models\User;
use App\Services\Dte\DteBorradorService;
use App\Services\Dte\PreflightEmisionProduccionExportacion;
use App\Services\Exportaciones\CrearFexDesdeExportacionService;
use Database\Seeders\ActividadEconomicaSeeder;
use Database\Seeders\CatalogosMhSeeder;
use Database\Seeders\CatalogosMhTablaSeeder;
use Database\Seeders\PaisSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Creación de 4 Clientes DTE de exportación (CLIENTE ALFA, CLIENTE BETA, CLIENTE
 * GAMA y DISTRIBUIDORA DELTA) y el bloqueo por documento provisional de CLIENTE
 * BETA. Usa datos de ejemplo con la misma forma que los de un cliente de
 * exportación (ceros iniciales, guion, documento provisional), en la BD aislada
 * de tests y sin tocar la BD real.
 */
class ClienteExportacionDocumentoProvisionalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PaisSeeder::class);
        $this->seed(ActividadEconomicaSeeder::class);
        $this->seed(CatalogosMhSeeder::class);
        $this->seed(CatalogosMhTablaSeeder::class);
        foreach (['administrador', 'facturacion'] as $rol) {
            Role::findOrCreate($rol, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function usuario(): User
    {
        return User::factory()->create()->assignRole('administrador');
    }

    /** @return array{pais_id: int, actividad_id: int} */
    private function catalogos(): array
    {
        return [
            'pais_id' => Pais::where('codigo', 'US')->value('id'),
            'actividad_id' => ActividadEconomica::where('codigo', '46900')->value('id'),
        ];
    }

    /** @param array<string, mixed> $override */
    private function crearCliente(array $override = []): Cliente
    {
        ['pais_id' => $paisId, 'actividad_id' => $actividadId] = $this->catalogos();

        return Cliente::create(array_merge([
            'tipo_cliente' => TipoCliente::Exportacion->value,
            'tipo_persona' => 'juridica',
            'tipo_documento' => '37',
            'nombre' => 'Cliente de prueba',
            'nombre_comercial' => 'Cliente de prueba',
            'pais_id' => $paisId,
            'actividad_economica_id' => $actividadId,
            'direccion' => 'Dirección de prueba',
            'activo' => true,
        ], $override));
    }

    // ---------- 1-3: documentos exactos como texto ----------

    public function test_crea_los_cuatro_clientes_sin_convertir_documentos_a_numeros(): void
    {
        $clienteAlfa = $this->crearCliente(['nombre' => 'IMPORTADOR NORTE LLC', 'num_documento' => '55524680']);
        $clienteBeta = $this->crearCliente(['nombre' => 'IMPORTADOR ESTE INC.', 'num_documento' => '00000000000000']);
        $clienteGama = $this->crearCliente(['nombre' => 'PROVEEDOR ALFA INC.', 'num_documento' => '06145555552027']);
        $distribuidoraDelta = $this->crearCliente(['nombre' => 'Distribuidora Ejemplo Inc.', 'num_documento' => '00000001-8']);

        $this->assertSame('55524680', $clienteAlfa->fresh()->num_documento);
        $this->assertSame('00000000000000', $clienteBeta->fresh()->num_documento);
        $this->assertSame('06145555552027', $clienteGama->fresh()->num_documento);
        $this->assertSame('00000001-8', $distribuidoraDelta->fresh()->num_documento);
        $this->assertIsString($clienteBeta->fresh()->num_documento);
    }

    public function test_preserva_cero_inicial_de_cliente_gama(): void
    {
        $clienteGama = $this->crearCliente(['nombre' => 'PROVEEDOR ALFA INC.', 'num_documento' => '06145555552027']);

        $this->assertSame('06145555552027', $clienteGama->fresh()->num_documento);
        $this->assertStringStartsWith('0', $clienteGama->fresh()->num_documento);
        $this->assertSame(14, strlen($clienteGama->fresh()->num_documento));
    }

    public function test_preserva_cero_inicial_y_guion_de_distribuidora_delta(): void
    {
        $distribuidoraDelta = $this->crearCliente(['nombre' => 'Distribuidora Ejemplo Inc.', 'num_documento' => '00000001-8']);

        $this->assertSame('00000001-8', $distribuidoraDelta->fresh()->num_documento);
        $this->assertStringStartsWith('0', $distribuidoraDelta->fresh()->num_documento);
        $this->assertStringContainsString('-', $distribuidoraDelta->fresh()->num_documento);
    }

    // ---------- 4-5: documento provisional ----------

    public function test_cliente_beta_queda_con_documento_provisional_exacto(): void
    {
        $clienteBeta = $this->crearCliente(['nombre' => 'IMPORTADOR ESTE INC.', 'num_documento' => Cliente::DOCUMENTO_PROVISIONAL]);

        $this->assertSame('00000000000000', $clienteBeta->num_documento);
        $this->assertSame(Cliente::DOCUMENTO_PROVISIONAL, $clienteBeta->num_documento);
    }

    public function test_tiene_documento_provisional_detecta_solo_cliente_beta(): void
    {
        $clienteAlfa = $this->crearCliente(['nombre' => 'IMPORTADOR NORTE LLC', 'num_documento' => '55524680']);
        $clienteBeta = $this->crearCliente(['nombre' => 'IMPORTADOR ESTE INC.', 'num_documento' => '00000000000000']);
        $clienteGama = $this->crearCliente(['nombre' => 'PROVEEDOR ALFA INC.', 'num_documento' => '06145555552027']);
        $distribuidoraDelta = $this->crearCliente(['nombre' => 'Distribuidora Ejemplo Inc.', 'num_documento' => '00000001-8']);
        // Un contribuyente nacional con NIT casualmente todo ceros no debe marcarse
        // (el chequeo exige tipo_cliente = exportación, no solo el valor).
        $contribuyenteCeros = Cliente::factory()->contribuyente()->create(['num_documento' => '00000000000000']);

        $this->assertFalse($clienteAlfa->tieneDocumentoProvisional());
        $this->assertTrue($clienteBeta->tieneDocumentoProvisional());
        $this->assertFalse($clienteGama->tieneDocumentoProvisional());
        $this->assertFalse($distribuidoraDelta->tieneDocumentoProvisional());
        $this->assertFalse($contribuyenteCeros->tieneDocumentoProvisional());
    }

    // ---------- 6-7: bloqueo de creación FEX y preflight ----------

    public function test_crear_fex_para_cliente_beta_queda_bloqueado(): void
    {
        $clienteBeta = $this->crearCliente(['nombre' => 'IMPORTADOR ESTE INC.', 'num_documento' => '00000000000000']);
        $expo = ExportacionCliente::create(['nombre' => 'IMPORTADOR ESTE INC.', 'cliente_id' => $clienteBeta->id, 'activo' => true]);
        $lista = Exportacion::create([
            'exportacion_cliente_id' => $expo->id, 'cliente_nombre' => $expo->nombre,
            'exportador_nombre' => 'Dulces La Negrita', 'fecha' => '2026-07-17', 'estado' => 'aprobada',
        ]);
        $lista->items()->create([
            'nombre_es' => 'Producto de ejemplo 85 g', 'nombre_en' => 'Example product 85 g', 'unidad' => 'Bolsa',
            'unidades_por_caja' => 144, 'cantidad_cajas' => 10, 'precio_caja' => 18.00,
            'gramos_por_unidad' => 85, 'onzas_por_unidad' => 3.00,
            'peso_neto_caja_kg' => 12, 'peso_bruto_caja_kg' => 13, 'peso_neto_caja_lb' => 26, 'peso_bruto_caja_lb' => 28,
        ]);

        $this->expectException(ValidationException::class);
        app(CrearFexDesdeExportacionService::class)->crear($lista);
    }

    public function test_preflight_fex_para_cliente_beta_queda_bloqueado(): void
    {
        $empresa = Empresa::create(['razon_social' => 'Dulces La Negrita', 'ambiente' => '00', 'activo' => true]);
        $estab = Establecimiento::create(['empresa_id' => $empresa->id, 'codigo' => 'M001', 'nombre' => 'Casa Matriz', 'activo' => true]);
        $pv = PuntoVenta::create(['establecimiento_id' => $estab->id, 'codigo' => 'P001', 'nombre' => 'Caja 1', 'activo' => true]);
        $clienteBeta = $this->crearCliente(['nombre' => 'IMPORTADOR ESTE INC.', 'num_documento' => '00000000000000']);

        $dte = app(DteBorradorService::class)->crearBorrador([
            'tipo_dte' => TipoDte::FacturaExportacion,
            'cliente_id' => $clienteBeta->id,
            'establecimiento_id' => $estab->id,
            'punto_venta_id' => $pv->id,
            'tipo_item_expor' => 1, 'recinto_fiscal' => '01', 'tipo_regimen' => 'EX-1', 'regimen' => '1000.000', 'cod_incoterms' => '09',
        ]);

        $resultado = app(PreflightEmisionProduccionExportacion::class)->evaluar($dte);

        $this->assertFalse($resultado['puede']);
        $this->assertContains('Cliente sin documento provisional', $resultado['faltantes']);
    }

    // ---------- 8: corregir el documento elimina el bloqueo ----------

    public function test_corregir_documento_provisional_elimina_el_bloqueo(): void
    {
        $empresa = Empresa::create(['razon_social' => 'Dulces La Negrita', 'ambiente' => '00', 'activo' => true]);
        $estab = Establecimiento::create(['empresa_id' => $empresa->id, 'codigo' => 'M001', 'nombre' => 'Casa Matriz', 'activo' => true]);
        $pv = PuntoVenta::create(['establecimiento_id' => $estab->id, 'codigo' => 'P001', 'nombre' => 'Caja 1', 'activo' => true]);
        Correlativo::create(['tipo_dte' => '11', 'establecimiento_id' => $estab->id, 'punto_venta_id' => $pv->id, 'ambiente' => '00', 'ultimo_numero' => 0, 'activo' => true]);

        $clienteBeta = $this->crearCliente(['nombre' => 'IMPORTADOR ESTE INC.', 'num_documento' => '00000000000000']);
        $expo = ExportacionCliente::create(['nombre' => 'IMPORTADOR ESTE INC.', 'cliente_id' => $clienteBeta->id, 'activo' => true]);
        $lista = Exportacion::create([
            'exportacion_cliente_id' => $expo->id, 'cliente_nombre' => $expo->nombre,
            'exportador_nombre' => 'Dulces La Negrita', 'fecha' => '2026-07-17', 'estado' => 'aprobada',
        ]);
        $lista->items()->create([
            'nombre_es' => 'Producto de ejemplo 85 g', 'nombre_en' => 'Example product 85 g', 'unidad' => 'Bolsa',
            'unidades_por_caja' => 144, 'cantidad_cajas' => 10, 'precio_caja' => 18.00,
            'gramos_por_unidad' => 85, 'onzas_por_unidad' => 3.00,
            'peso_neto_caja_kg' => 12, 'peso_bruto_caja_kg' => 13, 'peso_neto_caja_lb' => 26, 'peso_bruto_caja_lb' => 28,
        ]);

        $clienteBeta->update(['num_documento' => '99887766']);

        $this->assertFalse($clienteBeta->fresh()->tieneDocumentoProvisional());
        $dte = app(CrearFexDesdeExportacionService::class)->crear($lista->fresh());
        $this->assertNotNull($dte->id);
    }

    // ---------- 9-11: validación de cliente para los otros tres ----------

    public function test_cliente_alfa_pasa_la_validacion_de_cliente(): void
    {
        $this->validaClienteHttp('IMPORTADOR NORTE LLC', '55524680', 'cliente.exportacion1@ejemplo.test', '100 Main St. Springfield, MD 20000 EEUU');
    }

    public function test_cliente_gama_pasa_la_validacion_de_cliente(): void
    {
        $this->validaClienteHttp('PROVEEDOR ALFA INC.', '06145555552027', 'facturacion@proveedor-ejemplo.test', '2100 Sample Ave. Springfield, CA 90000');
    }

    public function test_distribuidora_delta_pasa_la_validacion_de_cliente(): void
    {
        $this->validaClienteHttp('Distribuidora Ejemplo Inc.', '00000001-8', 'importador2@ejemplo.test', '500 - C Test Rd, Springfield MD 20000');
    }

    private function validaClienteHttp(string $nombre, string $numDocumento, string $correo, string $direccion): void
    {
        ['pais_id' => $paisId, 'actividad_id' => $actividadId] = $this->catalogos();

        $this->actingAs($this->usuario())
            ->post(route('clientes.store'), [
                'tipo_cliente' => 'exportacion',
                'tipo_persona' => 'juridica',
                'tipo_documento' => '37',
                'num_documento' => $numDocumento,
                'nombre' => $nombre,
                'nombre_comercial' => $nombre,
                'pais_id' => $paisId,
                'actividad_economica_id' => $actividadId,
                'direccion' => $direccion,
                'correo' => $correo,
                'activo' => '1',
            ])
            ->assertSessionDoesntHaveErrors();

        $this->assertDatabaseHas('clientes', ['nombre' => $nombre, 'num_documento' => $numDocumento]);
    }

    // ---------- 12: los cuatro vinculados ----------

    public function test_los_cuatro_quedan_vinculados_correctamente(): void
    {
        $clienteAlfa = $this->crearCliente(['nombre' => 'IMPORTADOR NORTE LLC', 'num_documento' => '55524680']);
        $clienteBeta = $this->crearCliente(['nombre' => 'IMPORTADOR ESTE INC.', 'num_documento' => '00000000000000']);
        $clienteGama = $this->crearCliente(['nombre' => 'PROVEEDOR ALFA INC.', 'num_documento' => '06145555552027']);
        $distribuidoraDelta = $this->crearCliente(['nombre' => 'Distribuidora Ejemplo Inc.', 'num_documento' => '00000001-8']);

        $expoClienteAlfa = ExportacionCliente::create(['nombre' => 'IMPORTADOR NORTE LLC', 'activo' => true]);
        $expoClienteBeta = ExportacionCliente::create(['nombre' => 'IMPORTADOR ESTE INC.', 'activo' => true]);
        $expoClienteGama = ExportacionCliente::create(['nombre' => 'PROVEEDOR ALFA INC', 'activo' => true]);
        $expoDistribuidoraDelta = ExportacionCliente::create(['nombre' => 'Distribuidora Ejemplo Inc.', 'activo' => true]);

        $expoClienteAlfa->update(['cliente_id' => $clienteAlfa->id]);
        $expoClienteBeta->update(['cliente_id' => $clienteBeta->id]);
        $expoClienteGama->update(['cliente_id' => $clienteGama->id]);
        $expoDistribuidoraDelta->update(['cliente_id' => $distribuidoraDelta->id]);

        $this->assertTrue($expoClienteAlfa->fresh()->cliente->is($clienteAlfa));
        $this->assertTrue($expoClienteBeta->fresh()->cliente->is($clienteBeta));
        $this->assertTrue($expoClienteGama->fresh()->cliente->is($clienteGama));
        $this->assertTrue($expoDistribuidoraDelta->fresh()->cliente->is($distribuidoraDelta));
    }

    // ---------- 13: sin duplicados (unicidad por documento+tipo) ----------

    public function test_no_permite_crear_cliente_duplicado_por_documento(): void
    {
        $this->crearCliente(['nombre' => 'PROVEEDOR ALFA INC.', 'num_documento' => '06145555552027']);

        $this->actingAs($this->usuario())
            ->post(route('clientes.store'), [
                'tipo_cliente' => 'exportacion',
                'tipo_persona' => 'juridica',
                'tipo_documento' => '37',
                'num_documento' => '06145555552027',
                'nombre' => 'PROVEEDOR ALFA INC. (duplicado)',
                'pais_id' => $this->catalogos()['pais_id'],
                'actividad_economica_id' => $this->catalogos()['actividad_id'],
                'direccion' => 'Otra dirección',
                'activo' => '1',
            ])
            ->assertSessionHasErrors('num_documento');

        $this->assertSame(1, Cliente::where('num_documento', '06145555552027')->count());
    }

    // ---------- 14-16: cero DTE / correlativos / firma / correo ----------

    public function test_crear_los_clientes_no_toca_dte_correlativos_ni_correo(): void
    {
        $antesDtes = Dte::count();
        $antesCorrelativos = Correlativo::count();
        $antesEnvios = DteEnvio::count();

        $this->crearCliente(['nombre' => 'IMPORTADOR NORTE LLC', 'num_documento' => '55524680']);
        $this->crearCliente(['nombre' => 'IMPORTADOR ESTE INC.', 'num_documento' => '00000000000000']);
        $this->crearCliente(['nombre' => 'PROVEEDOR ALFA INC.', 'num_documento' => '06145555552027']);
        $this->crearCliente(['nombre' => 'Distribuidora Ejemplo Inc.', 'num_documento' => '00000001-8']);

        $this->assertSame($antesDtes, Dte::count());
        $this->assertSame($antesCorrelativos, Correlativo::count());
        $this->assertSame($antesEnvios, DteEnvio::count());
    }
}

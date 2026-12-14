<?php

namespace Tests\Feature\Importacion;

use App\Enums\TipoDte;
use App\Models\Cliente;
use App\Models\ClienteSucursal;
use App\Models\Empresa;
use App\Models\Establecimiento;
use App\Models\Municipio;
use App\Models\Producto;
use App\Models\ProductoPrecioCliente;
use App\Models\PuntoVenta;
use App\Models\User;
use App\Services\Dte\DteBorradorService;
use App\Services\Importacion\ExportadorDatos;
use App\Services\Importacion\ImportadorProductosPrecios;
use App\Services\Importacion\ImportadorSalas;
use App\Services\Importacion\ResultadoImportacion;
use App\Support\Ubicacion\CoherenciaUbicacion;
use Database\Seeders\CatalogosMhSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ImportacionTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $temporales = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['administrador', 'facturacion', 'jefatura', 'contabilidad'] as $rol) {
            Role::findOrCreate($rol, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(CatalogosMhSeeder::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->temporales as $ruta) {
            @unlink($ruta);
        }
        parent::tearDown();
    }

    private function usuario(string $rol): User
    {
        return User::factory()->create()->assignRole($rol);
    }

    private function calleja(): Cliente
    {
        return Cliente::factory()->contribuyente()->create(['nombre' => 'Calleja, S.A. de C.V.']);
    }

    private function csv(string $contenido): string
    {
        $ruta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'imp_'.uniqid().'.csv';
        file_put_contents($ruta, $contenido);
        $this->temporales[] = $ruta;

        return $ruta;
    }

    private function csvSalas(): string
    {
        return $this->csv(<<<'CSV'
        No.,Nombre comercial,Dirección,Distrito,Municipio,Departamento
        1,Sala de ejemplo Norte,Calle de ejemplo 1,Centro,San Salvador,San Salvador
        2,Sala de ejemplo Sur,Avenida de ejemplo 2,Norte,Soyapango,San Salvador
        CSV);
    }

    private function csvPrecios(): string
    {
        return $this->csv(<<<'CSV'
        Código interno,Código de barra,Descripción de producto,Factor de empaque,Fecha de inicio,Costo nuevo / unidad libra / precio
        EJ-0001,2000000001001,Producto de ejemplo 1,BOLSA,2026-01-01,1.1000
        EJ-0002,2000000001002,Producto de ejemplo 2,BOLSA,,1.2000
        999,888,SIN PRECIO,BOLSA,,
        CSV);
    }

    private function csvSalasConTitulo(): string
    {
        return $this->csv(<<<'CSV'
        LISTADO DE SALAS CON SU RESPECTIVA DIRECCION,,,,,
        No.,NOMBRE COMERCIAL,DIRECCIÓN,DISTRITO,MUNICIPIO,DEPARTAMENTO
        1,Sala de ejemplo Norte,"Calle de ejemplo 1, local 2",Centro,San Salvador,San Salvador
        2,Sala de ejemplo Sur,Avenida de ejemplo 2,Norte,Soyapango,San Salvador
        CSV);
    }

    // --- Salas ---

    public function test_importar_salas_crea_sucursales(): void
    {
        $calleja = $this->calleja();

        $resultado = app(ImportadorSalas::class)->importar($calleja, $this->csvSalas());

        $this->assertSame(2, $resultado->leidas);
        $this->assertSame(2, $resultado->creadas);
        $this->assertCount(2, $calleja->refresh()->sucursales);
        $this->assertTrue($calleja->sucursales->pluck('nombre')->contains('Sala de ejemplo Norte'));
    }

    public function test_importar_salas_asigna_codigo_de_sala(): void
    {
        $calleja = $this->calleja();

        $csv = $this->csv(<<<'CSV'
        No.,Nombre comercial,Código de sala,Dirección,Distrito,Municipio,Departamento
        1,Sala de prueba Poniente,930,Calle de prueba 3,Centro,San Salvador,San Salvador
        CSV);

        app(ImportadorSalas::class)->importar($calleja, $csv);

        // El código se normaliza a 4 dígitos con cero inicial (930 -> 0930).
        $this->assertSame('0930', $calleja->sucursales()->where('nombre', 'Sala de prueba Poniente')->value('codigo'));
    }

    public function test_importar_salas_con_fila_de_titulo_antes_del_encabezado(): void
    {
        $calleja = $this->calleja();

        $resultado = app(ImportadorSalas::class)->importar($calleja, $this->csvSalasConTitulo());

        $this->assertSame(0, $resultado->errores);
        $this->assertSame(2, $resultado->leidas);   // no cuenta el título
        $this->assertSame(2, $resultado->creadas);
        $this->assertCount(2, $calleja->refresh()->sucursales);
    }

    public function test_importar_salas_encabezados_mayusculas_y_acentos(): void
    {
        $calleja = $this->calleja();
        $csv = $this->csv(<<<'CSV'
        NO.,NOMBRE COMERCIAL,DIRECCION,DISTRITO,MUNICIPIO,DEPARTAMENTO
        1,Sala Uno,Dir 1,Centro,San Salvador,San Salvador
        2,Sala Dos,Dir 2,Norte,Soyapango,San Salvador
        CSV);

        $resultado = app(ImportadorSalas::class)->importar($calleja, $csv);

        $this->assertSame(2, $resultado->creadas);
        $this->assertTrue($calleja->refresh()->sucursales->pluck('nombre')->contains('Sala Uno'));
    }

    public function test_importar_salas_ignora_filas_vacias(): void
    {
        $calleja = $this->calleja();
        $csv = $this->csv(<<<'CSV'
        LISTADO DE SALAS,,,,,
        No.,Nombre comercial,Dirección,Distrito,Municipio,Departamento
        ,,,,,
        1,Sala Llena,Dir,Centro,San Salvador,San Salvador
        CSV);

        $resultado = app(ImportadorSalas::class)->importar($calleja, $csv);

        $this->assertSame(1, $resultado->leidas);   // la fila vacía no se cuenta
        $this->assertSame(1, $resultado->creadas);
    }

    public function test_importar_salas_sin_encabezado_muestra_error(): void
    {
        $calleja = $this->calleja();
        $csv = $this->csv(<<<'CSV'
        foo,bar,baz
        1,2,3
        CSV);

        $resultado = app(ImportadorSalas::class)->importar($calleja, $csv);

        $this->assertSame(1, $resultado->errores);
        $this->assertCount(0, $calleja->refresh()->sucursales);
        $this->assertStringContainsString('No se encontró la fila de encabezados', $resultado->detalles[0]['detalle']);
    }

    /** Importa una sola sala con la ubicación dada y devuelve la sucursal. */
    private function importarUnaSala(Cliente $cliente, string $municipio, string $distrito = '', string $departamento = 'San Salvador'): ClienteSucursal
    {
        // Campos entre comillas para que las comas internas (ej. "San ,Miguel") no rompan el CSV.
        $csv = $this->csv("No.,Nombre comercial,Dirección,Distrito,Municipio,Departamento\n1,\"Sala X\",\"Dir\",\"{$distrito}\",\"{$municipio}\",\"{$departamento}\"\n");
        app(ImportadorSalas::class)->importar($cliente, $csv);

        return $cliente->refresh()->sucursales()->where('nombre', 'Sala X')->firstOrFail();
    }

    public function test_san_salvador_centro_se_mapea(): void
    {
        $sucursal = $this->importarUnaSala($this->calleja(), 'San Salvador Centro', '', 'San Salvador');
        $this->assertSame('San Salvador', Municipio::find($sucursal->municipio_id)?->nombre);
    }

    public function test_santa_ana_centro_se_mapea_a_santa_ana(): void
    {
        $sucursal = $this->importarUnaSala($this->calleja(), 'Santa Ana Centro', '', 'Santa Ana');
        $this->assertSame('Santa Ana', Municipio::find($sucursal->municipio_id)?->nombre);
    }

    public function test_san_miguel_centro_con_coma_se_mapea(): void
    {
        // Municipio escrito como "San ,Miguel Centro".
        $sucursal = $this->importarUnaSala($this->calleja(), 'San ,Miguel Centro', '', 'San Miguel');
        $this->assertSame('San Miguel', Municipio::find($sucursal->municipio_id)?->nombre);
    }

    public function test_sonsonate_centro_se_mapea(): void
    {
        $sucursal = $this->importarUnaSala($this->calleja(), 'Sonsonate Centro', '', 'Sonsonate');
        $this->assertSame('Sonsonate', Municipio::find($sucursal->municipio_id)?->nombre);
    }

    public function test_distrito_tiene_prioridad_sobre_municipio_nuevo(): void
    {
        // Distrito = Santa Tecla, Municipio = La Libertad Sur → usa Santa Tecla (distrito).
        $sucursal = $this->importarUnaSala($this->calleja(), 'La Libertad Sur', 'Santa Tecla', 'La Libertad');
        $this->assertSame('Santa Tecla', Municipio::find($sucursal->municipio_id)?->nombre);
    }

    public function test_sin_equivalencia_segura_crea_sucursal_con_advertencia(): void
    {
        $calleja = $this->calleja();
        $csv = $this->csv("No.,Nombre comercial,Dirección,Distrito,Municipio,Departamento\n1,Sala Rara,\"Col. Centro, #5\",Mi Distrito,Pueblo Inexistente XYZ,Departamento Raro\n");

        $resultado = app(ImportadorSalas::class)->importar($calleja, $csv);

        // 1) La sucursal se crea igual.
        $this->assertSame(1, $resultado->creadas);
        $sucursal = $calleja->refresh()->sucursales()->where('nombre', 'Sala Rara')->firstOrFail();
        $this->assertNull($sucursal->municipio_id);
        $this->assertNull($sucursal->departamento_id);

        // 2) Los datos originales quedan guardados (dirección + texto en observaciones).
        $this->assertSame('Col. Centro, #5', $sucursal->direccion);
        $this->assertStringContainsString('Mi Distrito', $sucursal->observaciones);
        $this->assertStringContainsString('Pueblo Inexistente XYZ', $sucursal->observaciones);
        $this->assertStringContainsString('Departamento Raro', $sucursal->observaciones);

        // 3) El reporte muestra la advertencia claramente.
        $this->assertGreaterThanOrEqual(1, $resultado->advertencias);
        $detalle = $resultado->detalles[0]['detalle'];
        $this->assertStringContainsString('Municipio no encontrado: Pueblo Inexistente XYZ', $detalle);
        $this->assertStringContainsString('Departamento no encontrado: Departamento Raro', $detalle);
    }

    // --- Distrito (CAT-008): el CCF v4 lo exige en la sala ---

    private function clienteFicticio(): Cliente
    {
        return Cliente::factory()->contribuyente()->create(['nombre' => 'Distribuidora Ficticia, S.A. de C.V.']);
    }

    /**
     * Importa una fila y devuelve el resultado y la sala guardada.
     *
     * @return array{0: ResultadoImportacion, 1: ClienteSucursal}
     */
    private function importarFila(Cliente $cliente, string $distrito, string $municipio, string $departamento, string $nombre = 'Sala Prueba'): array
    {
        $csv = $this->csv("No.,Nombre comercial,Dirección,Distrito,Municipio,Departamento\n1,\"{$nombre}\",\"Calle Ficticia 1\",\"{$distrito}\",\"{$municipio}\",\"{$departamento}\"\n");
        $resultado = app(ImportadorSalas::class)->importar($cliente, $csv);

        return [$resultado, $cliente->sucursales()->where('nombre', $nombre)->firstOrFail()];
    }

    public function test_sala_con_distrito_en_el_archivo_queda_enlazada(): void
    {
        [$resultado, $sala] = $this->importarFila($this->clienteFicticio(), 'Santa Tecla', 'La Libertad Sur', 'La Libertad');

        $this->assertSame('Santa Tecla', $sala->distrito?->nombre);
        $this->assertSame('La Libertad', $sala->departamento?->nombre);
        $this->assertNull(CoherenciaUbicacion::problemaDe($sala));
        $this->assertSame(0, $resultado->sinDistrito);
    }

    public function test_sin_distrito_el_municipio_viejo_que_hoy_es_distrito_lo_enlaza(): void
    {
        // Antes de 2024 «Soyapango» era municipio; hoy es distrito de San Salvador Este.
        [, $sala] = $this->importarFila($this->clienteFicticio(), '', 'Soyapango', 'San Salvador');

        $this->assertSame('Soyapango', $sala->distrito?->nombre);
        $this->assertSame('San Salvador Este', $sala->distrito?->municipio);
        $this->assertNull(CoherenciaUbicacion::problemaDe($sala));
    }

    public function test_el_distrito_completa_el_municipio_y_el_departamento_que_faltan(): void
    {
        // «Guacotecti» no está en el catálogo de municipios y es un nombre único en el país.
        [$resultado, $sala] = $this->importarFila($this->clienteFicticio(), 'Guacotecti', '', '');

        $this->assertSame('Guacotecti', $sala->distrito?->nombre);
        $this->assertSame('Cabañas', $sala->departamento?->nombre);
        $this->assertSame('Cabañas Este', $sala->municipio?->nombreFiscal());
        $this->assertNull(CoherenciaUbicacion::problemaDe($sala));
        $this->assertStringContainsString('Municipio tomado del distrito: Guacotecti', $resultado->detalles[0]['detalle']);
    }

    public function test_distrito_de_otro_departamento_no_se_enlaza(): void
    {
        // «Santa Tecla» es de La Libertad; la fila dice San Salvador.
        [$resultado, $sala] = $this->importarFila($this->clienteFicticio(), 'Santa Tecla', 'San Salvador Centro', 'San Salvador');

        $this->assertNull($sala->distrito_id);
        $this->assertSame('San Salvador', $sala->departamento?->nombre);
        $this->assertNull(CoherenciaUbicacion::problemaDe($sala), 'Nunca se guarda un trío incoherente.');
        $detalle = $resultado->detalles[0]['detalle'];
        $this->assertStringContainsString('Distrito «Santa Tecla» no está en el departamento indicado', $detalle);
        $this->assertStringContainsString('Sin distrito: completalo en la sala antes de facturar (el CCF lo exige)', $detalle);
    }

    public function test_trio_incoherente_queda_sin_distrito_y_con_advertencia(): void
    {
        // «Ilobasco» es distrito de Cabañas Oeste, no del municipio Cabañas Este que dice la fila.
        [$resultado, $sala] = $this->importarFila($this->clienteFicticio(), 'Ilobasco', 'Cabañas Este', 'Cabañas');

        $this->assertNull($sala->distrito_id);
        $this->assertSame('Cabañas Este', $sala->municipio?->nombreFiscal());
        $this->assertNull(CoherenciaUbicacion::problemaDe($sala), 'Nunca se guarda un trío incoherente.');
        $detalle = $resultado->detalles[0]['detalle'];
        $this->assertStringContainsString('Distrito no enlazado: El distrito «Ilobasco» pertenece a «Cabañas Oeste», no al municipio «Cabañas Este»', $detalle);
        $this->assertStringContainsString('Sin distrito: completalo en la sala antes de facturar (el CCF lo exige)', $detalle);
        $this->assertSame(1, $resultado->sinDistrito);
    }

    public function test_sala_existente_no_pierde_su_distrito_si_la_fila_no_trae_uno(): void
    {
        $cliente = $this->clienteFicticio();
        [, $sala] = $this->importarFila($cliente, 'Soyapango', 'San Salvador Este', 'San Salvador');
        $distritoId = $sala->distrito_id;
        $this->assertNotNull($distritoId);

        // «San Salvador Centro» agrupa varios distritos: con esa fila no hay distrito que enlazar.
        [$resultado, $sala] = $this->importarFila($cliente, '', 'San Salvador Centro', 'San Salvador');

        $this->assertSame(1, $resultado->actualizadas);
        $this->assertSame($distritoId, $sala->distrito_id);
        $this->assertNull(CoherenciaUbicacion::problemaDe($sala), 'Nunca se guarda un trío incoherente.');
        $this->assertSame(0, $resultado->sinDistrito);
        $this->assertStringNotContainsString('Sin distrito', $resultado->detalles[0]['detalle']);
    }

    public function test_resumen_cuenta_las_salas_sin_distrito(): void
    {
        $cliente = $this->clienteFicticio();
        $archivo = UploadedFile::fake()->createWithContent('salas.csv', <<<'CSV'
        No.,Nombre comercial,Dirección,Distrito,Municipio,Departamento
        1,Sala Prueba Uno,Calle 1,Santa Tecla,La Libertad Sur,La Libertad
        2,Sala Prueba Dos,Calle 2,,San Salvador Centro,San Salvador
        3,Sala Prueba Tres,Calle 3,Distrito Inventado,Pueblo Inventado,Departamento Inventado
        CSV);
        $admin = $this->usuario('administrador');

        $this->actingAs($admin)
            ->post(route('importaciones.salas.importar'), ['cliente_id' => $cliente->id, 'archivo' => $archivo])
            ->assertSessionHas('resumen.sin_distrito', 2);

        $this->actingAs($admin)
            ->get(route('importaciones.index'))
            ->assertOk()
            ->assertSeeText('Sin distrito: 2');
    }

    public function test_distrito_ambiguo_sin_departamento_no_se_enlaza(): void
    {
        // «San Isidro» es distrito de Cabañas y de Morazán.
        $cliente = $this->clienteFicticio();
        [$resultado, $sala] = $this->importarFila($cliente, 'San Isidro', '', '');

        $this->assertNull($sala->distrito_id);
        $this->assertStringContainsString('Distrito ambiguo: «San Isidro» existe en más de un departamento', $resultado->detalles[0]['detalle']);

        // Con el departamento deja de ser ambiguo y queda enlazado.
        [, $otra] = $this->importarFila($cliente, 'San Isidro', '', 'Cabañas', 'Sala Prueba Dos');
        $this->assertSame('Cabañas Este', $otra->distrito?->municipio);
    }

    public function test_importar_salas_dos_veces_no_duplica(): void
    {
        $calleja = $this->calleja();
        $ruta = $this->csvSalas();

        app(ImportadorSalas::class)->importar($calleja, $ruta);
        $segunda = app(ImportadorSalas::class)->importar($calleja, $this->csvSalas());

        $this->assertSame(2, $segunda->actualizadas);
        $this->assertCount(2, $calleja->refresh()->sucursales);
    }

    // --- Productos / precios ---

    public function test_importar_productos_crea_con_codigo_y_barra(): void
    {
        $calleja = $this->calleja();

        app(ImportadorProductosPrecios::class)->importar($calleja, $this->csvPrecios());

        $this->assertDatabaseHas('productos', ['codigo' => 'EJ-0001', 'codigo_barra' => '2000000001001', 'nombre' => 'Producto de ejemplo 1']);
        $this->assertDatabaseHas('productos', ['codigo' => 'EJ-0002', 'codigo_barra' => '2000000001002']);
    }

    public function test_importar_precios_crea_precio_especial_calleja(): void
    {
        $calleja = $this->calleja();

        app(ImportadorProductosPrecios::class)->importar($calleja, $this->csvPrecios());

        $producto = Producto::where('codigo', 'EJ-0001')->firstOrFail();
        $this->assertDatabaseHas('producto_precios_cliente', [
            'producto_id' => $producto->id, 'cliente_id' => $calleja->id, 'precio' => 1.1000, 'activo' => true,
        ]);
    }

    public function test_producto_sin_precio_numerico_se_ignora(): void
    {
        $calleja = $this->calleja();

        $resultado = app(ImportadorProductosPrecios::class)->importar($calleja, $this->csvPrecios());

        $this->assertSame(1, $resultado->ignoradas);
        $this->assertDatabaseMissing('productos', ['codigo' => '999']);
    }

    public function test_importar_precios_dos_veces_no_duplica(): void
    {
        $calleja = $this->calleja();
        app(ImportadorProductosPrecios::class)->importar($calleja, $this->csvPrecios());
        app(ImportadorProductosPrecios::class)->importar($calleja, $this->csvPrecios());

        $this->assertSame(2, Producto::whereIn('codigo', ['EJ-0001', 'EJ-0002'])->count());
        $this->assertSame(2, ProductoPrecioCliente::where('cliente_id', $calleja->id)->count());
    }

    /**
     * Los índices únicos de la base cuentan también los productos eliminados: antes la fila
     * intentaba crear otro producto con ese código y la importación entera daba error 500.
     */
    public function test_fila_con_codigo_de_un_producto_eliminado_queda_con_error_y_las_demas_entran(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create(['nombre' => 'Cliente de prueba']);
        $eliminado = Producto::factory()->create(['codigo' => 'EJ-0001', 'nombre' => 'Dulce de ejemplo 1']);
        $eliminado->delete();

        $resultado = app(ImportadorProductosPrecios::class)->importar($cliente, $this->csvPrecios());

        $this->assertSame(1, $resultado->errores);
        $this->assertSame(1, $resultado->creadas);
        $error = collect($resultado->detalles)->firstWhere('accion', 'error');
        $this->assertSame(1, $error['fila']);
        $this->assertSame('El código interno EJ-0001 es del producto «Dulce de ejemplo 1», que se eliminó y no se puede recuperar desde el sistema: usá otro código interno.', $error['detalle']);

        // El eliminado sigue eliminado y sin tocar; la otra fila sí entró.
        $this->assertSoftDeleted('productos', ['id' => $eliminado->id, 'nombre' => 'Dulce de ejemplo 1', 'codigo_barra' => null]);
        $this->assertDatabaseMissing('producto_precios_cliente', ['producto_id' => $eliminado->id]);
        $this->assertDatabaseHas('productos', ['codigo' => 'EJ-0002', 'deleted_at' => null]);
    }

    public function test_fila_con_codigo_de_barra_de_un_producto_eliminado_queda_con_error_y_las_demas_entran(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create(['nombre' => 'Cliente de prueba']);
        Producto::factory()->create(['codigo' => 'VIEJO-1', 'codigo_barra' => '2000000001001', 'nombre' => 'Dulce de ejemplo 1'])->delete();
        Producto::factory()->create(['codigo' => 'VIEJO-2', 'codigo_barra' => '2000000009999', 'nombre' => 'Dulce de ejemplo 2'])->delete();

        $resultado = app(ImportadorProductosPrecios::class)->importar($cliente, $this->csv(<<<'CSV'
        Código interno,Código de barra,Descripción de producto,Factor de empaque,Fecha de inicio,Costo nuevo / unidad libra / precio
        EJ-0001,2000000001001,Producto de ejemplo 1,BOLSA,,1.1000
        ,2000000009999,Producto de ejemplo 9,BOLSA,,1.9000
        EJ-0002,2000000001002,Producto de ejemplo 2,BOLSA,,1.2000
        CSV));

        $this->assertSame(2, $resultado->errores);
        $this->assertSame(1, $resultado->creadas);
        $errores = collect($resultado->detalles)->where('accion', 'error')->values();
        $this->assertSame([1, 2], $errores->pluck('fila')->all());
        $this->assertSame('El código de barra 2000000001001 es del producto «Dulce de ejemplo 1», que se eliminó y no se puede recuperar desde el sistema: usá otro código de barra.', $errores[0]['detalle']);
        $this->assertSame('El código de barra 2000000009999 es del producto «Dulce de ejemplo 2», que se eliminó y no se puede recuperar desde el sistema: usá otro código de barra.', $errores[1]['detalle']);

        $this->assertDatabaseMissing('productos', ['codigo' => 'EJ-0001']);
        $this->assertDatabaseHas('productos', ['codigo' => 'EJ-0002', 'codigo_barra' => '2000000001002']);
    }

    public function test_fila_con_codigo_de_barra_de_otro_producto_vigente_queda_con_error(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create(['nombre' => 'Cliente de prueba']);
        $vigente = Producto::factory()->create(['codigo' => 'OTRO-1', 'codigo_barra' => '2000000001001', 'nombre' => 'Dulce de ejemplo 1']);

        $resultado = app(ImportadorProductosPrecios::class)->importar($cliente, $this->csvPrecios());

        $this->assertSame(1, $resultado->errores);
        $error = collect($resultado->detalles)->firstWhere('accion', 'error');
        $this->assertSame('El código de barra 2000000001001 ya es del producto «Dulce de ejemplo 1».', $error['detalle']);
        $this->assertDatabaseMissing('productos', ['codigo' => 'EJ-0001']);
        $this->assertDatabaseHas('productos', ['id' => $vigente->id, 'codigo_barra' => '2000000001001']);
        $this->assertDatabaseHas('productos', ['codigo' => 'EJ-0002']);
    }

    /**
     * Otra importación o pantalla guarda el mismo código entre la revisión y el guardado: el
     * índice único frena el duplicado. Antes daba error 500 y las filas de abajo no entraban.
     */
    public function test_fila_cuyo_codigo_otro_guarda_a_la_vez_queda_con_error_y_las_demas_entran(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create(['nombre' => 'Cliente de prueba']);
        Producto::creating(function (Producto $producto) {
            if ($producto->codigo === 'EJ-0001') {
                Producto::withoutEvents(fn () => Producto::factory()->create(['codigo' => 'EJ-0001', 'nombre' => 'Dulce de ejemplo 5']));
            }
        });

        $resultado = app(ImportadorProductosPrecios::class)->importar($cliente, $this->csvPrecios());

        $this->assertSame(1, $resultado->errores);
        $this->assertSame(1, $resultado->creadas);
        $error = collect($resultado->detalles)->firstWhere('accion', 'error');
        $this->assertSame(1, $error['fila']);
        $this->assertSame('El código interno EJ-0001 ya es del producto «Dulce de ejemplo 5».', $error['detalle']);
        $this->assertSame(1, Producto::where('codigo', 'EJ-0001')->count());
        $this->assertDatabaseHas('productos', ['codigo' => 'EJ-0002']);
    }

    /**
     * Una fila sin código interno usa el de barra en su lugar. El aviso tiene que hablar del
     * código que trae la fila: antes decía «el código interno X» y su consejo no alcanzaba.
     */
    public function test_fila_solo_con_codigo_de_barra_avisa_por_el_codigo_que_trae(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create(['nombre' => 'Cliente de prueba']);
        Producto::factory()->create(['codigo' => '2000000009999', 'codigo_barra' => '2000000009999', 'nombre' => 'Dulce de ejemplo 9'])->delete();
        Producto::factory()->create(['codigo' => '2000000008888', 'codigo_barra' => null, 'nombre' => 'Dulce de ejemplo 8'])->delete();

        $resultado = app(ImportadorProductosPrecios::class)->importar($cliente, $this->csv(<<<'CSV'
        Código interno,Código de barra,Descripción de producto,Factor de empaque,Fecha de inicio,Costo nuevo / unidad libra / precio
        ,2000000009999,Producto de ejemplo 9,BOLSA,,1.9000
        ,2000000008888,Producto de ejemplo 8,BOLSA,,1.8000
        EJ-0002,2000000001002,Producto de ejemplo 2,BOLSA,,1.2000
        CSV));

        $this->assertSame(2, $resultado->errores);
        $this->assertSame(1, $resultado->creadas);
        $errores = collect($resultado->detalles)->where('accion', 'error')->values();
        $this->assertSame([1, 2], $errores->pluck('fila')->all());
        $this->assertSame('El código de barra 2000000009999 es del producto «Dulce de ejemplo 9», que se eliminó y no se puede recuperar desde el sistema: usá otro código de barra.', $errores[0]['detalle']);
        $this->assertSame('La fila no trae código interno y usa el código de barra en su lugar. El código interno 2000000008888 es del producto «Dulce de ejemplo 8», que se eliminó y no se puede recuperar desde el sistema: usá otro código interno.', $errores[1]['detalle']);
        $this->assertDatabaseHas('productos', ['codigo' => 'EJ-0002']);
    }

    /**
     * La celda vacía de «Código de barra» llega como texto vacío: antes la fila entraba como
     * un producto con código interno vacío y la segunda fila igual daba error 500.
     */
    public function test_fila_sin_ningun_codigo_se_ignora_aunque_el_archivo_traiga_la_columna_de_barra(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create(['nombre' => 'Cliente de prueba']);

        $resultado = app(ImportadorProductosPrecios::class)->importar($cliente, $this->csv(<<<'CSV'
        Código interno,Código de barra,Descripción de producto,Factor de empaque,Fecha de inicio,Costo nuevo / unidad libra / precio
        ,,Producto de ejemplo 8,BOLSA,,1.8000
        ,,Producto de ejemplo 9,BOLSA,,1.9000
        EJ-0002,2000000001002,Producto de ejemplo 2,BOLSA,,1.2000
        CSV));

        $this->assertSame(0, $resultado->errores);
        $this->assertSame(2, $resultado->ignoradas);
        $this->assertSame(1, $resultado->creadas);
        $ignoradas = collect($resultado->detalles)->where('accion', 'ignorado')->values();
        $this->assertSame([1, 2], $ignoradas->pluck('fila')->all());
        $this->assertSame(['Sin código interno ni código de barra.', 'Sin código interno ni código de barra.'], $ignoradas->pluck('detalle')->all());
        $this->assertDatabaseMissing('productos', ['codigo' => '']);
        $this->assertDatabaseHas('productos', ['codigo' => 'EJ-0002']);
    }

    /**
     * Un código de barra «0» cuenta como el código que trae la fila, igual que cualquier otro:
     * se guarda también como código de barra. Antes se tomaba para el código interno pero no
     * se guardaba como código de barra, y al importar el mismo archivo otra vez la fila no
     * encontraba su producto y quedaba con error.
     */
    public function test_fila_sin_codigo_interno_y_codigo_de_barra_cero_se_vuelve_a_importar_sin_error(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create(['nombre' => 'Cliente de prueba']);
        $archivo = <<<'CSV'
        Código interno,Código de barra,Descripción de producto,Factor de empaque,Fecha de inicio,Costo nuevo / unidad libra / precio
        ,0,Producto de ejemplo 7,BOLSA,,1.7000
        CSV;

        $primera = app(ImportadorProductosPrecios::class)->importar($cliente, $this->csv($archivo));
        $this->assertSame(1, $primera->creadas);
        $this->assertDatabaseHas('productos', ['codigo' => '0', 'codigo_barra' => '0', 'nombre' => 'Producto de ejemplo 7']);

        $segunda = app(ImportadorProductosPrecios::class)->importar($cliente, $this->csv(str_replace('1.7000', '1.7500', $archivo)));
        $this->assertSame(0, $segunda->errores);
        $this->assertSame(1, $segunda->actualizadas);
        $producto = Producto::where('codigo', '0')->sole();
        $this->assertEqualsWithDelta(1.75, (float) ProductoPrecioCliente::where(['producto_id' => $producto->id, 'cliente_id' => $cliente->id, 'activo' => true])->sole()->precio, 0.00001);
    }

    public function test_precio_calleja_tiene_prioridad_al_facturar(): void
    {
        $calleja = $this->calleja();
        app(ImportadorProductosPrecios::class)->importar($calleja, $this->csvPrecios());
        $producto = Producto::where('codigo', 'EJ-0001')->firstOrFail();

        $empresa = Empresa::create(['razon_social' => 'X', 'ambiente' => '00', 'activo' => true]);
        $estab = Establecimiento::create(['empresa_id' => $empresa->id, 'codigo' => 'M001', 'nombre' => 'Matriz', 'activo' => true]);
        $pv = PuntoVenta::create(['establecimiento_id' => $estab->id, 'codigo' => 'P001', 'nombre' => 'Caja', 'activo' => true]);

        $borradores = app(DteBorradorService::class);
        $dte = $borradores->crearBorrador([
            'tipo_dte' => TipoDte::CreditoFiscal,
            'cliente_id' => $calleja,
            'establecimiento_id' => $estab->id,
            'punto_venta_id' => $pv->id,
        ]);

        $linea = $borradores->agregarLineaDesdeProducto($dte, $producto, cantidad: 1);

        $this->assertSame('1.100000', $linea->precio_unitario);
    }

    // --- Exportación ---

    public function test_exportar_salas_devuelve_datos(): void
    {
        $calleja = $this->calleja();
        app(ImportadorSalas::class)->importar($calleja, $this->csvSalas());

        $csv = app(ExportadorDatos::class)->salasCsv($calleja);

        $this->assertStringContainsString('cliente,sucursal,codigo,direccion', $csv);
        $this->assertStringContainsString('Sala de ejemplo Norte', $csv);
    }

    public function test_exportar_precios_devuelve_datos(): void
    {
        $calleja = $this->calleja();
        app(ImportadorProductosPrecios::class)->importar($calleja, $this->csvPrecios());

        $csv = app(ExportadorDatos::class)->preciosCsv($calleja);

        $this->assertStringContainsString('codigo_interno,codigo_barra,producto', $csv);
        $this->assertStringContainsString('EJ-0001', $csv);
        $this->assertStringContainsString('Producto de ejemplo 1', $csv);
    }

    // --- Seguridad y flujo HTTP ---

    public function test_solo_admin_accede(): void
    {
        // Invitado primero (sin sesión activa).
        $this->get(route('importaciones.index'))->assertRedirect('/login');
        $this->actingAs($this->usuario('facturacion'))->get(route('importaciones.index'))->assertForbidden();
        $this->actingAs($this->usuario('jefatura'))->get(route('importaciones.index'))->assertForbidden();
        $this->actingAs($this->usuario('administrador'))->get(route('importaciones.index'))->assertOk();
    }

    public function test_solo_admin_descarga_plantilla_de_salas(): void
    {
        $this->get(route('importaciones.salas.plantilla'))->assertRedirect('/login');
        $this->actingAs($this->usuario('jefatura'))->get(route('importaciones.salas.plantilla'))->assertForbidden();

        $respuesta = $this->actingAs($this->usuario('administrador'))->get(route('importaciones.salas.plantilla'));
        $respuesta->assertOk();
        $contenido = $respuesta->streamedContent();
        foreach (['Nombre comercial', 'Dirección', 'Distrito', 'Municipio', 'Departamento', 'Requiere orden compra'] as $encabezado) {
            $this->assertStringContainsString($encabezado, $contenido);
        }
    }

    public function test_solo_admin_descarga_plantilla_de_productos(): void
    {
        $this->actingAs($this->usuario('facturacion'))->get(route('importaciones.precios.plantilla'))->assertForbidden();

        $respuesta = $this->actingAs($this->usuario('administrador'))->get(route('importaciones.precios.plantilla'));
        $respuesta->assertOk();
        $contenido = $respuesta->streamedContent();
        foreach (['Código interno', 'Código de barra', 'Descripción de producto', 'Factor de empaque', 'Fecha de inicio', 'Costo nuevo / unidad libra / precio'] as $encabezado) {
            $this->assertStringContainsString($encabezado, $contenido);
        }
    }

    public function test_admin_importa_salas_por_la_ruta(): void
    {
        $calleja = $this->calleja();
        $archivo = UploadedFile::fake()->createWithContent('salas.csv', file_get_contents($this->csvSalas()));

        $this->actingAs($this->usuario('administrador'))
            ->post(route('importaciones.salas.importar'), ['cliente_id' => $calleja->id, 'archivo' => $archivo])
            ->assertRedirect()
            ->assertSessionHas('resumen');

        $this->assertCount(2, $calleja->refresh()->sucursales);
    }

    // --- Reporte detallado ---

    public function test_resultado_incluye_detalle_por_fila(): void
    {
        $calleja = $this->calleja();

        $resultado = app(ImportadorSalas::class)->importar($calleja, $this->csvSalas());

        $this->assertCount(2, $resultado->detalles);
        $this->assertSame('creado', $resultado->detalles[0]['accion']);
        $this->assertSame(1, $resultado->detalles[0]['fila']);
        $this->assertSame('Sala de ejemplo Norte', $resultado->detalles[0]['nombre']);
    }

    public function test_producto_sin_precio_aparece_como_ignorado_en_detalle(): void
    {
        $calleja = $this->calleja();

        $resultado = app(ImportadorProductosPrecios::class)->importar($calleja, $this->csvPrecios());

        $ignorados = array_filter($resultado->detalles, fn ($d) => $d['accion'] === 'ignorado');
        $this->assertCount(1, $ignorados);
        $fila = array_values($ignorados)[0];
        $this->assertSame('SIN PRECIO', $fila['nombre']);
        $this->assertStringContainsString('Precio vacío', $fila['detalle']);
    }

    public function test_reporte_se_muestra_en_pantalla(): void
    {
        $calleja = $this->calleja();
        $archivo = UploadedFile::fake()->createWithContent('salas.csv', file_get_contents($this->csvSalas()));
        $admin = $this->usuario('administrador');

        $this->actingAs($admin)
            ->post(route('importaciones.salas.importar'), ['cliente_id' => $calleja->id, 'archivo' => $archivo]);

        $this->actingAs($admin)
            ->get(route('importaciones.index'))
            ->assertOk()
            ->assertSee('Creadas')
            ->assertSee('Sala de ejemplo Norte')
            ->assertSee('Creado');
    }
}

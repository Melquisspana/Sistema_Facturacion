<?php

namespace Tests\Feature\Importacion;

use App\Models\Cliente;
use App\Models\ClienteSucursal;
use App\Models\Producto;
use App\Models\ProductoPrecioCliente;
use App\Models\User;
use Database\Seeders\CatalogosMhSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Importaciones › las plantillas de ejemplo: la que se descarga por su ruta se sube tal
 * cual por la ruta de importar y entra completa, sin errores. Si alguien cambia un
 * encabezado de la plantilla o un alias del importador, esta prueba se pone roja: cada
 * columna de la plantilla tiene que llegar a su campo.
 */
class PlantillasImportacionTest extends TestCase
{
    use RefreshDatabase;

    private Cliente $cliente;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogosMhSeeder::class);
        $this->cliente = Cliente::factory()->contribuyente()->create(['nombre' => 'Cliente de prueba']);
        $this->admin = User::factory()->create()->assignRole('administrador');
    }

    /** Descarga la plantilla por su ruta y la deja lista para subir, sin tocarla. */
    private function plantilla(string $ruta, string $nombre): UploadedFile
    {
        $respuesta = $this->actingAs($this->admin)->get(route($ruta));
        $respuesta->assertOk();

        return UploadedFile::fake()->createWithContent($nombre, $respuesta->streamedContent());
    }

    private function importar(string $ruta, UploadedFile $archivo)
    {
        return $this->actingAs($this->admin)->from(route('importaciones.index'))
            ->post(route($ruta), ['cliente_id' => $this->cliente->id, 'archivo' => $archivo]);
    }

    public function test_la_plantilla_de_salas_se_importa_tal_cual_y_completa(): void
    {
        $archivo = $this->plantilla('importaciones.salas.plantilla', 'plantilla-salas.csv');

        $this->importar('importaciones.salas.importar', $archivo)
            ->assertRedirect(route('importaciones.index'))
            ->assertSessionHas('resumen.leidas', 2)
            ->assertSessionHas('resumen.creadas', 2)
            ->assertSessionHas('resumen.errores', 0)
            ->assertSessionHas('resumen.advertencias', 0)
            ->assertSessionHas('resumen.sin_distrito', 0);

        $norte = ClienteSucursal::where('cliente_id', $this->cliente->id)->where('nombre', 'Sala de ejemplo Norte')->sole();
        $this->assertSame('9001', $norte->codigo);
        $this->assertSame('Calle de ejemplo 1', $norte->direccion);
        $this->assertSame('Santa Tecla', $norte->distrito?->nombre);
        $this->assertSame('La Libertad', $norte->departamento?->nombre);
        $this->assertFalse($norte->requiere_orden_compra);

        $sur = ClienteSucursal::where('cliente_id', $this->cliente->id)->where('nombre', 'Sala de ejemplo Sur')->sole();
        $this->assertSame('9002', $sur->codigo);
        $this->assertSame('Avenida de ejemplo 2', $sur->direccion);
        $this->assertSame('Soyapango', $sur->distrito?->nombre);
        $this->assertSame('San Salvador', $sur->departamento?->nombre);
        $this->assertNull($sur->requiere_orden_compra, 'Vacío hereda lo del cliente.');
    }

    public function test_la_plantilla_de_precios_se_importa_tal_cual_y_completa(): void
    {
        $archivo = $this->plantilla('importaciones.precios.plantilla', 'plantilla-precios.csv');

        $this->importar('importaciones.precios.importar', $archivo)
            ->assertRedirect(route('importaciones.index'))
            ->assertSessionHas('resumen.leidas', 2)
            ->assertSessionHas('resumen.creadas', 2)
            ->assertSessionHas('resumen.ignoradas', 0)
            ->assertSessionHas('resumen.errores', 0)
            ->assertSessionHas('resumen.advertencias', 0);

        $uno = Producto::where('codigo', 'EJ-0001')->sole();
        $this->assertSame('2000000001001', $uno->codigo_barra);
        $this->assertSame('Producto de ejemplo 1', $uno->nombre);
        $this->assertSame('Empaque: BOLSA', $uno->observaciones);
        $precioUno = ProductoPrecioCliente::where('producto_id', $uno->id)->where('cliente_id', $this->cliente->id)->sole();
        $this->assertSame('1.1000', $precioUno->precio);
        $this->assertSame('2026-01-01', $precioUno->fecha_inicio?->toDateString());

        $dos = Producto::where('codigo', 'EJ-0002')->sole();
        $this->assertSame('2000000001002', $dos->codigo_barra);
        $this->assertSame('Producto de ejemplo 2', $dos->nombre);
        $precioDos = ProductoPrecioCliente::where('producto_id', $dos->id)->where('cliente_id', $this->cliente->id)->sole();
        $this->assertSame('1.2000', $precioDos->precio);
        $this->assertNull($precioDos->fecha_inicio, 'Sin fecha de inicio en la plantilla.');
    }
}

<?php

namespace Tests\Feature\Clientes;

use App\Models\Cliente;
use App\Models\ClienteSucursal;
use App\Models\Departamento;
use App\Models\Distrito;
use App\Models\Municipio;
use App\Models\User;
use Database\Seeders\CatalogosMhSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ClienteSucursalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['administrador', 'facturacion', 'jefatura', 'contabilidad'] as $rol) {
            Role::findOrCreate($rol, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(CatalogosMhSeeder::class);
    }

    private function usuario(string $rol): User
    {
        return User::factory()->create()->assignRole($rol);
    }

    private function datosSucursal(array $override = []): array
    {
        $distrito = Distrito::where('nombre', 'Olocuilta')->first()
            ?? Distrito::firstOrFail();

        return array_merge([
            'nombre' => 'Sala de prueba Norte',
            // Ubicación administrativa 2024 (obligatoria): departamento → municipio → distrito.
            'departamento_id' => $distrito->departamento_id,
            'municipio_2024' => $distrito->municipio,
            'distrito_id' => $distrito->id,
            'activo' => '1',
            'requiere_orden_compra' => '', // hereda del cliente
        ], $override);
    }

    /**
     * El municipio (CAT-013) es el que el serializador toma de la sala para
     * `receptor.direccion.municipio`. Antes el formulario no lo enviaba nunca y
     * toda sala creada desde la UI quedaba con municipio_id NULL.
     */
    public function test_sucursal_guarda_municipio_fiscal(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create();
        $distrito = Distrito::where('nombre', 'Olocuilta')->firstOrFail();
        $municipio = Municipio::where('departamento_id', $distrito->departamento_id)
            ->where('nombre', 'Olocuilta')->firstOrFail();

        $this->actingAs($this->usuario('administrador'))
            ->post(route('clientes.sucursales.store', $cliente), $this->datosSucursal([
                'municipio_id' => $municipio->id,
            ]))
            ->assertRedirect(route('clientes.show', $cliente));

        $this->assertDatabaseHas('cliente_sucursales', [
            'cliente_id' => $cliente->id,
            'municipio_id' => $municipio->id,
            'distrito_id' => $distrito->id,
        ]);
    }

    public function test_municipio_fiscal_debe_pertenecer_al_departamento(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create();
        // La sala se declara en La Paz (Olocuilta) pero con un municipio de San Salvador.
        $sanSalvador = Departamento::where('codigo', '06')->firstOrFail();
        $municipioAjeno = Municipio::where('departamento_id', $sanSalvador->id)
            ->where('nombre', 'San Salvador')->firstOrFail();

        $this->actingAs($this->usuario('administrador'))
            ->post(route('clientes.sucursales.store', $cliente), $this->datosSucursal([
                'municipio_id' => $municipioAjeno->id,
            ]))
            ->assertSessionHasErrors('municipio_id');

        $this->assertDatabaseCount('cliente_sucursales', 0);
    }

    /** El municipio es opcional: el catálogo sembrado no cubre todo el país. */
    public function test_sucursal_se_guarda_sin_municipio_fiscal(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create();

        $this->actingAs($this->usuario('administrador'))
            ->post(route('clientes.sucursales.store', $cliente), $this->datosSucursal([
                'municipio_id' => '', // "— Sin municipio —"
            ]))
            ->assertRedirect(route('clientes.show', $cliente));

        $this->assertDatabaseHas('cliente_sucursales', [
            'cliente_id' => $cliente->id,
            'municipio_id' => null,
        ]);
    }

    /** Editar una sala existente no debe perder el municipio que ya tenía. */
    public function test_editar_sucursal_conserva_municipio_fiscal(): void
    {
        $distrito = Distrito::where('nombre', 'Olocuilta')->firstOrFail();
        $municipio = Municipio::where('departamento_id', $distrito->departamento_id)
            ->where('nombre', 'Olocuilta')->firstOrFail();

        $cliente = Cliente::factory()->contribuyente()->create();
        $sucursal = ClienteSucursal::factory()->create([
            'cliente_id' => $cliente->id,
            'departamento_id' => $distrito->departamento_id,
            'municipio_id' => $municipio->id,
            'distrito_id' => $distrito->id,
        ]);

        $this->actingAs($this->usuario('administrador'))
            ->put(route('clientes.sucursales.update', [$cliente, $sucursal]), $this->datosSucursal([
                'nombre' => 'Sala de prueba Centro',
                'municipio_id' => $municipio->id,
            ]))
            ->assertRedirect(route('clientes.show', $cliente));

        $this->assertDatabaseHas('cliente_sucursales', [
            'id' => $sucursal->id,
            'nombre' => 'Sala de prueba Centro',
            'municipio_id' => $municipio->id,
        ]);
    }

    public function test_formulario_de_sala_ofrece_municipio_fiscal(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create();

        // La sala usa el componente compartido de ubicación: el municipio se rotula
        // "Municipio" y se aclara que es el fiscal 2024 (CAT-013), el que viaja en el DTE.
        $this->actingAs($this->usuario('administrador'))
            ->get(route('clientes.sucursales.create', $cliente))
            ->assertOk()
            ->assertSee('name="municipio_id"', false)
            ->assertSee('Municipio fiscal 2024 (CAT-013)');
    }

    public function test_formulario_de_sala_muestra_un_solo_municipio(): void
    {
        // Un ÚNICO select de municipio: el fiscal CAT-013. Antes existía además un
        // `municipio_2024` que solo agrupaba distritos y no se guardaba.
        $cliente = Cliente::factory()->contribuyente()->create();

        $html = $this->actingAs($this->usuario('administrador'))
            ->get(route('clientes.sucursales.create', $cliente))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, substr_count($html, 'name="municipio_id"'));
        $this->assertStringNotContainsString('name="municipio_2024"', $html);
        $this->assertStringNotContainsString('agrupación 2024', $html);
    }

    public function test_sala_precarga_telefono_por_defecto(): void
    {
        // El 77777777 sugerido vive ahora en el alta de sala.
        $cliente = Cliente::factory()->contribuyente()->create();

        $this->actingAs($this->usuario('administrador'))
            ->get(route('clientes.sucursales.create', $cliente))
            ->assertOk()
            ->assertSee('77777777');
    }

    public function test_sala_creada_sin_municipio_2024_conserva_el_municipio_del_distrito(): void
    {
        // Se demuestra que quitar el campo municipio_2024 no pierde información:
        // el municipio 2024 sigue derivándose del distrito guardado.
        $cliente = Cliente::factory()->contribuyente()->create();
        $distrito = Distrito::where('nombre', 'Olocuilta')->firstOrFail();

        $datos = $this->datosSucursal();
        unset($datos['municipio_2024']); // el formulario ya no lo envía

        $this->actingAs($this->usuario('administrador'))
            ->post(route('clientes.sucursales.store', $cliente), $datos)
            ->assertRedirect(route('clientes.show', $cliente));

        $sucursal = $cliente->sucursales()->firstOrFail();
        $this->assertSame($distrito->id, $sucursal->distrito_id);
        // El municipio 2024 se recupera por relación, sin haberlo capturado.
        $this->assertSame($distrito->municipio, $sucursal->distrito->municipio);
    }

    public function test_sala_guarda_contacto_y_orden_de_compra(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create();

        $this->actingAs($this->usuario('administrador'))
            ->post(route('clientes.sucursales.store', $cliente), $this->datosSucursal([
                'telefono' => '2250-4321',
                'correo' => 'sala@cliente.sv',
                'requiere_orden_compra' => '1',
            ]))->assertRedirect(route('clientes.show', $cliente));

        $sucursal = $cliente->sucursales()->firstOrFail();
        $this->assertSame('2250-4321', $sucursal->telefono);
        $this->assertSame('sala@cliente.sv', $sucursal->correo);
        $this->assertTrue($sucursal->requiere_orden_compra);
    }

    public function test_sucursal_exige_distrito(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create();

        $this->actingAs($this->usuario('administrador'))
            ->post(route('clientes.sucursales.store', $cliente), $this->datosSucursal(['distrito_id' => '', 'departamento_id' => '']))
            ->assertSessionHasErrors(['departamento_id', 'distrito_id']);

        $this->assertDatabaseCount('cliente_sucursales', 0);
    }

    public function test_sucursal_guarda_distrito(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create();
        $distrito = Distrito::where('nombre', 'Olocuilta')->firstOrFail();

        $this->actingAs($this->usuario('administrador'))
            ->post(route('clientes.sucursales.store', $cliente), $this->datosSucursal())
            ->assertRedirect(route('clientes.show', $cliente));

        $this->assertDatabaseHas('cliente_sucursales', [
            'cliente_id' => $cliente->id,
            'distrito_id' => $distrito->id,
        ]);
    }

    public function test_distrito_debe_pertenecer_al_departamento(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create();
        // Olocuilta (La Paz) pero declarando un departamento distinto (San Salvador).
        $olocuilta = Distrito::where('nombre', 'Olocuilta')->firstOrFail();
        $sanSalvador = Departamento::where('codigo', '06')->firstOrFail();

        $this->actingAs($this->usuario('administrador'))
            ->post(route('clientes.sucursales.store', $cliente), $this->datosSucursal([
                'departamento_id' => $sanSalvador->id,
                'distrito_id' => $olocuilta->id,
            ]))
            ->assertSessionHasErrors('distrito_id');

        $this->assertDatabaseCount('cliente_sucursales', 0);
    }

    public function test_cliente_puede_tener_varias_sucursales(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create();
        ClienteSucursal::factory()->count(3)->create(['cliente_id' => $cliente->id]);

        $this->assertCount(3, $cliente->refresh()->sucursales);
    }

    public function test_calleja_varias_salas_mismo_cliente_fiscal(): void
    {
        // Un solo cliente fiscal (mismo NIT/NRC), varias salas.
        $calleja = Cliente::factory()->contribuyente()->create(['nombre' => 'Calleja S.A. de C.V.']);

        foreach (['Sala de prueba Norte', 'Sala de prueba Sur', 'Sala de prueba Oriente'] as $sala) {
            ClienteSucursal::factory()->create(['cliente_id' => $calleja->id, 'nombre' => $sala]);
        }

        $this->assertSame(1, Cliente::where('num_documento', $calleja->num_documento)->count());
        $this->assertCount(3, $calleja->refresh()->sucursales);
    }

    public function test_administrador_puede_crear_sucursal(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create();

        $this->actingAs($this->usuario('administrador'))
            ->post(route('clientes.sucursales.store', $cliente), $this->datosSucursal())
            ->assertRedirect(route('clientes.show', $cliente));

        $this->assertDatabaseHas('cliente_sucursales', [
            'cliente_id' => $cliente->id,
            'nombre' => 'Sala de prueba Norte',
            'requiere_orden_compra' => null, // heredó del cliente
        ]);
    }

    public function test_facturacion_no_puede_crear_sucursal(): void
    {
        // Nueva política: facturación es SOLO lectura en clientes/salas.
        $cliente = Cliente::factory()->contribuyente()->create();

        $this->actingAs($this->usuario('facturacion'))
            ->post(route('clientes.sucursales.store', $cliente), $this->datosSucursal())
            ->assertForbidden();

        $this->assertDatabaseCount('cliente_sucursales', 0);
    }

    public function test_facturacion_no_edita_ni_inactiva_ni_borra_salas(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create();
        $sala = ClienteSucursal::factory()->create(['cliente_id' => $cliente->id, 'nombre' => 'Sala de prueba', 'activo' => true]);
        $facturacion = $this->usuario('facturacion');

        $this->actingAs($facturacion)->get(route('clientes.sucursales.create', $cliente))->assertForbidden();
        $this->actingAs($facturacion)->get(route('clientes.sucursales.edit', [$cliente, $sala]))->assertForbidden();
        $this->actingAs($facturacion)->put(route('clientes.sucursales.update', [$cliente, $sala]), $this->datosSucursal(['nombre' => 'Otro nombre']))->assertForbidden();
        $this->actingAs($facturacion)->patch(route('clientes.sucursales.toggle-activo', [$cliente, $sala]))->assertForbidden();
        $this->actingAs($facturacion)->delete(route('clientes.sucursales.destroy', [$cliente, $sala]))->assertForbidden();

        $sala->refresh();
        $this->assertSame('Sala de prueba', $sala->nombre);
        $this->assertTrue($sala->activo);
        $this->assertNull($sala->deleted_at);
    }

    public function test_sucursal_puede_requerir_orden_compra_propia(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create(['requiere_orden_compra' => false]);

        $this->actingAs($this->usuario('administrador'))
            ->post(route('clientes.sucursales.store', $cliente), $this->datosSucursal(['requiere_orden_compra' => '1']))
            ->assertRedirect();

        $sucursal = $cliente->sucursales()->firstOrFail();
        $this->assertTrue($sucursal->requiere_orden_compra);
        $this->assertTrue($sucursal->requiereOrdenCompra());
    }

    public function test_consulta_no_puede_crear_sucursal(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create();

        $this->actingAs($this->usuario('jefatura'))
            ->post(route('clientes.sucursales.store', $cliente), $this->datosSucursal())
            ->assertForbidden();

        $this->assertDatabaseCount('cliente_sucursales', 0);
    }

    public function test_no_se_gestiona_sucursal_de_otro_cliente(): void
    {
        $clienteA = Cliente::factory()->contribuyente()->create();
        $clienteB = Cliente::factory()->contribuyente()->create();
        $sucursalB = ClienteSucursal::factory()->create(['cliente_id' => $clienteB->id]);

        // Intentar inactivar la sucursal de B usando la ruta de A → 404.
        $this->actingAs($this->usuario('administrador'))
            ->patch(route('clientes.sucursales.toggle-activo', [$clienteA, $sucursalB]))
            ->assertNotFound();
    }

    public function test_sucursal_se_puede_inactivar(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create();
        $sucursal = ClienteSucursal::factory()->create(['cliente_id' => $cliente->id, 'activo' => true]);

        $this->actingAs($this->usuario('administrador'))
            ->patch(route('clientes.sucursales.toggle-activo', [$cliente, $sucursal]))
            ->assertRedirect();

        $this->assertFalse($sucursal->refresh()->activo);
    }
}

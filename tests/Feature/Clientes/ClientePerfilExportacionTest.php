<?php

namespace Tests\Feature\Clientes;

use App\Models\Cliente;
use App\Models\ExportacionClienteProducto;
use App\Models\ExportacionProducto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Perfil de exportación DENTRO de la ficha del cliente.
 *
 * La regla que estas pruebas protegen es que el cliente sigue siendo UNO: no hay un
 * segundo directorio, no se duplica el nombre ni la dirección fiscal, y habilitar o
 * deshabilitar la exportación no crea ni borra registros de cliente.
 */
class ClientePerfilExportacionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['administrador', 'facturacion', 'jefatura'] as $rol) {
            Role::findOrCreate($rol, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function usuario(string $rol = 'administrador'): User
    {
        return User::factory()->create()->assignRole($rol);
    }

    private function producto(array $extra = []): ExportacionProducto
    {
        return ExportacionProducto::create($extra + [
            'nombre_es' => 'Producto de ejemplo 1',
            'nombre_en' => 'Example product 1',
            'unidad' => 'Bolsa',
            'unidades_por_caja' => 144,
            'gramos_por_unidad' => 85,
            'onzas_por_unidad' => 3,
            'precio_caja' => 144.00,
            'peso_neto_caja_kg' => 19.40,
            'peso_bruto_caja_kg' => 20.40,
            'peso_neto_caja_lb' => 42.77,
            'peso_bruto_caja_lb' => 44.97,
            'activo' => true,
        ]);
    }

    // ------------------------------------------- cliente normal vs de exportación

    public function test_un_cliente_nacional_no_muestra_el_bloque_de_exportacion(): void
    {
        $nacional = Cliente::factory()->contribuyente()->create();

        $this->actingAs($this->usuario())->get(route('clientes.show', $nacional))->assertOk()
            ->assertDontSee('Habilitar para exportación')
            ->assertDontSee('FDA del importador');
    }

    public function test_un_cliente_de_exportacion_ofrece_habilitarlo_sin_duplicarlo(): void
    {
        $cliente = Cliente::factory()->exportacion()->create(['nombre' => 'PROVEEDOR ALFA INC']);
        $clientesAntes = Cliente::count();

        $this->actingAs($this->usuario())->get(route('clientes.show', $cliente))->assertOk()
            ->assertSee('Habilitar para exportación');

        $this->actingAs($this->usuario())
            ->post(route('clientes.exportacion.habilitar', $cliente))
            ->assertRedirect(route('clientes.show', $cliente))
            ->assertSessionHas('status');

        // No nació ningún cliente nuevo: solo un perfil colgando del que ya existía.
        $this->assertSame($clientesAntes, Cliente::count());
        $this->assertSame(1, $cliente->exportacionClientes()->count());

        $perfil = $cliente->exportacionClientes()->first();
        $this->assertTrue($perfil->activo);
        $this->assertSame($cliente->id, $perfil->cliente_id);
        // El nombre legal siempre resuelve al directorio, no a una copia editable.
        $this->assertSame('PROVEEDOR ALFA INC', $perfil->nombreLegal());
    }

    public function test_deshabilitar_conserva_perfil_precios_e_historico(): void
    {
        $cliente = Cliente::factory()->exportacion()->create();
        $producto = $this->producto();

        $this->actingAs($this->usuario())->post(route('clientes.exportacion.habilitar', $cliente));
        $perfil = $cliente->exportacionClientes()->first();

        ExportacionClienteProducto::create([
            'exportacion_cliente_id' => $perfil->id,
            'exportacion_producto_id' => $producto->id,
            'precio_caja' => 150.00,
            'activo' => true,
        ]);

        $this->actingAs($this->usuario())
            ->post(route('clientes.exportacion.deshabilitar', $cliente))
            ->assertSessionHas('status');

        $perfil->refresh();
        $this->assertFalse($perfil->activo);
        $this->assertSame(1, $perfil->productos()->count(), 'deshabilitar no puede borrar la lista de precios');

        // Y volver a habilitarlo reutiliza el MISMO perfil, no crea otro.
        $this->actingAs($this->usuario())->post(route('clientes.exportacion.habilitar', $cliente));
        $this->assertSame(1, $cliente->exportacionClientes()->count());
        $this->assertTrue($perfil->fresh()->activo);
    }

    public function test_habilitar_esta_reservado_a_clientes_de_tipo_exportacion(): void
    {
        $nacional = Cliente::factory()->contribuyente()->create();

        $this->actingAs($this->usuario())
            ->post(route('clientes.exportacion.habilitar', $nacional))
            ->assertSessionHasErrors('tipo_cliente');

        $this->assertSame(0, $nacional->exportacionClientes()->count());
    }

    // ------------------------------- ningún dato del cliente se vuelve a pedir

    /**
     * El bloque ya no pide contacto del embarque ni dirección de entrega: eran los
     * mismos datos de la ficha, tecleados otra vez. Lo único propio del perfil es la
     * lista de precios, y no queda ruta para guardar otra cosa.
     */
    public function test_el_bloque_no_repite_ningun_dato_de_la_ficha(): void
    {
        $cliente = Cliente::factory()->exportacion()->create([
            'nombre' => 'IMPORTADOR ESTE INC.',
            'direccion' => '200 OCEAN AVE. SPRINGFIELD NY 10000',
        ]);
        $this->actingAs($this->usuario())->post(route('clientes.exportacion.habilitar', $cliente));

        $resp = $this->actingAs($this->usuario())->get(route('clientes.show', $cliente))->assertOk();

        $resp->assertDontSee('Contacto del embarque');
        $resp->assertDontSee('Dirección de entrega o bodega');
        $resp->assertDontSee('Guardar datos de exportación');
        $resp->assertDontSee('FDA del importador');
        $resp->assertDontSee('name="fda_reg_number"', false);
        $resp->assertDontSee('name="contacto"', false);
        $resp->assertDontSee('name="nombre"', false);
        $resp->assertDontSee('name="num_documento"', false);

        $this->assertFalse(Route::has('clientes.exportacion.update'));
    }

    // -------------------------------------------------------- lista de precios

    /**
     * La ficha MUESTRA la lista de precios, pero ya no la escribe: sus rutas se
     * retiraron (409) y los precios se asignan en Productos › «De exportación».
     */
    public function test_la_ficha_muestra_la_lista_de_precios_y_sus_rutas_viejas_no_la_cambian(): void
    {
        $cliente = Cliente::factory()->exportacion()->create();
        $producto = $this->producto(['nombre_es' => 'PRODUCTO DE EJEMPLO 1']);
        $otro = $this->producto(['nombre_es' => 'PRODUCTO DE EJEMPLO 1 GRANDE', 'unidades_por_caja' => 216]);
        $this->actingAs($this->usuario())->post(route('clientes.exportacion.habilitar', $cliente));
        $asignacion = ExportacionClienteProducto::create([
            'exportacion_cliente_id' => $cliente->exportacionClientes()->first()->id,
            'exportacion_producto_id' => $producto->id,
            'precio_caja' => 160.00,
            'activo' => true,
        ]);

        $this->actingAs($this->usuario())->get(route('clientes.show', $cliente))->assertOk()
            ->assertSee('PRODUCTO DE EJEMPLO 1')
            ->assertSee('160.00')
            ->assertSee(route('productos.exportacion.index'), false);

        // Agregar (también con precio $0 confirmado), cambiar el precio y apagarlo: nada cambia.
        foreach ([['precio_caja' => 175.00], ['precio_caja' => 0, 'confirmar_cero' => 1]] as $datos) {
            $this->actingAs($this->usuario())->post(route('clientes.exportacion.productos.store', $cliente), $datos + [
                'exportacion_producto_id' => $otro->id,
            ])->assertStatus(409);
        }
        $this->actingAs($this->usuario())->patch(route('clientes.exportacion.productos.update', [$cliente, $asignacion]), [
            'precio_caja' => 175.25,
            'confirmar_cero' => 1,
        ])->assertStatus(409);
        $this->actingAs($this->usuario())->patch(route('clientes.exportacion.productos.update', [$cliente, $asignacion]), [
            'toggle_activo' => 1,
        ])->assertStatus(409);

        $this->assertSame(1, ExportacionClienteProducto::count());
        $this->assertSame('160.00', (string) $asignacion->fresh()->precio_caja);
        $this->assertTrue($asignacion->fresh()->activo);
    }

    public function test_tampoco_se_puede_tocar_el_precio_de_otro_cliente(): void
    {
        $clienteA = Cliente::factory()->exportacion()->create();
        $clienteB = Cliente::factory()->exportacion()->create();
        $producto = $this->producto();

        $this->actingAs($this->usuario())->post(route('clientes.exportacion.habilitar', $clienteA));
        $this->actingAs($this->usuario())->post(route('clientes.exportacion.habilitar', $clienteB));

        $perfilB = $clienteB->exportacionClientes()->first();
        $deB = ExportacionClienteProducto::create([
            'exportacion_cliente_id' => $perfilB->id,
            'exportacion_producto_id' => $producto->id,
            'precio_caja' => 100,
            'activo' => true,
        ]);

        $this->actingAs($this->usuario())
            ->patch(route('clientes.exportacion.productos.update', [$clienteA, $deB]), ['precio_caja' => 1])
            ->assertStatus(409);

        $this->assertSame('100.00', (string) $deB->fresh()->precio_caja);
    }

    // -------------------------------------------------------------------- permisos

    public function test_sin_permiso_de_gestion_el_bloque_es_de_solo_lectura(): void
    {
        $cliente = Cliente::factory()->exportacion()->create();
        $this->actingAs($this->usuario())->post(route('clientes.exportacion.habilitar', $cliente));

        $jefa = $this->usuario('jefatura');

        $this->actingAs($jefa)->get(route('clientes.show', $cliente))->assertOk()
            ->assertSee('Exportación')
            ->assertDontSee('Deshabilitar para exportación');

        $this->actingAs($jefa)->post(route('clientes.exportacion.deshabilitar', $cliente))->assertForbidden();
    }
}

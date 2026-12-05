<?php

namespace Tests\Feature\Productos;

use App\Models\Producto;
use App\Models\UnidadMedida;
use App\Models\User;
use Database\Seeders\CatalogosMhSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * La posición en la orden de compra se pone en la ficha del producto: opcional, de 1 a 999,
 * solo quien gestiona productos y queda en la bitácora. Datos inventados.
 */
class ProductoPosicionOcTest extends TestCase
{
    use RefreshDatabase;

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['administrador', 'facturacion', 'jefatura'] as $rol) {
            Role::findOrCreate($rol, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(CatalogosMhSeeder::class);

        $this->producto = Producto::factory()->create(['codigo' => 'PRB-1', 'nombre' => 'Dulce de prueba', 'posicion_oc' => 7]);
    }

    private function usuario(string $rol): User
    {
        return User::factory()->create()->assignRole($rol);
    }

    private function guardar(User $usuario, mixed $posicion)
    {
        return $this->actingAs($usuario)->put(route('productos.update', $this->producto), [
            'codigo' => 'PRB-1',
            'nombre' => 'Dulce de prueba',
            'tipo_producto' => '1',
            'unidad_medida_id' => UnidadMedida::where('nombre', 'Unidad')->value('id'),
            'precio_unitario' => '1.50',
            'tipo_impuesto' => 'gravado',
            'maneja_inventario' => '0',
            'activo' => '1',
            'posicion_oc' => $posicion,
        ]);
    }

    public function test_el_administrador_pone_la_posicion_y_queda_en_la_bitacora(): void
    {
        $admin = $this->usuario('administrador');

        $this->guardar($admin, '3')->assertSessionHasNoErrors()->assertRedirect(route('productos.show', $this->producto));

        $this->assertSame(3, $this->producto->fresh()->posicion_oc);
        $actividad = Activity::where('subject_type', Producto::class)->where('subject_id', $this->producto->id)
            ->where('description', 'actualizó el producto')->latest('id')->firstOrFail();
        $this->assertSame($admin->id, $actividad->causer_id);
        $this->assertSame(3, $actividad->properties['attributes']['posicion_oc']);
        $this->assertSame(7, $actividad->properties['old']['posicion_oc']);
    }

    public function test_vacia_queda_sin_posicion(): void
    {
        $this->guardar($this->usuario('administrador'), '')->assertSessionHasNoErrors();

        $this->assertNull($this->producto->fresh()->posicion_oc);
    }

    public function test_rechaza_lo_que_no_es_un_entero_de_1_a_999(): void
    {
        $admin = $this->usuario('administrador');

        foreach (['0', '-1', '1000', 'abc', '2.5'] as $valor) {
            $this->guardar($admin, $valor)->assertSessionHasErrors('posicion_oc');
            $this->assertSame(7, $this->producto->fresh()->posicion_oc, "Se guardó «{$valor}».");
        }

        $this->guardar($admin, '1000')->assertSessionHasErrors(['posicion_oc' => 'La posición en la orden de compra va de 1 a 999.']);
        $this->guardar($admin, 'abc')->assertSessionHasErrors(['posicion_oc' => 'La posición en la orden de compra tiene que ser un número entero.']);
    }

    public function test_sin_permiso_de_gestionar_productos_da_403_y_no_cambia(): void
    {
        foreach (['facturacion', 'jefatura'] as $rol) {
            $this->guardar($this->usuario($rol), '1')->assertForbidden();
        }

        $this->assertSame(7, $this->producto->fresh()->posicion_oc);
    }

    public function test_el_formulario_y_la_ficha_muestran_la_posicion(): void
    {
        $admin = $this->usuario('administrador');

        $this->actingAs($admin)->get(route('productos.edit', $this->producto))->assertOk()
            ->assertSee('Posición en la orden de compra (opcional)')
            ->assertSee('name="posicion_oc"', false)
            ->assertSee('value="7"', false)
            ->assertSee('Vacío: va al final, por nombre. Con el mismo número salen juntos, por nombre.');

        $this->actingAs($admin)->get(route('productos.show', $this->producto))->assertOk()
            ->assertSee('Posición en la orden de compra</dt><dd>7</dd>', false);

        $this->producto->update(['posicion_oc' => null]);
        $this->actingAs($admin)->get(route('productos.show', $this->producto))->assertOk()
            ->assertSee('Posición en la orden de compra</dt><dd>—</dd>', false);
    }
}

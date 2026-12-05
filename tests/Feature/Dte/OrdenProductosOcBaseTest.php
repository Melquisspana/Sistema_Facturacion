<?php

namespace Tests\Feature\Dte;

use App\Models\Producto;
use App\Models\UnidadMedida;
use App\Support\Dte\OrdenProductosOc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * {@see OrdenProductosOc::rank()} contra la base: la posición sale de `productos.posicion_oc`.
 * Productos y códigos inventados (rango 200…).
 */
class OrdenProductosOcBaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        UnidadMedida::create(['codigo' => '59', 'nombre' => 'Unidad', 'abreviatura' => 'u', 'activo' => true]);
    }

    private function producto(string $nombre, ?string $barra, ?int $posicion): Producto
    {
        return Producto::factory()->create(['nombre' => $nombre, 'codigo_barra' => $barra, 'posicion_oc' => $posicion]);
    }

    public function test_un_archivado_conserva_su_lugar(): void
    {
        $this->producto('Dulce de prueba archivado', '2000000002026', 2)->delete();

        // Una línea vieja de ese producto (por código o por nombre) sigue en su lugar.
        $this->assertSame(2, OrdenProductosOc::rank('2000000002026', 'otro nombre'));
        $this->assertSame(2, OrdenProductosOc::rank(null, 'DULCE DE PRUEBA ARCHIVADO'));
    }

    public function test_uno_sin_posicion_va_al_final(): void
    {
        $this->producto('Dulce de prueba con lugar', '2000000002019', 1);
        $this->producto('Dulce de prueba sin lugar', '2000000002033', null);

        $this->assertSame(1, OrdenProductosOc::rank('2000000002019', 'Dulce de prueba con lugar'));
        $this->assertSame(OrdenProductosOc::FUERA_DE_ORDEN, OrdenProductosOc::rank('2000000002033', 'Dulce de prueba sin lugar'));
    }

    public function test_un_producto_sin_posicion_va_al_final_aunque_otro_se_llame_igual(): void
    {
        $this->producto('Dulce de prueba Ñ', '2000000002040', 4);
        $sinCodigo = $this->producto('dulce de prueba n', null, null);

        $this->assertSame(OrdenProductosOc::FUERA_DE_ORDEN, OrdenProductosOc::rank($sinCodigo->codigo_barra, $sinCodigo->nombre));
    }

    public function test_manda_el_numero_de_la_ficha_aunque_otro_producto_se_llame_igual(): void
    {
        $conCodigo = $this->producto('Dulce de prueba', '2000000002033', 3);
        $sinCodigo = $this->producto('DULCE DE PRUEBA', null, 9);

        $this->assertSame(9, OrdenProductosOc::rank($sinCodigo->codigo_barra, $sinCodigo->nombre));

        // Cambiar el otro no arrastra a este.
        $conCodigo->update(['posicion_oc' => 1]);
        $this->assertSame(9, OrdenProductosOc::rank($sinCodigo->codigo_barra, $sinCodigo->nombre));
        $this->assertSame(1, OrdenProductosOc::rank($conCodigo->codigo_barra, $conCodigo->nombre));
    }

    public function test_un_archivado_no_le_cambia_el_lugar_a_un_activo(): void
    {
        // Vaciado en la ficha, con un archivado que se llama igual y tenía número.
        $this->producto('Mani de prueba', null, 4)->delete();
        $vaciado = $this->producto('Maní de prueba', '2000000002057', 6);
        $vaciado->update(['posicion_oc' => null]);
        $this->assertSame(OrdenProductosOc::FUERA_DE_ORDEN, OrdenProductosOc::rank($vaciado->codigo_barra, $vaciado->nombre));

        // Nuevo, con el nombre de un archivado que tenía número: entra con la ficha vacía.
        $this->producto('Melcocha de prueba', '2000000002064', 2)->delete();
        $nuevo = $this->producto('MELCOCHA DE PRUEBA', null, null);
        $this->assertSame(OrdenProductosOc::FUERA_DE_ORDEN, OrdenProductosOc::rank($nuevo->codigo_barra, $nuevo->nombre));
    }

    public function test_un_cambio_de_posicion_se_ve_despues_de_guardar(): void
    {
        $producto = $this->producto('Dulce de prueba que cambia', '2000000002057', 5);
        $this->assertSame(5, OrdenProductosOc::rank('2000000002057', null));

        $producto->update(['posicion_oc' => 1]);
        $this->assertSame(1, OrdenProductosOc::rank('2000000002057', null));

        $producto->update(['posicion_oc' => null]);
        $this->assertSame(OrdenProductosOc::FUERA_DE_ORDEN, OrdenProductosOc::rank('2000000002057', null));
    }

    public function test_archivar_o_restaurar_no_deja_el_orden_viejo(): void
    {
        $producto = $this->producto('Dulce de prueba restaurado', '2000000002064', 3);
        $producto->delete();
        $this->assertSame(3, OrdenProductosOc::rank('2000000002064', null));

        $producto->restore();
        $producto->forceDelete();
        $this->assertSame(OrdenProductosOc::FUERA_DE_ORDEN, OrdenProductosOc::rank('2000000002064', null));
    }

    public function test_sin_ninguna_posicion_todo_va_al_final(): void
    {
        $this->producto('Dulce de prueba A', '2000000002071', null);
        $this->producto('Dulce de prueba B', null, null);

        $this->assertSame(OrdenProductosOc::FUERA_DE_ORDEN, OrdenProductosOc::rank('2000000002071', 'Dulce de prueba A'));
        $this->assertSame(OrdenProductosOc::FUERA_DE_ORDEN, OrdenProductosOc::rank(null, 'Dulce de prueba B'));
    }

    public function test_muchas_lineas_se_ordenan_con_una_sola_consulta(): void
    {
        foreach (range(1, 6) as $i) {
            $this->producto('Dulce de prueba '.$i, null, $i);
        }

        DB::enableQueryLog();
        foreach (range(1, 6) as $i) {
            $this->assertSame($i, OrdenProductosOc::rank(null, 'Dulce de prueba '.$i));
        }
        $consultas = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], 'posicion_oc'));
        DB::disableQueryLog();

        $this->assertCount(1, $consultas);
    }
}

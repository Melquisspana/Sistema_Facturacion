<?php

namespace Tests\Unit\Dte;

use App\Support\Dte\OrdenProductosOc;
use PHPUnit\Framework\TestCase;

/**
 * La regla del orden de la orden de compra, sin base de datos: {@see OrdenProductosOc::mapasDe()}
 * arma los mapas con una lista y {@see OrdenProductosOc::rankEn()} ubica un producto en ellos.
 * Todos los nombres y códigos son inventados (rango 200…, de uso interno).
 */
class OrdenProductosOcTest extends TestCase
{
    /** [posicion, codigo_barra, nombre], desordenada a propósito. */
    private const LISTA = [
        [3, '2000000002033', 'Dulce de prueba C'],
        [1, '2000000002019', 'Dulce de prueba Ñandú'],
        [17, '2000000002170', 'Merengue de prueba'],
        [9, '2000000002095', 'Dulce de prueba I'],
        [2, null, 'Dulce de prueba sin código'],
    ];

    /** @return array{codigo: array<string, int>, nombre: array<string, int>} */
    private function mapas(array $lista = self::LISTA): array
    {
        return OrdenProductosOc::mapasDe(array_map(
            fn (array $f) => ['posicion' => $f[0], 'codigo_barra' => $f[1], 'nombre' => $f[2]],
            $lista,
        ));
    }

    public function test_ubica_por_codigo_de_barras_en_la_posicion_de_la_lista(): void
    {
        $this->assertSame(1, OrdenProductosOc::rankEn($this->mapas(), '2000000002019', 'lo que sea'));
        $this->assertSame(17, OrdenProductosOc::rankEn($this->mapas(), '2000000002170', 'Merengue de prueba'));
    }

    public function test_el_codigo_de_barras_manda_sobre_el_nombre(): void
    {
        // Código del ítem 9 aunque el nombre sea el del ítem 3.
        $this->assertSame(9, OrdenProductosOc::rankEn($this->mapas(), '2000000002095', 'Dulce de prueba C'));
        // Con espacios alrededor también calza.
        $this->assertSame(9, OrdenProductosOc::rankEn($this->mapas(), ' 2000000002095 ', 'otro'));
    }

    public function test_un_producto_que_no_esta_en_la_lista_va_al_final_por_codigo_y_por_nombre(): void
    {
        // Excluido a propósito: ni su código ni su nombre están en la lista.
        $this->assertSame(OrdenProductosOc::FUERA_DE_ORDEN, OrdenProductosOc::rankEn($this->mapas(), '2000000002187', 'Dulce excluido'));
        $this->assertSame(OrdenProductosOc::FUERA_DE_ORDEN, OrdenProductosOc::rankEn($this->mapas(), null, 'Dulce excluido'));
    }

    public function test_calza_por_nombre_sin_tildes_ni_mayusculas_ni_espacios_de_mas(): void
    {
        $this->assertSame(17, OrdenProductosOc::rankEn($this->mapas(), null, 'merengue de PRUEBA'));
        $this->assertSame(1, OrdenProductosOc::rankEn($this->mapas(), '', '  dulce   de prueba nandu '));
        // Un código que no está en la lista no impide calzar por nombre.
        $this->assertSame(2, OrdenProductosOc::rankEn($this->mapas(), '2000000002200', 'DULCE DE PRUEBA SIN CÓDIGO'));
    }

    public function test_desconocido_o_null_va_al_final(): void
    {
        $this->assertSame(OrdenProductosOc::FUERA_DE_ORDEN, OrdenProductosOc::rankEn($this->mapas(), '0000000000000', 'Producto inexistente'));
        $this->assertSame(OrdenProductosOc::FUERA_DE_ORDEN, OrdenProductosOc::rankEn($this->mapas(), null, null));
        $this->assertSame(OrdenProductosOc::FUERA_DE_ORDEN, OrdenProductosOc::rankEn($this->mapas(), '', ''));
    }

    public function test_con_mapas_vacios_todo_va_al_final(): void
    {
        $vacios = OrdenProductosOc::mapasDe([]);

        $this->assertSame(['codigo' => [], 'nombre' => []], $vacios);
        $this->assertSame(OrdenProductosOc::FUERA_DE_ORDEN, OrdenProductosOc::rankEn($vacios, '2000000002019', 'Dulce de prueba Ñandú'));
        $this->assertSame(OrdenProductosOc::FUERA_DE_ORDEN, OrdenProductosOc::rankEn([], '2000000002019', 'Dulce de prueba Ñandú'));
    }

    public function test_si_dos_filas_se_llaman_igual_o_comparten_codigo_gana_la_posicion_menor(): void
    {
        $mapas = $this->mapas([
            [8, '2000000002088', 'Dulce repetido'],
            [4, '2000000002040', 'DULCE REPETIDO'],
            [12, '2000000002125', 'Dulce con código repetido'],
            [6, '2000000002125', 'Otro nombre'],
        ]);

        $this->assertSame(4, OrdenProductosOc::rankEn($mapas, null, 'dulce repetido'));
        $this->assertSame(6, OrdenProductosOc::rankEn($mapas, '2000000002125', null));
        // Cada código conserva el suyo.
        $this->assertSame(8, OrdenProductosOc::rankEn($mapas, '2000000002088', 'Dulce repetido'));
    }

    /**
     * Con los productos de la base, cada uno conserva SU número aunque otro comparta nombre
     * o código: el que no tiene número va al final.
     *
     * @param  list<array{0: ?int, 1: ?string, 2: string, 3?: bool}>  $productos  [posicion, codigo_barra, nombre, archivado]
     */
    private function mapasDeProductos(array $productos): array
    {
        return OrdenProductosOc::mapasDe(array_map(
            fn (array $p) => ['posicion' => $p[0], 'codigo_barra' => $p[1], 'nombre' => $p[2], 'archivado' => $p[3] ?? false],
            $productos,
        ));
    }

    public function test_un_producto_sin_codigo_conserva_su_numero_aunque_otro_se_llame_igual(): void
    {
        $mapas = $this->mapasDeProductos([
            [3, '2000000002033', 'Dulce de prueba'],
            [9, null, 'DULCE DE PRUEBA'],
        ]);

        $this->assertSame(9, OrdenProductosOc::rankEn($mapas, null, 'Dulce de prueba'));
        $this->assertSame(3, OrdenProductosOc::rankEn($mapas, '2000000002033', 'Dulce de prueba'));
    }

    public function test_un_producto_sin_numero_va_al_final_aunque_otro_comparta_su_nombre(): void
    {
        $mapas = $this->mapasDeProductos([
            [4, null, 'Maní de prueba', true],
            [null, '2000000002040', 'Mani de prueba'],
            [2, '2000000002057', 'Cocada de prueba'],
            [null, null, 'cocada de prueba'],
        ]);

        // Con código: vale el de su código, aunque esté vacío.
        $this->assertSame(OrdenProductosOc::FUERA_DE_ORDEN, OrdenProductosOc::rankEn($mapas, '2000000002040', 'Mani de prueba'));
        // Sin código: vale el suyo, no el del que tiene código y se llama igual.
        $this->assertSame(OrdenProductosOc::FUERA_DE_ORDEN, OrdenProductosOc::rankEn($mapas, null, 'Cocada de prueba'));
    }

    public function test_un_activo_gana_a_un_archivado_con_el_mismo_codigo_o_nombre(): void
    {
        $mapas = $this->mapasDeProductos([
            [3, '2000000002064', 'Alfajor de prueba viejo', true],
            [8, '2000000002064', 'Alfajor de prueba'],
            [1, null, 'Melcocha de prueba', true],
            [null, null, 'Melcocha de prueba'],
        ]);

        $this->assertSame(8, OrdenProductosOc::rankEn($mapas, '2000000002064', 'Alfajor de prueba viejo'));
        $this->assertSame(OrdenProductosOc::FUERA_DE_ORDEN, OrdenProductosOc::rankEn($mapas, null, 'Melcocha de prueba'));
    }

    public function test_un_archivado_conserva_el_lugar_de_sus_lineas_si_ningun_activo_lo_reemplaza(): void
    {
        $mapas = $this->mapasDeProductos([
            [5, '2000000002071', 'Pastel de prueba', true],
            [null, '2000000002088', 'Otro producto de prueba'],
        ]);

        $this->assertSame(5, OrdenProductosOc::rankEn($mapas, '2000000002071', 'Pastel de prueba'));
        $this->assertSame(5, OrdenProductosOc::rankEn($mapas, null, 'PASTEL DE PRUEBA'));
    }

    public function test_la_lista_completa_ordena_como_la_orden_de_compra(): void
    {
        // Desordenados; al ordenar por rank y nombre quedan en la secuencia de la lista.
        $productos = [
            ['Merengue de prueba', '2000000002170'],
            ['Fuera de la lista', '2000000002194'],
            ['Dulce de prueba I', '2000000002095'],
            ['dulce de prueba sin codigo', null],
            ['Dulce de prueba Ñandú', '2000000002019'],
        ];
        $mapas = $this->mapas();

        usort($productos, fn ($a, $b) => [OrdenProductosOc::rankEn($mapas, $a[1], $a[0]), $a[0]]
            <=> [OrdenProductosOc::rankEn($mapas, $b[1], $b[0]), $b[0]]);

        $this->assertSame(
            ['Dulce de prueba Ñandú', 'dulce de prueba sin codigo', 'Dulce de prueba I', 'Merengue de prueba', 'Fuera de la lista'],
            array_column($productos, 0),
        );
    }
}

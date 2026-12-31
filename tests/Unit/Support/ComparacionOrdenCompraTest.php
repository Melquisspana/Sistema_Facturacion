<?php

namespace Tests\Unit\Support;

use App\Models\OrdenCompraRecibida;
use App\Support\Dte\ComparacionOrdenCompra;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * La orden de compra contra lo nuestro: por código de barras, en unidades y sin IVA.
 * No toca la base. Códigos, nombres y precios inventados.
 */
class ComparacionOrdenCompraTest extends TestCase
{
    private const COCADA = '7400000000011';

    private const MANI = '7400000000028';

    private const TURRON = '7400000000035';

    /** @param  list<array{0: string, 1: string, 2: string, 3?: string}>|null  $lineas  código, cantidad, precio y nombre */
    private function orden(?array $lineas, ?string $total = null): OrdenCompraRecibida
    {
        $lineas = $lineas === null ? null : array_map(fn (array $l) => [
            'codigo' => $l[0], 'articulo' => $l[3] ?? 'ARTICULO CORT', 'cantidad' => $l[1], 'precio' => $l[2],
            'total' => bcmul($l[1], $l[2], 2),
        ], $lineas);

        return new OrdenCompraRecibida(['lineas' => $lineas, 'total' => $total]);
    }

    /** @return array{codigo_barra: ?string, nombre: string, cantidad: string, precio: ?string} */
    private function linea(?string $codigo, string $nombre, string $cantidad, ?string $precio = '1.250000'): array
    {
        return ['codigo_barra' => $codigo, 'nombre' => $nombre, 'cantidad' => $cantidad, 'precio' => $precio];
    }

    public function test_los_mismos_codigos_cantidades_y_precios_son_iguales_aunque_el_nombre_y_el_orden_cambien(): void
    {
        $c = ComparacionOrdenCompra::entre(
            $this->orden([[self::MANI, '6.000', '0.8700'], [self::COCADA, '12.000', '1.2500', 'COCADA DE PRU']], '20.22'),
            [$this->linea(self::COCADA, 'Cocada de prueba', '12.0000'), $this->linea(self::MANI, 'Maní de prueba', '6.0000', '0.870000')],
        );

        $this->assertSame(ComparacionOrdenCompra::IGUAL, $c->estado);
        $this->assertSame([], $c->diferencias);
        $this->assertSame(['20.22', '20.22'], [$c->totalOrden, $c->totalNuestro]);
        $this->assertSame([], $c->avisos());
    }

    public function test_dice_producto_por_producto_que_cambia_y_los_dos_montos(): void
    {
        // La orden trae menos cocadas y un turrón que no va; le falta el maní.
        $c = ComparacionOrdenCompra::entre(
            $this->orden([[self::COCADA, '3.000', '1.2500'], [self::TURRON, '3.000', '1.1000', 'TURRON DE PRU']], '7.05'),
            [$this->linea(self::COCADA, 'Cocada de prueba', '15.0000'), $this->linea(self::MANI, 'Maní de prueba', '20.0000', '0.870000')],
            [self::TURRON => 'Turrón de prueba'],
        );

        $this->assertSame(ComparacionOrdenCompra::DISTINTA, $c->estado);
        $this->assertSame([
            ['Cocada de prueba', '3', '15'],
            ['Maní de prueba', '0', '20'],
            ['Turrón de prueba', '3', '0'],
        ], array_map(fn (array $d) => [$d['nombre'], $d['orden'], $d['nuestra']], $c->diferencias));
        $this->assertSame(['7.05', '36.15'], [$c->totalOrden, $c->totalNuestro]);
        $this->assertSame([
            'La orden de compra no es igual a este CCF.',
            'Cocada de prueba: orden 3, CCF 15.',
            'Maní de prueba: orden 0, CCF 20.',
            'Turrón de prueba: orden 3, CCF 0.',
            'La orden suma $7.05 y este CCF $36.15, sin IVA y antes del descuento.',
        ], $c->avisos());
        $this->assertSame('Cocada de prueba: orden 3, pedido 15.', $c->renglones('pedido')[0]);
    }

    public function test_el_producto_que_no_esta_en_productos_sale_con_el_nombre_de_la_orden(): void
    {
        $c = ComparacionOrdenCompra::entre($this->orden([[self::TURRON, '3', '1.1000', 'TURRON DE PRU']]), []);

        $this->assertSame('TURRON DE PRU', $c->diferencias[0]['nombre']);
    }

    public function test_un_codigo_repetido_se_suma_en_los_dos_lados(): void
    {
        $orden = $this->orden([[self::COCADA, '10', '1.2500'], [self::COCADA, '5', '1.2500']]);

        $this->assertSame(ComparacionOrdenCompra::IGUAL, ComparacionOrdenCompra::entre($orden, [$this->linea(self::COCADA, 'Cocada', '15')])->estado);
        $this->assertSame(ComparacionOrdenCompra::IGUAL, ComparacionOrdenCompra::entre($orden,
            [$this->linea(self::COCADA, 'Cocada', '8'), $this->linea(self::COCADA, 'Cocada', '7')])->estado);
        $c = ComparacionOrdenCompra::entre($orden, [$this->linea(self::COCADA, 'Cocada', '10')]);
        $this->assertSame(['Cocada: orden 15, CCF 10.'], $c->renglones());
    }

    public function test_con_la_misma_cantidad_y_otro_precio_dice_los_dos_precios(): void
    {
        $c = ComparacionOrdenCompra::entre($this->orden([[self::COCADA, '12', '1.2500']]), [$this->linea(self::COCADA, 'Cocada', '12', '1.310000')]);

        $this->assertSame(ComparacionOrdenCompra::DISTINTA, $c->estado);
        $this->assertSame(['Cocada: precio en la orden $1.25, en el CCF $1.31.'], $c->renglones());
        $this->assertSame(['12', '12', '1.25', '1.31'], [
            $c->diferencias[0]['orden'], $c->diferencias[0]['nuestra'], $c->diferencias[0]['precio_orden'], $c->diferencias[0]['precio_nuestro'],
        ]);
    }

    /** @return array<string, array{list<array{0: string, 1: string}>, bool}> cantidad y nuestro precio de cada producto (en la orden, 1.0375) */
    public static function centavos(): array
    {
        return [
            // 2 × 1.0375 = 2.08 y 2 × 1.0350 = 2.07.
            'un centavo en toda la orden' => [[['2', '1.0350']], true],
            'dos centavos en un producto' => [[['4', '1.0325']], false],
            'un centavo en cada uno de dos productos' => [[['2', '1.0350'], ['2', '1.0350']], false],
            // Uno de más y otro de menos dan el mismo total, pero no es la misma venta.
            'se compensan entre dos productos' => [[['10', '1.1375'], ['10', '0.9375']], false],
        ];
    }

    /** @param  list<array{0: string, 1: string}>  $nuestras */
    #[DataProvider('centavos')]
    public function test_por_redondeo_se_perdona_un_centavo_y_no_mas(array $nuestras, bool $igual): void
    {
        $codigos = [self::COCADA, self::MANI];
        $c = ComparacionOrdenCompra::entre(
            $this->orden(array_map(fn (array $n, int $i) => [$codigos[$i], $n[0], '1.0375'], $nuestras, array_keys($nuestras))),
            array_map(fn (array $n, int $i) => $this->linea($codigos[$i], 'Producto '.$i, $n[0], $n[1]), $nuestras, array_keys($nuestras)),
        );

        $this->assertSame($igual ? ComparacionOrdenCompra::IGUAL : ComparacionOrdenCompra::DISTINTA, $c->estado);
    }

    public function test_si_las_cantidades_y_los_precios_son_iguales_el_total_guardado_no_la_hace_distinta(): void
    {
        // 30 renglones de 2 × 1.0375: la orden los suma con todos los decimales y el CCF ya redondeados.
        $orden = $lineas = [];
        foreach (range(1, 30) as $n) {
            $codigo = '74000000001'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
            $orden[] = [$codigo, '2', '1.0375'];
            $lineas[] = $this->linea($codigo, 'Producto '.$n, '2', '1.037500');
        }
        $c = ComparacionOrdenCompra::entre($this->orden($orden, '62.25'), $lineas);

        $this->assertSame(ComparacionOrdenCompra::IGUAL, $c->estado);
        $this->assertSame(['62.25', '62.40'], [$c->totalOrden, $c->totalNuestro]);
    }

    public function test_un_producto_nuestro_sin_codigo_de_barras_sale_como_diferencia_y_lo_dice(): void
    {
        $c = ComparacionOrdenCompra::entre(
            $this->orden([[self::COCADA, '12', '1.2500']]),
            [$this->linea(self::COCADA, 'Cocada', '12'), $this->linea(null, 'Maní', '5'), $this->linea('  ', 'Turrón', '2')],
        );

        $this->assertSame(ComparacionOrdenCompra::DISTINTA, $c->estado);
        $this->assertSame([
            'Maní: no tiene código de barras en el sistema y no se puede buscar en la orden (CCF 5).',
            'Turrón: no tiene código de barras en el sistema y no se puede buscar en la orden (CCF 2).',
        ], $c->renglones());
        $this->assertSame([true, true], array_column($c->diferencias, 'sin_codigo'));
    }

    public function test_sin_precios_nuestros_compara_las_cantidades_y_no_inventa_un_monto(): void
    {
        $orden = $this->orden([[self::COCADA, '12', '1.2500']], '15.00');
        $sinPrecio = ['codigo_barra' => self::COCADA, 'nombre' => 'Cocada', 'cantidad' => '12.0000'];

        $igual = ComparacionOrdenCompra::entre($orden, [$sinPrecio]);
        $this->assertSame([ComparacionOrdenCompra::IGUAL, '15.00', null], [$igual->estado, $igual->totalOrden, $igual->totalNuestro]);

        $distinta = ComparacionOrdenCompra::entre($orden, [['cantidad' => '10'] + $sinPrecio]);
        $this->assertSame(ComparacionOrdenCompra::DISTINTA, $distinta->estado);
        // Sin el monto nuestro no se dice ninguno: uno solo no se puede comparar.
        $this->assertSame(['La orden de compra no es igual a este CCF.', 'Cocada: orden 12, CCF 10.'], $distinta->avisos());
        $this->assertSame('cambia 1 producto', $distinta->cuantosCambian());
    }

    public function test_sin_el_total_guardado_suma_los_renglones_de_la_orden(): void
    {
        $c = ComparacionOrdenCompra::entre($this->orden([[self::COCADA, '12', '1.2500'], [self::MANI, '6', '0.8700']]), []);

        $this->assertSame(['20.22', '0.00'], [$c->totalOrden, $c->totalNuestro]);
    }

    /** @return array<string, array{list<mixed>|null}> */
    public static function sinProductos(): array
    {
        return ['no se leyeron' => [null], 'lista vacía' => [[]]];
    }

    /** @param  list<mixed>|null  $lineas */
    #[DataProvider('sinProductos')]
    public function test_la_orden_sin_productos_leidos_no_se_compara_y_pide_revisarla(?array $lineas): void
    {
        $c = ComparacionOrdenCompra::entre($this->orden($lineas), [$this->linea(self::COCADA, 'Cocada', '12')]);

        $this->assertSame(ComparacionOrdenCompra::SIN_LEER, $c->estado);
        $this->assertSame([], $c->diferencias);
        $this->assertSame(['No se pudieron leer los productos de la orden de compra: revisala contra este CCF antes de facturar.'], $c->avisos());
    }

    public function test_una_cantidad_con_decimales_se_compara_exacta(): void
    {
        $orden = $this->orden([[self::COCADA, '2.5', '1.2500']]);

        $this->assertSame(ComparacionOrdenCompra::IGUAL, ComparacionOrdenCompra::entre($orden, [$this->linea(self::COCADA, 'Cocada', '2.5000')])->estado);
        $this->assertSame(['Cocada: orden 2.5, CCF 2.'], ComparacionOrdenCompra::entre($orden, [$this->linea(self::COCADA, 'Cocada', '2')])->renglones());
    }
}

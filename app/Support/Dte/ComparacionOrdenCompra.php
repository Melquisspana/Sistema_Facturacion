<?php

namespace App\Support\Dte;

use App\Models\OrdenCompraRecibida;
use App\Models\PedidoSalaLinea;
use App\Support\Dinero;

/**
 * La orden de compra que llegó por correo contra lo nuestro (las líneas de un CCF o de un
 * pedido), producto por producto. No consulta la base: quien la llama trae la orden, las
 * líneas y los nombres ({@see OrdenCompraRecibida::nombresDeProductos()}).
 *
 * Comprobado con órdenes reales (30/12/2026): el código de barras de la orden es el del
 * producto, la cantidad va en unidades y el costo unitario es nuestro precio sin IVA. El
 * nombre NO coincide (la orden trae otro y cortado): se empareja siempre por código. El
 * total de la orden es la suma de sus renglones antes del descuento general, o sea las
 * ventas del CCF antes del descuento global, nunca su total a pagar.
 *
 * @phpstan-type Linea array{codigo_barra: ?string, nombre: string, cantidad: string|int|float, precio?: string|int|float|null}
 * @phpstan-type Diferencia array{nombre: string, orden: string, nuestra: string, precio_orden: ?string, precio_nuestro: ?string, sin_codigo: bool}
 */
final class ComparacionOrdenCompra
{
    public const IGUAL = 'igual';

    public const DISTINTA = 'distinta';

    /** Llegó por correo pero de su PDF no se leyeron los productos: la revisa una persona. */
    public const SIN_LEER = 'sin_leer';

    /** Lo que se perdona por redondeo, en toda la orden. */
    private const TOLERANCIA = '0.01';

    /**
     * @param  list<Diferencia>  $diferencias  cantidades ya legibles («3», «2.5»); los precios, solo si la cantidad es la misma
     * @param  ?string  $totalNuestro  null si alguna línea vino sin precio
     */
    private function __construct(
        public readonly string $estado,
        public readonly array $diferencias,
        public readonly ?string $totalOrden,
        public readonly ?string $totalNuestro,
    ) {}

    /**
     * @param  iterable<array-key, Linea>  $nuestras  `precio` sin IVA; sin él se comparan solo las cantidades
     * @param  array<array-key, string>  $nombres  [código de barras => nuestro nombre], para lo que trae la orden y nosotros no
     */
    public static function entre(OrdenCompraRecibida $orden, iterable $nuestras, array $nombres = []): self
    {
        $deLaOrden = self::porCodigo('orden', array_map(fn (array $l) => [
            'codigo_barra' => $l['codigo'] ?? null,
            'nombre' => $nombres[$l['codigo'] ?? ''] ?? (string) ($l['articulo'] ?? ''),
            'cantidad' => $l['cantidad'] ?? '0',
            'precio' => $l['precio'] ?? null,
        ], $orden->lineas ?? []));
        $nuestras = self::porCodigo('nuestra', $nuestras);
        $totalOrden = $orden->total ?? self::total($deLaOrden);
        $totalNuestro = self::total($nuestras);
        if ($deLaOrden === []) {
            return new self(self::SIN_LEER, [], $orden->total, $totalNuestro);
        }

        $diferencias = [];
        $soloPrecios = true;
        $porPrecio = '0';
        // Primero lo nuestro, en su orden; al final, lo que solo trae la orden.
        foreach ($nuestras + $deLaOrden as $clave => $producto) {
            $o = $deLaOrden[$clave] ?? null;
            $n = $nuestras[$clave] ?? null;
            $cantidades = [$o['cantidad'] ?? '0', $n['cantidad'] ?? '0'];
            $diferencia = [
                'nombre' => $producto['nombre'],
                'orden' => PedidoSalaLinea::legible($cantidades[0]),
                'nuestra' => PedidoSalaLinea::legible($cantidades[1]),
                'precio_orden' => null,
                'precio_nuestro' => null,
                'sin_codigo' => $n !== null && $n['codigo'] === '',
            ];

            if ($diferencia['sin_codigo'] || Dinero::comparar(...$cantidades) !== 0) {
                $soloPrecios = false;
                $diferencias[] = $diferencia;
            } elseif (isset($o['precio'], $n['precio']) && Dinero::comparar($o['precio'], $n['precio']) !== 0) {
                $porPrecio = Dinero::sumar($porPrecio, ltrim(Dinero::restar($o['monto'], $n['monto']), '-'));
                $diferencias[] = ['precio_orden' => Dinero::precio($o['precio']), 'precio_nuestro' => Dinero::precio($n['precio'])] + $diferencia;
            }
        }
        if ($soloPrecios && Dinero::comparar($porPrecio, self::TOLERANCIA) <= 0) {
            $diferencias = [];
        }

        return new self($diferencias === [] ? self::IGUAL : self::DISTINTA, $diferencias, $totalOrden, $totalNuestro);
    }

    /** «cambia 1 producto», «cambian 11 productos»: la lista se desliza y no se ve entera. */
    public function cuantosCambian(): string
    {
        return count($this->diferencias) === 1 ? 'cambia 1 producto' : 'cambian '.count($this->diferencias).' productos';
    }

    /**
     * Un renglón por producto que cambia: «Cocada: orden 3, CCF 0.». `$nuestro` nombra lo
     * que se compara («CCF», «pedido»).
     *
     * @return list<string>
     */
    public function renglones(string $nuestro = 'CCF'): array
    {
        return array_map(fn (array $d) => $d['nombre'].': '.match (true) {
            $d['sin_codigo'] => 'no tiene código de barras en el sistema y no se puede buscar en la orden ('.$nuestro.' '.$d['nuestra'].').',
            $d['precio_orden'] !== null => 'precio en la orden $'.$d['precio_orden'].', en el '.$nuestro.' $'.$d['precio_nuestro'].'.',
            default => 'orden '.$d['orden'].', '.$nuestro.' '.$d['nuestra'].'.',
        }, $this->diferencias);
    }

    /**
     * Lo que se confirma antes de facturar, un aviso por renglón. Vacío si es igual.
     *
     * @return list<string>
     */
    public function avisos(string $nuestro = 'CCF'): array
    {
        return match ($this->estado) {
            self::IGUAL => [],
            self::SIN_LEER => ['No se pudieron leer los productos de la orden de compra: revisala contra este '.$nuestro.' antes de facturar.'],
            default => array_values(array_filter([
                'La orden de compra no es igual a este '.$nuestro.'.',
                ...$this->renglones($nuestro),
                $this->totalOrden === null || $this->totalNuestro === null ? null
                    : 'La orden suma $'.number_format((float) $this->totalOrden, 2).' y este '.$nuestro.' $'
                        .number_format((float) $this->totalNuestro, 2).', sin IVA y antes del descuento.',
            ])),
        };
    }

    /**
     * Las líneas sumadas por código de barras. Una sin código no se puede emparejar: queda
     * sola, con una clave propia de su lado. La clave lleva letra porque PHP vuelve número
     * un código de solo dígitos.
     *
     * @param  iterable<array-key, Linea>  $lineas
     * @return array<string, array{codigo: string, nombre: string, cantidad: string, monto: ?string, precio: ?string}>
     */
    private static function porCodigo(string $lado, iterable $lineas): array
    {
        $productos = [];
        foreach ($lineas as $i => $l) {
            $codigo = trim((string) $l['codigo_barra']);
            $clave = $codigo !== '' ? 'codigo-'.$codigo : $lado.'-'.$i;
            $precio = isset($l['precio']) ? Dinero::redondear($l['precio'], 4) : null;
            $importe = $precio === null ? null : Dinero::multiplicar($l['cantidad'], $precio);
            $p = $productos[$clave] ?? ['codigo' => $codigo, 'nombre' => $l['nombre'], 'cantidad' => '0', 'importe' => '0', 'monto' => '0.00'];

            $productos[$clave] = [
                'cantidad' => Dinero::sumar($p['cantidad'], $l['cantidad']),
                'importe' => $importe === null || $p['importe'] === null ? null : Dinero::sumar($p['importe'], $importe),
                // Cada renglón se redondea por su lado, como en el CCF y en la orden.
                'monto' => $importe === null || $p['monto'] === null ? null : Dinero::sumar($p['monto'], Dinero::redondear($importe)),
            ] + $p;
        }

        // El precio de un código repetido con dos precios es el promedio de los dos.
        return array_map(fn (array $p) => $p + [
            'precio' => $p['importe'] === null || Dinero::comparar($p['cantidad'], '0') <= 0 ? null
                : Dinero::redondear(Dinero::dividir($p['importe'], $p['cantidad']), 4),
        ], $productos);
    }

    /** @param  array<string, array{monto: ?string}>  $productos */
    private static function total(array $productos): ?string
    {
        $montos = array_column($productos, 'monto');

        return in_array(null, $montos, true) ? null : Dinero::redondear(array_reduce($montos, Dinero::sumar(...), '0'));
    }
}

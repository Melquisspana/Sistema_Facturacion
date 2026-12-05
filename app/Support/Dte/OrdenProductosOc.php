<?php

namespace App\Support\Dte;

use App\Models\Producto;
use App\Support\MemoDePedido;

/**
 * Orden de los productos según la orden de compra del cliente. Lo usan el catálogo de
 * «productos disponibles» y los «productos agregados» del borrador, el CCF al generarse
 * (decide el numItem del JSON oficial y el orden del PDF) y Sacar pedido en Rutas.
 *
 * La posición se guarda en cada producto (`productos.posicion_oc`, de 1 a 999), desde su
 * ficha o con `productos:cargar-orden-oc`. Nada de la lista vive en el código.
 *
 * Regla: se busca primero por código de barras exacto y, si no calza, por nombre
 * normalizado (mayúsculas, sin tildes ni eñe, espacios juntos). Así una línea de un
 * documento, o un producto sin número, toma la posición del producto con su mismo código
 * o con su mismo nombre. Lo que no calza va al final ({@see FUERA_DE_ORDEN}) y se ordena
 * por nombre; con el mismo número también salen juntos, por nombre. Si dos productos
 * comparten nombre o código, gana la posición menor. Cuentan también los archivados:
 * una línea vieja de un producto archivado conserva su lugar.
 */
final class OrdenProductosOc
{
    /** Rank para lo que no está en la orden de compra: va al final. */
    public const FUERA_DE_ORDEN = PHP_INT_MAX;

    private const CLAVE_MEMO = 'productos.orden_oc.mapas';

    /**
     * Posición del producto en la orden de compra (la de `posicion_oc`), o
     * {@see FUERA_DE_ORDEN} si no calza. Primero por código de barras y, si no, por nombre.
     */
    public static function rank(?string $codigoBarra, ?string $nombre): int
    {
        return self::rankEn(self::mapas(), $codigoBarra, $nombre);
    }

    /**
     * La misma regla sobre unos mapas dados ({@see mapasDe()}). No consulta la base.
     *
     * @param  array{codigo?: array<array-key, int>, nombre?: array<array-key, int>}  $mapas
     */
    public static function rankEn(array $mapas, ?string $codigoBarra, ?string $nombre): int
    {
        $codigo = trim((string) $codigoBarra);
        if ($codigo !== '' && isset($mapas['codigo'][$codigo])) {
            return $mapas['codigo'][$codigo];
        }

        $nom = self::normalizar($nombre);
        if ($nom !== '' && isset($mapas['nombre'][$nom])) {
            return $mapas['nombre'][$nom];
        }

        return self::FUERA_DE_ORDEN;
    }

    /**
     * Arma los mapas de búsqueda con filas `['posicion' => int, 'codigo_barra' => ?string,
     * 'nombre' => ?string]`. Si dos filas comparten código o nombre, queda la posición menor.
     *
     * @param  iterable<array{posicion: int|string, codigo_barra?: ?string, nombre?: ?string}>  $filas
     * @return array{codigo: array<array-key, int>, nombre: array<array-key, int>}
     */
    public static function mapasDe(iterable $filas): array
    {
        $mapas = ['codigo' => [], 'nombre' => []];

        foreach ($filas as $fila) {
            $posicion = (int) $fila['posicion'];

            $codigo = trim((string) ($fila['codigo_barra'] ?? ''));
            if ($codigo !== '') {
                $mapas['codigo'][$codigo] = min($mapas['codigo'][$codigo] ?? $posicion, $posicion);
            }

            $nombre = self::normalizar($fila['nombre'] ?? null);
            if ($nombre !== '') {
                $mapas['nombre'][$nombre] = min($mapas['nombre'][$nombre] ?? $posicion, $posicion);
            }
        }

        return $mapas;
    }

    /**
     * Los mapas de la base: una sola consulta por pedido (o por trabajo de la cola), aunque
     * se ordenen muchas líneas. {@see Producto} los olvida al guardarse o borrarse.
     *
     * @return array{codigo: array<array-key, int>, nombre: array<array-key, int>}
     */
    public static function mapas(): array
    {
        return MemoDePedido::actual()->recordar(self::CLAVE_MEMO, fn (): array => self::mapasDe(
            Producto::withTrashed()
                ->whereNotNull('posicion_oc')
                ->toBase()
                ->get(['codigo_barra', 'nombre', 'posicion_oc'])
                ->map(fn (object $p): array => [
                    'posicion' => (int) $p->posicion_oc,
                    'codigo_barra' => $p->codigo_barra,
                    'nombre' => $p->nombre,
                ]),
        ));
    }

    /** Lo llama {@see Producto} al cambiar: el orden nuevo se ve en la consulta siguiente. */
    public static function olvidar(): void
    {
        MemoDePedido::actual()->olvidar(self::CLAVE_MEMO);
    }

    /** Mayúsculas, sin acentos, espacios colapsados: para comparar nombres. */
    private static function normalizar(?string $s): string
    {
        $s = mb_strtoupper(trim((string) $s));
        $s = strtr($s, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N', 'Ü' => 'U']);

        return (string) preg_replace('/\s+/', ' ', $s);
    }
}

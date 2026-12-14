<?php

namespace App\Support\Dte;

use App\Models\Producto;
use App\Support\MemoDePedido;
use Closure;
use Illuminate\Support\Collection;

/**
 * Orden de los productos según la orden de compra del cliente. Lo usan el catálogo de
 * «productos disponibles» y los «productos agregados» del borrador, el CCF al generarse
 * (decide el numItem del JSON oficial y el orden del PDF), Sacar pedido en Rutas y los
 * productos de cada pedido de sala en todas sus pantallas ({@see ordenar()}).
 *
 * La posición se guarda en cada producto (`productos.posicion_oc`, de 1 a 999), desde su
 * ficha o con `productos:cargar-orden-oc`. Nada de la lista vive en el código.
 *
 * Regla: manda el número de la ficha. A {@see rank()} le llegan el código de barras y el
 * nombre de un producto, o de una línea que los copió de su producto:
 * 1. Si un producto tiene ese código de barras, vale SU número; si no tiene, va al final.
 * 2. Si no hay código, o ningún producto lo tiene, se busca por nombre normalizado
 *    (mayúsculas, sin tildes ni eñe, espacios juntos): primero entre los productos sin
 *    código de barras (solo se los encuentra así) y, si no hay ninguno, entre los demás.
 * En cada paso un producto activo gana a uno archivado: un archivado conserva el lugar de
 * sus líneas viejas solo si ningún activo tiene su código o su nombre. Si aun así quedan
 * varios (dos activos sin código que se llaman igual), gana la posición menor.
 *
 * Lo que no calza va al final ({@see FUERA_DE_ORDEN}) y se ordena por nombre; con el mismo
 * número también salen juntos, por nombre.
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
     * Ordena lo que lleva un producto (`$producto` dice cuál, con su código de barras y su
     * nombre) como el CCF y el catálogo de «Sacar pedido»: por {@see rank()} y, con el mismo,
     * por nombre. Lo usan las líneas de los pedidos de sala y de sus envíos, en todas sus
     * pantallas (Melqui, 06/12/2026: «en el orden de la hoja»).
     *
     * @template TValue
     *
     * @param  Collection<array-key, TValue>  $items
     * @param  Closure(TValue): ?Producto  $producto
     * @return Collection<int, TValue>
     */
    public static function ordenar(Collection $items, Closure $producto): Collection
    {
        return $items->sortBy(function ($item) use ($producto) {
            $p = $producto($item);

            return [self::rank($p?->codigo_barra, $p?->nombre), mb_strtoupper((string) $p?->nombre)];
        })->values();
    }

    /**
     * La misma regla sobre unos mapas dados ({@see mapasDe()}). No consulta la base.
     *
     * @param  array{codigo?: array<array-key, int>, nombre?: array<array-key, int>}  $mapas
     */
    public static function rankEn(array $mapas, ?string $codigoBarra, ?string $nombre): int
    {
        // Un código conocido decide aunque su producto no tenga número (va al final).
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
     * Arma los mapas de búsqueda con filas `['posicion' => ?int, 'codigo_barra' => ?string,
     * 'nombre' => ?string, 'archivado' => bool]` (sin `archivado`, cuenta como activo). Para
     * cada código y cada nombre queda la posición del producto que gana según la regla de la
     * clase; si ese no tiene número, {@see FUERA_DE_ORDEN}.
     *
     * @param  iterable<array{posicion: int|string|null, codigo_barra?: ?string, nombre?: ?string, archivado?: bool}>  $filas
     * @return array{codigo: array<array-key, int>, nombre: array<array-key, int>}
     */
    public static function mapasDe(iterable $filas): array
    {
        // clave => [prioridad => posiciones]; gana el grupo de prioridad menor.
        $candidatos = ['codigo' => [], 'nombre' => []];

        foreach ($filas as $fila) {
            $posicion = isset($fila['posicion']) && $fila['posicion'] !== '' ? (int) $fila['posicion'] : null;
            $archivado = empty($fila['archivado']) ? 0 : 1;

            $codigo = trim((string) ($fila['codigo_barra'] ?? ''));
            if ($codigo !== '') {
                $candidatos['codigo'][$codigo][$archivado][] = $posicion;
            }

            $nombre = self::normalizar($fila['nombre'] ?? null);
            if ($nombre !== '') {
                // Primero los que no tienen código de barras: solo se los encuentra por nombre.
                $candidatos['nombre'][$nombre][($codigo === '' ? 0 : 2) + $archivado][] = $posicion;
            }
        }

        return [
            'codigo' => array_map(self::elegir(...), $candidatos['codigo']),
            'nombre' => array_map(self::elegir(...), $candidatos['nombre']),
        ];
    }

    /**
     * Los mapas de la base, con todos los productos (también los archivados y los que no
     * tienen número): una sola consulta por pedido (o por trabajo de la cola), aunque se
     * ordenen muchas líneas. {@see Producto} los olvida al guardarse o borrarse.
     *
     * @return array{codigo: array<array-key, int>, nombre: array<array-key, int>}
     */
    public static function mapas(): array
    {
        return MemoDePedido::actual()->recordar(self::CLAVE_MEMO, fn (): array => self::mapasDe(
            Producto::withTrashed()
                ->toBase()
                ->get(['codigo_barra', 'nombre', 'posicion_oc', 'deleted_at'])
                ->map(fn (object $p): array => [
                    'posicion' => $p->posicion_oc,
                    'codigo_barra' => $p->codigo_barra,
                    'nombre' => $p->nombre,
                    'archivado' => $p->deleted_at !== null,
                ]),
        ));
    }

    /** Lo llama {@see Producto} al cambiar: el orden nuevo se ve en la consulta siguiente. */
    public static function olvidar(): void
    {
        MemoDePedido::actual()->olvidar(self::CLAVE_MEMO);
    }

    /**
     * Del grupo que gana (el de prioridad menor), la posición menor; si ninguno tiene
     * número, al final.
     *
     * @param  array<int, list<?int>>  $porPrioridad
     */
    private static function elegir(array $porPrioridad): int
    {
        ksort($porPrioridad);
        $posiciones = array_filter((array) reset($porPrioridad), fn (?int $p): bool => $p !== null);

        return $posiciones === [] ? self::FUERA_DE_ORDEN : min($posiciones);
    }

    /** Mayúsculas, sin acentos, espacios colapsados: para comparar nombres. */
    private static function normalizar(?string $s): string
    {
        $s = mb_strtoupper(trim((string) $s));
        $s = strtr($s, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N', 'Ü' => 'U']);

        return (string) preg_replace('/\s+/', ' ', $s);
    }
}

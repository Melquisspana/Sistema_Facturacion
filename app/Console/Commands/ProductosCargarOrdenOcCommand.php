<?php

namespace App\Console\Commands;

use App\Models\Producto;
use App\Services\Importacion\EncabezadoNoEncontradoException;
use App\Services\Importacion\LectorCsv;
use App\Support\Dte\OrdenProductosOc;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Carga la posición en la orden de compra (`productos.posicion_oc`) desde un CSV que vive
 * FUERA del repositorio: el orden del cliente es un dato privado.
 *
 * El CSV lleva el encabezado `posicion,codigo_barra,nombre` (el código puede ir vacío). A
 * cada producto, también a los archivados, le toca la posición que le daría la regla de
 * {@see OrdenProductosOc} con la lista del archivo: primero por código de barras y, si no,
 * por nombre.
 *
 * Por defecto NO escribe nada: muestra qué se cargaría, qué ya tiene ese número, qué tiene
 * otro número puesto a mano (eso no se toca nunca) y qué filas no calzan con ningún
 * producto. Con `--aplicar` llena, en una sola transacción, solo los productos sin número.
 * Si el archivo tiene un error, no escribe nada.
 *
 * Por pantalla solo salen números de fila, ids y posiciones; ni nombres ni códigos, porque
 * la salida de un comando termina en registros. Las filas se cuentan como en la hoja: el
 * encabezado es la 1 (las filas vacías no cuentan).
 *
 * Siempre termina comparando, producto por producto, el lugar que le da el archivo con el
 * que le da la base (ya cargada o como quedaría). Con `--aplicar` y alguna diferencia,
 * termina con error para que se revise.
 */
class ProductosCargarOrdenOcCommand extends Command
{
    private const COLUMNAS = ['posicion', 'codigo_barra', 'nombre'];

    protected $signature = 'productos:cargar-orden-oc
        {archivo : CSV con la orden de compra (posicion,codigo_barra,nombre), fuera del repositorio}
        {--aplicar : Escribe las posiciones (sin esto solo muestra lo que haría)}';

    protected $description = 'Carga la posición de cada producto en la orden de compra desde un CSV privado (por defecto, solo muestra lo que haría)';

    public function handle(LectorCsv $lector): int
    {
        try {
            $filas = $this->leer($lector, (string) $this->argument('archivo'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage().' No se escribió nada.');

            return self::FAILURE;
        }

        $aplicar = (bool) $this->option('aplicar');
        $mapasArchivo = OrdenProductosOc::mapasDe($filas);
        $productos = Producto::withTrashed()->orderBy('id')->get();

        // Lo que le toca a cada producto según el archivo (null: no está en la lista).
        $calculadas = $productos->mapWithKeys(function (Producto $p) use ($mapasArchivo) {
            $posicion = OrdenProductosOc::rankEn($mapasArchivo, $p->codigo_barra, $p->nombre);

            return [$p->id => $posicion === OrdenProductosOc::FUERA_DE_ORDEN ? null : $posicion];
        });

        // Solo se llenan los que no tienen número: lo puesto a mano no se toca nunca.
        $porCargar = $productos
            ->filter(fn (Producto $p) => $p->posicion_oc === null && $calculadas[$p->id] !== null)
            ->mapWithKeys(fn (Producto $p) => [$p->id => $calculadas[$p->id]]);
        $cargadas = $aplicar ? $this->cargar($porCargar) : 0;

        $this->informar($productos, $calculadas, $aplicar);
        $sinProducto = $this->filasSinProducto($filas, $productos);

        $this->info($aplicar
            ? 'Cargadas '.$cargadas.' posición(es). Filas del archivo sin producto: '.$sinProducto.'.'
            : 'Se cargarían '.$porCargar->count().' posición(es). Filas del archivo sin producto: '.$sinProducto.'. '
                .'No se escribió nada. Usá --aplicar para cargarlas.');

        $diferencias = $this->diferencias($productos, $calculadas, $mapasArchivo, $aplicar);
        $this->line('Diferencias de orden entre el archivo y la base: '.$diferencias);

        return $aplicar && $diferencias > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Muestra qué pasa con cada producto que está en la lista.
     *
     * @param  Collection<int, Producto>  $productos  como estaban antes de cargar
     * @param  Collection<int, ?int>  $calculadas
     */
    private function informar(Collection $productos, Collection $calculadas, bool $aplicar): void
    {
        foreach ($productos as $p) {
            $posicion = $calculadas[$p->id];
            if ($posicion === null) {
                continue;
            }

            $quien = 'Producto '.$p->id.($p->trashed() ? ' (archivado)' : '');

            if ($p->posicion_oc === null) {
                $this->line($quien.': '.($aplicar ? 'cargada' : 'se cargaría').' la posición '.$posicion.'.');
            } elseif ($p->posicion_oc === $posicion) {
                $this->line($quien.': ya tiene la posición '.$posicion.'.');
            } else {
                $this->line($quien.': tiene la posición '.$p->posicion_oc.' puesta a mano; el archivo dice '.$posicion.'. No se toca.');
            }
        }
    }

    /**
     * Escribe en una transacción, solo en los que siguen sin número (con el producto
     * bloqueado: si alguien le puso uno a mano mientras tanto, se respeta). Cada cambio
     * queda en la bitácora del producto.
     *
     * @param  Collection<int, int>  $porCargar
     */
    private function cargar(Collection $porCargar): int
    {
        return DB::transaction(function () use ($porCargar): int {
            $productos = Producto::withTrashed()->whereKey($porCargar->keys())->whereNull('posicion_oc')->lockForUpdate()->get();

            foreach ($productos as $p) {
                $p->posicion_oc = $porCargar[$p->id];
                $p->save();
            }

            return $productos->count();
        });
    }

    /**
     * Filas del archivo cuyo código o nombre no tiene ningún producto (archivados incluidos).
     *
     * @param  array<int, array{posicion: int, codigo_barra: ?string, nombre: string}>  $filas
     * @param  Collection<int, Producto>  $productos
     */
    private function filasSinProducto(array $filas, Collection $productos): int
    {
        $sinProducto = 0;

        foreach ($filas as $numero => $fila) {
            $mapas = OrdenProductosOc::mapasDe([$fila]);
            $calza = $productos->contains(
                fn (Producto $p) => OrdenProductosOc::rankEn($mapas, $p->codigo_barra, $p->nombre) !== OrdenProductosOc::FUERA_DE_ORDEN
            );

            if (! $calza) {
                $sinProducto++;
                $this->line('Fila '.$numero.': no calza con ningún producto.');
            }
        }

        return $sinProducto;
    }

    /**
     * Cuántos productos quedan en otro lugar que el que les da el archivo: con `--aplicar`,
     * según la base ya cargada; sin él, según cómo quedaría.
     *
     * @param  Collection<int, Producto>  $productos
     * @param  Collection<int, ?int>  $calculadas
     * @param  array{codigo: array<array-key, int>, nombre: array<array-key, int>}  $mapasArchivo
     */
    private function diferencias(Collection $productos, Collection $calculadas, array $mapasArchivo, bool $aplicar): int
    {
        if ($aplicar) {
            OrdenProductosOc::olvidar();
            $enBase = fn (Producto $p): int => OrdenProductosOc::rank($p->codigo_barra, $p->nombre);
        } else {
            $simulados = OrdenProductosOc::mapasDe($productos
                ->map(fn (Producto $p) => [
                    'posicion' => $p->posicion_oc ?? $calculadas[$p->id],
                    'codigo_barra' => $p->codigo_barra,
                    'nombre' => $p->nombre,
                ])
                ->filter(fn (array $fila) => $fila['posicion'] !== null));
            $enBase = fn (Producto $p): int => OrdenProductosOc::rankEn($simulados, $p->codigo_barra, $p->nombre);
        }

        $diferencias = 0;

        foreach ($productos as $p) {
            $enArchivo = OrdenProductosOc::rankEn($mapasArchivo, $p->codigo_barra, $p->nombre);
            $base = $enBase($p);

            if ($enArchivo !== $base) {
                $diferencias++;
                $this->line('Producto '.$p->id.': el archivo lo pone en '.$this->lugar($enArchivo).' y la base en '.$this->lugar($base).'.');
            }
        }

        return $diferencias;
    }

    private function lugar(int $posicion): string
    {
        return $posicion === OrdenProductosOc::FUERA_DE_ORDEN ? 'el final' : 'la posición '.$posicion;
    }

    /**
     * Lee y valida el archivo entero antes de tocar nada.
     *
     * @return array<int, array{posicion: int, codigo_barra: ?string, nombre: string}> número de fila => fila
     */
    private function leer(LectorCsv $lector, string $ruta): array
    {
        if (! is_file($ruta)) {
            throw new RuntimeException('No existe el archivo.');
        }

        try {
            $crudas = $lector->leer($ruta, array_combine(self::COLUMNAS, self::COLUMNAS), self::COLUMNAS);
        } catch (EncabezadoNoEncontradoException) {
            throw new RuntimeException('El encabezado tiene que ser: '.implode(',', self::COLUMNAS).'.');
        }

        if ($crudas === []) {
            throw new RuntimeException('El archivo no tiene filas.');
        }

        $filas = [];
        $errores = [];
        $codigos = [];

        foreach ($crudas as $i => $cruda) {
            $numero = $i + 2;
            $posicion = $cruda['posicion'] ?? '';
            $codigo = $cruda['codigo_barra'] ?? '';
            $nombre = $cruda['nombre'] ?? '';

            if (preg_match('/^\d{1,3}$/', $posicion) !== 1 || (int) $posicion < 1) {
                $errores[] = 'Fila '.$numero.': la posición tiene que ser un número entero de 1 a 999.';
            }
            if ($nombre === '') {
                $errores[] = 'Fila '.$numero.': falta el nombre.';
            } elseif (! mb_check_encoding($nombre, 'UTF-8')) {
                $errores[] = 'Fila '.$numero.': el nombre no está en UTF-8. Guardá el archivo como «CSV UTF-8».';
            }
            if ($codigo !== '' && isset($codigos[$codigo])) {
                $errores[] = 'Fila '.$numero.': el código de barras ya está en la fila '.$codigos[$codigo].'.';
            }
            if ($codigo !== '') {
                $codigos[$codigo] ??= $numero;
            }

            $filas[$numero] = ['posicion' => (int) $posicion, 'codigo_barra' => $codigo !== '' ? $codigo : null, 'nombre' => $nombre];
        }

        if ($errores !== []) {
            foreach ($errores as $error) {
                $this->error($error);
            }

            throw new RuntimeException('El archivo tiene '.count($errores).' error(es).');
        }

        return $filas;
    }
}

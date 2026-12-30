<?php

namespace App\Services\Rutas;

use App\Models\ClienteSucursal;
use App\Models\OrdenCompraRecibida;
use App\Models\PedidoSala;
use App\Models\PedidoSalaEnvio;
use App\Models\PedidoSalaEnvioLinea;
use App\Models\PedidoSalaLinea;
use App\Models\Producto;
use App\Models\User;
use App\Services\Dte\PrecioProductoResolver;
use App\Services\Ppq\SalaSucursalResolver;
use App\Support\Dte\ComparacionOrdenCompra;
use App\Support\Dte\ReglaOrdenCompra;
use App\Support\OrdenCompra;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

/**
 * La orden de compra que llegó por correo contra el pedido de la sala (Melqui, 30/12/2026):
 * una sala mandó 3 de un producto cuando el pedido llevaba 15 y se facturó sin que nadie lo
 * notara. «Llegó de pedidos», la ficha del pedido y el formulario del CCF dicen si es igual o
 * qué cambia ({@see ComparacionOrdenCompra}); si viene mal, «Esperar orden nueva» la descarta
 * y «Volver a usarla» lo deshace.
 *
 * Con un borrador abierto ya no se compara acá: lo hace el editor, contra lo que lleva el CCF
 * ({@see ReglaOrdenCompra::comparacion()}).
 */
class OrdenDelPedido
{
    /** Bitácora de {@see esperarNueva()} y {@see volverAUsar()}, en el pedido y en la orden. */
    public const DESCARTO = 'descartó la orden de compra y espera una nueva';

    public const VOLVIO_A_USAR = 'volvió a usar la orden de compra descartada';

    public function __construct(
        private readonly PrecioProductoResolver $precios,
        private readonly SalaSucursalResolver $salas,
    ) {}

    /**
     * Le agrega a la OC de cada pedido ({@see FacturarPedido::oc()}) lo de la orden del correo,
     * solo si hay algo por facturar y no hay borrador abierto:
     *  - `orden` y `comparacion`: la orden que llegó con la única OC propuesta, y qué cambia;
     *  - `otra_posterior`: después llegó otra con el mismo número y sigue «sin leer»;
     *  - `descartar`: ¿se ofrece «Esperar orden nueva»? De su sala, sin CCF y que no sea igual a
     *    otro pedido de la sala, aunque no venga en `$pedidos` (entonces la orden es de ese);
     *  - `descartadas`: las de su sala que se descartaron después de sacar el pedido y se pueden
     *    volver a usar. Si no hay otra OC, el pedido espera la nueva: ni «OC lista» ni directo.
     *
     * Las consultas son las mismas para un pedido o para todos. Solo una orden distinta busca
     * los precios de su pedido, para mostrar los dos montos.
     *
     * @param  Collection<int, PedidoSala>  $pedidos  con `sala`, `lineas.producto` y `envios.lineas`
     * @param  array<int, array<string, mixed>>  $facturacion  [pedido_id => {@see FacturarPedido::estado()}]
     * @param  array<int, array<string, mixed>>  $oc  [pedido_id => {@see FacturarPedido::oc()} más `directo`]
     * @return array<int, array<string, mixed>>
     */
    public function revisar(Collection $pedidos, array $facturacion, array $oc): array
    {
        $porDecidir = $pedidos->filter(fn (PedidoSala $p) => $facturacion[$p->id]['por_facturar']->isNotEmpty() && $facturacion[$p->id]['borrador'] === null)->keyBy('id');
        $numeros = $porDecidir->filter(fn (PedidoSala $p) => count($oc[$p->id]['propuestas']) === 1)
            ->mapWithKeys(fn (PedidoSala $p) => [$p->id => OrdenCompra::normalizar($oc[$p->id]['propuestas'][0])])->all();
        $ordenes = OrdenCompraRecibida::porNumero($numeros);
        $nombres = OrdenCompraRecibida::nombresDeProductos($ordenes);
        $conOtra = OrdenCompraRecibida::conOtraPosterior($ordenes);
        $conCcf = OrdenCompraRecibida::ccfPorNumero($numeros);
        $descartadas = $this->descartadasPorSala($porDecidir);

        $comparaciones = [];
        $iguales = [];
        foreach ($porDecidir as $pedido) {
            $orden = $ordenes[$numeros[$pedido->id] ?? ''] ?? null;
            if ($orden === null) {
                continue;
            }
            $comparacion = $comparaciones[$pedido->id] = $this->comparar($pedido, $facturacion[$pedido->id]['por_facturar'], $orden, $nombres);
            if ($comparacion->estado === ComparacionOrdenCompra::IGUAL) {
                $iguales[$orden->id] = true;
            }
        }
        $iguales += $this->igualesAOtroDeLaSala(
            $porDecidir->filter(fn (PedidoSala $p) => ($comparaciones[$p->id] ?? null)?->estado === ComparacionOrdenCompra::DISTINTA)
                ->map(fn (PedidoSala $p) => $ordenes[$numeros[$p->id]])->reject(fn (OrdenCompraRecibida $o) => isset($iguales[$o->id])),
            $porDecidir, array_keys($comparaciones), $nombres);

        foreach ($pedidos as $pedido) {
            $comparacion = $comparaciones[$pedido->id] ?? null;
            $orden = $comparacion === null ? null : $ordenes[$numeros[$pedido->id]];
            $distinta = $comparacion?->estado === ComparacionOrdenCompra::DISTINTA;
            $oc[$pedido->id]['orden'] = $orden;
            $oc[$pedido->id]['otra_posterior'] = $orden !== null && in_array($orden->id, $conOtra, true);
            $oc[$pedido->id]['comparacion'] = $distinta ? $this->conMontos($pedido, $orden, $nombres) : $comparacion;
            $oc[$pedido->id]['descartar'] = $orden !== null && ! isset($conCcf[$orden->numero])
                && ! ($distinta && isset($iguales[$orden->id])) && $this->esDeSuSala($orden, $pedido);
            $oc[$pedido->id]['descartadas'] = $porDecidir->has($pedido->id)
                ? ($descartadas[$pedido->cliente_sucursal_id] ?? collect())->filter(fn (OrdenCompraRecibida $o) => self::descartadaDespues($o, $pedido))->values()->all()
                : [];
            if ($oc[$pedido->id]['descartadas'] !== [] && $oc[$pedido->id]['propuestas'] === []) {
                $oc[$pedido->id]['lista'] = $oc[$pedido->id]['directo'] = false;
            }
            // Descartada, y le volvieron a anotar ese número: se decide en el formulario ({@see FacturarPedido::OC_DESCARTADA}).
            if ($orden?->estado === OrdenCompraRecibida::DESCARTADA) {
                $oc[$pedido->id]['directo'] = false;
            }
        }

        return $oc;
    }

    /**
     * Las órdenes del correo de la sala, con qué es cada una contra el pedido (`contra_pedido`),
     * para elegirla en el formulario del CCF.
     *
     * @param  list<array{numero: string, detalle: string}>  $delCorreo  {@see OrdenCompraRecibida::pendientesPorSucursal()}
     * @return list<array{numero: string, detalle: string, contra_pedido: string}>
     */
    public function enElFormulario(PedidoSala $pedido, array $delCorreo): array
    {
        $ordenes = OrdenCompraRecibida::porNumero(array_column($delCorreo, 'numero'));
        $nombres = OrdenCompraRecibida::nombresDeProductos($ordenes);
        $pedido->loadMissing(['lineas.producto', 'envios.lineas', 'envios.dte']);
        $porFacturar = FacturarPedido::estado($pedido)['por_facturar'];

        return array_map(fn (array $o) => $o + ['contra_pedido' => match ($this->comparar($pedido, $porFacturar, $ordenes[$o['numero']], $nombres)->estado) {
            ComparacionOrdenCompra::IGUAL => 'Igual al pedido',
            ComparacionOrdenCompra::DISTINTA => 'Distinta del pedido',
            default => 'No se pudieron leer sus productos: revisala',
        }], $delCorreo);
    }

    /**
     * «Esperar orden nueva»: la orden queda descartada y no se ofrece más. Si su número lo había
     * anotado el vendedor, se le quita al pedido. Los dos quedan en la bitácora. Devuelve false
     * si ya estaba así (doble toque).
     *
     * @throws ValidationException si no es de la sala del pedido, no está leída o ya tiene un CCF
     */
    public function esperarNueva(PedidoSala $pedido, OrdenCompraRecibida $orden, User $usuario): bool
    {
        $cambio = DB::transaction(function () use ($pedido, $orden, $usuario) {
            // El pedido primero, como FacturarPedido::crear(): si se está facturando, espera.
            [$pedido, $orden] = $this->bloquear($pedido, $orden);
            if ($orden->estado === OrdenCompraRecibida::SIN_LEER) {
                throw ValidationException::withMessages(['orden' => 'Esa orden todavía no se pudo leer.']);
            }
            $delPedido = $orden->numero !== null && OrdenCompra::normalizar($pedido->numero_orden_compra) === $orden->numero
                ? $pedido->numero_orden_compra : null;
            // Descartada y con su número otra vez en el pedido (lo volvieron a anotar): se le quita.
            if ($orden->estado === OrdenCompraRecibida::DESCARTADA && $delPedido === null) {
                return false;
            }
            $this->exigirSinCcf($orden);

            if ($delPedido !== null) {
                $pedido->update(['numero_orden_compra' => null]);
            }
            // Con touch(): la que ya estaba descartada también cuenta desde ahora ({@see descartadaDespues()}).
            $orden->fill(['estado' => OrdenCompraRecibida::DESCARTADA, 'cliente_sucursal_id' => $orden->cliente_sucursal_id ?? $pedido->cliente_sucursal_id])->touch();
            $this->auditar(self::DESCARTO, $pedido, $orden, $usuario, ['quitada_del_pedido' => $delPedido]);

            return true;
        }, 3);

        $this->releerLasDeSuSala($pedido, $orden);

        return $cambio;
    }

    /**
     * «Volver a usarla»: deshace {@see esperarNueva()}, con el número en el pedido que lo tenía
     * ({@see devolverElNumero()}). Devuelve false si ya se estaba usando (doble toque).
     *
     * @throws ValidationException si no es de la sala, se descartó antes de este pedido, ya
     *                             llegó otra con su número o ya tiene un CCF
     */
    public function volverAUsar(PedidoSala $pedido, OrdenCompraRecibida $orden, User $usuario): bool
    {
        return DB::transaction(function () use ($pedido, $orden, $usuario) {
            [$pedido, $orden] = $this->bloquear($pedido, $orden);
            if ($orden->estado === OrdenCompraRecibida::LEIDA) {
                return false;
            }
            if ($orden->estado !== OrdenCompraRecibida::DESCARTADA || ! self::descartadaDespues($orden, $pedido)) {
                throw ValidationException::withMessages(['orden' => 'Esa orden no se descartó para este pedido.']);
            }
            if ($orden->numero === null) {
                throw ValidationException::withMessages(['orden' => 'Ya llegó otra orden con ese mismo número: la vieja no se puede volver a usar.']);
            }
            $this->exigirSinCcf($orden);

            $orden->update(['estado' => OrdenCompraRecibida::LEIDA]);
            $otros = $this->devolverElNumero($pedido, $orden)->where('id', '!=', $pedido->id);
            $this->auditar(self::VOLVIO_A_USAR, $pedido, $orden, $usuario);
            foreach ($otros as $otro) {
                activity('pedido_sala')->performedOn($otro)->causedBy($usuario)
                    ->withProperties(['orden_id' => $orden->id, 'numero' => $orden->numero])->log(self::VOLVIO_A_USAR);
            }

            return true;
        }, 3);
    }

    /**
     * El número que «Esperar orden nueva» quitó vuelve al pedido que lo tenía, que puede no ser
     * `$pedido`: «Volver a usarla» sale en todos los de la sala. No, si ya le anotaron otro o ya
     * tiene un CCF ({@see FacturarPedido::sinOcPorSala()}).
     *
     * @return Collection<int, PedidoSala> los que lo recuperaron
     */
    private function devolverElNumero(PedidoSala $pedido, OrdenCompraRecibida $orden): Collection
    {
        $bitacora = Activity::query()->where('log_name', 'orden_compra')->whereMorphedTo('subject', $orden)
            ->whereIn('description', [self::DESCARTO, self::VOLVIO_A_USAR])->orderBy('id')->get();
        $quitadas = $bitacora->where('id', '>', $bitacora->where('description', self::VOLVIO_A_USAR)->max('id') ?? 0)
            ->mapWithKeys(fn (Activity $a) => [$a->properties['pedido_sala_id'] => $a->properties['quitada_del_pedido'] ?? null])->filter();
        $pueden = FacturarPedido::sinOcPorSala($pedido->cliente_sucursal_id)[$pedido->cliente_sucursal_id] ?? [];

        return PedidoSala::whereKey($quitadas->keys()->intersect($pueden)->all())->orderBy('id')->lockForUpdate()->get()
            ->filter(fn (PedidoSala $p) => blank($p->numero_orden_compra))
            ->each(fn (PedidoSala $p) => $p->update(['numero_orden_compra' => $quitadas[$p->id]]));
    }

    /**
     * De estas órdenes, las que son iguales a otro pedido de la sala que no se comparó: la ficha
     * trae un solo pedido, y la lista, los de un día o los que ya salieron. Una consulta para
     * todas, y solo si hay alguna.
     *
     * @param  Collection<int, OrdenCompraRecibida>  $ordenes  [pedido_id => su orden, distinta]
     * @param  Collection<int, PedidoSala>  $pedidos  por id
     * @param  list<int>  $comparados
     * @param  array<array-key, string>  $nombres
     * @return array<int, true> [orden_id => true]
     */
    private function igualesAOtroDeLaSala(Collection $ordenes, Collection $pedidos, array $comparados, array $nombres): array
    {
        $porSala = $ordenes->groupBy(fn (OrdenCompraRecibida $o, int $pedidoId) => $pedidos[$pedidoId]->cliente_sucursal_id);
        $otros = $porSala->isEmpty() ? [] : FacturarPedido::abiertosSinCcf()
            ->whereIn('cliente_sucursal_id', $porSala->keys())->whereKeyNot($comparados)
            ->with(['lineas.producto', 'envios.lineas', 'envios.dte'])->get();

        $iguales = [];
        foreach ($otros as $otro) {
            $anotada = OrdenCompra::normalizar($otro->numero_orden_compra);
            foreach ($porSala[$otro->cliente_sucursal_id] as $orden) {
                if (in_array($anotada, ['', $orden->numero], true)
                    && $this->comparar($otro, FacturarPedido::estado($otro)['por_facturar'], $orden, $nombres)->estado === ComparacionOrdenCompra::IGUAL) {
                    $iguales[$orden->id] = true;
                }
            }
        }

        return $iguales;
    }

    /**
     * Primero contra lo que se va a facturar (lo que llegó y no se facturó) y, si no es igual,
     * contra lo que se pidió: con cualquiera de los dos la orden está bien, y lo que faltó de
     * la fábrica ya se ve en la fila. Solo cantidades: los precios los compara el editor.
     *
     * @param  Collection<int, PedidoSalaEnvio>  $porFacturar
     * @param  array<array-key, string>  $nombres
     */
    private function comparar(PedidoSala $pedido, Collection $porFacturar, OrdenCompraRecibida $orden, array $nombres): ComparacionOrdenCompra
    {
        $lineas = $pedido->lineas->keyBy('id');
        $loQueLlego = $porFacturar->flatMap(fn (PedidoSalaEnvio $e) => $e->lineas)
            ->map(fn (PedidoSalaEnvioLinea $l) => self::linea($lineas[$l->pedido_sala_linea_id]->producto, (string) $l->cantidad));
        $contraLoQueLlego = ComparacionOrdenCompra::entre($orden, $loQueLlego, $nombres);

        return $contraLoQueLlego->estado !== ComparacionOrdenCompra::DISTINTA ? $contraLoQueLlego
            : ComparacionOrdenCompra::entre($orden, $pedido->lineas->map(fn (PedidoSalaLinea $l) => self::linea($l->producto, (string) $l->cantidad)), $nombres);
    }

    /**
     * La orden distinta contra lo pedido, con los precios de la sala, para los dos montos.
     *
     * @param  array<array-key, string>  $nombres
     */
    private function conMontos(PedidoSala $pedido, OrdenCompraRecibida $orden, array $nombres): ComparacionOrdenCompra
    {
        $productos = Producto::withTrashed()->findMany($pedido->lineas->pluck('producto_id'))->keyBy('id');
        $sala = $pedido->sala instanceof ClienteSucursal ? $pedido->sala : null;

        return ComparacionOrdenCompra::entre($orden, $pedido->lineas->map(function (PedidoSalaLinea $l) use ($sala, $productos) {
            $precio = $this->precios->resolverConOrigen($productos[$l->producto_id], $sala?->cliente_id, $sala?->id)['precio'];

            // Sin precio (o en cero) no hay monto que mostrar: el mismo criterio que «Facturar».
            return self::linea($l->producto, (string) $l->cantidad) + ['precio' => (float) $precio > 0 ? $precio : null];
        }), $nombres);
    }

    /** @return array{codigo_barra: ?string, nombre: string, cantidad: string} */
    private static function linea(?Producto $producto, string $cantidad): array
    {
        return ['codigo_barra' => $producto?->codigo_barra, 'nombre' => $producto->nombre ?? 'Un producto', 'cantidad' => $cantidad];
    }

    /**
     * Las descartadas sin CCF de las salas de estos pedidos, la última primero.
     *
     * @param  Collection<int, PedidoSala>  $pedidos
     * @return Collection<int, Collection<int, OrdenCompraRecibida>> [cliente_sucursal_id => órdenes]
     */
    private function descartadasPorSala(Collection $pedidos): Collection
    {
        $salas = $pedidos->pluck('cliente_sucursal_id')->filter()->unique()->values();

        return $salas->isEmpty() || ! OrdenCompraRecibida::instalada() ? collect() : OrdenCompraRecibida::query()->sinCcf()
            ->where('estado', OrdenCompraRecibida::DESCARTADA)->whereIn('cliente_sucursal_id', $salas)
            ->orderByDesc('updated_at')->orderByDesc('id')->get(['id', 'numero', 'cliente_sucursal_id', 'updated_at'])->groupBy('cliente_sucursal_id');
    }

    /** Lo último que le pasa a una descartada es que la descarten: `updated_at` dice cuándo fue. */
    private static function descartadaDespues(OrdenCompraRecibida $orden, PedidoSala $pedido): bool
    {
        return $orden->updated_at->gte($pedido->created_at);
    }

    /** ¿La orden es de la sala del pedido? Si su sala no está en Clientes, no tiene que decir que es de otra. */
    private function esDeSuSala(OrdenCompraRecibida $orden, PedidoSala $pedido): bool
    {
        $sala = $orden->cliente_sucursal_id ?? $this->salas->resolver($orden->sala_codigo)['cliente_sucursal_id'];

        return $pedido->cliente_sucursal_id !== null && ($sala !== null ? $sala === $pedido->cliente_sucursal_id
            : $pedido->sala instanceof ClienteSucursal && ReglaOrdenCompra::salaDistinta($orden->numero, $pedido->sala) === null);
    }

    /**
     * Las dos filas con candado, el pedido primero, y la orden de su sala.
     *
     * @return array{0: PedidoSala, 1: OrdenCompraRecibida}
     */
    private function bloquear(PedidoSala $pedido, OrdenCompraRecibida $orden): array
    {
        $pedido = PedidoSala::whereKey($pedido->id)->lockForUpdate()->firstOrFail();
        $orden = OrdenCompraRecibida::whereKey($orden->id)->lockForUpdate()->firstOrFail();
        if (! $this->esDeSuSala($orden, $pedido)) {
            throw ValidationException::withMessages(['orden' => 'Esa orden no es de la sala de este pedido.']);
        }

        return [$pedido, $orden];
    }

    private function exigirSinCcf(OrdenCompraRecibida $orden): void
    {
        $ccf = OrdenCompraRecibida::ccfPorNumero([$orden->numero])[$orden->numero] ?? null;
        if ($ccf !== null) {
            throw ValidationException::withMessages(['orden' => 'La orden '.$orden->numero.' ya está en un CCF'
                .($ccf->esEditable() ? ' en borrador: eliminá primero ese borrador en Facturación.' : '.')]);
        }
    }

    /**
     * La corregida puede haber caído antes, con el mismo número: quedó «sin leer» y ya se
     * intentó releer. Se olvida ese intento en las de la misma sala (y en las que no se sabe de
     * cuál son), para que la próxima corrida de `ordenes:sincronizar` la lea.
     */
    private function releerLasDeSuSala(PedidoSala $pedido, OrdenCompraRecibida $orden): void
    {
        $sinLeer = OrdenCompraRecibida::query()->where('estado', OrdenCompraRecibida::SIN_LEER)
            ->where(fn ($q) => $q->where('cliente_sucursal_id', $pedido->cliente_sucursal_id)
                ->orWhere('sala_codigo', $orden->sala_codigo)->orWhereNull('sala_codigo'))
            ->get(['id']);
        // Sin each(): se corta con el false que devuelve forget() cuando no hay marca.
        foreach ($sinLeer as $o) {
            Cache::forget($o->marcaRelectura());
        }
    }

    /** @param  array<string, mixed>  $mas  va en la bitácora de los dos */
    private function auditar(string $que, PedidoSala $pedido, OrdenCompraRecibida $orden, User $usuario, array $mas = []): void
    {
        activity('pedido_sala')->performedOn($pedido)->causedBy($usuario)
            ->withProperties(['orden_id' => $orden->id, 'numero' => $orden->numero] + $mas)->log($que);
        activity('orden_compra')->performedOn($orden)->causedBy($usuario)
            ->withProperties(['pedido_sala_id' => $pedido->id, 'numero' => $orden->numero] + $mas)->log($que);
    }
}

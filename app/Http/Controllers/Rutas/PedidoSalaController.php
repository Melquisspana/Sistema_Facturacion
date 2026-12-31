<?php

namespace App\Http\Controllers\Rutas;

use App\Enums\EstadoPedidoSala;
use App\Http\Controllers\Controller;
use App\Http\Requests\Rutas\CorregirPedidoOficinaRequest;
use App\Models\ClienteSucursal;
use App\Models\Dte;
use App\Models\OrdenCompraRecibida;
use App\Models\PedidoSala;
use App\Models\PedidoSalaEnvioLinea;
use App\Models\PedidoSalaLinea;
use App\Models\Ruta;
use App\Services\Rutas\FacturarPedido;
use App\Services\Rutas\OrdenDelPedido;
use App\Services\Rutas\PedidosFabrica;
use App\Services\Rutas\PedidosOficina;
use App\Services\Rutas\PedidosSala;
use App\Services\Rutas\ReglasPedidoSala;
use App\Support\OrdenCompra;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * «Pedidos» de la oficina: la lista con filtros por fecha, ruta y sala, y el detalle, donde
 * se agrega la OC y se ve lo que mandó la fábrica (sus envíos, vigentes y anulados). Desde
 * el 13/11/2026 la oficina también lo corrige o lo anula ({@see PedidosOficina}).
 */
class PedidoSalaController extends Controller
{
    public function index(Request $request): View
    {
        $filtros = $request->validate([
            'estado' => ['nullable', Rule::in([...array_column(EstadoPedidoSala::cases(), 'value'), 'todos'])],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
            'ruta_id' => ['nullable', 'integer'],
            'sala' => ['nullable', 'string', 'max:100'],
            'salida' => ['nullable', 'integer'],
            'mandado_el' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $estado = $filtros['estado'] ?? '';

        $pedidos = PedidoSala::query()
            ->with(['sala:id,nombre,codigo', 'ruta:id,nombre', 'salida:id,ruta_id', 'salida.ruta:id,nombre', 'sacadoPor:id,nombre'])
            ->withCount('lineas')
            ->when($estado !== 'todos', fn (Builder $q) => $estado === ''
                ? $q->where('estado', '!=', EstadoPedidoSala::Anulado->value)
                : $q->where('estado', $estado))
            ->when($filtros['desde'] ?? null, fn (Builder $q, $f) => $q->whereDate('fecha', '>=', $f))
            ->when($filtros['hasta'] ?? null, fn (Builder $q, $f) => $q->whereDate('fecha', '<=', $f))
            ->when($filtros['ruta_id'] ?? null, fn (Builder $q, $r) => $q->where('ruta_id', $r))
            ->when($filtros['salida'] ?? null, fn (Builder $q, $s) => $q->where('salida_ruta_id', $s))
            // Lo que llegó ese día: un envío VIGENTE de la fábrica con esa fecha.
            ->when($filtros['mandado_el'] ?? null, fn (Builder $q, $f) => $q->whereHas('envios', fn (Builder $e) => $e
                ->whereNull('anulado_en')->whereDate('fecha', $f)))
            // La sala por nombre o código; la tienda nueva, por el nombre que escribió el vendedor.
            ->when($filtros['sala'] ?? null, fn (Builder $q, $texto) => $q->where(fn (Builder $w) => $w
                ->whereHas('sala', fn (Builder $s) => $s
                    ->where('nombre', 'like', '%'.addcslashes($texto, '%_\\').'%')
                    ->orWhere('codigo', 'like', '%'.addcslashes($texto, '%_\\').'%'))
                ->orWhere('sala_nueva_nombre', 'like', '%'.addcslashes($texto, '%_\\').'%')))
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        return view('rutas.pedidos.index', [
            'pedidos' => $pedidos,
            'rutas' => Ruta::orderBy('nombre')->get(['id', 'nombre']),
            'filtrado' => array_filter($filtros, fn ($v) => $v !== null && $v !== '') !== [],
        ]);
    }

    public function show(Request $request, PedidoSala $pedido, FacturarPedido $facturar, PedidosFabrica $fabrica): View
    {
        Gate::authorize('view', $pedido);
        $pedido->load(['sala:id,cliente_id,nombre,codigo,requiere_orden_compra', 'sala.cliente:id,requiere_orden_compra', 'ruta:id,nombre', 'salida', 'salida.ruta:id,nombre', 'sacadoPor:id,nombre', 'registradoPor:id,name',
            // Los productos, también los de cada envío, en el orden de la hoja del cliente.
            'lineas' => PedidoSalaLinea::enOrdenDeLaHoja(...), 'lineas.producto:id,codigo_barra,codigo,nombre', 'lineas.envioLineasVigentes',
            'envios' => fn ($q) => $q->orderBy('numero'), 'envios.lineas' => PedidoSalaEnvioLinea::enOrdenDeLaHoja(...), 'envios.lineas.linea.producto:id,codigo_barra,nombre',
            'envios.registradoPor:id,name', 'envios.anuladoPor:id,name', 'envios.dte']);

        // `regresa`: por producto_id, llegó − facturado en los CCF vigentes (FacturarPedido::regresa).
        // `oc`: para «Facturar», con la misma regla que «Llegó de pedidos»; solo a quien factura.
        // `volvio`: la auditoría de «Volvió a la fábrica» (cuándo, por qué y quién), o null.
        return view('rutas.pedidos.show', [
            'pedido' => $pedido,
            'regresa' => $facturar->regresa($pedido),
            'oc' => Gate::allows('create', Dte::class) ? self::ocParaFacturar($pedido) : null,
            'volvio' => $pedido->estado === EstadoPedidoSala::Volvio ? ($fabrica->volvieron([$pedido->id])[$pedido->id] ?? null) : null,
            // «Volver» (28/11/2026): abierto desde la historia de su sala (`?desde=sala`), vuelve a
            // ella; si no, a «Todos los pedidos». Solo esa marca, y la sala es la del pedido: nada
            // de la dirección que llega se usa para volver.
            'volver' => $request->query('desde') === 'sala' && $pedido->sala !== null
                ? ['url' => route('rutas.clientes.show', $pedido->sala), 'texto' => 'Volver a la sala']
                : ['url' => route('rutas.pedidos.index'), 'texto' => 'Volver a pedidos'],
        ]);
    }

    /**
     * La OC del pedido, si «Facturar» va directo al borrador ({@see FacturarPedido::oc()} y
     * {@see FacturarPedido::vaDirecto()}) y si la orden del correo es igual al pedido
     * ({@see OrdenDelPedido::revisar()}), con `sala.cliente`, `lineas.producto`, `envios.lineas` y
     * `envios.dte` ya cargados.
     *
     * @return array<string, mixed>
     */
    private static function ocParaFacturar(PedidoSala $pedido): array
    {
        $estado = FacturarPedido::estado($pedido);
        $numero = OrdenCompra::normalizar($pedido->numero_orden_compra);
        $oc = FacturarPedido::oc($pedido, $estado, OrdenCompraRecibida::pendientesPorSucursal()[$pedido->cliente_sucursal_id] ?? [],
            OrdenCompraRecibida::ccfPorNumero([$numero])[$numero] ?? null,
            FacturarPedido::otroSinOc($pedido, FacturarPedido::sinOcPorSala($pedido->cliente_sucursal_id)));

        $oc['directo'] = FacturarPedido::vaDirecto($pedido, $estado, $oc, FacturarPedido::emisorSolo());

        return app(OrdenDelPedido::class)->revisar(collect([$pedido]), [$pedido->id => $estado], [$pedido->id => $oc])[$pedido->id];
    }

    /**
     * La hoja de lo que salió: el sugerido en limpio para imprimir. Todo lo que pidió el
     * vendedor, lo que llegó en cada envío vigente y una «F» en lo que faltó. Sin precios.
     * `fecha` es el día que se miraba en «Llegó de la fábrica», para volver a ese día.
     */
    public function hoja(Request $request, PedidoSala $pedido, FacturarPedido $facturar): View
    {
        Gate::authorize('view', $pedido);
        $fecha = $request->validate([
            'fecha' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'fecha.date_format' => 'Elegí un día válido.',
        ])['fecha'] ?? null;

        return view('rutas.pedidos.hoja', self::datosHoja($pedido, $facturar, $fecha));
    }

    /**
     * Lo que lleva la hoja. La usan la oficina (acá) y el vendedor desde «Por entregar».
     *
     * @return array{pedido: PedidoSala, regresa: array, volverAl: ?string}
     */
    public static function datosHoja(PedidoSala $pedido, FacturarPedido $facturar, ?string $fecha): array
    {
        $pedido->load(['sala:id,nombre,codigo', 'ruta:id,nombre', 'salida:id,ruta_id', 'salida.ruta:id,nombre', 'sacadoPor:id,nombre',
            'lineas' => PedidoSalaLinea::enOrdenDeLaHoja(...), 'lineas.producto:id,codigo_barra,codigo,nombre', 'lineas.envioLineasVigentes', 'envios' => fn ($q) => $q->whereNull('anulado_en')->orderBy('numero'), 'envios.lineas', 'envios.dte']);

        return [
            'pedido' => $pedido,
            'regresa' => $facturar->regresa($pedido),
            // Sin día, a todo lo pendiente: así abre «Llegó de pedidos» (24/11/2026).
            'volverAl' => $fecha,
        ];
    }

    /** Agregar o corregir la OC, que suele llegar después por EDI. Avisa si su forma no cuadra. */
    public function ordenCompra(Request $request, PedidoSala $pedido, PedidosSala $pedidos): RedirectResponse
    {
        $datos = $request->validate(['numero_orden_compra' => ['nullable', 'string', 'max:30']], [
            'numero_orden_compra.max' => 'El número de orden de compra puede tener hasta 30 caracteres.',
        ]);
        $pedido = $pedidos->cambiarOrdenCompra($pedido, $datos['numero_orden_compra'] ?? null, $request->user());
        $avisos = $pedido->avisosOrdenCompra();

        return redirect()->route('rutas.pedidos.show', $pedido)->with('status', trim(
            ($pedido->numero_orden_compra ? 'Orden de compra guardada.' : 'Orden de compra quitada.')
            .($avisos ? ' Revisala: '.implode(' ', $avisos) : '')
        ));
    }

    /**
     * «Corregir»: la sala (con un buscador `?q=` que recarga, como en la tienda nueva) y las
     * cantidades de lo que falta mandar. Lo que se puede, lo dice {@see PedidosOficina}.
     */
    public function corregir(Request $request, PedidoSala $pedido, PedidosFabrica $fabrica): View|RedirectResponse
    {
        Gate::authorize('corregirEnOficina', $pedido);
        $pedido = $this->paraFormulario($pedido, $fabrica);
        // Lo que no se corrige (el pedido web, o cerrado y facturado): de vuelta con el porqué.
        if (($porQue = ReglasPedidoSala::porQueNoCorrigeLaOficina($pedido)) !== null) {
            return redirect()->route('rutas.pedidos.show', $pedido)->with('error', $porQue);
        }
        $texto = trim((string) ($request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? ''));
        $salas = mb_strlen($texto) >= 2 && ! $pedido->esTiendaNueva()
            ? ClienteSucursal::query()->buscarTexto($texto)->where('activo', true)
                ->whereKeyNot([...PedidosSala::salasSinPedidos(), $pedido->cliente_sucursal_id])
                ->with(['cliente:id,nombre', 'distrito:id,nombre'])->orderBy('nombre')->limit(20)->get()
            : collect();

        return view('rutas.pedidos.corregir', [
            'pedido' => $pedido,
            'texto' => $texto,
            'salas' => $salas,
        ]);
    }

    public function guardarCorreccion(CorregirPedidoOficinaRequest $request, PedidoSala $pedido, PedidosOficina $oficina, PedidosSala $pedidos): RedirectResponse
    {
        $pedido = $oficina->corregir($pedido, $request->validated(), $request->user());
        $avisos = $pedidos->avisosCantidad($pedido);

        return redirect()->route('rutas.pedidos.show', $pedido)
            ->with('status', trim('Pedido corregido: «'.$pedido->nombreSala().'».'.($avisos ? ' '.implode(' ', $avisos) : '')));
    }

    /** «Anular»: el motivo y la confirmación. Si no se anula, de vuelta al pedido con el porqué. */
    public function confirmarAnular(PedidoSala $pedido, PedidosFabrica $fabrica): View|RedirectResponse
    {
        Gate::authorize('corregirEnOficina', $pedido);
        $pedido = $this->paraFormulario($pedido, $fabrica);
        if (($porQue = ReglasPedidoSala::porQueNoAnulaLaOficina($pedido)) !== null) {
            return redirect()->route('rutas.pedidos.show', $pedido)->with('error', $porQue);
        }

        return view('rutas.pedidos.anular', ['pedido' => $pedido]);
    }

    public function anular(Request $request, PedidoSala $pedido, PedidosOficina $oficina): RedirectResponse
    {
        Gate::authorize('corregirEnOficina', $pedido);
        $datos = $request->validate([
            'version' => ['required', 'string', 'size:64'],
            'motivo' => ['required', 'string', 'max:500'],
        ], [
            'version.*' => 'Volvé a abrir el pedido y anulalo de nuevo.',
            'motivo.required' => 'Escribí por qué se anula.',
            'motivo.max' => 'El motivo puede tener hasta 500 caracteres.',
        ]);
        $oficina->anular($pedido, $datos['version'], $datos['motivo'], $request->user());

        return redirect()->route('rutas.pedidos.show', $pedido)->with('status', 'Pedido de «'.$pedido->nombreSala().'» anulado.');
    }

    /**
     * «No mandar lo que falta» (30/11/2026, P4): el motivo, con lo que falta a la vista. Si no
     * se puede, de vuelta al pedido con el porqué.
     */
    public function confirmarNoMandar(PedidoSala $pedido, PedidosFabrica $fabrica): View|RedirectResponse
    {
        Gate::authorize('corregirEnOficina', $pedido);
        $pedido = $this->paraFormulario($pedido, $fabrica);
        if (($porQue = ReglasPedidoSala::porQueNoCierraLaOficina($pedido)) !== null) {
            return redirect()->route('rutas.pedidos.show', $pedido)->with('error', $porQue);
        }

        return view('rutas.pedidos.no-mandar', ['pedido' => $pedido]);
    }

    public function noMandar(Request $request, PedidoSala $pedido, PedidosOficina $oficina): RedirectResponse
    {
        Gate::authorize('corregirEnOficina', $pedido);
        $datos = $request->validate([
            'version' => ['required', 'string', 'size:64'],
            'motivo' => ['required', 'string', 'max:200'],
        ], [
            'version.*' => 'Volvé a abrir el pedido y probá de nuevo.',
            'motivo.required' => 'Escribí por qué no se manda lo que falta.',
            'motivo.string' => 'Escribí por qué no se manda lo que falta.',
            'motivo.max' => PedidosFabrica::MOTIVO_LARGO,
        ]);
        $oficina->noMandarLoQueFalta($pedido, $datos['version'], $datos['motivo'], $request->user());

        return redirect()->route('rutas.pedidos.show', $pedido)->with('status', 'Lo que falta del pedido de «'.$pedido->nombreSala().'» no se manda.');
    }

    /** Con lo que piden los formularios: las líneas con lo mandado, los envíos con su CCF y la versión. */
    private function paraFormulario(PedidoSala $pedido, PedidosFabrica $fabrica): PedidoSala
    {
        return $pedido->load($fabrica->relaciones())
            ->load(['sala:id,nombre,codigo', 'lineas' => PedidoSalaLinea::enOrdenDeLaHoja(...), 'lineas.producto:id,codigo_barra,nombre,codigo', 'envios.dte']);
    }
}

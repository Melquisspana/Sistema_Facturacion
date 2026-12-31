<?php

namespace App\Http\Controllers\Facturacion;

use App\DataTransferObjects\Dte\Salida\EventoInvalidacionData;
use App\Enums\AmbienteHacienda;
use App\Enums\CondicionPago;
use App\Enums\EstadoDte;
use App\Enums\ModalidadNotaCredito;
use App\Enums\MotivoAnulacion;
use App\Enums\TipoAnulacionMh;
use App\Enums\TipoCliente;
use App\Enums\TipoDte;
use App\Enums\TipoImpuesto;
use App\Enums\TipoItemExportacion;
use App\Enums\TipoNotaCredito;
use App\Exceptions\Dte\AnulacionException;
use App\Exceptions\Dte\DocumentoInmutableException;
use App\Exceptions\Dte\DteEmisionEnCursoException;
use App\Exceptions\Dte\DteEvidenciaProtegidaException;
use App\Exceptions\Dte\DteInvalidacionException;
use App\Exceptions\Dte\DteJsonException;
use App\Exceptions\Dte\DteJsonInvalidoException;
use App\Exceptions\Dte\DteTransmisionException;
use App\Exceptions\Dte\GeneracionException;
use App\Exceptions\Dte\OrdenCompraRequeridaException;
use App\Exceptions\Dte\SaldoAcreditableExcedidoException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Dte\ActualizarLineaDteRequest;
use App\Http\Requests\Dte\AgregarLineaDteRequest;
use App\Http\Requests\Dte\CrearBorradorRequest;
use App\Http\Requests\Dte\RevertirConNotaCreditoRequest;
use App\Http\Requests\Dte\TransmitirInvalidacionRequest;
use App\Models\CatalogoMh;
use App\Models\Cliente;
use App\Models\ClientePerfilDocumento;
use App\Models\ClienteSucursal;
use App\Models\Cobros\CobroAjuste;
use App\Models\Correlativo;
use App\Models\Dte;
use App\Models\DteEnvio;
use App\Models\DteLinea;
use App\Models\Empresa;
use App\Models\Establecimiento;
use App\Models\Exportacion;
use App\Models\OrdenCompraRecibida;
use App\Models\PedidoSala;
use App\Models\PpqAlbaran;
use App\Models\Producto;
use App\Models\PuntoVenta;
use App\Rules\SinNotacionCientifica;
use App\Services\Cobros\DevolucionesAlbaran;
use App\Services\Cobros\NotaCreditoAjuste;
use App\Services\Dte\AlbaranNotaCreditoService;
use App\Services\Dte\ArchivoEntregaDteService;
use App\Services\Dte\BusquedaCcfParaNotaCredito;
use App\Services\Dte\BusquedaDocumentoReemplazo;
use App\Services\Dte\CopiaDeAceptadoTardio;
use App\Services\Dte\DteAnulacionService;
use App\Services\Dte\DteBorradorService;
use App\Services\Dte\DteGeneracionService;
use App\Services\Dte\DteInvalidacionMockService;
use App\Services\Dte\DteInvalidacionService;
use App\Services\Dte\DteJsonService;
use App\Services\Dte\DteTransmisionResiliente;
use App\Services\Dte\DteTransmisionService;
use App\Services\Dte\EnvioDteCorreoService;
use App\Services\Dte\FirmaTransmisionDte;
use App\Services\Dte\PdfConOrdenCompra;
use App\Services\Dte\PerfilDocumentoResolver;
use App\Services\Dte\PrecioProductoResolver;
use App\Services\Dte\PreflightEmisionProduccion;
use App\Services\Dte\PreflightEmisionProduccionExportacion;
use App\Services\Dte\PreflightEmisionProduccionFactura;
use App\Services\Dte\Refacturacion;
use App\Services\Dte\SaldoMontoCcf;
use App\Services\Dte\ValidadorReglasInvalidacion;
use App\Services\Exportaciones\VincularFexALista;
use App\Services\Rutas\FacturarPedido;
use App\Services\Rutas\OrdenDelPedido;
use App\Support\Contabilidad\CorreoContabilidad;
use App\Support\Dinero;
use App\Support\Dte\ArchivoEntregaDte;
use App\Support\Dte\CandadoEmisionDte;
use App\Support\Dte\CondicionOperacion;
use App\Support\Dte\CorreoReceptorDte;
use App\Support\Dte\DatosExportacionPresentacion;
use App\Support\Dte\OpcionesInvalidacion;
use App\Support\Dte\OrdenProductosOc;
use App\Support\Dte\PlazoNotaCredito;
use App\Support\Dte\PoliticaInvalidacion;
use App\Support\Dte\ReceptorExportacionPresentacion;
use App\Support\Dte\ReglaOrdenCompra;
use App\Support\Dte\ResuelveEmisorUnico;
use App\Support\HoraNegocio;
use App\Support\NumeroAlbaran;
use Barryvdh\DomPDF\Facade\Pdf;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * UI de Facturación — borradores CCF (tipo 03). Toda la lógica de cálculo y
 * persistencia vive en DteBorradorService; aquí solo se orquesta la pantalla.
 *
 * Alcance actual: solo CCF. Factura 01 y exportación 11 llegan en pasos posteriores.
 */
class DteController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly DteBorradorService $borradores,
        private readonly EnvioDteCorreoService $envioCorreo,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Dte::class);

        $filtros = [
            'q' => trim((string) $request->input('q', '')),
            'tipo_dte' => $request->input('tipo_dte'),
            'estado' => $request->input('estado'),
            'cliente_id' => $request->input('cliente_id'),
            'cliente_sucursal_id' => $request->input('cliente_sucursal_id'),
            'fecha_desde' => self::fechaDeFiltro($request->input('fecha_desde')),
            'fecha_hasta' => self::fechaDeFiltro($request->input('fecha_hasta')),
        ];

        // Jefatura ve solo lo que Hacienda ya procesó (aceptados y anulados), sin filtro de
        // estado: lo impone el servidor aunque cambie la URL (12/11/2026).
        $soloProcesados = $request->user()->abreDocumentosComoPdf();
        if ($soloProcesados) {
            $filtros['estado'] = null;
        }

        $dtes = Dte::query()
            ->select('dtes.*')
            // Listado OPERATIVO: muestra el ambiente ACTIVO de ESTA instalación (config
            // ('dte.ambiente')) — '00' en desarrollo/APITEST, '01' en el servidor de
            // producción — con TODOS sus estados (borrador incluido), para poder seguir
            // trabajando. Nunca mezcla ambos ambientes en la misma vista por defecto. El
            // filtro fijo a SIEMPRE producción real es exclusivo del Dashboard (negocio);
            // acá forzarlo ocultaría los borradores/generados recién creados en desarrollo.
            ->ambienteOperativoActual()
            // Los RECHAZADOS ARCHIVADOS quedan fuera de la operación diaria: se ven solo
            // con el filtro dedicado (estado=rechazados_archivados) o desde Auditoría. El
            // acceso por URL directa a la ficha nunca se filtra.
            ->when($filtros['estado'] !== 'rechazados_archivados', fn ($qb) => $qb->noArchivados())
            ->when($soloProcesados, fn ($qb) => $qb->procesadoPorHacienda())
            // Estado del ÚLTIMO envío de correo por documento (badge del listado), como
            // subquery para no caer en N+1. Solo lectura.
            ->addSelect(['ultimo_envio_estado' => DteEnvio::select('estado')
                ->whereColumn('dte_id', 'dtes.id')
                ->latest('id')
                ->limit(1)])
            // La etiqueta «De Claude», también en la misma consulta.
            ->withExists('marcaDeClaude')
            ->with(['cliente', 'clienteSucursal', 'dteRelacionado.cliente', 'dteRelacionado.clienteSucursal'])
            ->when($filtros['tipo_dte'], fn ($qb, $v) => $qb->where('tipo_dte', $v))
            ->when($filtros['estado'], function ($qb, $v) {
                // "pendientes": documento todavía no tiene un resultado FINAL de Hacienda (ni
                // aceptado ni rechazado) ni fue invalidado. No es un estado real de EstadoDte,
                // es un valor especial de filtro que agrupa borrador+generado+firmado+enviado.
                if ($v === 'pendientes') {
                    return $qb->whereIn('estado', [
                        EstadoDte::Borrador->value,
                        EstadoDte::Generado->value,
                        EstadoDte::Firmado->value,
                        EstadoDte::Enviado->value,
                    ]);
                }

                // "rechazados_invalidados": agrupa ambos estados finales negativos (rechazado
                // por Hacienda o invalidado/anulado internamente) en un solo acceso rápido.
                if ($v === 'rechazados_invalidados') {
                    return $qb->whereIn('estado', [
                        EstadoDte::Rechazado->value,
                        EstadoDte::Invalidado->value,
                    ]);
                }

                // "rechazados_archivados": los retirados de la operación diaria. Único
                // filtro que los muestra (el resto del listado los excluye).
                if ($v === 'rechazados_archivados') {
                    return $qb->rechazadosArchivados();
                }

                return $qb->where('estado', $v);
            })
            ->when($filtros['cliente_id'], fn ($qb, $v) => $qb->where('cliente_id', $v))
            ->when($filtros['cliente_sucursal_id'], fn ($qb, $v) => $qb->where('cliente_sucursal_id', $v))
            ->when($filtros['fecha_desde'], fn ($qb, $v) => $qb->whereDate('fecha_emision', '>=', $v))
            ->when($filtros['fecha_hasta'], fn ($qb, $v) => $qb->whereDate('fecha_emision', '<=', $v))
            ->when($filtros['q'] !== '', function ($qb) use ($filtros) {
                $t = $filtros['q'];
                $qb->where(function ($w) use ($t) {
                    $w->where('numero_interno', 'like', "%{$t}%")
                        ->orWhere('numero_control', 'like', "%{$t}%")
                        ->orWhere('numero_orden_compra', 'like', "%{$t}%")
                        ->orWhere('motivo', 'like', "%{$t}%")
                        ->orWhere('observaciones', 'like', "%{$t}%")
                        ->orWhereHas('cliente', fn ($c) => $c->where('nombre', 'like', "%{$t}%")->orWhere('nombre_comercial', 'like', "%{$t}%"))
                        ->orWhereHas('clienteSucursal', fn ($s) => $s->where('nombre', 'like', "%{$t}%"))
                        ->orWhereHas('dteRelacionado', fn ($r) => $r->where('numero_interno', 'like', "%{$t}%")->orWhere('numero_control', 'like', "%{$t}%"));

                    // El albarán de crédito se busca exacto para que 9209 no traiga 19209.
                    $albaran = NumeroAlbaran::desde($t);
                    if ($albaran !== null || preg_match('/^\d{1,10}$/', $t)) {
                        $w->orWhere(fn ($nc) => $nc
                            ->where('tipo_dte', TipoDte::NotaCredito->value)
                            ->whereHas('albaran', function ($a) use ($albaran, $t) {
                                if ($albaran !== null) {
                                    $a->where('numero_canonico', $albaran->canonico);
                                } else {
                                    $numero = ltrim($t, '0');
                                    $a->where('numero', $numero === '' ? '0' : $numero);
                                }
                            }));
                    }
                });
            })
            ->orderByDesc('fecha_emision')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        $clientes = Cliente::where('activo', true)->orderBy('nombre')->get(['id', 'nombre']);

        // Etiqueta clara del ambiente que se está listando (nunca "producción" fijo:
        // depende del ambiente activo de esta instalación).
        $ambienteListado = AmbienteHacienda::tryFrom((string) config('dte.ambiente'))?->label()
            ?? (string) config('dte.ambiente');

        return view('facturacion.index', compact('dtes', 'filtros', 'clientes', 'ambienteListado'));
    }

    /**
     * Pantalla INVALIDACIONES: lista de documentos que SÍ se pueden invalidar
     * (CCF y NC aceptados REALMENTE por Hacienda), con filtros. SOLO LECTURA: no
     * invalida ni transmite nada; cada documento enlaza a su ficha, donde vive el
     * panel de invalidación (dry-run/mock; la transmisión real es por consola).
     */
    public function invalidaciones(Request $request): View
    {
        $this->authorize('viewAny', Dte::class);

        $filtros = [
            'q' => trim((string) $request->input('q', '')),
            'tipo_dte' => $request->input('tipo_dte'),
            'fecha_desde' => self::fechaDeFiltro($request->input('fecha_desde')),
            'fecha_hasta' => self::fechaDeFiltro($request->input('fecha_hasta')),
        ];

        $dtes = Dte::query()
            ->produccion()
            // Invalidable = aceptado REAL por el MH (con sello) y aún no invalidado.
            ->where('estado', EstadoDte::Aceptado->value)
            ->whereNotNull('sello_recepcion')
            ->whereIn('tipo_dte', [TipoDte::CreditoFiscal->value, TipoDte::NotaCredito->value])
            ->with(['cliente', 'clienteSucursal', 'dteRelacionado'])
            ->when($filtros['tipo_dte'], fn ($qb, $v) => $qb->where('tipo_dte', $v))
            ->when($filtros['fecha_desde'], fn ($qb, $v) => $qb->whereDate('fecha_emision', '>=', $v))
            ->when($filtros['fecha_hasta'], fn ($qb, $v) => $qb->whereDate('fecha_emision', '<=', $v))
            ->when($filtros['q'] !== '', function ($qb) use ($filtros) {
                $t = $filtros['q'];
                $qb->where(function ($w) use ($t) {
                    $w->where('numero_control', 'like', "%{$t}%")
                        ->orWhere('numero_interno', 'like', "%{$t}%")
                        ->orWhereHas('cliente', fn ($c) => $c->where('nombre', 'like', "%{$t}%")->orWhere('nombre_comercial', 'like', "%{$t}%"))
                        ->orWhereHas('clienteSucursal', fn ($s) => $s->where('nombre', 'like', "%{$t}%"));
                });
            })
            ->orderByDesc('fecha_emision')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('facturacion.invalidaciones', compact('dtes', 'filtros'));
    }

    /**
     * Formulario del CCF. Con `?pedido=` (desde «Llegó de la fábrica») además recibe:
     *  - `$pedido` (PedidoSala, con `sala.cliente`): la sala y el cliente van fijos y el
     *    formulario se manda a `facturacion.pedidos.facturar`.
     *  - `$propuesta` ({@see FacturarPedido::propuesta()}): `lineas` (nombre, cantidad,
     *    entero, precio, problema), `problemas` (si hay alguno, el botón va apagado), `oc`
     *    (la del pedido, valor inicial; `old()` sigue mandando), `oc_con_ccf` y `borrador`.
     *  - `$cancelar` (url): a donde se estaba. `desde=pedido` vuelve a la ficha del pedido; si
     *    no, a «Llegó de pedidos» con su `fecha` o, sin una fecha válida, a todo lo pendiente.
     * Sin `?pedido=` la pantalla queda exactamente igual.
     */
    public function createCcf(Request $request): View
    {
        $this->authorize('create', Dte::class);

        $pedido = null;
        if ($request->filled('pedido')) {
            $pedido = PedidoSala::with('sala.cliente')->findOrFail($request->integer('pedido'));
            $this->authorize('view', $pedido);
        }
        // Solo arma rutas propias: nada de la consulta llega tal cual a un enlace.
        $fecha = Validator::make($request->query(), ['fecha' => ['required', 'date_format:Y-m-d']])->passes()
            ? $request->query('fecha') : null;

        $datos = $this->datosFormularioCcf();
        // Con el pedido, cada orden de su sala dice si es igual o distinta.
        if ($pedido !== null && isset($datos['ordenesPorSala'][$pedido->cliente_sucursal_id])) {
            $datos['ordenesPorSala'][$pedido->cliente_sucursal_id] = app(OrdenDelPedido::class)
                ->enElFormulario($pedido, $datos['ordenesPorSala'][$pedido->cliente_sucursal_id]);
        }

        return view('facturacion.create-ccf', $datos + ($pedido === null ? [] : [
            'pedido' => $pedido,
            'propuesta' => app(FacturarPedido::class)->propuesta($pedido),
            'cancelar' => match (true) {
                $request->query('desde') === 'pedido' => route('rutas.pedidos.show', $pedido),
                $fecha !== null => route('facturacion.llego-de-fabrica', ['fecha' => $fecha]),
                default => route('facturacion.llego-de-fabrica'),
            },
        ]));
    }

    public function storeCcf(CrearBorradorRequest $request): RedirectResponse
    {
        $this->authorize('create', Dte::class);

        $datos = $request->validated();
        $datos['tipo_dte'] = TipoDte::CreditoFiscal->value;

        // El correlativo NO se elige en el formulario: lo resuelve la generación.
        unset($datos['correlativo_id']);

        // La condición se TOMA de la sucursal/cliente (no se pide a mano). El
        // descuento es un PORCENTAJE del cliente/sucursal: el servicio lo resuelve
        // y lo convierte a monto al recalcular (no se pasa como monto aquí).
        $cliente = Cliente::find($datos['cliente_id'] ?? null);
        $sucursal = ClienteSucursal::find($datos['cliente_sucursal_id'] ?? null);
        unset($datos['descuento_global']);
        $datos['condicion_operacion'] = CondicionOperacion::para($cliente, $sucursal);

        try {
            $dte = $this->borradores->crearBorrador($datos, $request->user());
        } catch (OrdenCompraRequeridaException $e) {
            return back()->withInput()->withErrors(['numero_orden_compra' => $e->getMessage()]);
        }

        return redirect()
            ->route('facturacion.edit', $dte)
            ->with('status', 'Borrador CCF creado. Agrega los productos.');
    }

    public function createFactura(): View
    {
        $this->authorize('create', Dte::class);

        return view('facturacion.create-factura', $this->datosFormularioFactura());
    }

    public function storeFactura(CrearBorradorRequest $request): RedirectResponse
    {
        $this->authorize('create', Dte::class);

        $datos = $request->validated();
        $datos['tipo_dte'] = TipoDte::Factura->value;
        // Factura 01: cliente opcional, nunca orden de compra ni retención de IVA.
        $datos['aplica_retencion'] = false;
        unset($datos['numero_orden_compra'], $datos['correlativo_id']);

        // Condición desde cliente/sucursal; descuento PORCENTUAL resuelto por el servicio.
        $cliente = Cliente::find($datos['cliente_id'] ?? null);
        $sucursal = ClienteSucursal::find($datos['cliente_sucursal_id'] ?? null);
        unset($datos['descuento_global']);
        $datos['condicion_operacion'] = CondicionOperacion::para($cliente, $sucursal);

        $dte = $this->borradores->crearBorrador($datos, $request->user());

        return redirect()
            ->route('facturacion.edit', $dte)
            ->with('status', 'Borrador de Factura creado. Agrega los productos.');
    }

    /**
     * Formulario de Factura de Exportación. Es el ÚNICO alta de FEX del sistema y no
     * se duplicó en ningún otro sitio.
     *
     * Acepta opcionalmente una LISTA DE EMPAQUE en contexto (`?lista=`). Eso no
     * cambia nada del formulario: solo lo recuerda, para que al guardar la factura
     * quede vinculada a esa lista y su número aparezca ahí sin teclearlo. Sin el
     * parámetro, la pantalla se comporta exactamente igual que siempre.
     */
    public function createExportacion(Request $request): View
    {
        $this->authorize('create', Dte::class);

        $lista = $request->filled('lista')
            ? Exportacion::find($request->integer('lista'))
            : null;

        return view('facturacion.create-exportacion', $this->datosFormularioExportacion() + [
            'listaEmpaque' => $lista,
            // Preselecciona el receptor de la lista para no obligar a buscarlo otra vez.
            // Es una comodidad, no una regla: el usuario puede cambiarlo.
            'clientePreseleccionado' => (string) ($lista?->cliente?->cliente_id ?? ''),
        ]);
    }

    public function storeExportacion(CrearBorradorRequest $request): RedirectResponse
    {
        $this->authorize('create', Dte::class);

        $datos = $request->validated();
        $datos['tipo_dte'] = TipoDte::FacturaExportacion->value;
        // Exportación: 0% IVA, sin retención ni orden de compra.
        $datos['aplica_retencion'] = false;
        unset($datos['numero_orden_compra'], $datos['correlativo_id']);

        // Condición desde cliente/sucursal; descuento PORCENTUAL resuelto por el servicio.
        // Flete y seguro SÍ vienen del request (propios de cada exportación).
        $cliente = Cliente::find($datos['cliente_id'] ?? null);
        $sucursal = ClienteSucursal::find($datos['cliente_sucursal_id'] ?? null);
        unset($datos['descuento_global']);
        $datos['condicion_operacion'] = CondicionOperacion::para($cliente, $sucursal);

        $dte = $this->borradores->crearBorrador($datos, $request->user());

        // Vínculo con la lista de empaque de origen, si el formulario venía desde una.
        // Se hace acá y no en el servicio de borradores porque es una relación del
        // módulo comercial, no del documento fiscal: un fallo al vincular no puede
        // dejar sin crear una factura que ya es válida.
        $aviso = $this->vincularListaDeEmpaque($request, $dte);

        return redirect()
            ->route('facturacion.edit', $dte)
            ->with('status', 'Borrador de Factura de exportación creado. Agrega los productos.'.$aviso);
    }

    /**
     * Vincula el borrador FEX recién creado con la lista de empaque indicada por el
     * formulario. Devuelve el texto que se añade al mensaje de éxito.
     *
     * Nunca lanza: si la lista desapareció, se finalizó o el vínculo se rechaza, la
     * factura ya existe y es correcta — lo que corresponde es avisar, no perderla.
     */
    private function vincularListaDeEmpaque(Request $request, Dte $dte): string
    {
        if (! $request->filled('lista_id')) {
            return '';
        }

        $lista = Exportacion::find($request->integer('lista_id'));

        if ($lista === null) {
            return ' La lista de empaque indicada ya no existe, así que la factura quedó sin vincular.';
        }

        try {
            app(VincularFexALista::class)->vincular($lista, $dte);
        } catch (\Throwable $e) {
            return ' No se pudo vincular con la lista de empaque #'.$lista->id.': '.$e->getMessage()
                .' La factura sí se creó; podés vincularla a mano desde la lista.';
        }

        return ' Quedó vinculada a la lista de empaque #'.$lista->id.'.';
    }

    /**
     * Formulario de la Nota de crédito como documento INDEPENDIENTE.
     * Si llega ?ccf={id} y es un CCF que este formulario puede acreditar, se preselecciona.
     *
     * La preselección se resuelve con el MISMO servicio que llena la tarjeta y el select
     * de respaldo ({@see BusquedaCcfParaNotaCredito::seleccionable()}). Antes se resolvía
     * acá con una consulta propia, más ancha, y un CCF que pasara esa y no la del buscador
     * —el caso real: ambiente 01 en una instalación configurada en 00— dejaba la pantalla
     * con una tarjeta de CCF vacía y un POST sin `dte_relacionado_id`: el operador creía
     * haber elegido el documento y al guardar se lo volvían a pedir. Un solo universo
     * significa que lo que se ve elegido es lo que viaja.
     */
    public function createNotaCredito(Request $request, BusquedaCcfParaNotaCredito $busqueda): View
    {
        $this->authorize('create', Dte::class);

        $precargaAc04 = null;
        $notaAc04 = null;
        if ($request->filled('ac04')) {
            $request->validate(['ac04' => ['integer', 'exists:ppq_albaranes,id']]);
            $notaAc04 = PpqAlbaran::findOrFail($request->integer('ac04'));
            if (! $request->filled('ccf')) {
                $request->merge(['ccf' => $notaAc04->dte_id]);
            }
        }

        $cobroAjuste = null;
        $salaAjuste = null;
        if ($request->filled('cobro_ajuste')) {
            $request->validate(['cobro_ajuste' => ['integer', 'exists:cobro_ajustes,id']]);
            $cobroAjuste = CobroAjuste::with('notaCredito')->findOrFail($request->integer('cobro_ajuste'));
            $servicio = app(NotaCreditoAjuste::class);
            $servicio->validarPendiente($cobroAjuste);
            $salaAjuste = $servicio->salaPropuesta($cobroAjuste->cliente_id);
        }

        $preCcf = null;
        $ccfPedidoNoDisponible = null;
        if (! $cobroAjuste && $request->filled('ccf')) {
            $preCcf = $busqueda->seleccionable($request->integer('ccf'))?->loadMissing('cliente');

            // Se pidió uno concreto y no es de los que se pueden acreditar. Se dice, en vez
            // de abrir el formulario como si nada y dejar que el error salga al guardar.
            if ($preCcf === null) {
                $ccfPedidoNoDisponible = $request->integer('ccf');
            }
        }

        // El formulario ya no precarga cientos de CCF: el buscador los consulta al
        // servidor. Pero el CCF ya elegido —por `?ccf=` o repintado con old() tras un
        // error de validación— debe seguir estando entre las opciones del select de
        // respaldo aunque no sea reciente, o el POST viajaría sin documento relacionado.
        $ccfElegido = $preCcf?->id ?? (old('dte_relacionado_id') !== null
            ? (int) old('dte_relacionado_id')
            : null);
        // La NC del ajuste abre lista: con un CCF del cliente que alcanza ya elegido.
        if ($cobroAjuste && $ccfElegido === null) {
            $ccfElegido = app(NotaCreditoAjuste::class)->ccfSugerido($cobroAjuste);
        }

        $formulario = $this->datosFormularioNotaCredito($ccfElegido, $preCcf);
        if ($notaAc04 !== null && $preCcf !== null) {
            $precargaAc04 = app(DevolucionesAlbaran::class)->precargar($preCcf, $notaAc04);
            $formulario['datosNc']['modalidad'] = (string) old('modalidad', 'devolucion_faltante');
            $formulario['datosNc']['tipo'] = (string) old('tipo', 'devolucion_producto');
        }
        if ($cobroAjuste) {
            foreach ([
                'clienteId' => ['cliente_id', $cobroAjuste->cliente_id],
                'clienteSalaId' => ['cliente_sucursal_id', $salaAjuste ?? ''],
                'modalidad' => ['modalidad', 'pronto_pago'],
                'motivo' => ['motivo', 'Pronto pago '.$cobroAjuste->referencia],
            ] as $campo => [$entrada, $valor]) {
                $formulario['datosNc'][$campo] = (string) old($entrada, $valor);
            }

            // El monto de la nota ya se conoce: los CCF cuyo saldo no alcanza se
            // muestran, pero no se pueden elegir (Hacienda rechazaría la nota).
            $formulario['datosNc']['cobroAjusteId'] = (string) $cobroAjuste->id;
            $precargados = $busqueda->recientes(incluirId: $ccfElegido);
            $formulario['opcionesCcf'] = $servicio->anotarSaldos($formulario['opcionesCcf'], $precargados, $cobroAjuste);
            $formulario['datosNc']['ccfs'] = collect($servicio->anotarSaldos(
                array_values($formulario['datosNc']['ccfs']), $precargados, $cobroAjuste,
            ))->keyBy('id')->all();
        }

        return view('facturacion.create-nota-credito', array_merge($formulario, compact('preCcf', 'ccfPedidoNoDisponible', 'cobroAjuste', 'precargaAc04')));
    }

    /**
     * Buscador PAGINADO de CCF relacionados para el formulario de Nota de Crédito (JSON).
     *
     * SOLO LECTURA. Exige el MISMO permiso que la pantalla (`DtePolicy::create`) y no
     * decide nada: el id que el navegador devuelva lo revalida de cero
     * storeNotaCreditoIndependiente() + DteBorradorService::crearNotaCredito().
     *
     * `cliente_id` y `cliente_sucursal_id` son el CONTEXTO OPERATIVO del formulario, no
     * un permiso: acotan lo que se ofrece a la sala en la que se está trabajando. Salir
     * de la sala es una decisión explícita de quien emite (el formulario la cobra con
     * advertencia y motivo obligatorio); salir del CLIENTE no se puede, y por eso el
     * filtro de cliente se aplica acá y además se vuelve a exigir al guardar.
     */
    public function buscarCcfParaNotaCredito(
        Request $request,
        BusquedaCcfParaNotaCredito $busqueda,
    ): JsonResponse {
        $this->authorize('create', Dte::class);

        // La NC de pronto pago va a la sala de las notas (en Calleja, la bodega de oficina
        // central), que no tiene CCF propios: se relaciona con un CCF de cualquier sala del
        // cliente. Filtrar por esa sala dejaba el buscador vacío (06/11/2026).
        $deAjuste = $request->filled('cobro_ajuste');
        $pagina = $busqueda->paginar(
            texto: (string) $request->input('q', ''),
            pagina: max(1, (int) $request->input('pagina', 1)),
            clienteId: $request->filled('cliente_id') ? $request->integer('cliente_id') : null,
            salaId: ! $deAjuste && $request->filled('cliente_sucursal_id') ? $request->integer('cliente_sucursal_id') : null,
        );

        // Desde el ajuste del TXT el monto de la nota ya se conoce: cada CCF viaja con su
        // saldo y con si alcanza, para no ofrecer como elegible uno que Hacienda rechazaría.
        $resultados = $busqueda->opciones($pagina['resultados']);
        if ($request->filled('cobro_ajuste')) {
            $ajuste = CobroAjuste::find($request->integer('cobro_ajuste'));
            if ($ajuste !== null) {
                $resultados = app(NotaCreditoAjuste::class)->anotarSaldos($resultados, $pagina['resultados'], $ajuste);
            }
        }

        return response()->json([
            'ok' => true,
            'resultados' => $resultados,
            'pagina' => $pagina['pagina'],
            'por_pagina' => $pagina['por_pagina'],
            'hay_mas' => $pagina['hay_mas'],
            'hay_previa' => $pagina['hay_previa'],
        ]);
    }

    /**
     * Crea una Nota de crédito desde este formulario propio (independiente del flujo
     * "NC desde el detalle de un CCF"). El CCF ACEPTADO relacionado es OBLIGATORIO para
     * todos los tipos de NC (DteBorradorService::crearNotaCredito lo exige siempre); el
     * cliente se toma del CCF vinculado.
     */
    public function storeNotaCreditoIndependiente(Request $request): RedirectResponse
    {
        $this->authorize('create', Dte::class);

        // No usa CrearBorradorRequest (form propio). Resuelve el CCF relacionado ANTES de
        // fijar establecimiento_id/punto_venta_id: si hay CCF, la NC SIEMPRE hereda esos dos
        // campos de él (series independientes, ver DteBorradorService::crearNotaCredito) sin
        // importar lo que haya llegado del formulario/JS. Sin CCF, usa la misma regla general
        // que los demás formularios (ResuelveEmisorUnico: predeterminado configurado / único
        // activo).
        $original = $request->filled('dte_relacionado_id')
            ? Dte::find($request->integer('dte_relacionado_id'))
            : null;

        $request->merge($original !== null
            ? ['establecimiento_id' => $original->establecimiento_id, 'punto_venta_id' => $original->punto_venta_id]
            : ResuelveEmisorUnico::resolver(
                $request->input('establecimiento_id'),
                $request->input('punto_venta_id'),
            ));

        // El CCF es OBLIGATORIO por defecto, también en la avería: en la enorme mayoría de
        // los casos existe. Guardar sin él es una excepción que hay que activar a mano en
        // el formulario (`sin_ccf_excepcional`) y explicar por escrito; el borrador queda
        // incompleto y bloqueado para emitir hasta que se le vincule uno.
        //
        // Sin ese pedido explícito, un `dte_relacionado_id` ausente es lo que parece: un
        // dato que falta, y se rechaza como en cualquier otra modalidad.
        $sinCcf = $original === null
            && $request->boolean('sin_ccf_excepcional')
            && ModalidadNotaCredito::tryFrom((string) $request->input('modalidad'))?->admiteGuardarSinCcf() === true;

        $datos = $request->validate([
            // MODALIDAD OPERATIVA (las cuatro de la pantalla nueva). `tipo` sigue
            // aceptándose para no romper a quien ya postea la modalidad interna directa
            // —la tarjeta del CCF y las pruebas existentes—; resolverTipoNotaCredito()
            // decide cuál manda.
            'cobro_ajuste_id' => ['nullable', 'integer', 'exists:cobro_ajustes,id'],
            'ac04_id' => ['nullable', 'integer', 'exists:ppq_albaranes,id'],
            'modalidad' => ['nullable', Rule::enum(ModalidadNotaCredito::class)],
            'tipo' => ['nullable', Rule::in(array_map(fn ($t) => $t->value, TipoNotaCredito::cases()))],
            'cliente_id' => ['nullable', 'integer', 'exists:clientes,id'],
            'cliente_sucursal_id' => ['nullable', 'integer', 'exists:cliente_sucursales,id'],
            // Sala a la que CORRESPONDE la avería. Independiente de la del CCF: acreditar
            // contra un CCF de otra sala no mueve de lugar al producto dañado.
            'sucursal_averia_id' => ['nullable', 'integer', 'exists:cliente_sucursales,id'],
            // Excepción explícita para guardar sin CCF. Sin esto, el documento relacionado
            // es obligatorio en todas las modalidades.
            'sin_ccf_excepcional' => ['nullable', 'boolean'],
            'dte_relacionado_id' => ['nullable', 'integer', 'exists:dtes,id'],
            'establecimiento_id' => ['required', 'integer', 'exists:establecimientos,id'],
            'punto_venta_id' => ['required', 'integer', 'exists:puntos_venta,id'],
            'motivo' => ['nullable', 'string', 'max:1000'],
            // numero_orden_compra NO se acepta: se copia del CCF relacionado.
        ]);

        try {
            $datos['tipo'] = $this->resolverTipoNotaCredito($datos)->value;
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }

        // Sin CCF relacionado solo puede seguir la avería de una visita sin pedido; para
        // cualquier otra modalidad el CCF es obligatorio y lo exige crearNotaCredito().
        if ($original === null && (! $sinCcf || ! empty($datos['cobro_ajuste_id']))) {
            return back()->withInput()->withErrors([
                'dte_relacionado_id' => 'Seleccione el CCF aceptado que la nota de crédito acredita.',
            ]);
        }

        // crearNotaCredito valida coherencia (CCF emitido, cliente del original,
        // y exige relacionado en NC por productos) y lanza ValidationException.
        $avisosAc04 = [];
        $nc = DB::transaction(function () use ($datos, $original, $request, &$avisosAc04) {
            $precarga = null;
            if (! empty($datos['ac04_id'])) {
                if ($original === null || $datos['tipo'] !== 'devolucion_producto' || ! empty($datos['cobro_ajuste_id'])) {
                    throw ValidationException::withMessages(['ac04_id' => 'La AC04 requiere una devolución de producto de su CCF.']);
                }
                // El mismo bloqueo que registrar(): serializa incluso dos borradores a la vez.
                Cliente::whereKey($original->cliente_id)->lockForUpdate()->firstOrFail();
                $nota = PpqAlbaran::lockForUpdate()->findOrFail($datos['ac04_id']);
                $precarga = app(DevolucionesAlbaran::class)->precargar($original, $nota);
                $avisosAc04 = $precarga['avisos'];
            }
            $nc = ! empty($datos['cobro_ajuste_id'])
            ? app(NotaCreditoAjuste::class)->crear(
                CobroAjuste::findOrFail($datos['cobro_ajuste_id']),
                $original, $datos, $request->user(),
            )
            : $this->borradores->crearNotaCredito($original, $datos, $request->user());

            if ($precarga !== null) {
                $nota = $precarga['nota'];
                $albaran = app(AlbaranNotaCreditoService::class)->registrar($nc, [
                    'numero' => $nota->numero_albaran, 'fecha' => $nota->fecha_albaran?->toDateString(), 'total' => $precarga['total'],
                ]);
                $albaran->update(['ppq_albaran_id' => $nota->id]);
                foreach ($precarga['lineas'] as $fila) {
                    try {
                        $this->borradores->acreditarLinea($nc, $original->lineas()->findOrFail($fila['linea_id']), $fila['cantidad']);
                    } catch (SaldoAcreditableExcedidoException $e) {
                        throw ValidationException::withMessages(['cantidad' => $e->getMessage()]);
                    }
                }
                if ($precarga['gravado'] !== null) {
                    $gravadoAc04 = $precarga['gravado'];
                    $nc->refresh();
                    $gravadoNc = Dinero::restar($nc->total_gravado, $nc->descuento_gravado);
                    if (Dinero::comparar(Dinero::redondear($gravadoNc), Dinero::redondear($gravadoAc04)) !== 0) {
                        $avisosAc04[] = 'El gravado del borrador ($'.Dinero::redondear($gravadoNc).') difiere del gravado de la AC04 ($'.Dinero::redondear($gravadoAc04).'). Revise los importes antes de generar.';
                    }
                }
            }

            return $nc;
        });

        // Desde el ajuste del TXT el concepto ya viene agregado: pedir que se agregue
        // confundiría.
        $mensaje = ! empty($datos['cobro_ajuste_id'])
            ? 'Nota de crédito creada con el importe del TXT. Revisá el concepto y generala.'
            : $this->mensajeNotaCredito($nc);

        return redirect()->route('facturacion.edit', $nc)->with('status', trim($mensaje.' '.implode(' ', $avisosAc04)));
    }

    public function show(
        Dte $dte,
        DteTransmisionService $transmision,
        DteInvalidacionService $invalidacionService,
        PreflightEmisionProduccion $preflightProduccion,
        PreflightEmisionProduccionFactura $preflightFactura,
        PreflightEmisionProduccionExportacion $preflightExportacion,
        BusquedaDocumentoReemplazo $reemplazos,
        ValidadorReglasInvalidacion $reglasInvalidacion,
    ): View|RedirectResponse {
        // Jefatura no usa la ficha: va al PDF si Hacienda ya lo procesó, o al aviso si no.
        // Va antes de `view`, que a ella solo le deja ver lo procesado (DtePolicy::view): el
        // aviso no muestra nada del documento.
        if (auth()->user()->abreDocumentosComoPdf()) {
            $this->authorize('viewAny', Dte::class);

            return $dte->procesadoPorHacienda()
                ? redirect()->route('facturacion.pdf', $dte)
                : redirect()->route('facturacion.index')->with('error', 'Ese documento todavía no está listo: Hacienda no lo ha procesado.');
        }

        $this->authorize('view', $dte);

        $dte->load(['cliente.pais', 'cliente.actividadEconomica', 'clienteSucursal', 'lineas', 'establecimiento', 'puntoVenta', 'dteRelacionado', 'anuladoPor', 'envios', 'marcaDeClaude',
            // «Viene del pedido N» (los envíos de la fábrica que se facturaron acá).
            'enviosPedido' => fn ($q) => $q->vigentes()->orderBy('numero'), 'enviosPedido.pedido']);

        // Solo para precisar la nota de retención en los totales (no recalcula nada).
        $esAgenteRetencion = $this->borradores->esAgenteRetencion($dte);

        // Estado técnico / preflight (solo gestores). Reusa DteTransmisionService:
        // diagnóstico de SOLO LECTURA, no transmite, no toca BD, no muestra secretos.
        $tecnico = null;
        if (auth()->user()?->can('verEstadoTecnico', $dte)) {
            $candados = $transmision->evaluarCandados();
            $preflight = $transmision->preflight($dte);
            $tecnico = [
                'candados' => $candados,
                'preflight' => $preflight,
                'resultado' => $preflight['listo'] ? 'LISTO PARA TRANSMISIÓN' : 'BLOQUEADO',
                'dry_run_disponible' => $transmision->puedeDryRun($dte),
                'dry_run' => session('dry_run'),
            ];
        }

        // Aviso operativo SOLO para gestores: correos en cola sin procesar hace >5 min
        // (worker probablemente apagado). Lectura simple de la tabla jobs; no toca la cola.
        $correosAtascados = 0;
        if (auth()->user()?->can('verEstadoTecnico', $dte)) {
            $correosAtascados = (int) DB::table('jobs')
                ->where('created_at', '<=', now()->subMinutes(5)->getTimestamp())
                ->count();
        }

        // Invalidación (evento anulardte): panel de candados + evidencia. SOLO LECTURA aquí;
        // evaluarCandados no firma, no transmite, no toca BD. La UI solo ofrece mock/dry-run.
        $invalidacion = null;
        if (auth()->user()?->can('verInvalidacion', $dte)) {
            $evento = $this->eventoInvalidacionDesdeConfig(TipoAnulacionMh::RescindirOperacion);
            // Notas de crédito/débito vigentes que PROHÍBEN invalidar este documento. La
            // decisión de si el tipo documental depende de ellas la toma la política
            // (hoy: solo el CCF), no la vista ni el modelo; acá solo se consume. Se listan
            // para que quien factura sepa qué invalidar primero, y el enlace lo decide la
            // vista según el permiso de ver cada nota.
            $notasQueBloquean = $reglasInvalidacion->notasQueBloquean($dte);

            $invalidacion = [
                'puede_mock' => auth()->user()->can('invalidarMock', $dte),
                'puede_transmitir' => auth()->user()->can('transmitirInvalidacion', $dte),
                'mock_activo' => (bool) config('dte.invalidacion.mock', false),
                'ya_invalidado' => $dte->tieneEventoInvalidacion(),
                // Último envío sin respuesta, o rechazo que puede ser «ya invalidado»: la ficha
                // pide verificar en el portal de Hacienda antes de reintentar.
                'aviso_hacienda' => $dte->tieneEventoInvalidacion() ? null : $invalidacionService->avisoPendiente($dte),
                'protegido' => $dte->estaProtegidoComoEvidencia(),
                'bloqueado_por_notas' => $notasQueBloquean->isNotEmpty(),
                'notas_vigentes' => $notasQueBloquean,
                // Candados de la transmisión REAL evaluados como si el usuario pulsara el
                // botón ahora (transmitirReal/confirmoInvalidar = true): así las razones
                // reflejan solo los bloqueos reales del entorno (flags, firma, ambiente…),
                // no las confirmaciones que el propio botón ya aporta. SOLO LECTURA: no
                // firma ni transmite.
                'candados' => $invalidacionService->evaluarCandados($dte, $evento, true, true),
                'dry_run' => session('dry_run_invalidacion'),
                'tipos' => TipoAnulacionMh::opciones(),
                // Requisitos del paso 1 del asistente RESUELTOS PARA ESTE DOCUMENTO: la UI
                // no tiene su propia matriz, lee la del servidor (ver OpcionesInvalidacion
                // y PoliticaInvalidacion). Un CCF y una NC reciben banderas distintas.
                'opciones_motivo' => OpcionesInvalidacion::opciones($dte->tipo_dte),
                // Candidatos a documento sustituto (solo los usan las celdas que lo exigen).
                // Se precargan para que el paso 2 no dependa de una llamada previa; el
                // autocomplete refina sobre la MISMA consulta, con los MISMOS filtros que
                // verifica el servidor. SOLO LECTURA: lo que se envíe lo revalidan el Form
                // Request, ValidadorReglasInvalidacion y el serializador.
                'reemplazos' => $reemplazos->opciones($reemplazos->buscar($dte)),
                'buscar_reemplazo_url' => route('facturacion.invalidacion.buscar-reemplazo', $dte),
            ];
        }

        // "Generar y transmitir producción": preflight + resumen para CCF/Factura/FEX
        // aún no aceptados y solo para gestores. Cada tipo usa SU preflight específico
        // (mismo criterio de seguridad, checks propios de cada uno). En ambiente != 01
        // el preflight corta barato (no le pega al firmador). SOLO LECTURA: no emite
        // ni transmite nada.
        $emisionProduccion = null;
        if ($dte->estado !== EstadoDte::Aceptado
            && blank($dte->sello_recepcion)
            && auth()->user()?->can('generarTransmitirProduccion', $dte)) {
            $preflight = $this->preflightParaTipo($dte, $preflightProduccion, $preflightFactura, $preflightExportacion);
            if ($preflight) {
                $emisionProduccion = [
                    'preflight' => $preflight->evaluar($dte),
                    'resumen' => $preflight->resumen($dte),
                ];
            }
        }

        // Confirmación de EMISIÓN EN PRODUCCIÓN, unificada para los cuatro tipos
        // (01/03/05/11). Solo decide QUÉ ruta y QUÉ candados alimentan la tarjeta
        // <x-dte.confirmacion-produccion>; el resumen que se muestra lo saca la vista
        // del propio $dte. SOLO LECTURA: no genera, no firma, no transmite.
        //
        // ── Qué decide que la sección EXISTA ──────────────────────────────────
        // La ELEGIBILIDAD del documento, y nada más: que alguna de las dos abilities
        // de emisión aplique, mirando de ellas todo MENOS el ambiente. Las abilities ya
        // excluyen lo que de verdad no corresponde (aceptado, con sello,
        // anulado/invalidado, archivado, estado o tipo fuera del flujo), y esas
        // exclusiones se respetan tal cual: aquí no se añade ninguna condición nueva
        // ni se relaja ninguna.
        //
        // Los CANDADOS —flags de entorno, preflight y el ambiente del propio
        // documento— deciden si la tarjeta está HABILITADA o BLOQUEADA, nunca si se ve:
        // esconder la sección entera dejaba al usuario sin saber por qué no puede
        // emitir. Un documento de PRUEBAS entra por esta última puerta: aparece con la
        // razón explicada, porque su numeración lleva el ambiente '00' y jamás se
        // transmite a producción.
        //
        // Los tipos con acción de producción (CCF/Factura/FEX, ver
        // DtePolicy::TIPOS_EMISION_PRODUCCION) usan su preflight y van a
        // `generar-transmitir-produccion`. La NC 05 no tiene esa acción —no se le
        // agrega: sería cambiar la policy— y conserva su vía de siempre,
        // `firmar-transmitir`. En ambos casos las razones son las que YA produce el
        // sistema; la del ambiente es la única que aporta esta capa, y es de
        // presentación (el candado real vive en la policy y en evaluarCandados()).
        $confirmacionProduccion = null;
        $esProduccion = $dte->ambiente === AmbienteHacienda::Produccion;
        $puedeFirmarTransmitir = (bool) auth()->user()?->can('firmarTransmitir', $dte);

        // ¿Aplica la acción de producción a ESTE documento? El ambiente no entra en la
        // pregunta: generarTransmitirProduccion lo exige (y hace bien: es una defensa
        // real de la ruta), pero para decidir si la sección SE VE hay que preguntar por
        // todo lo demás —permiso, tipo, estado, sello, anulado, archivado—. Se consulta
        // la MISMA ability sobre una copia EN MEMORIA marcada como producción: así no
        // se duplica ni se modifica ninguna regla de DtePolicy. Esta copia no se guarda
        // y no sale de aquí; la autorización de la ruta se sigue evaluando contra el
        // documento real, que rechazará el POST de un documento de pruebas.
        $comoProduccion = $esProduccion ? $dte : (clone $dte)->forceFill([
            'ambiente' => AmbienteHacienda::Produccion->value,
        ]);
        $aplicaProduccion = (bool) auth()->user()?->can('generarTransmitirProduccion', $comoProduccion);

        if ($aplicaProduccion || $puedeFirmarTransmitir) {
            $razonAmbiente = $esProduccion ? [] : [
                'Este documento es de pruebas (ambiente '.$dte->ambiente->value.'): su numeración '
                .'no corresponde a producción, así que no puede emitirse por esta vía.',
            ];

            if ($aplicaProduccion) {
                $avisosOc = $dte->estado === EstadoDte::Borrador ? ReglaOrdenCompra::avisos($dte) : [];
                // El preflight solo existe cuando el documento es de producción: en un
                // documento de pruebas no se evalúa a propósito, para no lanzar un
                // diagnóstico (que puede consultar al firmador) por una vía que ese
                // documento nunca podrá usar. La razón del ambiente ya lo explica.
                $pf = $emisionProduccion['preflight'] ?? null;
                $confirmacionProduccion = [
                    'accion' => route('facturacion.generar-transmitir-produccion', $dte),
                    'puede' => $esProduccion && (bool) ($pf['puede'] ?? false),
                    'razones' => array_merge($razonAmbiente, (array) ($pf['faltantes'] ?? [])),
                    'checks' => (array) ($pf['checks'] ?? []),
                    // El controlador exige esta casilla en esta ruta (barrera_conta).
                    'requiere_barrera' => true,
                    // Avisos de la orden de compra: se confirman con su propia casilla, que solo
                    // vale por los productos si acá se ve qué cambia ({@see confirmaAvisosOc()}).
                    'avisos_oc' => $avisosOc,
                    'confirmar_avisos_oc' => $avisosOc === ReglaOrdenCompra::avisosDeForma($dte) ? 'numero' : '1',
                    'etiqueta' => 'Firmar y transmitir a Hacienda',
                ];
            } else {
                $candados = $transmision->evaluarCandados();
                $confirmacionProduccion = [
                    'accion' => route('facturacion.firmar-transmitir', $dte),
                    // emisionRealPosible() ya exige ambiente de producción; se combina
                    // con el del documento de forma explícita para que la condición se
                    // lea completa en un solo lugar.
                    'puede' => $esProduccion && $transmision->emisionRealPosible(),
                    'razones' => array_merge($razonAmbiente, $candados['razones']),
                    'checks' => [],
                    // `firmar-transmitir` no pide casilla de revisión, solo la frase.
                    'requiere_barrera' => false,
                    // Un documento ya firmado solo se retransmite: el label lo dice sin
                    // cambiar nada del flujo (el servicio sigue siendo idempotente).
                    'etiqueta' => $dte->estado === EstadoDte::Firmado
                        ? 'Reintentar transmisión a Hacienda'
                        : 'Firmar y transmitir a Hacienda',
                ];
            }
        }

        // Indicadores SOLO LECTURA para la ficha (no cambian nada):
        //  - copia a contabilidad activa (BCC en el envío manual del correo).
        //  - si el documento ya cae en las ventas del paquete mensual (aceptado REAL).
        // Misma fuente que usa el job al enviar (CorreoContabilidad): la ficha no
        // puede decir "va copia a X" mientras el envío resuelve otra cosa.
        $contabilidad = app(CorreoContabilidad::class);
        $copiaContabilidad = [
            'activa' => $contabilidad->enviarCopia(),
            'correo' => $contabilidad->direccion(),
        ];
        $enReporteContadora = $dte->estado === EstadoDte::Aceptado
            && Dte::whereKey($dte->id)->aceptadoRealMh()->exists();

        // Datos FEX (tipo 11) ya guardados en el DTE, resueltos a etiquetas legibles.
        // Solo presentación: null si no es exportación.
        $datosExportacion = DatosExportacionPresentacion::resolver($dte);
        $datosReceptor = ReceptorExportacionPresentacion::resolver($dte);

        // Salas del MISMO cliente que pueden RECIBIR una nota de crédito por monto
        // (pronto pago). Alimenta el selector "Sala receptora" del panel de NC: incluye
        // salas administrativas sin CCF propio, como "Bodega administrativa de prueba".
        $salasNotaCredito = $this->salasReceptorasNotaCredito($dte);

        // Orden de compra recibida por correo con el número de este CCF: «Imprimir» saca los
        // dos o, en el borrador, habilita «PDF + orden».
        $ordenRecibida = OrdenCompraRecibida::deCcf($dte);
        // La que llegó con el CCF ya generado no pasó por ningún aviso: la ficha dice qué cambia,
        // sin frenar, porque «Imprimir» la saca igual. Las que ya estaban se confirmaron al generar.
        $ordenDespues = $ordenRecibida !== null && ! $dte->esEditable() && filled($dte->fecha_emision)
            && ! in_array($dte->getRawOriginal('estado'), OrdenCompraRecibida::estadosQueNoFacturan(), true)
            && $ordenRecibida->updated_at->gt(Carbon::parse(Carbon::parse($dte->fecha_emision)->toDateString().' '.$dte->hora_emision, HoraNegocio::zona()))
            ? ReglaOrdenCompra::comparacion($dte) : null;

        // El aviso de orden repetida, también acá: desde la ficha de un borrador se emite.
        $ocDuplicada = $dte->esEditable() ? $this->ccfConLaMismaOrden($dte) : null;

        // La copia de un rechazado que Hacienda después aceptó: el aviso va en la ficha de
        // la copia (con el original) y en la del original (con sus copias).
        $copias = app(CopiaDeAceptadoTardio::class);
        ['original' => $originalAceptado, 'sin_determinar' => $copiaSinDeterminar] = $copias->freno($dte);
        $copiasDelAceptado = $copias->copiasDe($dte);

        // Refacturación: el aviso de arriba sale en el CCF viejo, en el nuevo y en la nota que
        // anula al viejo. Una consulta a la bitácora en toda ficha; lo demás, solo si hace falta.
        //  · En el viejo, `vigente` (el CCF nuevo y la nota siguen valiendo) y, con los dos ya
        //    aceptados y el albarán sin pasar, por qué todavía no pasó (sin mover nada).
        //  · `$refacturar` alimenta la sección «Refacturar» de la tarjeta de reversión: solo
        //    con el permiso y sin una refacturación vigente (si la hay, se muestra esa).
        $refacturaciones = app(Refacturacion::class);
        $refacturacion = $refacturaciones->deDocumento($dte);
        if ($refacturacion !== null && $refacturacion['rol'] === 'refactura' && $ocDuplicada?->is($refacturacion['ccf'])) {
            // El CCF nuevo lleva a propósito la orden del que refactura: su aviso ya lo dice.
            $ocDuplicada = null;
        }
        if ($refacturacion !== null && $refacturacion['rol'] === 'refacturado') {
            $nuevo = $refacturacion['ccf_nuevo'];
            $nota = $refacturacion['nc'];
            $refacturacion['vigente'] = $nuevo?->sigueFacturado() === true && $nota?->sigueFacturado() === true;
            $refacturacion['falta'] = $refacturacion['vigente'] && ! $refacturacion['completada']
                && $nuevo->aceptadoRealmentePorMh() && $nota->aceptadoRealmentePorMh()
                ? $refacturaciones->queFalta($dte) : null;
        }
        if ($refacturacion !== null && $refacturacion['rol'] === 'anula' && $refacturacion['ccf'] !== null) {
            // En la nota: las parciales ya descontadas con las que deja al viejo en $0.00, y lo
            // que le queda (nada, o el centavo que el redondeo del IVA no deja anular).
            $refacturacion['previas'] = Dte::withTrashed()->whereKey($refacturacion['notas_previas'])->orderBy('id')->get();
            $refacturacion['residuo'] = $refacturaciones->residuo($refacturacion['ccf'], $refacturacion['previas']->concat([$dte]));
        }
        if ($refacturacion !== null) {
            // Si el CCF viejo no está en Cobros ni en un PPQ, no hay albarán que pasar: los
            // textos no lo prometen. Ya completa, lo dice `albaran_pasado`.
            $refacturacion['cobros'] = ! $refacturacion['completada'] && $refacturacion['ccf'] !== null
                && $refacturaciones->llevaCobros($refacturacion['ccf']);
        }
        $refacturar = null;
        if (! ($refacturacion['vigente'] ?? false) && auth()->user()?->can('refacturar', $dte)) {
            $ncCandidatas = $refacturaciones->ncCandidatas($dte);
            $refacturar = [
                // El CCF nuevo de una vez anterior que sigue valiendo: es el único que se ofrece.
                'ccf_nuevo_previo' => $refacturaciones->ccfNuevoVivo($dte),
                'candidatos' => $refacturaciones->candidatos($dte),
                'nc_candidatas' => $ncCandidatas,
                // Las notas parciales ya descontadas que quedan como están, por qué no se puede si
                // alguna no sirve, y por cuánto sale la nota que lo deja en $0.00.
                'notas' => $refacturaciones->notasPrevias($dte, $ncCandidatas->first()),
                'cobros' => $refacturaciones->llevaCobros($dte),
                // Si todavía se puede invalidar con reemplazo (en plazo y sin una nota vigente que
                // lo impida), eso es lo correcto: se avisa, no se impide.
                'plazo_abierto' => $reglasInvalidacion->problemasDePlazo($dte) === []
                    && $reglasInvalidacion->problemasDeDependencias($dte) === [],
            ];
        }

        return view('facturacion.show', compact('originalAceptado', 'copiaSinDeterminar', 'copiasDelAceptado', 'dte', 'esAgenteRetencion', 'tecnico', 'invalidacion', 'correosAtascados', 'emisionProduccion', 'copiaContabilidad', 'enReporteContadora', 'datosExportacion', 'datosReceptor', 'salasNotaCredito', 'confirmacionProduccion', 'ordenRecibida', 'ordenDespues', 'ocDuplicada', 'refacturacion', 'refacturar'));
    }

    /**
     * Aviso SUAVE de OC duplicada: la misma orden de compra ya usada en otro CCF del mismo
     * cliente que ya fue emitido (no borrador) y sigue vigente (no invalidado ni rechazado: la
     * misma regla que las órdenes recibidas). Solo advierte con link; NO bloquea generar (hay
     * casos legítimos).
     */
    private function ccfConLaMismaOrden(Dte $dte): ?Dte
    {
        if ($dte->getAttribute('tipo_dte') !== TipoDte::CreditoFiscal || blank($dte->numero_orden_compra)) {
            return null;
        }

        return Dte::query()
            ->where('id', '!=', $dte->id)
            ->where('tipo_dte', TipoDte::CreditoFiscal->value)
            ->where('cliente_id', $dte->cliente_id)
            ->where('numero_orden_compra', $dte->numero_orden_compra)
            ->whereNotIn('estado', [EstadoDte::Borrador->value, ...OrdenCompraRecibida::estadosQueNoFacturan()])
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Salas que pueden ser RECEPTORAS de una nota de crédito emitida contra este CCF:
     * las del mismo cliente, activas y con permiso de nota de crédito. NO se exige que
     * la sala tenga un CCF propio previo (ese es justamente el caso de una sala administrativa
     * como "Bodega administrativa de prueba" en el flujo de pronto pago).
     *
     * Devuelve [] cuando el documento no es un CCF o no tiene cliente: el selector
     * simplemente no se muestra. La sala del CCF se marca para poder señalarla en la UI.
     *
     * @return array<int, array{id: int, nombre: string, es_sala_ccf: bool}>
     */
    private function salasReceptorasNotaCredito(Dte $dte): array
    {
        if ($dte->tipo_dte !== TipoDte::CreditoFiscal || ! $dte->cliente_id) {
            return [];
        }

        return ClienteSucursal::query()
            ->where('cliente_id', $dte->cliente_id)
            ->where('activo', true)
            ->where('permite_nota_credito', true)
            ->orderBy('nombre')
            ->get(['id', 'nombre'])
            ->map(fn (ClienteSucursal $s) => [
                'id' => $s->id,
                'nombre' => $s->nombre,
                'es_sala_ccf' => (int) $s->id === (int) $dte->cliente_sucursal_id,
            ])
            ->all();
    }

    /**
     * IMPRIMIR: entrega la MISMA representación PDF que `pdf()`, en línea, para que el
     * visor del navegador la imprima tal cual.
     *
     * Antes esta ruta devolvía una vista HTML aparte (`facturacion.imprimir`) que era una
     * SEGUNDA maqueta del documento, mantenida en paralelo a `facturacion.pdf`. Con dos
     * plantillas para el mismo documento, lo que el usuario imprimía no era necesariamente
     * lo que veía, descargaba o recibía por correo: cualquier corrección aplicada a una
     * quedaba pendiente en la otra. Ahora hay una sola representación —la de
     * {@see DtePdfService}— y las cuatro salidas (ver, descargar, imprimir y adjuntar al
     * correo) se construyen con ella.
     *
     * Con un CCF que ya no es borrador y su orden de compra recibida por correo, detrás del
     * CCF sale la orden, para imprimir los dos de una vez (30/12/2026). Las otras salidas
     * siguen siendo solo el CCF.
     *
     * Sigue siendo solo lectura: NO transmite, NO cambia estado, NO usa credenciales. Si
     * no hay sello de recepción, el PDF se marca como preliminar. `view` (lectores).
     */
    public function imprimir(Dte $dte, PdfConOrdenCompra $conOrden): Response|RedirectResponse
    {
        $this->authorize('view', $dte);

        $orden = $dte->esEditable() ? null : OrdenCompraRecibida::deCcf($dte);
        if ($orden !== null) {
            return $conOrden->respuesta($dte, $orden);
        }

        return $this->construirPdf($dte)->stream($this->nombrePdf($dte));
    }

    /**
     * Representación gráfica PRELIMINAR en PDF (dompdf). Solo lectura: NO transmite,
     * NO cambia estado, NO guarda sello, NO usa credenciales. Si no hay sello de
     * recepción, el PDF se marca como preliminar / no transmitido. `view` (lectores).
     */
    public function pdf(Dte $dte): Response
    {
        $this->authorize('view', $dte);

        return $this->construirPdf($dte)->stream($this->nombrePdf($dte));
    }

    /** Descarga del PDF preliminar (mismas garantías que pdf()). */
    public function descargarPdf(Dte $dte): Response
    {
        $this->authorize('view', $dte);

        return $this->construirPdf($dte)->download($this->nombrePdf($dte));
    }

    /**
     * Construye el PDF (delegado a DtePdfService, reutilizado por el Job de correo). Es la
     * copia de la oficina: lleva el «Estado técnico (interno)», que el PDF del cliente no.
     */
    private function construirPdf(Dte $dte): \Barryvdh\DomPDF\PDF
    {
        return app(\App\Services\Dte\DtePdfService::class)->pdf($dte, interno: true);
    }

    /** Emisor a mostrar en el PDF/impresión (empresa real si el enlazado es placeholder). */
    public function resolverEmisorParaPdf(Dte $dte): ?Empresa
    {
        return app(\App\Services\Dte\DtePdfService::class)->emisor($dte);
    }

    /** Nombre del archivo PDF (delegado). */
    private function nombrePdf(Dte $dte): string
    {
        return app(\App\Services\Dte\DtePdfService::class)->nombre($dte);
    }

    /**
     * Ver (inline) el JSON oficial PRELIMINAR ya generado. Solo lectura del archivo
     * apuntado por json_generado_path; NO regenera, NO toca BD, NO firma, NO transmite.
     */
    public function verJson(Dte $dte): Response
    {
        $this->authorize('verJson', $dte); // gestor + json_generado_path presente (DtePolicy)

        [$disco, $ruta] = $this->rutaJsonSegura($dte);

        $contenido = Storage::disk($disco)->get($ruta);

        return response($contenido, 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'inline; filename="'.basename($ruta).'"',
            'X-Robots-Tag' => 'noindex',
        ]);
    }

    /**
     * Descargar la entrega fiscal con firma y sello; fuera de alcance fiscal conserva
     * el JSON técnico preliminar. Solo lectura: no regenera, firma ni toca BD.
     */
    public function descargarJson(Dte $dte): StreamedResponse|RedirectResponse
    {
        // El mismo permiso de gestor permite diagnosticar un aceptado sin ruta JSON.
        $this->authorize($dte->estado === EstadoDte::Aceptado ? 'verEstadoTecnico' : 'verJson', $dte);

        $entrega = app(ArchivoEntregaDteService::class)->construir($dte);
        if ($entrega->entregable()) {
            return response()->streamDownload(fn () => print $entrega->contenido, $entrega->nombre, [
                'Content-Type' => 'application/json; charset=utf-8',
            ]);
        }
        if ($entrega->estado === ArchivoEntregaDte::INCOMPLETO) {
            return back()->with('error', $entrega->explicacion().' '.implode('; ', $entrega->recuperacion).'.');
        }

        $this->authorize('verJson', $dte);
        [$disco, $ruta] = $this->rutaJsonSegura($dte);

        return Storage::disk($disco)->download($ruta, basename($ruta), [
            'Content-Type' => 'application/json; charset=utf-8',
        ]);
    }

    /**
     * Generar el JSON oficial PRELIMINAR desde la UI usando el mismo DteJsonService
     * que el comando `dte:generar-json`: asigna numeración, serializa, valida contra
     * el schema y guarda el archivo + json_generado_path (todo en una transacción).
     * NO firma, NO transmite, NO guarda sello, NO cambia estado a aceptado.
     */
    public function generarJson(Dte $dte, DteJsonService $jsonService): RedirectResponse
    {
        // gestor + estado generado + sin JSON previo (no se regenera desde la UI).
        $this->authorize('generarJson', $dte);

        return $this->conCandadoDeEmision(
            $dte,
            fn () => $this->generarJsonConCandado($dte, $jsonService),
            fn (string $aviso) => redirect()->route('facturacion.show', $dte)->with('error', $aviso),
        );
    }

    private function generarJsonConCandado(Dte $dte, DteJsonService $jsonService): RedirectResponse
    {
        try {
            $jsonService->generar($dte); // force=false: nunca regenera desde la UI
        } catch (DteJsonInvalidoException $e) {
            return redirect()
                ->route('facturacion.show', $dte)
                ->with('error', 'No se guardó nada porque Hacienda rechazaría el documento: '
                    .implode(' | ', array_slice($e->errores, 0, 8)));
        } catch (DteJsonException $e) {
            return redirect()
                ->route('facturacion.show', $dte)
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('facturacion.show', $dte)
            ->with('status', 'JSON generado localmente. SIN FIRMA / SIN TRANSMISIÓN / NO ENVIADO A HACIENDA.');
    }

    /**
     * Acción MANUAL única: firma y transmite el DTE en un solo paso, de forma idempotente.
     * Usa el núcleo compartido {@see FirmaTransmisionDte} (el mismo de la factura automática
     * de la tienda web) y su máquina de estados; NO duplica lógica de firma/transmisión. En modo MOCK
     * (DTE_FIRMADOR_MOCK / MH_MOCK) simula firma y aceptación sin firmador ni red.
     *
     * Garantías: NO consume correlativo nuevo (lo asigna la generación de JSON), NO re-firma si
     * ya hay JWS, NO retransmite si ya hay sello / está aceptado, y ante cualquier fallo deja el
     * documento en un estado consistente (generado o firmado) para reintentar. NO toca correos
     * ni PPQ.
     */
    public function firmarTransmitir(
        Request $request,
        Dte $dte,
        FirmaTransmisionDte $firmaTransmision,
        DteTransmisionService $transmision,
    ): RedirectResponse {
        $this->authorize('firmarTransmitir', $dte);

        return $this->conCandadoDeEmision(
            $dte,
            fn () => $this->firmarTransmitirConCandado($request, $dte, $firmaTransmision, $transmision),
            fn (string $aviso) => redirect()->route('facturacion.show', $dte)->with('error', $aviso),
        );
    }

    /**
     * Un solo pedido a la vez por documento: generar, firmar y transmitir van juntos bajo
     * {@see CandadoEmisionDte}. Quien llega segundo (otra pestaña, otro usuario, un
     * reenvío con Hacienda lenta) no hace nada y recibe el aviso de `$ocupado`.
     *
     * @param  Closure(): RedirectResponse  $accion
     * @param  Closure(string): RedirectResponse  $ocupado
     */
    private function conCandadoDeEmision(Dte $dte, Closure $accion, Closure $ocupado): RedirectResponse
    {
        try {
            return CandadoEmisionDte::ejecutar($dte, $accion);
        } catch (DteEmisionEnCursoException $e) {
            Log::info('DTE: emisión ya en curso, el segundo pedido no hizo nada', ['dte_id' => $dte->id]);

            return $ocupado($e->getMessage());
        }
    }

    /** Lo de {@see firmarTransmitir()}, ya con el candado del documento y releído. */
    private function firmarTransmitirConCandado(
        Request $request,
        Dte $dte,
        FirmaTransmisionDte $firmaTransmision,
        DteTransmisionService $transmision,
    ): RedirectResponse {
        $volver = redirect()->route('facturacion.show', $dte);

        // 0. Idempotencia dura: si ya está aceptado o ya tiene sello, no se hace nada.
        if ($dte->estado === EstadoDte::Aceptado || filled($dte->sello_recepcion)) {
            return $volver->with('status', 'El documento ya fue aceptado; no se vuelve a firmar ni transmitir.');
        }

        // 0.1 GUARDIA DE EMISIÓN REAL A PRODUCCIÓN: si los candados permiten transmitir de
        // verdad a producción, exigir la frase EXACTA escrita a mano. En MODO SEGURO
        // (paralelo/mock/dry-run/apitest) esto NO aplica (emisionRealPosible=false) y el
        // flujo sigue con su doble confirmación normal, sin estorbar. Antes de firmar/transmitir.
        if ($transmision->emisionRealPosible()
            && trim((string) $request->input('confirmacion_emision', '')) !== 'EMITIR PRODUCCION') {
            Log::warning('DTE firmar-transmitir: emisión real bloqueada por falta de frase', ['dte_id' => $dte->id]);

            return $volver->with('error', 'Emisión a PRODUCCIÓN bloqueada: para emitir REAL, escribí exactamente '
                .'la frase EMITIR PRODUCCION en el campo de confirmación. No se firmó ni transmitió nada.');
        }

        Log::info('DTE firmar-transmitir: inicio', [
            'dte_id' => $dte->id,
            'estado' => $dte->estado->value,
            'numero_control' => $dte->numero_control,
            'codigo_generacion' => $dte->codigo_generacion,
            'mock_firma' => (bool) config('dte.firma.mock'),
            'mock_transmision' => (bool) config('dte.transmision.mock'),
        ]);

        // Núcleo compartido: asegura JSON, firma (si generado) y transmite.
        $res = $firmaTransmision->procesar($dte, $request->user());
        if (isset($res['error'])) {
            return $volver->with('error', $res['error']);
        }

        $dte->refresh();

        Log::info('DTE firmar-transmitir: fin', [
            'dte_id' => $dte->id,
            'resultado' => $res['resultado']['resultado'],
            'estado_final' => $dte->estado->value,
        ]);

        return $this->respuestaFirmarTransmitir($volver, $res['resultado']);
    }

    /**
     * ACCIÓN REAL DE PRODUCCIÓN: "Generar y transmitir producción". Explícita y
     * separada del botón normal "Generar" (que sigue siendo local/seguro). Corre el
     * preflight de producción, exige la barrera anti-Conta y la frase EMITIR PRODUCCION,
     * y ejecuta: generar (si borrador) → firmar real → transmitir → guardar respuesta.
     * NO envía correo (eso queda como acción manual aparte).
     */
    public function generarTransmitirProduccion(
        Request $request,
        Dte $dte,
        FirmaTransmisionDte $firmaTransmision,
        DteGeneracionService $generacion,
        PreflightEmisionProduccion $preflightCcf,
        PreflightEmisionProduccionFactura $preflightFactura,
        PreflightEmisionProduccionExportacion $preflightExportacion,
    ): RedirectResponse {
        $this->authorize('generarTransmitirProduccion', $dte);

        return $this->conCandadoDeEmision(
            $dte,
            fn () => $this->generarTransmitirProduccionConCandado($request, $dte, $firmaTransmision, $generacion, $preflightCcf, $preflightFactura, $preflightExportacion),
            fn (string $aviso) => redirect()->route('facturacion.show', $dte)->with('error', $aviso),
        );
    }

    /** Lo de {@see generarTransmitirProduccion()}, ya con el candado del documento y releído. */
    private function generarTransmitirProduccionConCandado(
        Request $request,
        Dte $dte,
        FirmaTransmisionDte $firmaTransmision,
        DteGeneracionService $generacion,
        PreflightEmisionProduccion $preflightCcf,
        PreflightEmisionProduccionFactura $preflightFactura,
        PreflightEmisionProduccionExportacion $preflightExportacion,
    ): RedirectResponse {
        $volver = redirect()->route('facturacion.show', $dte);

        // 0. Idempotencia dura: si ya está aceptado o ya tiene sello, no se repite nada.
        if ($dte->estado === EstadoDte::Aceptado || filled($dte->sello_recepcion)) {
            return $volver->with('status', 'El documento ya fue aceptado; no se vuelve a generar/firmar/transmitir.');
        }

        $dte->loadMissing('lineas', 'cliente', 'clienteSucursal');

        // 1. Preflight de producción ESPECÍFICO del tipo (servidor): CCF/Factura/FEX cada
        // uno con sus propios checks. Si falta algo, bloquea y explica.
        $preflight = $this->preflightParaTipo($dte, $preflightCcf, $preflightFactura, $preflightExportacion);
        if (! $preflight) {
            return $volver->with('error', 'Tipo de documento sin preflight de producción configurado. No se hizo nada.');
        }
        $pf = $preflight->evaluar($dte);
        if (! $pf['puede']) {
            return $volver->with('error', 'Emisión a producción bloqueada por el preflight. Falta: '
                .implode('; ', $pf['faltantes']).'. No se generó, firmó ni transmitió nada.');
        }

        // 2. Confirmación de revisión (casilla del modal) obligatoria — mismo mecanismo
        // para los tres tipos; el texto en pantalla puede variar levemente pero la
        // exigencia de marcarla es igual de estricta.
        if (! $request->boolean('barrera_conta')) {
            return $volver->with('error', 'Confirmá la revisión del documento antes de emitir. No se hizo nada.');
        }

        // 3. Frase exacta EMITIR PRODUCCION (además de la guardia del navegador).
        if (trim((string) $request->input('confirmacion_emision', '')) !== 'EMITIR PRODUCCION') {
            Log::warning('DTE generar-transmitir-produccion: frase faltante', ['dte_id' => $dte->id]);

            return $volver->with('error', 'Emisión a PRODUCCIÓN bloqueada: escribí exactamente la frase '
                .'EMITIR PRODUCCION. No se generó, firmó ni transmitió nada.');
        }

        Log::info('DTE generar-transmitir-produccion: inicio', [
            'dte_id' => $dte->id, 'estado' => $dte->estado->value,
        ]);

        if ($dte->estado === EstadoDte::Borrador && ($plazo = PlazoNotaCredito::fueraDePlazo($dte))) {
            return back()->withErrors(['generar' => PlazoNotaCredito::aviso($plazo)]);
        }

        // Mismos avisos de la orden de compra que «Generar»: no frenan si se confirman.
        $avisosOc = $dte->estado === EstadoDte::Borrador ? ReglaOrdenCompra::avisos($dte) : [];
        if ($avisosOc !== [] && ! $this->confirmaAvisosOc($request, $dte, $avisosOc)) {
            return $volver->with('error', 'Revisá antes de emitir: '.implode(' ', $avisosOc)
                .' Si va así, marcá la confirmación de la orden de compra y emitilo de nuevo. No se hizo nada.');
        }

        // 4. Generar SOLO si todavía es borrador (asigna correlativo + numeración + JSON).
        if ($dte->estado === EstadoDte::Borrador) {
            try {
                $generacion->generar($dte, $request->user(), null, $avisosOc);
                $dte->refresh();
            } catch (GeneracionException $e) {
                return $volver->with('error', 'No se pudo generar el documento: '.$e->getMessage().' No se transmitió nada.');
            } catch (UniqueConstraintViolationException $e) {
                // Otro pedido usó ese número entre la lectura y el guardado: la base lo frenó y
                // la transacción de generar() ya revirtió todo, como en «Generar».
                Log::error('No se pudo generar el DTE por un conflicto de numeración en BD.', [
                    'dte_id' => $dte->id,
                    'exception' => $e->getMessage(),
                ]);

                return $volver->with('error', 'No se pudo generar el documento: otro documento acaba de tomar ese número. El borrador quedó como estaba y no se transmitió nada: intentá de nuevo.');
            }
        }

        // 5. Firmar (real) + transmitir (núcleo compartido). NO envía correo.
        $res = $firmaTransmision->procesar($dte, $request->user());
        if (isset($res['error'])) {
            return $volver->with('error', $res['error']);
        }

        $dte->refresh();
        Log::info('DTE generar-transmitir-produccion: fin', [
            'dte_id' => $dte->id, 'resultado' => $res['resultado']['resultado'], 'estado_final' => $dte->estado->value,
        ]);

        return $this->respuestaFirmarTransmitir($volver, $res['resultado']);
    }

    /**
     * «Es otra venta: se emite igual». La copia de un CCF rechazado que Hacienda después
     * aceptó queda frenada ({@see CopiaDeAceptadoTardio}), y también la copia de la que no
     * se pudo determinar el original; esto la libera, a pedido de quien puede emitir y con
     * un motivo que queda en la bitácora. No invalida nada ni mueve pedidos.
     */
    public function resolverCopiaDeAceptado(Request $request, Dte $dte, CopiaDeAceptadoTardio $copias): RedirectResponse
    {
        $this->authorize('resolverCopiaDeAceptado', $dte);

        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:300'],
        ], [
            'motivo.required' => 'Contá por qué es otra venta.',
            'motivo.min' => 'El motivo tiene que decir algo: después nadie sabrá por qué se emitió.',
        ]);

        ['original' => $original, 'sin_determinar' => $sinDeterminar] = $copias->freno($dte);
        if ($original === null && ! $sinDeterminar) {
            return back()->withErrors(['motivo' => 'Este documento no tiene nada pendiente de revisar.']);
        }

        $copias->resolver($dte, $original, $request->user(), trim($datos['motivo']));

        return back()->with('status', 'Quedó anotado que es otra venta. Ya se puede emitir.');
    }

    /**
     * Resuelve el preflight de producción específico según el tipo del DTE. CCF usa
     * el suyo (histórico, con reconciliación de correlativo externo/Conta); Factura y
     * FEX usan los suyos propios (mismos checks de infraestructura vía
     * ChecksProduccionComunes + validaciones fiscales propias de cada tipo). Ningún
     * tipo sin mapear aquí puede usar la acción real (la Policy ya lo impide antes).
     */
    private function preflightParaTipo(
        Dte $dte,
        PreflightEmisionProduccion $preflightCcf,
        PreflightEmisionProduccionFactura $preflightFactura,
        PreflightEmisionProduccionExportacion $preflightExportacion,
    ): PreflightEmisionProduccion|PreflightEmisionProduccionFactura|PreflightEmisionProduccionExportacion|null {
        return match ($dte->tipo_dte) {
            TipoDte::CreditoFiscal => $preflightCcf,
            TipoDte::Factura => $preflightFactura,
            TipoDte::FacturaExportacion => $preflightExportacion,
            default => null,
        };
    }

    /**
     * Traduce el resultado de la transmisión a un redirect con mensaje claro:
     *  - aceptado  → status (con sello).
     *  - rechazado → error con el motivo completo (mensaje + observaciones del MH).
     *  - transitorio (error_conexion/token_invalido/respuesta_malformada/error_http/…) → error
     *    invitando a reintentar (el documento sigue firmado).
     *
     * @param  array{resultado: string, http_status: int|null, mensaje: string, sello: string|null, observaciones?: array<int, string>}  $r
     */
    private function respuestaFirmarTransmitir(RedirectResponse $volver, array $r): RedirectResponse
    {
        if ($r['resultado'] === 'transitorio') {
            return $volver->with('status', $r['mensaje']);
        }
        $mock = (bool) config('dte.transmision.mock');
        $sufijoMock = $mock ? ' [MODO PRUEBA / MOCK — NO VÁLIDO ANTE HACIENDA]' : '';

        if ($r['resultado'] === 'aceptado') {
            $sello = $r['sello'] ?? null;

            return $volver->with('status', 'Documento ACEPTADO'.($mock ? ' (simulado)' : ' por Hacienda').'.'
                .(filled($sello) ? ' Sello: '.$sello.'.' : '').$sufijoMock);
        }

        if ($r['resultado'] === 'rechazado') {
            $detalle = $r['mensaje'];
            if (! empty($r['observaciones'])) {
                $detalle .= ' — '.implode(' | ', $r['observaciones']);
            }

            return $volver->with('error', 'Documento RECHAZADO'.($mock ? ' (simulado)' : ' por Hacienda').': '
                .$detalle.$sufijoMock);
        }

        // Sin confirmar si Hacienda lo recibió: el mensaje ya dice qué pasó y qué hacer.
        if ($r['resultado'] === DteTransmisionResiliente::ESTADO_INCIERTO) {
            return $volver->with('error', $r['mensaje']);
        }

        // Transitorio: el documento queda firmado y se puede reintentar. El código del
        // resultado y el detalle técnico ya quedaron en el registro (FirmaTransmisionDte).
        return $volver->with('error', 'No se completó la transmisión: '.$r['mensaje']
            .' El documento queda firmado; podés reintentar.');
    }

    /**
     * DRY-RUN visual: arma el payload de transmisión y muestra un resumen SEGURO en
     * la pantalla. NO hace HTTP, NO transmite, NO guarda sello, NO cambia estado, NO
     * muestra token/contraseña ni el JWS completo. Solo gestores.
     */
    public function dryRun(Dte $dte, DteTransmisionService $transmision): RedirectResponse
    {
        $this->authorize('verEstadoTecnico', $dte);

        try {
            $resumen = $transmision->dryRun($dte);
        } catch (DteTransmisionException $e) {
            return redirect()
                ->route('facturacion.show', $dte)
                ->with('error', 'No se puede preparar el dry-run: '.$e->getMessage());
        }

        return redirect()
            ->route('facturacion.show', $dte)
            ->with('dry_run', $resumen)
            ->with('status', 'Dry-run ejecutado (solo diagnóstico). NO se transmitió nada a Hacienda.');
    }

    /**
     * Autocomplete del «documento de reemplazo» del asistente de invalidación (paso 2 del
     * tipo 1 de CAT-024). SOLO CONSULTA: devuelve el MISMO universo que la vista ya
     * precarga en `show()` —ver {@see BusquedaDocumentoReemplazo}—, filtrado por el texto
     * escrito. No decide nada: el código que el navegador devuelva lo revalidan de cero el
     * Form Request y `SerializadorInvalidacionMh::candados()`, exactamente igual que si se
     * hubiera escrito a mano en el modo avanzado.
     *
     * Exige la MISMA ability que ver el bloque de invalidación (`verInvalidacion`), además
     * del permiso `dte.invalidar` del middleware de la ruta.
     */
    public function buscarReemplazoInvalidacion(
        Request $request,
        Dte $dte,
        BusquedaDocumentoReemplazo $reemplazos,
    ): JsonResponse {
        $this->authorize('verInvalidacion', $dte);

        return response()->json([
            'ok' => true,
            'resultados' => $reemplazos->opciones(
                $reemplazos->buscar($dte, (string) $request->input('q', ''))
            ),
        ]);
    }

    /**
     * DRY-RUN visual de la INVALIDACIÓN (evento anulardte): arma el evento con los datos
     * de config + form, lo valida contra el schema y muestra a qué endpoint iría, el estado
     * de los candados y el evento serializado. Solo lectura: NO firma, NO transmite, NO
     * toca BD, NO muestra secretos (el `documento`/JWS va como marcador). Solo gestores.
     */
    public function dryRunInvalidacion(Request $request, Dte $dte, DteInvalidacionService $invalidacionService): RedirectResponse
    {
        $this->authorize('verInvalidacion', $dte);

        $evento = $this->eventoInvalidacionDesdeRequest($request, $dte);

        try {
            $resumen = $invalidacionService->dryRun($dte, $evento);
        } catch (DteInvalidacionException $e) {
            return redirect()
                ->route('facturacion.show', $dte)
                ->with('error', 'No se puede preparar el dry-run de invalidación: '.$e->getMessage());
        }

        return redirect()
            ->route('facturacion.show', $dte)
            ->with('dry_run_invalidacion', $resumen)
            ->with('status', 'Dry-run de invalidación ejecutado (solo diagnóstico). NO se firmó ni transmitió nada.');
    }

    /**
     * Firma el evento de invalidación en MODO MOCK (Fase C): persiste columnas dedicadas
     * (JSON/JWS ficticios + sello MOCK) SIN transmitir a Hacienda, SIN cambiar el estado del
     * DTE y SIN tocar la evidencia de recepción original. La transmisión REAL a apitest NO
     * está disponible desde la UI: se hace solo por consola (dte:invalidacion-real).
     */
    public function invalidarMock(Request $request, Dte $dte, DteInvalidacionMockService $mockService): RedirectResponse
    {
        $this->authorize('invalidarMock', $dte);

        $evento = $this->eventoInvalidacionDesdeRequest($request, $dte);
        $confirmar = $request->boolean('confirmar_sin_flag');

        try {
            $r = $mockService->firmarMock($dte, $evento, persistir: true, permitirSinMock: $confirmar);
        } catch (DteInvalidacionException $e) {
            return redirect()
                ->route('facturacion.show', $dte)
                ->with('error', 'No se pudo firmar la invalidación en MOCK: '.$e->getMessage());
        }

        return redirect()
            ->route('facturacion.show', $dte)
            ->with('status', 'Evento de invalidación firmado en MODO PRUEBA (MOCK). Sello: '.$r['sello_invalidacion']
                .'. NO se transmitió nada a Hacienda y el estado del DTE ("'.$r['estado_dte'].'") no cambió.');
    }

    /**
     * Transmisión REAL del evento de invalidación a Hacienda (anulardte) desde la web.
     *
     * Reutiliza tal cual {@see DteInvalidacionService::transmitir()} (NO duplica su lógica):
     * ese servicio RE-valida TODOS los candados (flags, firma real, ambiente/endpoint,
     * doble invalidación, evidencia protegida, matriz documento x motivo, sustituto
     * verificado y notas de crédito/débito vigentes), solo transiciona
     * Aceptado→Invalidado si Hacienda ACEPTA, conserva el estado en rechazo/fallo y registra
     * la auditoría. La frase exacta INVALIDAR DTE y la candidatura las valida el Form Request
     * en servidor. En el entorno actual (modo seguro) los candados la BLOQUEAN.
     */
    public function transmitirInvalidacion(TransmitirInvalidacionRequest $request, Dte $dte, DteInvalidacionService $invalidacionService): RedirectResponse
    {
        // Defensa en profundidad (el Form Request ya autorizó).
        $this->authorize('transmitirInvalidacion', $dte);

        $evento = $this->eventoInvalidacionDesdeConfig(
            TipoAnulacionMh::from((int) $request->input('tipo')),
            $request->input('motivo'),
            $request->input('reemplazo'),
            TransmitirInvalidacionRequest::solicitanteDe($request->all()),
        );

        try {
            // `confirmar_nc_relacionada` ya NO se lee: la dependencia de notas fiscales
            // vigentes es una prohibición del MH, no un riesgo confirmable. El campo se
            // sigue aceptando en el Form Request solo para no romper integraciones viejas.
            $r = $invalidacionService->transmitir(
                $dte,
                $evento,
                transmitirReal: true,
                confirmoInvalidar: true,
            );
        } catch (DteEvidenciaProtegidaException|DteInvalidacionException $e) {
            // Candado o evidencia protegida: nada se transmitió ni persistió (estado conservado).
            return redirect()
                ->route('facturacion.show', $dte)
                ->with('error', 'No se pudo transmitir la invalidación: '.$e->getMessage());
        }

        // Rechazo que puede ser «ya estaba invalidado»: no se ofrece revertir ni reintentar.
        if ($r['revisar'] ?? false) {
            return redirect()->route('facturacion.show', $dte)->with('error', $r['mensaje'].' Estado del documento: "'.$r['estado_dte'].'".');
        }

        // El servicio ya conservó el estado en rechazo/fallo y solo pasó a Invalidado si
        // Hacienda aceptó. Nunca crea una NC automáticamente: la reversión es una acción aparte.
        return match ($r['resultado']) {
            'aceptado' => redirect()->route('facturacion.show', $dte)->with(
                'status',
                'Invalidación ACEPTADA por Hacienda. Sello de invalidación: '.$r['sello'].'. El documento quedó en estado "'.$r['estado_dte'].'".'
            ),
            'rechazado' => redirect()->route('facturacion.show', $dte)->with(
                'error',
                'Hacienda RECHAZÓ la invalidación: '.$r['mensaje'].'. El documento conserva su estado ("'.$r['estado_dte'].'"). '
                .'Si la invalidación ya no procede, podés revertirlo con una nota de crédito.'
            ),
            // Hacienda contestó, pero no se pudo comprobar que la respuesta sea de este
            // documento o le faltó el sello: no se guardó y no conviene reintentar a ciegas.
            'aceptacion_sin_comprobar', 'rechazo_sin_comprobar' => redirect()->route('facturacion.show', $dte)->with(
                'error',
                $r['mensaje'].' Estado del documento: "'.$r['estado_dte'].'".'
            ),
            // El token no llegó a procesarse: se puede reintentar sin más.
            'token_invalido' => redirect()->route('facturacion.show', $dte)->with(
                'error',
                'No se completó la invalidación ('.$r['resultado'].'): '.$r['mensaje'].'. El documento conserva su estado ("'.$r['estado_dte'].'"); podés reintentar.'
            ),
            // Sin respuesta definitiva: Hacienda pudo haberla tomado; el mensaje dice qué verificar.
            default => redirect()->route('facturacion.show', $dte)->with(
                'error',
                'No se completó la invalidación ('.$r['resultado'].'): '.$r['mensaje'].' El documento conserva su estado ("'.$r['estado_dte'].'").'
            ),
        };
    }

    /**
     * Valida los campos del formulario de invalidación (tipo CAT-024, motivo, reemplazo) y
     * construye el EventoInvalidacionData con el responsable/solicitante de config.
     */
    private function eventoInvalidacionDesdeRequest(Request $request, Dte $dte): EventoInvalidacionData
    {
        // Normalización previa: un campo vacío es «sin valor», no un valor enviado. El
        // hidden del asistente viaja siempre, incluso cuando el motivo no pide sustituto.
        //
        // Se reutilizan los normalizadores del Form Request de la transmisión real —no una
        // copia— para que mock y dry-run traten la entrada EXACTAMENTE igual. Solo tocan
        // cadenas: un `reemplazo[]=x` llega intacto al validador, que lo rechaza por la
        // regla `string`, en vez de reventar en un `(string)` sobre un arreglo.
        $request->merge([
            'reemplazo' => TransmitirInvalidacionRequest::normalizarCodigo($request->input('reemplazo')),
            'motivo' => TransmitirInvalidacionRequest::normalizarTexto($request->input('motivo')),
        ]);

        // MISMA matriz que el Form Request de la transmisión real: mock y dry-run no pueden
        // aceptar un evento que el envío real rechazaría. Con un `tipo` no escalar no se
        // deduce nada (`(int) ['3']` sería el motivo 1): se cae al motivo 2, que no exige
        // sustituto, y la regla de `tipo` reporta la falla real.
        $requisitos = function () use ($request, $dte) {
            $entrada = $request->input('tipo');
            $motivo = is_scalar($entrada) ? TipoAnulacionMh::tryFrom((int) $entrada) : null;

            return PoliticaInvalidacion::requisitos($dte->tipo_dte, $motivo ?? TipoAnulacionMh::RescindirOperacion);
        };

        $datos = $request->validate([
            'tipo' => ['required', Rule::in(array_map(fn ($t) => $t->value, TipoAnulacionMh::cases()))],
            // Límite 200: el de invalidacion-schema-v3 para motivo.motivoAnulacion.
            'motivo' => ['nullable', 'string', 'max:200', Rule::requiredIf(fn () => $requisitos()->requiereMotivoTexto)],
            'reemplazo' => [
                'nullable', 'string', 'max:36',
                Rule::requiredIf(fn () => $requisitos()->requiereReemplazo),
                Rule::prohibitedIf(fn () => $requisitos()->prohibeReemplazo()),
            ],
            ...TransmitirInvalidacionRequest::reglasSolicitante(),
        ], [
            'motivo.required' => 'El motivo en texto es obligatorio para el tipo 3 (Otro).',
            'reemplazo.required' => 'Para este documento y motivo hace falta el código de generación del documento '
                .'que lo sustituye, previamente aceptado por Hacienda.',
            'reemplazo.prohibited' => 'Esta combinación de documento y motivo no admite documento de reemplazo: '
                .'el evento debe viajar con codigoGeneracionR en null.',
        ]);

        return $this->eventoInvalidacionDesdeConfig(
            TipoAnulacionMh::from((int) $datos['tipo']),
            $datos['motivo'] ?? null,
            $datos['reemplazo'] ?? null,
            TransmitirInvalidacionRequest::solicitanteDe($datos),
        );
    }

    /**
     * Arma el EventoInvalidacionData con el responsable de config('dte.invalidacion.*') —la
     * persona designada por el emisor— y el solicitante del formulario si lo hay (si no, el
     * de config, igual que los comandos de consola). El tipo/motivo/reemplazo los aporta
     * quien invoca.
     *
     * @param  array{nombre: ?string, tipo: ?string, numero: ?string}|null  $solicitante
     */
    private function eventoInvalidacionDesdeConfig(TipoAnulacionMh $tipo, ?string $motivo = null, ?string $reemplazo = null, ?array $solicitante = null): EventoInvalidacionData
    {
        $solicitante ??= TransmitirInvalidacionRequest::solicitanteDe([]);

        return new EventoInvalidacionData(
            tipoAnulacion: $tipo,
            nombreResponsable: config('dte.invalidacion.responsable.nombre') ?: null,
            tipoDocResponsable: config('dte.invalidacion.responsable.tipo_doc') ?: null,
            numDocResponsable: config('dte.invalidacion.responsable.num_doc') ?: null,
            nombreSolicita: $solicitante['nombre'],
            tipoDocSolicita: $solicitante['tipo'],
            numDocSolicita: $solicitante['numero'],
            motivoAnulacion: $motivo,
            codigoGeneracionReemplazo: $reemplazo,
        );
    }

    /**
     * Ver (inline) el JWS firmado localmente. Solo lectura del archivo apuntado por
     * json_firmado_path; NO transmite, NO toca BD, NO cambia estado, NO guarda sello.
     */
    public function verJsonFirmado(Dte $dte): Response
    {
        $this->authorize('verJsonFirmado', $dte); // gestor + json_firmado_path presente (DtePolicy)

        [$disco, $ruta] = $this->rutaArchivoSegura(
            $dte->json_firmado_path,
            (string) config('dte.storage.firmados', 'dte/firmados'),
            'documento firmado'
        );

        $contenido = Storage::disk($disco)->get($ruta);

        return response($contenido, 200, [
            'Content-Type' => 'text/plain; charset=utf-8', // JWS compacto (no JSON)
            'Content-Disposition' => 'inline; filename="'.basename($ruta).'"',
            'X-Robots-Tag' => 'noindex',
        ]);
    }

    /**
     * Descargar el JWS firmado localmente. Solo lectura; mismas garantías que
     * verJsonFirmado (no transmite, no toca BD, no cambia estado, no guarda sello).
     */
    public function descargarJsonFirmado(Dte $dte): StreamedResponse
    {
        $this->authorize('verJsonFirmado', $dte);

        [$disco, $ruta] = $this->rutaArchivoSegura(
            $dte->json_firmado_path,
            (string) config('dte.storage.firmados', 'dte/firmados'),
            'documento firmado'
        );

        return Storage::disk($disco)->download($ruta, basename($ruta));
    }

    /**
     * Resuelve y valida la ruta del JSON generado. Garantiza que se lea ÚNICAMENTE el
     * archivo bajo la carpeta oficial de JSON del disco configurado: rechaza path
     * traversal y rutas fuera de esa carpeta, y exige que el archivo exista.
     *
     * @return array{0: string, 1: string} [disco, ruta relativa al disco]
     */
    private function rutaJsonSegura(Dte $dte): array
    {
        return $this->rutaArchivoSegura(
            $dte->json_generado_path,
            (string) config('dte.storage.json', 'dte/json'),
            'JSON generado'
        );
    }

    /**
     * Resuelve y valida una ruta de archivo del DTE: solo se lee dentro de la carpeta
     * indicada del disco configurado. Rechaza path traversal y rutas fuera de esa
     * carpeta, y exige que el archivo exista. No toca BD.
     *
     * @return array{0: string, 1: string} [disco, ruta relativa al disco]
     */
    private function rutaArchivoSegura(?string $ruta, string $carpeta, string $tipoLabel): array
    {
        $disco = (string) config('dte.storage.disk', 'local');
        $carpeta = trim($carpeta, '/');
        $rutaNorm = ltrim(str_replace('\\', '/', (string) $ruta), '/');

        // Sin path traversal y dentro de la carpeta oficial.
        if ($rutaNorm === '' || str_contains($rutaNorm, '..') || ! str_starts_with($rutaNorm, $carpeta.'/')) {
            abort(404, 'El '.$tipoLabel.' no está disponible para este documento.');
        }
        if (! Storage::disk($disco)->exists($rutaNorm)) {
            abort(404, 'No se encontró el archivo del '.$tipoLabel.' en el almacenamiento.');
        }

        return [$disco, $rutaNorm];
    }

    public function edit(Request $request, Dte $dte): View
    {
        $this->authorize('update', $dte); // 403 si no es borrador (DtePolicy)

        // La Nota de crédito tiene su propia pantalla (acreditar líneas del original).
        if ($dte->tipo_dte === TipoDte::NotaCredito) {
            return $this->editNotaCredito($dte);
        }

        $dte->load(['cliente.pais', 'cliente.actividadEconomica', 'clienteSucursal', 'lineas', 'establecimiento', 'puntoVenta', 'exportacionOrigen', 'marcaDeClaude']);

        // Catálogo de productos disponibles para agregar al borrador (ya visible,
        // con precio resuelto y filtro en vivo en la vista).
        $productosDisponibles = $this->productosDisponibles($dte);

        // Catálogos oficiales para la sección "Datos aduaneros" (solo FEX tipo 11,
        // editable mientras siga en borrador). Solo lectura de catalogos_mh.
        $catalogosAduaneros = $dte->tipo_dte === TipoDte::FacturaExportacion ? [
            'tiposItemExpor' => TipoItemExportacion::cases(),
            'recintosFiscales' => CatalogoMh::where('cat', '027')->orderBy('codigo')->get(['codigo', 'valor']),
            'tiposRegimen' => CatalogoMh::where('cat', '033')->orderBy('codigo')->get(['codigo', 'valor']),
            'regimenes' => CatalogoMh::where('cat', '028')->orderBy('codigo')->get(['codigo', 'valor']),
            'incoterms' => CatalogoMh::where('cat', '031')->orderBy('codigo')->get(['codigo', 'valor']),
        ] : null;

        // Receptor (solo FEX): mismo panel compacto que ficha/PDF/impresión.
        $datosReceptor = ReceptorExportacionPresentacion::resolver($dte);

        // Info de retención para los totales (CCF): agente + umbral.
        $esAgenteRetencion = $this->borradores->esAgenteRetencion($dte);
        $umbralRetencion = number_format((float) config('dte.retencion_iva_umbral', 100), 2, '.', '');

        // Cantidad ya agregada por producto (para prellenar el input del catálogo y saber
        // si el botón es "Agregar" o "Actualizar"). producto_id => cantidad entera.
        $cantidadesPorProducto = $dte->lineas
            ->filter(fn (DteLinea $l) => $l->producto_id !== null)
            ->mapWithKeys(fn (DteLinea $l) => [$l->producto_id => (int) $l->cantidad])
            ->all();

        $ocDuplicada = $this->ccfConLaMismaOrden($dte);

        // Orden de compra con otra forma o sala sin código: aviso fijo arriba, con «Generar
        // igual». Los productos de la orden contra los del CCF van en el panel, que se repinta.
        $avisosOc = ReglaOrdenCompra::avisosDeForma($dte);
        $comparacionOc = ReglaOrdenCompra::comparacion($dte);
        $otraOrdenOc = OrdenCompraRecibida::hayOtraPosterior($dte);

        // Si salió de «Facturar» un pedido: «Viene del pedido N» y un aviso SUAVE de lo que
        // pasa de lo que llegó de la fábrica o no vino. NO frena la emisión.
        $dte->load(['enviosPedido' => fn ($q) => $q->vigentes()->orderBy('numero'), 'enviosPedido.pedido']);
        $avisosPedido = app(FacturarPedido::class)->avisosDelCcf($dte);

        // La copia de un rechazado que Hacienda después aceptó: no se emite sin revisarla.
        ['original' => $originalAceptado, 'sin_determinar' => $copiaSinDeterminar] = app(CopiaDeAceptadoTardio::class)->freno($dte);

        return view('facturacion.edit', compact('originalAceptado', 'copiaSinDeterminar', 'dte', 'productosDisponibles', 'esAgenteRetencion', 'umbralRetencion', 'cantidadesPorProducto', 'ocDuplicada', 'avisosOc', 'comparacionOc', 'otraOrdenOc', 'avisosPedido', 'catalogosAduaneros', 'datosReceptor'));
    }

    /**
     * Actualiza los DATOS ADUANEROS (tipo de ítem, recinto fiscal, tipo de régimen,
     * régimen, incoterm) de una Factura de exportación (11) en borrador. La misma
     * política 'update' exige borrador + gestor; DteBorradorService valida además
     * que el tipo sea 11 y que los códigos existan en su catálogo del MH.
     */
    public function actualizarDatosAduaneros(Request $request, Dte $dte): RedirectResponse
    {
        $this->authorize('update', $dte);

        $this->borradores->actualizarDatosAduaneros($dte, $request->only([
            'tipo_item_expor', 'recinto_fiscal', 'tipo_regimen', 'regimen', 'cod_incoterms',
        ]));

        return redirect()
            ->route('facturacion.edit', $dte)
            ->with('status', 'Datos aduaneros actualizados.');
    }

    /**
     * Catálogo de productos activos disponibles para agregar al borrador, con el
     * precio ya resuelto (sala → cliente → general) y marcado de origen.
     *
     * Orden: precios especiales del cliente/sala primero (los principales para
     * ese cliente), luego el resto por nombre; los "sin precio" al final y no
     * agregables.
     *
     * @return array<int, array<string, mixed>>
     */
    private function productosDisponibles(Dte $dte): array
    {
        $resolver = app(PrecioProductoResolver::class);

        $clienteEtiqueta = $dte->cliente?->nombre_comercial ?: $dte->cliente?->nombre;
        $salaEtiqueta = $dte->clienteSucursal?->nombre;

        $items = Producto::query()
            ->where('activo', true)
            ->orderBy('nombre')
            ->get()
            ->map(function (Producto $p) use ($resolver, $dte, $clienteEtiqueta, $salaEtiqueta) {
                $r = $resolver->resolverConOrigen($p, $dte->cliente_id, $dte->cliente_sucursal_id);
                $precio = $r['precio'];
                $esEspecial = $r['origen'] === 'sucursal' || $r['origen'] === 'cliente';
                $sinPrecio = $precio === null || ! is_numeric($precio) || (float) $precio <= 0;

                $origenLabel = match ($r['origen']) {
                    'sucursal' => 'especial '.($salaEtiqueta ?: 'sala'),
                    'cliente' => 'especial '.($clienteEtiqueta ?: 'cliente'),
                    default => 'precio general',
                };

                return [
                    'id' => $p->id,
                    'codigo' => $p->codigo,
                    'codigo_barra' => $p->codigo_barra,
                    'nombre' => $p->nombre,
                    'impuesto' => $p->tipo_impuesto?->label(),
                    'precio_fmt' => $sinPrecio ? null : number_format((float) $precio, 4),
                    'es_especial' => $esEspecial,
                    'origen_label' => $origenLabel,
                    'sin_precio' => $sinPrecio,
                    // Posición en la orden de compra (barcode/nombre); fuera de la lista al final.
                    'oc_rank' => OrdenProductosOc::rank($p->codigo_barra, $p->nombre),
                    'filtro' => mb_strtolower(trim(($p->codigo ?? '').' '.($p->codigo_barra ?? '').' '.$p->nombre)),
                ];
            });

        return $items
            ->sortBy([
                ['sin_precio', 'asc'],   // los sin precio (no agregables) al final
                ['oc_rank', 'asc'],      // orden fijo de la orden de compra
                ['nombre', 'asc'],       // desempate y fuera-de-lista por nombre
            ])
            ->values()
            ->all();
    }

    public function destroy(Dte $dte): RedirectResponse
    {
        $this->authorize('delete', $dte);

        $dte->delete(); // soft delete, solo borrador (policy + observer)

        return redirect()
            ->route('facturacion.index')
            ->with('status', 'Borrador eliminado.');
    }

    /**
     * DUPLICA un CCF en un borrador NUEVO editable (mismos cliente/sala/emisor/condición/
     * OC/observaciones y copia snapshot de las líneas). No modifica el original ni copia
     * numeración, correlativo, JSON/firma, sello/respuesta MH, correos ni anulaciones.
     * Si la OC copiada ya se usó, el aviso suave de OC duplicada aparece en la edición.
     */
    public function duplicar(Request $request, Dte $dte): RedirectResponse
    {
        $this->authorize('create', Dte::class);

        if ($dte->tipo_dte !== TipoDte::CreditoFiscal) {
            return back()->with('error', 'Solo se puede duplicar un Comprobante de Crédito Fiscal (CCF).');
        }

        try {
            $nuevo = $this->borradores->duplicarCcf($dte, $request->user());
        } catch (OrdenCompraRequeridaException $e) {
            return back()->with('error', 'No se pudo duplicar: '.$e->getMessage());
        } catch (ValidationException $e) {
            return back()->with('error', 'No se pudo duplicar: '.implode(' ', collect($e->errors())->flatten()->all()));
        }

        return redirect()
            ->route('facturacion.edit', $nuevo)
            ->with('status', 'CCF duplicado como borrador #'.$nuevo->id.' (a partir de '.($dte->numero_control ?? $dte->numero_interno ?? ('#'.$dte->id)).'). Revisá cantidades y orden de compra antes de generar.');
    }

    public function anular(Request $request, Dte $dte, DteAnulacionService $anulacion): RedirectResponse
    {
        $this->authorize('anular', $dte); // gestor + estado generado (DtePolicy)

        $datos = $request->validate([
            'motivo_anulacion' => ['required', Rule::in(array_map(fn ($m) => $m->value, MotivoAnulacion::cases()))],
            'observacion_anulacion' => ['nullable', 'string', 'max:1000'],
        ]);

        // El mismo candado que emitir: no se anula por dentro un documento que otro pedido
        // está firmando o transmitiendo en este momento.
        return $this->conCandadoDeEmision(
            $dte,
            function () use ($request, $dte, $anulacion, $datos) {
                try {
                    $anulacion->anular(
                        $dte,
                        MotivoAnulacion::from($datos['motivo_anulacion']),
                        $datos['observacion_anulacion'] ?? null,
                        $request->user(),
                    );
                } catch (AnulacionException $e) {
                    return back()->withErrors(['anular' => $e->getMessage()]);
                }

                return redirect()->route('facturacion.show', $dte)->with('status', 'Documento anulado internamente.');
            },
            fn (string $aviso) => back()->withErrors(['anular' => $aviso]),
        );
    }

    /**
     * Envía el documento por correo al cliente (MANUAL, síncrono): adjunta el PDF y,
     * si existen, el JSON oficial y el JWS firmado. Registra el intento en el historial
     * (enviado | error). NO transmite a Hacienda ni cambia el estado del DTE.
     */
    public function enviarCorreo(Request $request, Dte $dte, FirmaTransmisionDte $firmaTransmision): RedirectResponse
    {
        $this->authorize('enviarCorreo', $dte); // gestor + no borrador (DtePolicy)

        $datos = $request->validate([
            'destinatarios' => ['required', 'string', 'max:500'],
        ]);

        $emails = $this->parseDestinatarios($datos['destinatarios']);
        if ($emails === []) {
            return back()->withErrors(['destinatarios' => 'Indicá al menos un correo válido.'])->withInput();
        }

        // No mandar un correo incompleto: el DTE debe tener su JSON oficial guardado. Si falta
        // (documento viejo), se intenta generar automáticamente; si no se puede, se bloquea.
        if (($error = $this->asegurarJsonParaCorreo($dte, $firmaTransmision)) !== null) {
            return back()->withErrors(['destinatarios' => $error])->withInput();
        }

        $envio = $this->envioCorreo->encolar($dte, $emails, $request->user()?->id, DteEnvio::CANAL_CLIENTE);
        // Éxito (encolado nuevo o ya en cola): el envío corre en segundo plano (cola), la
        // respuesta NO espera al SMTP. Se redirige EN LA MISMA PESTAÑA a lo que se imprime: el
        // PDF y, si llegó por correo, la orden de compra (sin window.open, que el navegador
        // puede bloquear). Solo se abre si encoló.
        $mensaje = $envio === null
            ? 'El correo ya estaba en cola para esos destinatarios. Abriendo PDF para imprimir.'
            : 'Correo en cola para envío a: '.implode(', ', $emails).'. Abriendo PDF para imprimir.';

        return redirect()->route('facturacion.imprimir', $dte)->with('status', $mensaje);
    }

    /** Reenvía el documento con los destinatarios de un envío previo (nuevo registro). */
    public function reenviarCorreo(Request $request, Dte $dte, DteEnvio $envio): RedirectResponse
    {
        $this->authorize('enviarCorreo', $dte);
        abort_unless($envio->dte_id === $dte->id, 404);

        $emails = $envio->destinatarios ?: array_values(array_filter([$envio->destinatario]));
        if ($emails === []) {
            return back()->with('error', 'El envío no tiene destinatarios para reenviar.');
        }

        // El reenvío conserva el canal al cliente (es la acción del historial de la UI).
        $envio = $this->envioCorreo->encolar($dte, $emails, $request->user()?->id, DteEnvio::CANAL_CLIENTE);
        if ($envio === null) {
            return back()->with('status', 'Ya hay un envío pendiente para esos destinatarios; no se duplicó.');
        }

        return back()->with('status', 'Reenvío encolado para: '.implode(', ', $emails).'.');
    }

    /**
     * Envío RÁPIDO (un clic) del documento al correo del cliente/sala. Resuelve el
     * destinatario (sala → cliente); si no hay uno válido, muestra un mensaje claro y NO
     * intenta enviar. Reusa el MISMO pipeline encolado que enviarCorreo (PDF + JSON/JWS,
     * historial DteEnvio, job en cola). No transmite a Hacienda ni cambia el estado.
     */
    public function enviarCorreoCliente(Dte $dte, FirmaTransmisionDte $firmaTransmision): RedirectResponse
    {
        $this->authorize('enviarCorreo', $dte); // gestor + no borrador (DtePolicy)

        $email = CorreoReceptorDte::resolver($dte);
        $email = is_string($email) ? strtolower(trim($email)) : '';
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $quien = $dte->clienteSucursal ? 'La sala/cliente' : 'El cliente';

            return back()->with('error', $quien.' no tiene un correo válido configurado. Agregá el correo para poder enviar el documento.');
        }

        // El correo no sale incompleto: garantizar el JSON oficial (se genera si falta).
        if (($error = $this->asegurarJsonParaCorreo($dte, $firmaTransmision)) !== null) {
            return back()->with('error', $error);
        }

        $envio = $this->envioCorreo->encolar($dte, [$email], request()->user()?->id, DteEnvio::CANAL_CLIENTE);
        if ($envio === null) {
            return back()->with('status', 'Ya hay un envío pendiente para '.$email.'; no se duplicó.');
        }

        return back()->with('status', 'Documento encolado para envío por correo a '.$email.'.');
    }

    /**
     * Envía UN documento a contabilidad por correo (PDF + JSON oficial), encolado. Es el
     * mismo envío que tenía la pantalla «Ventas» (retirada el 06/11/2026), ahora en la
     * ficha: hay quien trabaja mandando a diario en vez de esperar el paquete mensual.
     *
     * Solo documentos ACEPTADOS REALMENTE por Hacienda y solo al correo configurado en
     * Configuración > Contabilidad. El permiso `contabilidad.enviar` lo exige la ruta.
     * Reutiliza el servicio compartido con canal `contabilidad`: el anti-duplicado por
     * canal evita encolar dos veces lo mismo. No cambia el estado fiscal, ni sello, ni
     * correlativos: el resultado vive en `dte_envios` (en cola → enviado | simulado | error).
     */
    public function enviarContabilidad(Request $request, Dte $dte): RedirectResponse
    {
        abort_unless($dte->aceptadoRealmentePorMh(), 403);

        $correo = app(CorreoContabilidad::class)->direccion();
        if ($correo === null) {
            return back()->with('error', 'No hay un correo de contabilidad válido. Configuralo en Configuración > Contabilidad.');
        }

        $envio = $this->envioCorreo->encolar($dte, [$correo], $request->user()?->id, DteEnvio::CANAL_CONTABILIDAD);

        if ($envio === null) {
            return back()->with('status', 'Ese documento ya está en cola para contabilidad; no se duplicó.');
        }

        return back()->with('status', 'Documento en cola para envío a contabilidad ('.$correo.').');
    }

    /**
     * Garantiza que el DTE tenga su JSON oficial guardado antes de encolar el correo.
     * Si ya lo tiene, no hace nada. Si falta y el documento está en condiciones (tipo
     * soportado + estado generado), lo genera al vuelo. Si no se puede, devuelve el
     * mensaje de error para mostrar al usuario; null = todo OK.
     */
    private function asegurarJsonParaCorreo(Dte $dte, FirmaTransmisionDte $firmaTransmision): ?string
    {
        // Con el JSON ya guardado no se genera nada: no hace falta el candado.
        if (filled($dte->json_generado_path)) {
            return null;
        }

        // Generarlo asigna numeración y escribe el archivo, igual que al emitir: va bajo el
        // mismo candado por documento, que además lo relee antes de decidir que falta. Sin
        // esto, «enviar correo» y «firmar y transmitir» a la vez podían generarlo los dos.
        // La misma garantía que usa la emisión ({@see FirmaTransmisionDte::asegurarJson()}).
        try {
            return CandadoEmisionDte::ejecutar($dte, fn () => $firmaTransmision->asegurarJson($dte));
        } catch (DteEmisionEnCursoException $e) {
            return $e->getMessage();
        }
    }

    /**
     * Parsea correos separados por coma, punto y coma o salto de línea; normaliza,
     * deduplica y descarta inválidos.
     *
     * @return array<int, string>
     */
    private function parseDestinatarios(string $texto): array
    {
        $emails = [];
        foreach (preg_split('/[,;\r\n]+/', $texto) ?: [] as $p) {
            $e = strtolower(trim($p));
            if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) && ! in_array($e, $emails, true)) {
                $emails[] = $e;
            }
        }

        return $emails;
    }

    public function generar(
        Request $request,
        Dte $dte,
        DteGeneracionService $generacion,
        AlbaranNotaCreditoService $albaranes,
    ): RedirectResponse {
        // 'update' exige borrador + gestor (administrador/facturación).
        $this->authorize('update', $dte);

        return $this->conCandadoDeEmision(
            $dte,
            fn () => $this->generarConCandado($request, $dte, $generacion, $albaranes),
            fn (string $aviso) => back()->withErrors(['generar' => $aviso]),
        );
    }

    /** Lo de {@see generar()}, ya con el candado del documento y releído. */
    private function generarConCandado(
        Request $request,
        Dte $dte,
        DteGeneracionService $generacion,
        AlbaranNotaCreditoService $albaranes,
    ): RedirectResponse {
        // Los datos del albarán que el cliente declaró obligatorios SÍ frenan: no son
        // diferencias a valorar sino datos imprescindibles. Se dice QUÉ falta, porque el
        // albarán puede estar guardado a medias y «registre el albarán» mandaría a llenar
        // un formulario que ya tiene la mitad escrita.
        // Una NC que acredita más que el saldo de su CCF la rechaza Hacienda: se frena
        // acá, antes de consumir correlativo.
        $motivoPlazo = null;
        if ($plazo = PlazoNotaCredito::fueraDePlazo($dte)) {
            if (! $request->boolean('confirmar_plazo_nc')) {
                return back()->withErrors(['generar' => PlazoNotaCredito::aviso($plazo)])->withInput();
            }
            $request->merge(['motivo_plazo_nc' => is_string($request->input('motivo_plazo_nc')) ? trim($request->input('motivo_plazo_nc')) : $request->input('motivo_plazo_nc')]);
            $motivoPlazo = $request->validate(['motivo_plazo_nc' => ['required', 'string', 'min:10', 'max:500']])['motivo_plazo_nc'];
        }
        $excesoCcf = app(SaldoMontoCcf::class)->exceso($dte);
        if ($excesoCcf !== null) {
            return back()->withErrors(['generar' => $excesoCcf]);
        }

        $faltanDelAlbaran = $albaranes->datosObligatoriosFaltantes($dte);
        if ($faltanDelAlbaran !== []) {
            return back()->withErrors(['generar' => 'Antes de generar esta nota de crédito falta '
                .implode(', ', $faltanDelAlbaran).'. El cliente lo exige para poder incluirla en su '
                .'formato de notas de crédito.']);
        }

        // Retención y diferencia contra el albarán NO bloquean: se muestran y se confirman.
        // Bloquearlas sería inventar una regla del cliente que nadie nos dio, y ajustar los
        // números en silencio para que cuadren sería peor todavía.
        $avisos = $albaranes->avisos($dte);
        if ($avisos !== [] && ! $request->boolean('confirmar_avisos_nc')) {
            return back()->withErrors([
                'generar' => 'Revise antes de generar: '
                    .implode(' ', array_column($avisos, 'texto'))
                    .' Si es correcto, marque la confirmación y genere de nuevo.',
            ]);
        }

        // Orden de compra con otra forma, sala sin código o productos que no son los del CCF:
        // avisa, no frena. Se genera igual si el usuario lo confirma, y queda en la bitácora.
        $avisosOc = ReglaOrdenCompra::avisos($dte);
        if ($avisosOc !== [] && ! $this->confirmaAvisosOc($request, $dte, $avisosOc)) {
            $soloForma = $avisosOc === ReglaOrdenCompra::avisosDeForma($dte);

            return back()->withErrors([
                'generar' => 'Revisá antes de generar: '.implode(' ', $avisosOc)
                    .' Si va así, tocá «'.($soloForma ? 'Revisé la orden: generar igual' : 'Facturar así').'» en el aviso de la orden de compra.',
            ]);
        }

        try {
            $generacion->generar($dte, request()->user(), $motivoPlazo, $avisosOc);
        } catch (GeneracionException $e) {
            return back()->withErrors(['generar' => $e->getMessage()]);
        } catch (UniqueConstraintViolationException $e) {
            // Conflicto de numeración a nivel de BD (p. ej. numero_interno/numero_control
            // duplicado entre ambientes): la transacción de generar() ya revirtió todo
            // (el documento sigue en borrador, sin correlativo consumido). Se registra el
            // error real en logs y se devuelve al editor con un mensaje claro, en vez de
            // dejar que se muestre como un 500 genérico. Cualquier otra excepción NO
            // prevista sigue sin capturarse aquí (Laravel la registra y la maneja normal).
            Log::error('No se pudo generar el DTE por un conflicto de numeración en BD.', [
                'dte_id' => $dte->id,
                'exception' => $e->getMessage(),
            ]);

            return redirect()
                ->route('facturacion.edit', $dte)
                ->withErrors(['generar' => 'No se pudo generar el documento por un conflicto interno de numeración. El borrador no fue afectado: puede intentar generar de nuevo. Si el problema persiste, contacte soporte técnico.']);
        }

        return redirect()
            ->route('facturacion.show', $dte)
            ->with('status', 'Documento generado. Número interno: '.$dte->numero_interno);
    }

    /**
     * ¿Se confirmaron los avisos de la orden de compra? `numero` lo manda el botón (o la casilla)
     * que solo mostraba los del número: no vale si además cambian los productos, por ejemplo
     * porque la orden llegó con la página abierta. Los demás mandan `1`: confirman todo.
     *
     * @param  list<string>  $avisosOc  {@see ReglaOrdenCompra::avisos()}
     */
    private function confirmaAvisosOc(Request $request, Dte $dte, array $avisosOc): bool
    {
        return $request->input('confirmar_avisos_oc') === 'numero'
            ? $avisosOc === ReglaOrdenCompra::avisosDeForma($dte)
            : $request->boolean('confirmar_avisos_oc');
    }

    /**
     * Crea una Nota de crédito (05) a partir de un CCF original ($dte = CCF).
     * El tipo interno define el flujo (por productos vs. por monto/concepto).
     */
    public function storeNotaCredito(Request $request, Dte $dte): RedirectResponse
    {
        $this->authorize('create', Dte::class);

        $datos = $request->validate([
            // Misma pareja modalidad/tipo que el formulario propio: la tarjeta del CCF
            // ofrece ahora las cuatro modalidades operativas, y `tipo` sigue aceptándose
            // para no romper a los consumidores que ya posteaban la modalidad interna.
            'modalidad' => ['nullable', Rule::enum(ModalidadNotaCredito::class)],
            'tipo' => ['nullable', Rule::in(array_map(fn ($t) => $t->value, TipoNotaCredito::cases()))],
            'sucursal_averia_id' => ['nullable', 'integer', 'exists:cliente_sucursales,id'],
            'motivo' => ['nullable', 'string', 'max:1000'],
            // Sala RECEPTORA de la NC. Opcional: sin ella se usa la del CCF. Solo las
            // modalidades por monto (pronto pago…) admiten una distinta; la coherencia
            // (mismo cliente, activa, permite NC) y el motivo obligatorio al cambiarla
            // los valida crearNotaCredito().
            'cliente_sucursal_id' => ['nullable', 'integer', 'exists:cliente_sucursales,id'],
        ]);

        try {
            $datos['tipo'] = $this->resolverTipoNotaCredito($datos)->value;
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }

        // crearNotaCredito lanza ValidationException si el original no es válido.
        $nc = $this->borradores->crearNotaCredito($dte, $datos, $request->user());

        return redirect()->route('facturacion.edit', $nc)->with('status', $this->mensajeNotaCredito($nc));
    }

    /**
     * ARCHIVA un DTE rechazado: lo saca del listado operativo y le cierra toda acción
     * operativa (correo, firma, transmisión, edición). NO borra nada, NO cambia el
     * estado fiscal y NO libera el correlativo: el número consumido sigue consumido.
     * Las líneas, el JSON, la respuesta del MH, el número de control, el código de
     * generación y el historial quedan intactos. Sigue accesible por URL y por el
     * filtro "Rechazados archivados".
     */
    public function archivar(Request $request, Dte $dte): RedirectResponse
    {
        $this->authorize('archivar', $dte); // gestor + SOLO estado rechazado

        $dte->update(['archivado' => true, 'archivado_en' => now()]);

        activity('dte_archivado')
            ->performedOn($dte)
            ->causedBy($request->user())
            ->withProperties([
                'numero_control' => $dte->numero_control,
                'codigo_generacion' => $dte->codigo_generacion,
                'estado' => $dte->estado->value,
                'accion' => 'archivado',
            ])
            ->log('archivó un DTE rechazado (fuera de la operación diaria)');

        return back()->with('status', 'Documento rechazado archivado: ya no aparece en el listado normal '
            .'ni en las búsquedas rápidas. Se consulta con el filtro "Rechazados archivados". '
            .'No se borró nada y el correlativo sigue consumido.');
    }

    /** Desarchiva un DTE rechazado: vuelve al listado normal. No cambia nada fiscal. */
    public function desarchivar(Request $request, Dte $dte): RedirectResponse
    {
        $this->authorize('desarchivar', $dte);

        $dte->update(['archivado' => false, 'archivado_en' => null]);

        activity('dte_archivado')
            ->performedOn($dte)
            ->causedBy($request->user())
            ->withProperties([
                'numero_control' => $dte->numero_control,
                'codigo_generacion' => $dte->codigo_generacion,
                'estado' => $dte->estado->value,
                'accion' => 'desarchivado',
            ])
            ->log('desarchivó un DTE rechazado');

        return back()->with('status', 'Documento desarchivado: vuelve a aparecer en el listado normal.');
    }

    /**
     * Reversión TOTAL de un CCF con una Nota de Crédito por devolución: crea un borrador
     * relacionado con TODAS las líneas del CCF (saldo acreditable disponible). La
     * autorización (permiso operativo + CCF aceptado real) la resuelve el Form Request vía
     * DtePolicy::revertirConNotaCredito. Nunca emite, firma ni transmite: deja un borrador
     * para revisión y emisión manual. Si no queda saldo, el servicio revierte todo y
     * devuelve el error como campo.
     */
    public function revertirConNotaCredito(RevertirConNotaCreditoRequest $request, Dte $dte): RedirectResponse
    {
        try {
            $nc = $this->borradores->revertirCcfCompleto($dte, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()->route('facturacion.edit', $nc)->with(
            'status',
            'Borrador de reversión creado con todas las líneas del CCF (saldo acreditable disponible). '
            .'Revisalo y emitilo manualmente: no se emitió, firmó ni transmitió nada.'
        );
    }

    /** Mensaje de guía según la modalidad de la NC recién creada. */
    /**
     * Traduce lo que llegó del formulario a la MODALIDAD INTERNA con la que se guarda la
     * nota ({@see TipoNotaCredito}), que es lo único que la base de datos y el motor
     * fiscal conocen.
     *
     * Acepta dos vocabularios a propósito y en este orden:
     *
     *  1. `modalidad` — las cuatro opciones de la pantalla nueva ({@see
     *     ModalidadNotaCredito}), con `tipo` opcional como SUBMOTIVO dentro de ella
     *     (devolución vs. faltante, que son el mismo tratamiento fiscal pero dos hechos
     *     distintos que conviene no perder).
     *  2. `tipo` a secas — la modalidad interna directa. Es lo que ya posteaban la
     *     tarjeta del CCF y las pruebas antes de esta pantalla, y sigue funcionando
     *     igual: nadie tiene que migrar para seguir emitiendo.
     *
     * Un submotivo que NO pertenece a la modalidad elegida se rechaza en vez de
     * ignorarse: enviar «pronto pago» dentro de «avería» es una contradicción, y
     * resolverla en silencio guardaría una nota que no es la que se pidió.
     *
     * @param  array<string, mixed>  $datos
     *
     * @throws ValidationException
     */
    private function resolverTipoNotaCredito(array $datos): TipoNotaCredito
    {
        $modalidad = filled($datos['modalidad'] ?? null)
            ? ModalidadNotaCredito::from((string) $datos['modalidad'])
            : null;

        $tipo = filled($datos['tipo'] ?? null)
            ? TipoNotaCredito::from((string) $datos['tipo'])
            : null;

        if ($modalidad === null) {
            if ($tipo === null) {
                throw ValidationException::withMessages([
                    'modalidad' => 'Seleccione la modalidad de la nota de crédito.',
                ]);
            }

            return $tipo;
        }

        if ($tipo === null) {
            return $modalidad->tipoPorDefecto();
        }

        if (! $modalidad->admiteTipo($tipo)) {
            throw ValidationException::withMessages([
                'tipo' => 'El submotivo elegido no corresponde a la modalidad «'.$modalidad->label().'».',
            ]);
        }

        return $tipo;
    }

    private function mensajeNotaCredito(Dte $nc): string
    {
        // Sin CCF la nota queda REGISTRADA pero no emitible: hay que decirlo acá, en el
        // mensaje que se ve al terminar, y no solo cuando el botón de generar falle.
        if ($nc->dte_relacionado_id === null) {
            return 'Avería registrada; falta relacionar un CCF para emitir. '
                .'Agregá los productos y vinculá después un CCF aceptado del mismo cliente.';
        }

        return match (true) {
            $nc->tipo_nota_credito->esPorProductos() => 'Nota de crédito creada. Acredita las líneas del documento original.',
            $nc->tipo_nota_credito->esPorAveria() => 'Nota de crédito por avería creada. Agrega los productos del catálogo.',
            default => 'Nota de crédito creada. Agrega los conceptos del ajuste.',
        };
    }

    /**
     * Agrega un concepto manual a una NC por monto (pronto pago / descuento / ajuste).
     */
    public function agregarConceptoNc(Request $request, Dte $dte): RedirectResponse
    {
        $this->authorize('update', $dte);

        $this->borradores->agregarConceptoNotaCredito($dte, $request->only(['descripcion', 'monto', 'tipo_impuesto']));

        return back()->with('status', 'Concepto agregado.');
    }

    /**
     * Acredita una línea del documento original en la NC.
     * $dte = nota de crédito; $linea = línea del CCF original.
     */
    public function acreditarLinea(Request $request, Dte $dte, DteLinea $linea): RedirectResponse
    {
        $this->authorize('update', $dte);
        abort_unless($dte->dte_relacionado_id && (int) $linea->dte_id === (int) $dte->dte_relacionado_id, 404);

        $request->validate(['cantidad' => ['required', 'numeric', new SinNotacionCientifica, 'gt:0']]);

        try {
            $this->borradores->acreditarLinea($dte, $linea, $request->input('cantidad'));
        } catch (SaldoAcreditableExcedidoException $e) {
            return back()->withErrors(['cantidad' => $e->getMessage()]);
        }

        return back()->with('status', 'Línea acreditada.');
    }

    /**
     * ESTABLECE la cantidad acreditada de una línea del CCF original (devolución/faltante).
     *
     * Es el gemelo de {@see setCantidadProducto()} para el otro flujo de captura, y existe
     * para que las dos pantallas se manejen igual: se escribe la cantidad que se quiere y
     * el borrador queda con esa cantidad; 0 o vacío quita la línea. La ruta vieja
     * `acreditar` (que SUMA) sigue publicada y funcionando para quien ya la usaba.
     *
     * $dte = nota de crédito; $linea = línea del CCF original.
     */
    public function setCantidadAcreditada(Request $request, Dte $dte, DteLinea $linea): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $dte);
        abort_unless($dte->dte_relacionado_id && (int) $linea->dte_id === (int) $dte->dte_relacionado_id, 404);

        $request->validate(['cantidad' => ['nullable', 'numeric', new SinNotacionCientifica, 'min:0']]);

        $crudo = $request->input('cantidad');
        $cantidad = ($crudo === null || $crudo === '') ? null : $crudo;

        try {
            $res = $this->borradores->establecerCantidadAcreditada($dte, $linea, $cantidad);
        } catch (SaldoAcreditableExcedidoException $e) {
            return $this->errorLineas($request, ['cantidad' => $e->getMessage()]);
        } catch (ValidationException $e) {
            return $this->errorLineas($request, $e->errors());
        }

        $mensaje = match ($res['accion']) {
            'agregada' => 'Línea acreditada.',
            'actualizada' => 'Cantidad acreditada actualizada.',
            'eliminada' => 'Línea retirada de la nota de crédito.',
            default => null,
        };

        return $this->respuestaLineas($request, $dte, $mensaje);
    }

    /**
     * Vincula un CCF aceptado a una avería que se registró sin documento relacionado.
     *
     * Es lo que desbloquea la emisión: mientras la nota no tenga CCF no puede generarse,
     * porque el esquema del MH exige `documentoRelacionado`. La elegibilidad del CCF y el
     * motivo obligatorio al cruzar de sala los valida DteBorradorService.
     */
    public function vincularCcfNotaCredito(Request $request, Dte $dte): RedirectResponse
    {
        $this->authorize('update', $dte);

        $datos = $request->validate([
            'dte_relacionado_id' => ['required', 'integer', 'exists:dtes,id'],
            'motivo' => ['nullable', 'string', 'max:1000'],
        ]);

        $ccf = Dte::find($datos['dte_relacionado_id']);

        try {
            $this->borradores->vincularCcfANotaCredito($dte, $ccf, $datos, $request->user());
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }

        return back()->with('status', 'CCF relacionado. La nota de crédito ya puede generarse.');
    }

    private function editNotaCredito(Dte $nc): View
    {
        $nc->load(['cliente', 'clienteSucursal', 'lineas.lineaOriginal', 'dteRelacionado.lineas']);
        $original = $nc->dteRelacionado;

        $porProductos = $nc->tipo_nota_credito?->esPorProductos() ?? false;
        $porAveria = $nc->tipo_nota_credito?->esPorAveria() ?? false;

        // Avería: catálogo de productos libres (mismo helper que el CCF).
        $productosDisponibles = $porAveria ? $this->productosDisponibles($nc) : [];

        // Cantidad ya agregada por producto: prellena el input del catálogo y decide si el
        // botón dice "Agregar" o "Actualizar". Mismo dato que usa el editor del CCF.
        $cantidadesPorProducto = $nc->lineas
            ->filter(fn (DteLinea $l) => $l->producto_id !== null)
            ->mapWithKeys(fn (DteLinea $l) => [$l->producto_id => (int) $l->cantidad])
            ->all();

        // Saldo acreditable por línea del original (solo NC por productos).
        $lineasOriginales = collect();
        if ($porProductos && $original) {
            // Lo que ESTA nota ya acredita de cada línea original, indexado por línea. Se
            // resuelve una vez y no por fila: la tabla lo consulta para cada línea del CCF.
            $enEstaNc = $nc->lineas
                ->filter(fn (DteLinea $l) => $l->dte_linea_original_id !== null)
                ->groupBy('dte_linea_original_id')
                ->map(fn ($lineas) => $lineas->reduce(fn (string $total, DteLinea $l) => Dinero::sumar($total, (string) $l->cantidad), '0'))
                ->all();

            $otras = app(SaldoMontoCcf::class)->acreditadoPorLineas($original->lineas, $nc->id);
            $lineasOriginales = $original->lineas->map(function (DteLinea $lo) use ($enEstaNc, $otras) {
                $acreditado = Dinero::redondear((string) ($otras[$lo->id] ?? '0'), 4);

                $disponible = Dinero::redondear(
                    Dinero::restar(Dinero::de($lo->cantidad), $acreditado), 4
                );

                $propio = $enEstaNc[$lo->id] ?? null;

                return [
                    'linea' => $lo,
                    'acreditado' => $acreditado,
                    'disponible' => $disponible,
                    // Lo que esta nota acredita hoy de esta línea (null = nada).
                    'en_esta_nc' => $propio,
                    // El saldo excluye esta nota: este es también el tope del input.
                    'tope' => $disponible,
                ];
            });
        }

        $tiposImpuesto = TipoImpuesto::opciones();

        // Info de retención para el resumen fiscal del panel (mismo dato que el CCF).
        $esAgenteRetencion = $this->borradores->esAgenteRetencion($nc);

        return view('facturacion.edit-nc', array_merge(compact(
            'nc', 'original', 'lineasOriginales', 'porProductos', 'porAveria', 'productosDisponibles', 'tiposImpuesto',
            'cantidadesPorProducto', 'esAgenteRetencion'
        ), $this->estadoAlbaranNc($nc)));
    }

    /**
     * Estado del albarán de una NC, en la forma que consumen los dos partials que lo
     * muestran (`albaran-nc` y `resumen-nc`).
     *
     * Existe como helper porque lo pide TRES veces el mismo trabajo: al abrir el editor, al
     * volver de guardar el albarán y al volver de recalcular las líneas. Mientras cada una
     * lo armaba por su cuenta, la comparación solo se rehacía en la primera y quedaba vieja
     * hasta el siguiente F5.
     *
     * @return array<string, mixed>
     */
    private function estadoAlbaranNc(Dte $nc): array
    {
        $albaranes = app(AlbaranNotaCreditoService::class);

        // El panel solo aparece si el cliente declaró un perfil que mapea ESTA modalidad.
        // Sin perfil, la pantalla es exactamente la de siempre.
        return [
            'reglaAlbaran' => app(PerfilDocumentoResolver::class)->reglaNotaCredito($nc),
            'avisoImporteTxt' => app(NotaCreditoAjuste::class)->avisoImporte($nc),
            'excesoSaldoCcf' => app(SaldoMontoCcf::class)->exceso($nc),
            'albaran' => $nc->albaran,
            'comparacionAlbaran' => $albaranes->comparacion($nc),
            'avisosAlbaran' => $albaranes->avisos($nc),
            'albaranPendiente' => $albaranes->datosObligatoriosFaltantes($nc),
            'confirmGenerar' => $this->confirmarGenerarNc($nc),
        ];
    }

    /**
     * Texto del confirm de «Generar» de una NC. Lo arma el servidor porque lo necesitan dos
     * partials distintos y porque enumera datos del documento (modalidad, sala, líneas,
     * total) que tienen que ser los de AHORA y no los del último render completo.
     */
    private function confirmarGenerarNc(Dte $nc): string
    {
        $modalidad = ModalidadNotaCredito::desdeTipo($nc->tipo_nota_credito);

        return 'Generar la nota de crédito:'."\n\n"
            .'Modalidad: '.($modalidad?->label() ?? '—')."\n"
            .'Cliente: '.($nc->cliente?->nombre ?? '—')."\n"
            .'Sala: '.($nc->clienteSucursal?->nombre ?? '—')."\n"
            .'Líneas: '.$nc->lineas->count()."\n"
            .'Total: $'.number_format((float) $nc->total_pagar, 2)."\n\n"
            .'Se consume el correlativo interno y la nota ya no podrá editarse. ¿Continuar?';
    }

    /**
     * Registra el ALBARÁN DE CRÉDITO que originó esta nota (número, tipo, sala, fecha y
     * total). Es el dato que el sistema nunca había guardado y sin el cual no se puede
     * llenar el archivo que el cliente exige.
     *
     * No toca ningún valor fiscal: la nota sigue valiendo lo que calculó el motor. Si el
     * total del albarán difiere, la diferencia se muestra al generar.
     */
    public function guardarAlbaranNc(Request $request, Dte $dte, AlbaranNotaCreditoService $albaranes): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $dte);

        try {
            $albaranes->registrar($dte, $request->only(['numero', 'fecha', 'total', 'tipo_codigo', 'sala_codigo']));
        } catch (ValidationException $e) {
            // En AJAX NO se repinta nada: un guardado que falló no puede dejar en pantalla
            // números nuevos como si estuvieran confirmados. Solo viaja el mensaje.
            return $this->errorLineas($request, $e->errors());
        } catch (DocumentoInmutableException $e) {
            return $this->errorLineas($request, ['numero' => $e->getMessage()]);
        }

        return $this->respuestaLineas($request, $dte, 'Albarán registrado en la nota de crédito.');
    }

    /** Quita el albarán del borrador y lo libera para otra nota de crédito. */
    public function quitarAlbaranNc(Request $request, Dte $dte, AlbaranNotaCreditoService $albaranes): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $dte);

        try {
            $albaranes->quitar($dte);
        } catch (ValidationException $e) {
            return $this->errorLineas($request, $e->errors());
        } catch (DocumentoInmutableException $e) {
            return $this->errorLineas($request, ['numero' => $e->getMessage()]);
        }

        return $this->respuestaLineas($request, $dte, 'Albarán quitado de la nota de crédito.');
    }

    /**
     * Agrega un producto del catálogo a una NC por AVERÍA (cualquier producto
     * activo, no limitado al CCF original). Reutiliza la validación de cantidad
     * (entero ≥ 1) del FormRequest de líneas.
     */
    public function agregarProductoAveria(AgregarLineaDteRequest $request, Dte $dte): RedirectResponse
    {
        $this->authorize('update', $dte);

        $producto = Producto::findOrFail($request->integer('producto_id'));

        try {
            $this->borradores->agregarProductoNotaCreditoAveria($dte, $producto, $request->integer('cantidad'));
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('status', 'Producto agregado a la nota de crédito por avería.');
    }

    /**
     * Fija la cantidad de un producto en el borrador (auto-agregar por cantidad):
     * cantidad > 0 agrega o actualiza la línea (idempotente por producto, no duplica);
     * cantidad 0/vacía quita la línea si existía. Reusa DteBorradorService; no cambia
     * reglas fiscales, no firma ni transmite.
     */
    public function setCantidadProducto(Request $request, Dte $dte, Producto $producto): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $dte);

        // En una NC, los productos LIBRES del catálogo solo los admite la avería: es la
        // única modalidad que no se limita a las líneas del CCF original. Devolución y
        // faltante entran por establecerCantidadAcreditada() (acreditan líneas del CCF con
        // su saldo), y las modalidades por monto no llevan productos sino conceptos.
        if ($dte->tipo_dte === TipoDte::NotaCredito && ! ($dte->tipo_nota_credito?->esPorAveria() ?? false)) {
            return $this->errorLineas($request, [
                'cantidad' => 'Esta nota de crédito no admite productos del catálogo: acredite líneas del CCF original o agregue conceptos por monto.',
            ]);
        }

        $request->validate(['cantidad' => ['nullable', 'integer', 'min:0', 'max:999999']]);

        $raw = $request->input('cantidad');
        $cantidad = ($raw === null || $raw === '') ? null : (int) $raw;

        // Al agregar/actualizar con cantidad, el producto debe tener precio aplicable
        // (mismo criterio que storeLinea). Sin precio no se agrega.
        if ($cantidad !== null && $cantidad > 0) {
            $r = app(PrecioProductoResolver::class)->resolverConOrigen($producto, $dte->cliente_id, $dte->cliente_sucursal_id);
            if ($r['precio'] === null || ! is_numeric($r['precio']) || (float) $r['precio'] <= 0) {
                return $this->errorLineas($request, ['cantidad' => 'El producto no tiene un precio aplicable para este cliente; no se puede agregar.']);
            }
        }

        try {
            $res = $this->borradores->establecerCantidadProducto($dte, $producto, $cantidad);
        } catch (ValidationException $e) {
            return $this->errorLineas($request, $e->errors());
        }

        $mensaje = match ($res['accion']) {
            'agregada' => 'Producto agregado.',
            'actualizada' => 'Cantidad actualizada.',
            'eliminada' => 'Producto quitado del borrador.',
            default => null,
        };

        return $this->respuestaLineas($request, $dte, $mensaje);
    }

    /**
     * Modo ESCÁNER: busca el producto por código de barras EXACTO y lo agrega al
     * borrador; si ya estaba en las líneas, SUMA 1 a su cantidad (no duplica línea).
     * Reusa establecerCantidadProducto (misma idempotencia, snapshot de precio y
     * recálculo de totales que el catálogo manual); no cambia reglas fiscales.
     */
    public function escanearProducto(Request $request, Dte $dte): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $dte);

        // En una NC los productos entran por acreditación o por el catálogo de avería.
        if ($dte->tipo_dte === TipoDte::NotaCredito) {
            return $this->errorLineas($request, ['codigo_barra' => 'Use acreditar líneas o el catálogo de avería para una nota de crédito.']);
        }

        $datos = $request->validate(['codigo_barra' => ['required', 'string', 'max:60']]);
        $codigo = trim($datos['codigo_barra']);

        $producto = Producto::where('codigo_barra', $codigo)->first();
        if (! $producto) {
            return $this->errorLineas($request, ['codigo_barra' => 'No se encontró ningún producto con el código de barras "'.$codigo.'".']);
        }
        if (! $producto->activo) {
            return $this->errorLineas($request, ['codigo_barra' => 'El producto "'.$producto->nombre.'" está inactivo; no se puede agregar.']);
        }

        // Mismo criterio que storeLinea/setCantidadProducto: sin precio aplicable no se agrega.
        $r = app(PrecioProductoResolver::class)->resolverConOrigen($producto, $dte->cliente_id, $dte->cliente_sucursal_id);
        if ($r['precio'] === null || ! is_numeric($r['precio']) || (float) $r['precio'] <= 0) {
            return $this->errorLineas($request, ['codigo_barra' => 'El producto "'.$producto->nombre.'" no tiene un precio aplicable para este cliente; no se puede agregar.']);
        }

        $cantidadActual = (int) ($dte->lineas()->where('producto_id', $producto->id)->value('cantidad') ?? 0);
        $this->borradores->establecerCantidadProducto($dte, $producto, $cantidadActual + 1);

        $mensaje = $cantidadActual > 0
            ? 'Escaneado: '.$producto->nombre.' — cantidad actualizada a '.($cantidadActual + 1).'.'
            : 'Escaneado: '.$producto->nombre.' agregado (cantidad 1).';

        return $this->respuestaLineas($request, $dte, $mensaje);
    }

    public function storeLinea(AgregarLineaDteRequest $request, Dte $dte): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $dte);

        // En una Nota de crédito los productos entran por acreditación (devolución/
        // faltante) o por el catálogo de avería, no por esta ruta.
        if ($dte->tipo_dte === TipoDte::NotaCredito) {
            return $this->errorLineas($request, ['producto_id' => 'Use acreditar líneas o el catálogo de avería para una nota de crédito.']);
        }

        $producto = Producto::findOrFail($request->integer('producto_id'));

        // No se permiten productos sin precio aplicable (general ni especial).
        $r = app(PrecioProductoResolver::class)->resolverConOrigen($producto, $dte->cliente_id, $dte->cliente_sucursal_id);
        if ($r['precio'] === null || ! is_numeric($r['precio']) || (float) $r['precio'] <= 0) {
            return $this->errorLineas($request, ['producto_id' => 'El producto no tiene un precio aplicable para este cliente; no se puede agregar.']);
        }

        // Flujo normal: cantidad entera; precio resuelto por cliente/sucursal;
        // sin descuento por línea (el descuento global viene del cliente/sala).
        $this->borradores->agregarLineaDesdeProducto(
            $dte,
            $producto,
            $request->integer('cantidad'),
        );

        return $this->respuestaLineas($request, $dte, 'Línea agregada.');
    }

    /**
     * Agrega una línea SIN producto de catálogo (descripción libre) a una Factura
     * de Exportación. Reservado a FEX: DteBorradorService::agregarLineaLibre()
     * rechaza cualquier otro tipo de documento.
     */
    public function storeLineaLibre(Request $request, Dte $dte): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $dte);

        $this->borradores->agregarLineaLibre($dte, $request->only([
            'descripcion', 'unidad_codigo', 'cantidad', 'precio_unitario', 'descuento_monto',
        ]));

        return $this->respuestaLineas($request, $dte, 'Línea agregada.');
    }

    public function updateLinea(ActualizarLineaDteRequest $request, Dte $dte, DteLinea $linea): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $dte);
        $this->verificarLineaDelDte($dte, $linea);

        $this->borradores->actualizarLinea($linea, $request->validated());

        return $this->respuestaLineas($request, $dte, 'Línea actualizada.');
    }

    public function destroyLinea(Request $request, Dte $dte, DteLinea $linea): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $dte);
        $this->verificarLineaDelDte($dte, $linea);

        $this->borradores->eliminarLinea($linea);

        return $this->respuestaLineas($request, $dte, 'Línea eliminada.');
    }

    private function verificarLineaDelDte(Dte $dte, DteLinea $linea): void
    {
        abort_unless($linea->dte_id === $dte->id, 404);
    }

    /**
     * Respuesta de una acción sobre líneas del borrador (agregar/actualizar/quitar/escanear).
     * Si la petición espera JSON (editor AJAX) devuelve el panel del carrito re-renderizado +
     * las cantidades por producto para sincronizar el catálogo; si no, redirige como siempre
     * (fallback sin JS). NO recalcula ni cambia lógica fiscal: solo empaqueta el estado del $dte.
     */
    private function respuestaLineas(Request $request, Dte $dte, ?string $mensaje = null): RedirectResponse|JsonResponse
    {
        if (! $request->expectsJson()) {
            return $mensaje ? back()->with('status', $mensaje) : back();
        }

        // FUENTE DE VERDAD: recargar el modelo COMPLETO desde la BD. Los servicios de
        // borrador recalculan los totales sobre una instancia fresca del DTE, así que los
        // atributos de ESTA instancia (total_pagar, total_gravado, iva…) quedaron viejos.
        // `refresh()` trae los totales reales ya persistidos; sin esto el panel podría
        // mostrar un total desfasado (p. ej. seguir contando una línea recién eliminada).
        $dte->refresh();
        $dte->load('lineas');

        // La nota de crédito tiene su propio panel: mismo contrato (resumen_html), otro
        // contenido, porque lo que hay que verificar no es lo mismo (línea original,
        // saldo, modalidad). El editor AJAX no se entera de la diferencia.
        $esNc = $dte->tipo_dte === TipoDte::NotaCredito;

        // Estado del albarán: se resuelve UNA vez y alimenta los dos bloques que dependen
        // de él —el panel fiscal (para el botón Generar) y la comparación contra el
        // albarán—. Recalcular las líneas mueve el total de la nota, así que la
        // comparación cambia con cada acción y tiene que viajar de vuelta; antes se
        // quedaba con los números del último render completo hasta que alguien apretaba F5.
        $albaranNc = $esNc ? $this->estadoAlbaranNc($dte) : [];
        $comparacionOc = ReglaOrdenCompra::comparacion($dte);

        $html = view($esNc ? 'facturacion.partials.resumen-nc' : 'facturacion.partials.resumen-ccf', [
            'dte' => $dte,
            'esAgenteRetencion' => $this->borradores->esAgenteRetencion($dte),
            'confirmGenerar' => $albaranNc['confirmGenerar'] ?? null,
            'albaranPendiente' => $albaranNc['albaranPendiente'] ?? [],
            // Cambiar una línea mueve el total: los dos avisos tienen que volver medidos.
            'avisoImporteTxt' => $albaranNc['avisoImporteTxt'] ?? null,
            'excesoSaldoCcf' => $albaranNc['excesoSaldoCcf'] ?? null,
            // Lo que no cuadra con lo que llegó de la fábrica, medido con la cantidad nueva.
            'avisosPedido' => $esNc ? [] : app(FacturarPedido::class)->avisosDelCcf($dte),
            // Y la orden de compra que llegó por correo, también con la cantidad nueva.
            'comparacionOc' => $comparacionOc,
            'otraOrdenOc' => OrdenCompraRecibida::hayOtraPosterior($dte),
        ])->render();

        return response()->json([
            'ok' => true,
            'message' => $mensaje,
            'resumen_html' => $html,
            // Bloque del albarán ya repintado, con los dos totales, la diferencia, el color
            // y los avisos que el SERVIDOR acaba de calcular. Null cuando el documento no
            // es una NC: el editor entonces no toca nada.
            'albaran_html' => $esNc
                ? view('facturacion.partials.albaran-nc', ['nc' => $dte] + $albaranNc)->render()
                : null,
            'cantidades' => $dte->lineas
                ->filter(fn (DteLinea $l) => $l->producto_id !== null)
                ->mapWithKeys(fn (DteLinea $l) => [$l->producto_id => (int) $l->cantidad])
                ->all(),
            // Cantidades ya acreditadas por línea ORIGINAL: es lo que sincroniza los inputs
            // de la tabla de devolución/faltante, donde la clave no es el producto sino la
            // línea del CCF (un mismo producto puede estar en dos líneas del original).
            'acreditadas' => $esNc
                ? $dte->lineas
                    ->filter(fn (DteLinea $l) => $l->dte_linea_original_id !== null)
                    ->mapWithKeys(fn (DteLinea $l) => [
                        $l->dte_linea_original_id => rtrim(rtrim((string) $l->cantidad, '0'), '.'),
                    ])->all()
                : [],
            'sin_lineas' => $dte->lineas->isEmpty(),
            // Por qué NO se puede generar todavía. `sin_lineas` no alcanza: una NC sin
            // documento relacionado tampoco puede generarse, ni una NC a la que le faltan
            // datos del albarán que su cliente declaró obligatorios. El editor tiene que
            // saberlo o volvería a habilitar el botón que la vista acaba de pintar
            // deshabilitado. Los motivos son los MISMOS que frena el servidor; con la orden de
            // compra distinta (o sin leer) se genera solo con «Facturar así», en su aviso.
            'generar_bloqueado' => $dte->lineas->isEmpty()
                || ($esNc && $dte->dte_relacionado_id === null)
                || ($albaranNc['albaranPendiente'] ?? []) !== []
                || ($comparacionOc?->avisos() ?? []) !== [],
        ]);
    }

    /**
     * Error de una acción sobre líneas: JSON 422 con los mensajes (editor AJAX) o redirect
     * con errores (fallback sin JS). Mismo contrato de validación en ambos casos.
     *
     * @param  array<string, string|array<int, string>>  $errors
     */
    private function errorLineas(Request $request, array $errors): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json([
                'ok' => false,
                'message' => collect($errors)->flatten()->first(),
                'errors' => $errors,
            ], 422);
        }

        // withInput() para el camino SIN JavaScript: el formulario del albarán se repinta
        // con old() y, sin esto, un error de validación borraba lo que el operador acababa
        // de escribir. Los formularios de líneas no leen old() —sus valores salen de la
        // base—, así que para ellos el input flasheado no cambia nada.
        return back()->withInput()->withErrors($errors);
    }

    /**
     * Aplana clientes + sus sucursales activas en opciones para el buscador del CCF.
     * Cada opción lleva el cliente fiscal y, opcionalmente, la sala comercial.
     *
     * @param  Collection<int, Cliente>  $clientes
     * @return array<int, array<string, mixed>>
     */
    private function opcionesClienteSucursal($clientes): array
    {
        $opciones = [];

        foreach ($clientes as $cliente) {
            // Opción base: cliente sin sala específica.
            $opciones[] = $this->opcionCliente($cliente, null);

            // Una opción por cada sala activa.
            foreach ($cliente->sucursales as $sucursal) {
                $opciones[] = $this->opcionCliente($cliente, $sucursal);
            }
        }

        return $opciones;
    }

    /** @return array<string, mixed> */
    private function opcionCliente(Cliente $cliente, ?ClienteSucursal $sucursal): array
    {
        $condicion = CondicionOperacion::para($cliente, $sucursal);

        return [
            'key' => $cliente->id.'-'.($sucursal?->id ?? 0),
            'cliente_id' => $cliente->id,
            'cliente_sucursal_id' => $sucursal?->id,
            'nombre' => $cliente->nombre,
            'sucursal' => $sucursal?->nombre,
            'num_documento' => $cliente->num_documento,
            'nrc' => $cliente->nrc,
            // Regla única (OR): la exige el cliente o la sala. Coincide con el backend.
            'requiere_oc' => ReglaOrdenCompra::requerida($cliente, $sucursal),
            // Agente de retención efectivo (override de sala → cliente).
            'es_agente_retencion' => $this->esAgenteRetencionEfectivo($cliente, $sucursal),
            // Valores aplicados (informativos en el formulario). El descuento es %.
            'descuento_porcentaje' => $this->descuentoPorcentajeAplicado($cliente, $sucursal),
            'condicion' => $condicion,
            'condicion_label' => CondicionPago::tryFrom($condicion)?->label() ?? '—',
        ];
    }

    /** Agente de retención efectivo: override de la sala (no null) → cliente → false. */
    private function esAgenteRetencionEfectivo(?Cliente $cliente, ?ClienteSucursal $sucursal): bool
    {
        if ($sucursal && $sucursal->es_agente_retencion !== null) {
            return (bool) $sucursal->es_agente_retencion;
        }

        return (bool) $cliente?->es_agente_retencion;
    }

    /**
     * Porcentaje de descuento global a aplicar (0–100): sala → cliente → 0.
     * Es un PORCENTAJE, no un monto: "5.00" significa 5%.
     */
    private function descuentoPorcentajeAplicado(?Cliente $cliente, ?ClienteSucursal $sucursal): string
    {
        $valor = $sucursal?->descuento_global_default ?? $cliente?->descuento_global_default ?? 0;
        $valor = max(0.0, min(100.0, (float) $valor));

        return number_format($valor, 2, '.', '');
    }

    /**
     * Mapea clientes a opciones para el buscador, con descuento/condición aplicados
     * (a nivel cliente; informativos en el formulario).
     *
     * @param  Collection<int, Cliente>  $clientes
     * @return array<int, array<string, mixed>>
     */
    private function clientesInformativos($clientes): array
    {
        return $clientes->map(function (Cliente $c) {
            $condicion = CondicionOperacion::para($c, null);

            return [
                'id' => $c->id,
                'nombre' => $c->nombre,
                'nombre_comercial' => $c->nombre_comercial,
                'num_documento' => $c->num_documento,
                'nrc' => $c->nrc,
                'correo' => $c->correo,
                'descuento_porcentaje' => $this->descuentoPorcentajeAplicado($c, null),
                'condicion_label' => CondicionPago::tryFrom($condicion)?->label() ?? '—',
            ];
        })->values()->all();
    }

    /** @return array<string, mixed> */
    private function datosFormularioCcf(): array
    {
        // Solo salas que permiten CCF.
        $clientes = Cliente::query()
            ->where('tipo_cliente', TipoCliente::Contribuyente->value)
            ->where('activo', true)
            ->with(['sucursales' => fn ($q) => $q->where('activo', true)->where('permite_ccf', true)->orderBy('nombre')])
            ->orderBy('nombre')
            ->get();

        return [
            'opcionesCliente' => $this->opcionesClienteSucursal($clientes),
            // Órdenes recibidas por correo y sin CCF, por sala, para elegirlas en vez de copiarlas.
            'ordenesPorSala' => OrdenCompraRecibida::pendientesPorSucursal(),
            'establecimientos' => Establecimiento::where('activo', true)->orderBy('nombre')->get(['id', 'codigo', 'nombre']),
            'puntosVenta' => PuntoVenta::where('activo', true)->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'establecimiento_id']),
        ];
    }

    /** @return array<string, mixed> */
    private function datosFormularioFactura(): array
    {
        // Factura 01: cliente opcional; si se elige, nacional (consumidor final o contribuyente).
        $clientes = Cliente::query()
            ->whereIn('tipo_cliente', [TipoCliente::ConsumidorFinal->value, TipoCliente::Contribuyente->value])
            ->where('activo', true)
            ->orderBy('nombre')
            ->get();

        return [
            'clientes' => $this->clientesInformativos($clientes),
            'establecimientos' => Establecimiento::where('activo', true)->orderBy('nombre')->get(['id', 'codigo', 'nombre']),
            'puntosVenta' => PuntoVenta::where('activo', true)->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'establecimiento_id']),
        ];
    }

    /** @return array<string, mixed> */
    private function datosFormularioExportacion(): array
    {
        // Factura de exportación: cliente de exportación OBLIGATORIO.
        $clientes = Cliente::query()
            ->where('tipo_cliente', TipoCliente::Exportacion->value)
            ->where('activo', true)
            ->orderBy('nombre')
            ->get();

        return [
            'clientes' => $this->clientesInformativos($clientes),
            'establecimientos' => Establecimiento::where('activo', true)->orderBy('nombre')->get(['id', 'codigo', 'nombre']),
            'puntosVenta' => PuntoVenta::where('activo', true)->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'establecimiento_id']),
            // Campos FEX exigidos por el schema real del MH (fe-fex-v3.json), por-DTE.
            'tiposItemExpor' => TipoItemExportacion::cases(),
            'recintosFiscales' => CatalogoMh::where('cat', '027')->orderBy('codigo')->get(['codigo', 'valor']),
            'tiposRegimen' => CatalogoMh::where('cat', '033')->orderBy('codigo')->get(['codigo', 'valor']),
            'regimenes' => CatalogoMh::where('cat', '028')->orderBy('codigo')->get(['codigo', 'valor']),
            'incoterms' => CatalogoMh::where('cat', '031')->orderBy('codigo')->get(['codigo', 'valor']),
        ];
    }

    /** @return array<string, mixed> */
    private function datosFormularioNotaCredito(?int $ccfElegido = null, ?Dte $preCcf = null): array
    {
        // CCF ACEPTADOS REALMENTE por Hacienda (sello real + fecha_procesamiento_mh; no
        // mock/simulado ni solo locales) que se pueden vincular. Solo los más RECIENTES:
        // el resto los trae el autocomplete contra el servidor (buscarCcfParaNotaCredito),
        // en vez de embeber cientos de documentos en el HTML de cada carga. Estos alimentan
        // el select de respaldo que funciona sin JavaScript.
        $ccfs = app(BusquedaCcfParaNotaCredito::class)->recientes(incluirId: $ccfElegido);

        // Las CUATRO modalidades operativas de la pantalla, con su submotivo (cuando lo
        // tiene) y las dos reglas que cambian la interfaz: quién pide origen de avería y
        // quién admite una sala receptora distinta. Todo sale de la enum, para que la
        // pantalla no pueda contradecir al servidor.
        $modalidades = [];
        $submotivosPorModalidad = [];
        $sinCcfPorModalidad = [];
        $otraSalaPorModalidad = [];

        foreach (ModalidadNotaCredito::cases() as $m) {
            $modalidades[] = [
                'valor' => $m->value,
                'label' => $m->label(),
                'descripcion' => $m->descripcion(),
            ];

            $submotivosPorModalidad[$m->value] = collect($m->submotivos())
                ->map(fn (string $label, string $valor) => ['valor' => $valor, 'label' => $label])
                ->values()->all();

            if ($m->admiteGuardarSinCcf()) {
                $sinCcfPorModalidad[] = $m->value;
            }
            if ($m->permiteOtraSalaReceptora()) {
                $otraSalaPorModalidad[] = $m->value;
            }
        }

        // Códigos de albarán POR CLIENTE, y solo para los clientes que declararon un
        // perfil documental. La inmensa mayoría no tiene ninguno y para ellos la pantalla
        // no muestra código: la nota se emite con las reglas fiscales generales y no hay
        // nada que rotular. Un código fijo en la interfaz haría parecer requisito de todos
        // lo que es la exigencia particular de un cliente.
        //
        // Se recorre por MODALIDAD y se pregunta por reglaOperativaPara(): es la MISMA
        // resolución que aplica el motor fiscal, incluida la hermandad devolución/faltante.
        // Al revés —recorriendo las filas del perfil y traduciendo cada una a su
        // modalidad— dos filas de la misma modalidad se pisaban entre sí y el código
        // rotulado dependía del orden de la consulta.
        $codigosPorCliente = ClientePerfilDocumento::query()
            ->where('activo', true)
            ->with('tiposNc')
            ->get()
            ->mapWithKeys(fn (ClientePerfilDocumento $perfil) => [
                $perfil->cliente_id => collect(ModalidadNotaCredito::cases())
                    ->mapWithKeys(fn (ModalidadNotaCredito $m) => [
                        $m->value => $perfil->reglaOperativaPara($m->tipoPorDefecto())?->codigo_externo,
                    ])->filter()->all(),
            ])->all();

        // Receptores: contribuyentes con salas que PERMITEN nota de crédito.
        $clientes = Cliente::query()
            ->where('tipo_cliente', TipoCliente::Contribuyente->value)
            ->where('activo', true)
            ->with(['sucursales' => fn ($q) => $q->where('activo', true)->where('permite_nota_credito', true)->orderBy('nombre')])
            ->orderBy('nombre')
            ->get();

        // Salas RECEPTORAS posibles por cliente (activas y que permiten NC). Alimenta el
        // selector "Sala receptora" del formulario: una sala administrativa como "Bodega
        // administrativa de prueba" aparece acá aunque nunca haya recibido un CCF propio.
        $salasPorCliente = $clientes->mapWithKeys(fn (Cliente $c) => [
            $c->id => $c->sucursales->map(fn (ClienteSucursal $s) => [
                'id' => $s->id,
                'nombre' => $s->nombre,
            ])->values()->all(),
        ])->all();

        $opcionesCliente = $this->opcionesClienteSucursal($clientes);
        // Misma forma que devuelve el buscador (BusquedaCcfParaNotaCredito::opciones): la
        // ficha del CCF elegido se pinta igual venga de la precarga o de la búsqueda.
        $opcionesCcf = app(BusquedaCcfParaNotaCredito::class)->opciones($ccfs);

        // Un id elegido que NO quedó entre las opciones no puede seguir figurando como
        // elegido: la tarjeta se pintaría sin datos y el `<select>` que alimenta el POST no
        // tendría su opción, así que el formulario viajaría sin documento relacionado y
        // volvería a pedir el CCF al guardar. Mejor arrancar sin selección y que se elija
        // una vez, de verdad.
        $ccfDisponible = collect($opcionesCcf)->contains(fn (array $c) => (int) $c['id'] === $ccfElegido);
        if (! $ccfDisponible) {
            $ccfElegido = null;
        }

        return [
            'opcionesCliente' => $opcionesCliente,
            'opcionesCcf' => $opcionesCcf,
            'modalidades' => $modalidades,
            'codigosPorCliente' => $codigosPorCliente,
            'salasPorCliente' => $salasPorCliente,
            'establecimientos' => Establecimiento::where('activo', true)->orderBy('nombre')->get(['id', 'codigo', 'nombre']),
            'puntosVenta' => PuntoVenta::where('activo', true)->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'establecimiento_id']),

            // Estado inicial del componente Alpine, en UN solo objeto. Va aparte de los
            // catálogos de arriba porque es lo que se repinta con old() tras un error de
            // validación: si se armara dentro de la vista, cada campo tendría que acordarse
            // de leer old() por su cuenta y alguno se olvidaría.
            'datosNc' => [
                'opcionesCliente' => $opcionesCliente,
                'salasPorCliente' => $salasPorCliente,
                'submotivosPorModalidad' => $submotivosPorModalidad,
                'sinCcfPorModalidad' => $sinCcfPorModalidad,
                'otraSalaPorModalidad' => $otraSalaPorModalidad,
                'codigosPorCliente' => $codigosPorCliente,
                // Solo el CCF PRESELECCIONADO (llegó por ?ccf= o se repintó con old()),
                // indexado por id; el buscador va agregando los que traiga. No se embeben
                // acá los 20 de la precarga: esos ya viajan como <option> del select de
                // respaldo, y repetirlos en JSON duplicaría el HTML sin darle nada a nadie.
                'ccfs' => collect($opcionesCcf)
                    ->filter(fn (array $c) => $ccfElegido !== null && (int) $c['id'] === $ccfElegido)
                    ->keyBy('id')->all(),

                'modalidad' => (string) old('modalidad', ''),
                'tipo' => (string) old('tipo', ''),
                'motivo' => (string) old('motivo', ''),

                'clienteId' => (string) old('cliente_id', $preCcf?->cliente_id ?? ''),
                'clienteSalaId' => (string) old('cliente_sucursal_id', $preCcf?->cliente_sucursal_id ?? ''),
                'salaAveriaId' => (string) old('sucursal_averia_id', ''),
                // Sale de $ccfElegido —ya comprobado contra las opciones— y no de old() ni
                // de $preCcf por separado: es el único id del que se sabe que la pantalla
                // puede describir Y que el POST puede llevar.
                'ccfId' => (string) ($ccfElegido ?? ''),
                'salaNcId' => (string) old('cliente_sucursal_id', $preCcf?->cliente_sucursal_id ?? ''),
                'establecimientoId' => (string) old('establecimiento_id', $preCcf?->establecimiento_id ?? ''),
                'puntoVentaId' => (string) old('punto_venta_id', $preCcf?->punto_venta_id ?? ''),
                'ordenCompra' => (string) ($preCcf?->numero_orden_compra ?? ''),
            ],
        ];
    }

    /**
     * Fecha de un filtro del listado: solo `AAAA-MM-DD` de calendario válida; cualquier
     * otra cosa se descarta. El valor vuelve a la vista (estado de Alpine), así que no
     * se devuelve nada que el usuario haya escrito sin pasar por este formato.
     */
    private static function fechaDeFiltro(mixed $valor): ?string
    {
        if (! is_string($valor) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $valor, $m)) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $valor : null;
    }
}

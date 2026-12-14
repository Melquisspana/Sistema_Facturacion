<?php

namespace App\Http\Controllers\Ppq;

use App\Enums\Cobros\EstadoPagoCobro;
use App\Enums\Cobros\EstadoPresentacionCobro;
use App\Enums\Cobros\TipoEventoCobro;
use App\Enums\EstadoDte;
use App\Enums\EstadoPpq;
use App\Enums\RolSistema;
use App\Exceptions\Ppq\ArchivoConciliacionInconsistenteException;
use App\Exceptions\Ppq\ArchivoProveedorInvalidoException;
use App\Exceptions\Ppq\ArchivoQuedanIncompletoException;
use App\Exceptions\Ppq\ConciliacionYaProcesadaException;
use App\Facades\Ajustes;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ppq\PpqLoteRequest;
use App\Models\Cliente;
use App\Models\Cobros\CobroDocumento;
use App\Models\Cobros\CobroEvento;
use App\Models\NcExportacion;
use App\Models\NcExportacionItem;
use App\Models\PpqItem;
use App\Models\PpqLote;
use App\Services\Cobros\BandejaCobros;
use App\Services\Cobros\LiberarCcfDeLoteBorrado;
use App\Services\Cobros\PuestaAlDiaPagos;
use App\Services\Cobros\ReporteCasoCalleja;
use App\Services\Cobros\SoltarCcfDelQuedan;
use App\Services\Ppq\ActualizarPpqConTxt;
use App\Services\Ppq\ArchivoConciliacion;
use App\Services\Ppq\ConciliacionTxtParser;
use App\Services\Ppq\ConciliadorPpq;
use App\Services\Ppq\EstadoRealLotePpq;
use App\Services\Ppq\ExcelCallejaExporter;
use App\Services\Ppq\FichaLotePpq;
use App\Services\Ppq\NcExportacionService;
use App\Services\Ppq\NcPosterioresLotePpq;
use App\Services\Ppq\QuedanCallejaExporter;
use App\Services\Ppq\ReversionConciliacion;
use App\Support\EjercicioControl;
use App\Support\IdentidadPpq;
use App\Support\OrdenCompra;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Lotes de Prontos Pagos (PPQ). Gestión de los lotes de cobro; el detalle muestra
 * sus CCF/NC y permite agregar/quitar items. No toca la emisión de DTE.
 */
class PpqLoteController extends Controller
{
    /**
     * Historial de lotes con filtros OPCIONALES: cliente, estado, rango de fecha del lote y
     * un único campo de texto para la referencia o el número de lote (`#12` o `12`).
     *
     * Un filtro inválido (estado inexistente, fecha ilegible, un valor que no es texto) se
     * ignora en vez de romper la pantalla. Orden: fecha del lote y luego id, los más
     * recientes primero; el id deshace los empates de fecha, así que entre páginas ningún
     * lote se repite ni se pierde.
     */
    public function index(Request $request): View
    {
        $filtros = $this->filtrosHistorial($request);

        $lotes = PpqLote::query()
            ->withCount('items')
            // Total NETO del lote: CCF suma, NC (tipo 05) resta.
            ->addSelect(['total_dte' => PpqItem::query()
                ->selectRaw("COALESCE(SUM(CASE WHEN tipo_dte = '05' THEN -monto_dte ELSE monto_dte END), 0)")
                ->whereColumn('ppq_lote_id', 'ppq_lotes.id')])
            ->with('cliente:id,nombre,nombre_comercial')
            ->when($filtros['cliente_id'] !== '', fn ($q) => $q->where(fn ($w) => $w->where('cliente_id', (int) $filtros['cliente_id'])->orWhereNull('cliente_id')))
            ->when($filtros['desde'] !== '', fn ($q) => $q->whereDate('fecha', '>=', $filtros['desde']))
            ->when($filtros['hasta'] !== '', fn ($q) => $q->whereDate('fecha', '<=', $filtros['hasta']))
            ->when($filtros['q'] !== '', function ($q) use ($filtros) {
                $texto = $filtros['q'];
                $numero = ltrim($texto, '#');

                $q->where(function ($w) use ($texto, $numero) {
                    $w->where('referencia', 'like', '%'.$texto.'%');
                    // «12» o «#12»: también el número de lote, exacto.
                    if ($numero !== '' && ctype_digit($numero)) {
                        $w->orWhere('id', (int) $numero);
                    }
                });
            })
            ->orderByDesc('fecha')
            ->orderByDesc('id');

        $servicio = app(EstadoRealLotePpq::class);
        if ($filtros['estado'] !== '' || $filtros['cliente_id'] !== '') {
            $todos = $lotes->get();
            $estadosReales = $servicio->calcular($todos);
            $filtrados = $todos->filter(function ($lote) use ($filtros, $estadosReales) {
                $real = $estadosReales[$lote->id];

                return ($filtros['estado'] === '' || $real['estado']['key'] === $filtros['estado'])
                    && ($filtros['cliente_id'] === '' || (int) ($lote->cliente_id ?? $real['cliente_derivado']?->id) === (int) $filtros['cliente_id']);
            })->values();
            $pagina = LengthAwarePaginator::resolveCurrentPage();
            $lotes = new LengthAwarePaginator($filtrados->forPage($pagina, 20)->values(), $filtrados->count(), 20, $pagina, [
                'path' => $request->url(), 'query' => $request->query(),
            ]);
        } else {
            $lotes = $lotes->paginate(20)->withQueryString();
            $estadosReales = $servicio->calcular($lotes->getCollection());
        }

        return view('ppq.lotes.index', [
            'lotes' => $lotes,
            'estados' => EstadoRealLotePpq::opciones(),
            'estadosReales' => $estadosReales,
            'filtros' => $filtros,
            'hayFiltros' => collect($filtros)->contains(fn ($v) => $v !== ''),
            // Clientes con lotes, más los de cobros (perfil documental activo): un lote viejo
            // sin cliente guardado se filtra por el que se deriva de sus documentos.
            'clientes' => Cliente::query()
                ->where(fn ($q) => $q->whereIn('id', PpqLote::query()->whereNotNull('cliente_id')->select('cliente_id'))
                    ->orWhereHas('perfilDocumento', fn ($p) => $p->where('activo', true)))
                ->orderBy('nombre')
                ->get(['id', 'nombre']),
        ]);
    }

    /**
     * Filtros normalizados del historial; los inválidos quedan vacíos (se ignoran).
     *
     * @return array{cliente_id: string, estado: string, desde: string, hasta: string, q: string}
     */
    private function filtrosHistorial(Request $request): array
    {
        // Solo valores ESCALARES: `?q[]=x` llega como arreglo y convertirlo a texto rompería
        // la pantalla. Un arreglo (u otra cosa) cuenta como filtro vacío.
        $texto = function (string $clave) use ($request): string {
            $valor = $request->input($clave, '');

            return is_string($valor) || is_int($valor) || is_float($valor) ? trim((string) $valor) : '';
        };

        $fecha = function (string $clave) use ($texto): string {
            $valor = $texto($clave);

            // Solo Y-m-d reales: sin desbordes («2026-02-30» no pasa a marzo).
            $leida = $valor === '' ? null : rescue(fn () => Carbon::createFromFormat('!Y-m-d', $valor), null, false);

            return $leida !== null && $leida !== false && $leida->format('Y-m-d') === $valor ? $valor : '';
        };

        $cliente = $texto('cliente_id');
        $estado = $texto('estado');

        return [
            'cliente_id' => ctype_digit($cliente) ? $cliente : '',
            'estado' => in_array($estado, array_column(EstadoRealLotePpq::opciones(), 'value'), true) ? $estado : '',
            'desde' => $fecha('desde'),
            'hasta' => $fecha('hasta'),
            'q' => mb_substr($texto('q'), 0, 60),
        ];
    }

    public function create(): View
    {
        return view('ppq.lotes.create', [
            'clientes' => Cliente::orderBy('nombre')->get(['id', 'nombre']),
            'estados' => EstadoPpq::opciones(),
            'clienteDefault' => Ajustes::cliente('ppq.cliente_default_id'),
        ]);
    }

    public function store(PpqLoteRequest $request): RedirectResponse
    {
        // El módulo es de Calleja: el cliente y el estado inicial no se preguntan.
        $lote = PpqLote::create($request->validated() + [
            'user_id' => $request->user()->id,
            'estado' => EstadoPpq::Borrador->value,
            'cliente_id' => Ajustes::cliente('ppq.cliente_default_id')
                ?? Cliente::whereHas('perfilDocumento', fn ($q) => $q->where('activo', true))->value('id'),
        ]);

        return redirect()
            ->route('ppq.lotes.show', $lote)
            ->with('status', 'Lote PPQ creado. Agregá los CCF/NC desde la búsqueda.');
    }

    /**
     * Ficha del lote. Los documentos se muestran por páginas de 25, los más recientes primero;
     * los totales y conteos son del lote COMPLETO. Solo se hidratan con relaciones los items
     * de la página visible ({@see FichaLotePpq}).
     */
    public function show(PpqLote $lote, FichaLotePpq $ficha): View
    {
        $lote->load([
            'cliente:id,nombre,nombre_comercial',
            // Bitácora de conciliación: de dónde salió cada pago y quién lo corrigió.
            'conciliaciones.usuario:id,name',
        ]);

        $filas = $ficha->filas($lote);
        $items = $ficha->pagina($ficha->idsRecientesPrimero($filas));
        // Los nombres de sala que la página busca por código, juntos y no uno por sala.
        PpqItem::precargarSalas($items, OrdenCompra::posicionSala());
        $estadoReal = app(EstadoRealLotePpq::class)->calcular(collect([$lote]))[$lote->id];

        return view('ppq.lotes.show', [
            'lote' => $lote,
            'resumen' => $ficha->resumen($filas),
            'estadoReal' => $estadoReal,
            'ncNuevas' => app(NcPosterioresLotePpq::class)->notas($lote),
            'admiteNcNuevas' => app(NcPosterioresLotePpq::class)->admite($lote),
            'idsCcfLote' => $lote->items->where('tipo_dte', '03')->pluck('dte_id')->filter()->flip(),
            'items' => $items,
            // El aviso de «quitar» dice si el CCF sale también de su quedan presentado.
            'quedanAlQuitar' => $lote->esEditable() ? app(SoltarCcfDelQuedan::class)->quedanesAlQuitar($lote, $items->getCollection()) : [],
            // «Eliminar lote» con la regla de destroy: el porqué si no se elimina, y si pide el motivo.
            'noSeElimina' => $lote->motivoParaNoEliminar($estadoReal),
            'eliminarPideMotivo' => $lote->eliminarPideMotivo($estadoReal),
            // Lo que el formato quedan deja fuera porque ya no vale ante Hacienda (#12).
            'fueraDelQuedan' => app(QuedanCallejaExporter::class)->fueraDelArchivo($lote),
        ]);
    }

    public function agregarNc(Request $request, PpqLote $lote, NcPosterioresLotePpq $notas): RedirectResponse
    {
        return DB::transaction(function () use ($request, $lote, $notas) {
            $actual = PpqLote::whereKey($lote->id)->lockForUpdate()->firstOrFail();
            if (! $notas->admite($actual)) {
                return redirect()->route('ppq.lotes.show', $lote)
                    ->with('error', 'Este PPQ ya se presentó: las NC nuevas no se agregan.');
            }
            $cantidad = $notas->agregar($actual, $request->user());

            return redirect()->route('ppq.lotes.show', $lote)->with('status', "Se agregaron {$cantidad} NC al PPQ.");
        });
    }

    /** Registra la presentación manual del lote y sus CCF pendientes, con auditoría. */
    public function marcarPresentado(Request $request, PpqLote $lote): RedirectResponse
    {
        return DB::transaction(function () use ($request, $lote) {
            $actual = PpqLote::whereKey($lote->id)->lockForUpdate()->firstOrFail();
            $real = app(EstadoRealLotePpq::class)->calcular(collect([$actual]))[$actual->id];
            if (! in_array($real['estado']['key'], ['armado', 'anterior'], true)
                || in_array($actual->estado, [EstadoPpq::Enviado, EstadoPpq::Pagado], true)) {
                return redirect()->route('ppq.lotes.show', $lote)->with('error', 'Este PPQ ya figura como presentado.');
            }
            $datos = $request->validate(['fecha' => ['required', 'date_format:Y-m-d', 'before_or_equal:today',
                'after_or_equal:'.$actual->fecha->toDateString()]]);
            $fecha = Carbon::parse($datos['fecha']);
            $usuario = $request->user();
            $items = $actual->items->where('tipo_dte', '03');
            $claves = $items->pluck('numero_control')->map(fn ($n) => IdentidadPpq::normalizar($n))->filter();
            $documentos = CobroDocumento::where('tipo_dte', '03')
                ->when($actual->cliente_id !== null, fn ($q) => $q->where('cliente_id', $actual->cliente_id))
                ->where(fn ($q) => $q->whereIn('dte_id', $items->pluck('dte_id')->filter())
                    ->orWhereIn('numero_control_norm', $claves))
                ->whereIn('presentacion_estado', [EstadoPresentacionCobro::Preparada->value, EstadoPresentacionCobro::SinPresentar->value])
                ->where('pago_estado', EstadoPagoCobro::Pendiente->value)
                ->orderBy('id')->lockForUpdate()->get()
                ->filter(fn ($d) => $items->contains(fn ($i) => ($i->dte_id !== null && $i->dte_id === $d->dte_id)
                    || EjercicioControl::llave($i->numero_control, $i->ejercicio_control) === EjercicioControl::llave($d->numero_control, $d->ejercicio_control)));
            foreach ($documentos as $doc) {
                $doc->update(['presentacion_estado' => EstadoPresentacionCobro::Presentada->value]);
                CobroEvento::firstOrCreate([
                    'cobro_documento_id' => $doc->id, 'tipo' => TipoEventoCobro::Presentacion->value,
                    'referencia_linea' => "ppq-{$actual->id}-presentado",
                ], [
                    'origen' => 'manual', 'fecha' => $datos['fecha'], 'user_id' => $usuario->id,
                    'detalle' => "Presentado en el portal con el PPQ {$actual->referencia} (marcado a mano).",
                ]);
            }
            $actual->update([
                'estado' => EstadoPpq::Enviado,
                'observaciones' => trim(($actual->observaciones ?? '')."\nPresentado en el portal el {$fecha->format('d/m/Y')} (marcado a mano por {$usuario->name})."),
            ]);
            $cantidad = $documentos->count();
            activity()->performedOn($actual)->causedBy($usuario)
                ->withProperties(['fecha' => $datos['fecha'], 'ccf' => $cantidad])->log('ppq.marcado_presentado');

            return redirect()->route('ppq.lotes.show', $lote)
                ->with('status', "PPQ marcado como presentado el {$fecha->format('d/m/Y')}: {$cantidad} CCF.");
        });
    }

    public function edit(PpqLote $lote): View|RedirectResponse
    {
        // La misma regla que update(): un enlace guardado a «/editar» no abre el formulario
        // de un lote que ya no se edita.
        if (($motivo = $this->motivoNoEditable($lote)) !== null) {
            return redirect()->route('ppq.lotes.show', $lote)->with('error', $motivo);
        }

        return view('ppq.lotes.edit', [
            'lote' => $lote,
            'clientes' => Cliente::orderBy('nombre')->get(['id', 'nombre']),
            'estados' => EstadoPpq::opciones(),
        ]);
    }

    /**
     * Referencia, fecha y observaciones de un lote que todavía se arma. Presentado o pagado
     * ya no se edita, aunque lo haya presentado Cobros y la columna siga en borrador: como
     * en la ficha, que solo muestra «Editar» mientras se arma.
     */
    public function update(PpqLoteRequest $request, PpqLote $lote): RedirectResponse
    {
        return DB::transaction(function () use ($request, $lote) {
            $actual = PpqLote::whereKey($lote->id)->lockForUpdate()->firstOrFail();
            if (($motivo = $this->motivoNoEditable($actual)) !== null) {
                return redirect()->route('ppq.lotes.show', $lote)->with('error', $motivo);
            }

            $antes = $actual->only(['referencia', 'fecha', 'observaciones']);
            $actual->update($request->validated());
            activity()->performedOn($actual)->causedBy($request->user())
                ->withProperties(['antes' => $antes, 'despues' => $actual->only(['referencia', 'fecha', 'observaciones'])])
                ->log('ppq.lote_editado');

            return redirect()
                ->route('ppq.lotes.show', $lote)
                ->with('status', 'Lote PPQ actualizado.');
        });
    }

    /** Por qué el lote ya no se edita ({@see PpqLote::seEditaSegun()}), o null si se edita. */
    private function motivoNoEditable(PpqLote $lote): ?string
    {
        $real = app(EstadoRealLotePpq::class)->calcular(collect([$lote]))[$lote->id];
        if ($lote->seEditaSegun($real)) {
            return null;
        }

        return 'Este PPQ está '.($lote->esEditable() ? $real['estado']['label'] : $lote->estado->label()).' y ya no se edita.';
    }

    /**
     * Archivo de NC (formato aceptado por Calleja) con las NC del PPQ que aún no están en
     * ningún formato; si ya lo están todas, descarga el formato donde quedaron.
     */
    public function archivoNc(Request $request, PpqLote $lote, NcExportacionService $exportaciones): BinaryFileResponse|RedirectResponse
    {
        $ids = $lote->items()->where('tipo_dte', '05')->whereNotNull('dte_id')
            ->whereHas('dte', fn ($q) => $q->where('estado', EstadoDte::Aceptado->value))
            ->pluck('dte_id')->all();
        if ($ids === []) {
            return redirect()->route('ppq.lotes.show', $lote)->with('error', 'Este PPQ no tiene notas de crédito vigentes.');
        }

        $yaExportadas = NcExportacionItem::whereIn('dte_id', $ids)->pluck('nc_exportacion_id', 'dte_id');
        $pendientes = array_values(array_diff($ids, $yaExportadas->keys()->all()));

        if ($pendientes === []) {
            $formatos = $yaExportadas->unique()->values();

            return $formatos->count() === 1
                ? $this->descargarFormato(NcExportacion::findOrFail($formatos->first()))
                : redirect()->route('ppq.nc-exportaciones.index')->with('status', 'Las NC de este PPQ ya están en los formatos '
                    .NcExportacion::whereIn('id', $formatos)->pluck('referencia')->implode(', ').'.');
        }

        $cliente = $lote->cliente ?? Cliente::whereHas('perfilDocumento', fn ($q) => $q->where('activo', true))->firstOrFail();
        try {
            $formato = $exportaciones->crear($cliente, $pendientes, $request->user());
        } catch (ValidationException $e) {
            return redirect()->route('ppq.lotes.show', $lote)->with('error', collect($e->errors())->flatten()->implode(' '));
        }

        return $this->descargarFormato($formato);
    }

    /**
     * La descarga del formato ya no es un GET al que redirigir (va por POST porque queda
     * contada en la bitácora): se sirve en esta misma respuesta, con la misma lógica y el
     * mismo registro que el botón «Descargar Excel».
     */
    private function descargarFormato(NcExportacion $formato): BinaryFileResponse|RedirectResponse
    {
        return app(NcExportacionController::class)->descargar($formato);
    }

    /** Reporte del caso que devuelve el portal: el PPQ queda presentado y lo no tomado vuelve a por presentar. */
    public function reporteCaso(Request $request, PpqLote $lote, ReporteCasoCalleja $reportes): RedirectResponse
    {
        $request->validate([
            'reporte' => ['required', 'file', 'max:5120'],
            'caso' => ['nullable', 'digits_between:1,12'],
        ], [], ['reporte' => 'reporte del caso', 'caso' => 'número de caso']);

        try {
            $reporte = $reportes->leer($request->file('reporte')->getRealPath());
        } catch (\RuntimeException $e) {
            return redirect()->route('ppq.lotes.show', $lote)->with('error', $e->getMessage());
        }
        // El número definitivo es el del correo de Calleja; el del archivo puede ser de un intento previo.
        if ($request->filled('caso')) {
            $reporte['caso'] = (string) $request->input('caso');
        }

        $cliente = $lote->cliente ?? Cliente::whereHas('perfilDocumento', fn ($q) => $q->where('activo', true))->firstOrFail();
        $r = $reportes->aplicar($cliente, $reporte, $request->user(), $lote);

        $mensaje = "Caso {$r['caso']}: {$r['recibidos']} documento(s) registrados por {$cliente->nombre}. El PPQ quedó presentado.";
        $salieron = collect($r['devueltos'])->filter(fn ($doc) => $r['items_quitados']->contains(fn ($item) => $reportes->mismoDocumento($item, $doc)));
        if ($salieron->isNotEmpty()) {
            $mensaje .= ' Los devueltos salieron del PPQ y vuelven a por presentar: '
                .$salieron->map(fn ($d) => ($d->tipo_dte === '05' ? 'NC ' : '').$d->correlativoCorto())->implode(', ').'.';
        }
        if ($r['conservados']->isNotEmpty()) {
            $mensaje .= ' Se conservaron '.$r['conservados']->count().' item(s) con historial de conciliación.';
        }
        if ($r['retenidos'] !== []) {
            $mensaje .= ' No salieron del PPQ: '.collect($r['retenidos'])
                ->map(fn ($fila) => $fila['documento']->correlativoCorto().' ('.$fila['motivo'].')')->implode('; ').'.';
        }

        return redirect()->route('ppq.lotes.show', $lote)->with('status', $mensaje);
    }

    /**
     * Se elimina en cualquier momento, menos con pagos, con el TXT de pagos subido o con sus
     * CCF en un quedan de Cobros sin la presentación registrada (Melqui, 14/12/2026; la regla
     * es {@see PpqLote::motivoParaNoEliminar()}, la misma de la ficha). Se revisa con el lote
     * bloqueado, como el «quitar».
     *
     * Un lote que ya no se arma (presentado, con caso u observado) pide el motivo: el cliente
     * lo rechazó y se arma otro. Su presentación queda descartada en Cobros (no se borra) y
     * todos sus documentos actuales, CCF y NC, vuelven a «por presentar». Lo que ya salió del
     * lote, el archivo de NC y lo pagado no se tocan. Uno que se arma sigue como antes: sin
     * motivo y sin anular nada.
     */
    public function destroy(Request $request, PpqLote $lote, LiberarCcfDeLoteBorrado $liberador): RedirectResponse
    {
        $resultado = DB::transaction(function () use ($lote, $liberador, $request) {
            $actual = PpqLote::whereKey($lote->id)->lockForUpdate()->firstOrFail();
            $real = app(EstadoRealLotePpq::class)->calcular(collect([$actual]))[$actual->id];
            if (($freno = $actual->motivoParaNoEliminar($real, bloquear: true)) !== null) {
                return "Este PPQ ya no se elimina: {$freno}.";
            }
            $presentado = $actual->eliminarPideMotivo($real);
            $motivo = $presentado ? $request->validate(
                ['motivo' => ['required', 'string', 'min:5', 'max:500']],
                ['motivo.required' => 'Escribí por qué se elimina: el PPQ ya se presentó y el motivo queda en la auditoría.',
                    'motivo.min' => 'El motivo tiene que decir algo, por ejemplo: el cliente rechazó el PPQ.'],
                ['motivo' => 'motivo'],
            )['motivo'] : null;
            $usuario = $request->user();
            $casos = $presentado ? $actual->casos()->all() : [];
            $descartados = $presentado ? $liberador->descartarPresentacion($actual, $usuario, $motivo, $casos) : collect();
            $resultado = $liberador->liberar($actual, $usuario, conNc: true, motivo: $motivo, casos: $casos);
            if ($motivo !== null) {
                $actual->update(['observaciones' => trim(((string) $actual->observaciones)."\nSe eliminó el ".now()->format('d/m/Y')
                    .($casos === [] ? '' : ' (caso '.implode(', ', $casos).')').": {$motivo}")]);
            }
            $actual->delete();
            // La baja queda en la auditoría, como editar o marcar presentado: qué lote, de qué
            // cliente, qué tenía, a qué estado quedó cada documento, el motivo y lo descartado.
            // Quién, en el causante.
            activity()->performedOn($actual)->causedBy($usuario)->withProperties([
                'referencia' => $actual->referencia,
                'cliente_id' => $actual->cliente_id,
                'cliente' => $actual->cliente?->nombre,
                'ccf' => $actual->items()->where('tipo_dte', '03')->count(),
                'nc' => $actual->items()->where('tipo_dte', '05')->count(),
                'volvieron_a_por_presentar' => $resultado['liberados']->pluck('numero_control')->values()->all(),
                'no_se_tocaron' => $resultado['conservados']->map(fn ($fila) => [
                    'numero_control' => $fila['documento']->numero_control,
                    'estado' => $fila['documento']->presentacion_estado->value,
                    'motivo' => $fila['motivo'],
                ])->values()->all(),
                'ya_estaban_por_presentar' => $resultado['sin_cambio']->pluck('numero_control')->values()->all(),
            ] + ($motivo === null ? [] : ['motivo' => $motivo]) + [
                'casos' => $casos,
                'eventos_descartados' => $descartados->pluck('id')->all(),
            ])->log('ppq.lote_eliminado');

            return $resultado + ['casos' => $casos, 'descartados' => $descartados];
        });
        if (is_string($resultado)) {
            return redirect()->route('ppq.lotes.show', $lote)->with('error', $resultado);
        }
        $nc = $resultado['liberados']->where('tipo_dte', '05')->count();
        $mensaje = 'Lote PPQ eliminado. '.$resultado['liberados']->where('tipo_dte', '03')->count().' CCF'
            .($nc > 0 ? " y {$nc} NC" : '').' volvieron a por presentar.';
        if ($resultado['descartados']->isNotEmpty()) {
            $mensaje .= ' Se anuló la presentación'.($resultado['casos'] === [] ? '' : ' del caso '.implode(', ', $resultado['casos'])).'.';
        }
        if ($resultado['conservados']->isNotEmpty()) {
            $mensaje .= ' No se tocaron '.$resultado['conservados']->count().': '
                .$resultado['conservados']->map(fn ($fila) => $fila['documento']->correlativoCorto().' ('.$fila['motivo'].')')->implode('; ').'.';
        }

        return redirect()
            ->route('ppq.lotes.index')
            ->with('status', $mensaje);
    }

    public function excel(PpqLote $lote, ExcelCallejaExporter $exporter): BinaryFileResponse|RedirectResponse
    {
        $this->cerradoAJefatura();
        if ($lote->items()->count() === 0) {
            return redirect()->route('ppq.lotes.show', $lote)->with('error', 'El lote no tiene documentos para exportar.');
        }
        try {
            $ruta = $exporter->generar($lote);
        } catch (ArchivoProveedorInvalidoException $e) {
            return redirect()->route('ppq.lotes.show', $lote)->with('error', $e->getMessage());
        }

        return response()->download($ruta, $exporter->nombreArchivo($lote))->deleteFileAfterSend();
    }

    /**
     * Archivo de carga masiva de «Solicitud de Quedan» del portal de Calleja (5 columnas),
     * armado desde los CCF del lote. Es una LECTURA: no crea CobroSolicitud, no registra
     * presentación ni pago, y no toca el lote ni sus items. Ver {@see QuedanCallejaExporter}.
     */
    public function quedan(PpqLote $lote, QuedanCallejaExporter $exporter): BinaryFileResponse|RedirectResponse
    {
        $this->cerradoAJefatura();
        try {
            $ruta = $exporter->generar($lote);
        } catch (ArchivoQuedanIncompletoException|ArchivoProveedorInvalidoException $e) {
            return redirect()->route('ppq.lotes.show', $lote)->with('error', $e->getMessage());
        }

        // Tipo EXPLÍCITO: el temporal no lleva extensión (tempnam() sin ".xlsx", como en
        // ExportadorSolicitudCargaMasivaV1) y Symfony deduciría el MIME del contenido.
        return response()->download($ruta, $exporter->nombreArchivo($lote), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    /**
     * Jefatura no genera los archivos del portal (Excel y quedan), que llevan números de
     * control y sellos (Melqui, 13/11/2026): 403 aunque tenga `ppq.ver`. Va por rol, como el
     * formato de NC (NcExportacionController).
     */
    private function cerradoAJefatura(): void
    {
        abort_if(request()->user()?->hasRole(RolSistema::Jefatura->value), 403);
    }

    /**
     * Concilia el lote contra el TXT de pagos del cliente: marca como PAGADO cada CCF que
     * aparece en el archivo como CF (y como APLICADA cada NC que aparece como NC),
     * guardando la fecha y el monto que reporta el archivo.
     *
     * Lo que NO hace, y es el cambio importante: no toca los renglones que el archivo no
     * menciona. Antes se los limpiaba, así que un TXT parcial borraba pagos ya
     * registrados. Ver {@see ConciliadorPpq}.
     *
     * El archivo se guarda ANTES de procesar y queda referenciado en la bitácora con su
     * huella: es la prueba de que el cliente reportó esos pagos. Subir dos veces el mismo
     * archivo no vuelve a aplicar nada.
     *
     * En la misma transacción lo registra también en Cobros, igual que si se subiera desde allá
     * ({@see PuestaAlDiaPagos::aplicarArchivo()}, con el mismo permiso `ppq.gestionar`): si no,
     * el lector de correos lo daba por aplicado y Cobros nunca registraba esos pagos. Un cliente
     * sin seguimiento de Cobros (sin perfil documental activo) solo concilia el lote.
     *
     * NO modifica el Excel oficial del cliente.
     */
    public function conciliar(
        Request $request,
        PpqLote $lote,
        ConciliacionTxtParser $parser,
        ConciliadorPpq $conciliador,
        PuestaAlDiaPagos $cobros,
        BandejaCobros $bandeja,
    ): View|RedirectResponse {
        $request->validate([
            'archivo' => ['required', 'file', 'max:5120'],
        ], [], ['archivo' => 'archivo de pagos']);

        if ($lote->items()->count() === 0) {
            return redirect()->route('ppq.lotes.show', $lote)->with('error', 'El lote no tiene documentos para conciliar.');
        }

        // Se guarda la copia y se calcula la huella antes de tocar nada: la evidencia no
        // depende de que el procesamiento salga bien.
        $archivo = ArchivoConciliacion::desdeSubida($request->file('archivo'));
        $filas = $parser->parse($archivo->contenido);

        // Los mismos clientes que Cobros deja cargar: los de su bandeja.
        $delLote = $lote->cliente;
        $cliente = $delLote instanceof Cliente && $bandeja->clientes()->contains('id', $delLote->id) ? $delLote : null;

        try {
            $reporte = DB::transaction(function () use ($conciliador, $cobros, $lote, $filas, $archivo, $cliente, $request) {
                $reporte = $conciliador->conciliar($lote, $filas, $request->user(), $archivo);
                if ($cliente !== null) {
                    $cobros->aplicarArchivo($cliente, $filas, $archivo, $request->user());
                }

                return $reporte;
            });
        } catch (ConciliacionYaProcesadaException $e) {
            // No es un error del usuario ni un fallo: es la respuesta correcta a subir dos
            // veces el mismo archivo. Se dice cuándo se procesó y no se cambia nada.
            return redirect()->route('ppq.lotes.show', $lote)->with('status', $e->getMessage());
        } catch (ArchivoConciliacionInconsistenteException $e) {
            // El archivo se contradice a sí mismo. No se aplicó nada: el mensaje dice qué
            // documento está repetido y con qué valores, para poder reclamarlo al cliente.
            return redirect()->route('ppq.lotes.show', $lote)->with('error', $e->getMessage());
        } catch (ArchivoProveedorInvalidoException $e) {
            // Alguna fila trae un código de proveedor distinto del esperado. No se aplicó
            // nada: no se puede tratar como pago de este cliente lo que el archivo no dice
            // que sea suyo.
            return redirect()->route('ppq.lotes.show', $lote)->with('error', $e->getMessage());
        }

        // Igual que el TXT cargado en Cobros: con todos sus CCF pagados, el lote queda pagado (#12).
        ActualizarPpqConTxt::actualizarEstado($lote);

        return view('ppq.lotes.conciliacion', [
            'lote' => $lote,
            'reporte' => $reporte,
            'archivo' => $archivo->nombre,
            'totalFilas' => count($filas),
        ]);
    }

    /**
     * Quita el cobro registrado de UN renglón del lote. La única forma de deshacer un pago.
     *
     * Va aparte de conciliar —y con su propio permiso— porque son actos distintos: aquel
     * aplica lo que dijo el cliente, este contradice algo que ya se había dado por cobrado.
     * El motivo es obligatorio y queda con el nombre de quien lo pidió.
     */
    public function revertirItem(
        Request $request,
        PpqLote $lote,
        PpqItem $item,
        ReversionConciliacion $reversion,
    ): RedirectResponse {
        abort_unless($item->ppq_lote_id === $lote->id, 404);

        $datos = $request->validate([
            'motivo' => ['nullable', 'string', 'max:500'],
        ], [], ['motivo' => 'motivo']);

        $reversion->revertir($item, $datos['motivo'] ?? null, $request->user());

        // Vuelve a la MISMA página de la ficha desde la que se pidió (solo un entero ≥ 2).
        $pagina = $request->input('page');
        $pagina = is_scalar($pagina) && ctype_digit((string) $pagina) && (int) $pagina > 1 ? (int) $pagina : null;

        return redirect()
            ->route('ppq.lotes.show', array_filter(['lote' => $lote, 'page' => $pagina]))
            ->with('status', 'Se quitó el cobro registrado del documento. Vuelve a contar como pendiente y quedó anotado quién lo hizo y por qué.');
    }
}

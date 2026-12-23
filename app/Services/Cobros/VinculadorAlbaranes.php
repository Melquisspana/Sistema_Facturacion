<?php

namespace App\Services\Cobros;

use App\Enums\Cobros\EstadoPagoCobro;
use App\Enums\Cobros\EstadoPresentacionCobro;
use App\Enums\Cobros\EstadoVinculacionAlbaran;
use App\Enums\Cobros\TipoEventoCobro;
use App\Enums\EstadoDte;
use App\Models\Cobros\CobroDocumento;
use App\Models\PpqAlbaran;
use App\Models\PpqItem;
use App\Models\PpqLote;
use App\Models\User;
use App\Services\Dte\Refacturacion;
use App\Support\Albaran;
use App\Support\Dinero;
use App\Support\EjercicioControl;
use App\Support\IdentidadPpq;
use App\Support\OrdenCompra;
use App\Support\Sala;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Decide QUÉ ALBARÁN corresponde a un documento de cobro, y se niega a decidir cuando no
 * puede hacerlo sin suponer.
 *
 * ════════════════════════ La pregunta que este servicio contesta ════════════════════════
 *
 * No es «¿qué albarán se parece más?» sino «¿hay UNO SOLO que sea, sin contradicciones?».
 * Son preguntas distintas y la primera siempre tiene respuesta, que es justo el problema:
 * un albarán elegido por parecido presenta la factura con el respaldo de otra entrega, y
 * eso no se descubre hasta que el cliente lo rechaza semanas después.
 *
 * Por eso el resultado tiene tres formas y no dos: VINCULADO, SIN ALBARÁN y REVISAR. La
 * tercera no es un fallo del algoritmo: es la respuesta correcta cuando los datos no
 * alcanzan, y viene con su motivo y sus candidatos para que una persona resuelva en
 * segundos lo que la máquina no debe resolver nunca.
 *
 * ═══════════════════════════ Qué identifica y qué solo contradice ═══════════════════════════
 *
 * IDENTIFICAN (pueden CREAR un vínculo):
 *
 *   · el `dte_id` del albarán — vínculo explícito, el más fuerte;
 *   · la ORDEN DE COMPRA, sobre albaranes de ENTREGA (AC01) — es la llave que Calleja
 *     comparte entre el pedido y la factura.
 *
 * NO IDENTIFICAN NUNCA, ni juntos ni por separado:
 *
 *   · el IMPORTE — dos entregas del mismo día a la misma sala valen lo mismo con
 *     frecuencia, y una diferencia de centavos es normal (por eso existe la columna de
 *     diferencia en el formato del cliente);
 *   · la FECHA — un albarán se factura días después y varios caen el mismo día;
 *   · el CORRELATIVO suelto — `0986` existe en P001 y en P002.
 *
 * Esos tres sí sirven para lo contrario: para CONTRADECIR. Si el único candidato por OC
 * resulta ser de otra sala o de un período imposible, el vínculo no se hace y se explica.
 * Descartar es seguro; afirmar no.
 *
 * ═══════════════════════════ Auditar antes de automatizar ═══════════════════════════
 *
 * {@see auditar()} calcula el veredicto SIN escribir nada. Es el paso previo obligatorio:
 * permite ver sobre los datos reales cuántos vínculos saldrían únicos, cuántos ambiguos y
 * por qué, antes de dejar que el sistema los aplique solo. {@see aplicar()} solo escribe
 * lo que la auditoría ya dijo, y deja constancia de quién y cuándo.
 */
class VinculadorAlbaranes
{
    /**
     * Días de margen alrededor de la emisión del documento dentro de los que un albarán
     * es PLAUSIBLE. Fuera de eso no se descarta el candidato: se marca como contradicción
     * y va a revisión, porque un albarán de otro trimestre para la misma OC es
     * exactamente el caso que hay que mirar con ojos humanos.
     */
    private const DIAS_PLAUSIBLES = 120;

    /**
     * Veredicto para un documento, SIN escribir nada.
     *
     * @return array{
     *     estado: EstadoVinculacionAlbaran,
     *     albaran_id: ?int,
     *     motivo: ?string,
     *     candidatos: array<int, array<string, mixed>>
     * }
     */
    public function auditar(CobroDocumento $documento): array
    {
        if ($documento->estaInvalidado()) {
            return [
                'estado' => EstadoVinculacionAlbaran::SinAlbaran,
                'albaran_id' => null,
                'motivo' => 'El CCF fue invalidado en Hacienda; no se le vincula albarán.',
                'candidatos' => [],
            ];
        }
        // Refacturado: su albarán ya pasó al CCF nuevo ({@see Refacturacion::completar()}). Su
        // renglón del PPQ viejo todavía apunta al AC01, pero ya no le corresponde.
        if (($nuevo = app(Refacturacion::class)->refacturadoEn($documento->dte_id)) !== null) {
            return [
                'estado' => EstadoVinculacionAlbaran::SinAlbaran,
                'albaran_id' => null,
                'motivo' => 'Se refacturó en el '.$nuevo.': su albarán pasó a ese CCF.',
                'candidatos' => [],
            ];
        }

        // 1 · Vínculo EXPLÍCITO: el albarán ya dice a qué DTE pertenece.
        $explicitos = $documento->dte_id === null
            ? collect()
            : PpqAlbaran::where('dte_id', $documento->dte_id)
                ->where(fn ($q) => $q->whereNull('tipo_codigo')->orWhere('tipo_codigo', '!=', 'AC04'))->get();

        if ($explicitos->count() === 1) {
            // El vínculo explícito manda, pero no tapa en silencio un item PPQ histórico
            // que apunta con la misma identidad a OTRA entrega: eso se mira a mano.
            $historico = $this->evidenciaPpq($documento);
            // Contradicción positiva del historial (dos albaranes, identidad mezclada, OC
            // distinta, albarán reclamado por otro documento): tampoco se tapa.
            if (isset($historico['revisar'])) {
                // Acotado a la columna (VARCHAR 255): el comienzo ya dice que hay que revisar,
                // y el detalle completo queda en los candidatos.
                return $this->revisar(
                    Str::limit('El albarán apunta explícitamente a este documento, pero el historial PPQ se contradice: '
                        .$historico['revisar'], 250),
                    collect([$explicitos->first()])->concat($historico['candidatos'])->unique('id')->values(),
                );
            }
            if (isset($historico['albaran']) && $historico['albaran']->id !== $explicitos->first()->id) {
                return $this->revisar(
                    'El albarán apunta explícitamente a este documento, pero el lote '
                        .$historico['lotes'].' guardó otro albarán para el mismo CCF.',
                    collect([$explicitos->first(), $historico['albaran']]),
                );
            }

            return $this->veredictoUnico($documento, $explicitos->first(), 'vínculo explícito del albarán al documento');
        }

        if ($explicitos->count() > 1) {
            return $this->revisar(
                'Hay '.$explicitos->count().' albaranes apuntando al mismo documento. '
                    .'Dos entregas no pueden ser la misma factura: hay que decidir cuál.',
                $explicitos,
            );
        }

        // 1b · ALBARÁN GUARDADO en un item PPQ del circuito anterior para ESTE CCF. No es
        // una elección humana probada —el item pudo recibirlo prellenado— ni prueba de
        // presentación o pago: es un candidato con identidad, que pasa por las MISMAS
        // contradicciones y la misma regla de CCF que comparten OC que el de la OC.
        $historico = $this->evidenciaPpq($documento);
        if (isset($historico['revisar'])) {
            return $this->revisar($historico['revisar'], $historico['candidatos']);
        }
        if (isset($historico['albaran'])) {
            return $this->veredictoUnico($documento, $historico['albaran'], 'albarán guardado en el lote '.$historico['lotes']);
        }

        // 2 · ORDEN DE COMPRA sobre albaranes de ENTREGA.
        $oc = OrdenCompra::normalizar($documento->dte?->numero_orden_compra);

        if ($oc === '') {
            return [
                'estado' => EstadoVinculacionAlbaran::SinAlbaran,
                'albaran_id' => null,
                'motivo' => 'El documento no tiene orden de compra registrada, que es la llave con la que '
                    .'Calleja relaciona la entrega con la factura.',
                'candidatos' => [],
            ];
        }

        $candidatos = PpqAlbaran::query()
            ->deEntrega()
            ->whereRaw("REPLACE(REPLACE(numero_orden_compra, '-', ''), ' ', '') = ?", [$oc])
            ->get();

        if ($candidatos->isEmpty()) {
            // Una OC mal tecleada en el CCF dejaba el documento «sin albarán» en silencio
            // aunque la entrega hubiera llegado. Si hay un albarán LIBRE de la misma sala con
            // la OC casi igual, se pide revisión con su nombre; nunca se vincula solo.
            $casiIguales = $this->conOrdenCasiIgual($documento, $oc);
            if ($casiIguales->count() === 1) {
                $albaran = $casiIguales->first();

                return $this->revisar(
                    "El albarán {$albaran->numero_albaran} trae la orden ".OrdenCompra::normalizar($albaran->numero_orden_compra)
                        .", casi igual a la del CCF ({$oc}): revisá y enlazalo.",
                    $casiIguales,
                );
            }
            if ($casiIguales->count() > 1) {
                return $this->revisar(
                    'Hay '.$casiIguales->count().' albaranes de entrega libres de la misma sala con la orden casi igual '
                        ."a la del CCF ({$oc}): ".$casiIguales->pluck('numero_albaran')->implode(', ').'. Revisá cuál es y enlazalo.',
                    $casiIguales,
                );
            }

            return [
                'estado' => EstadoVinculacionAlbaran::SinAlbaran,
                'albaran_id' => null,
                'motivo' => "No hay ningún albarán de entrega registrado con la orden de compra {$oc}.",
                'candidatos' => [],
            ];
        }

        // Un albarán ya tomado por OTRO documento no es candidato: sería cobrar la misma
        // entrega dos veces. Se informa en vez de ignorarlo en silencio.
        $tomados = CobroDocumento::query()
            ->whereIn('ppq_albaran_id', $candidatos->pluck('id'))
            ->where('id', '!=', $documento->id)
            ->pluck('numero_control', 'ppq_albaran_id');

        $libres = $candidatos->reject(fn (PpqAlbaran $a) => $tomados->has($a->id));

        if ($libres->isEmpty()) {
            return $this->revisar(
                "Los albaranes de la orden {$oc} ya están vinculados a otros documentos ("
                    .$tomados->values()->implode(', ').').',
                $candidatos,
                $tomados,
            );
        }

        if ($libres->count() > 1) {
            return $this->revisar(
                'La orden de compra '.$oc.' tiene '.$libres->count().' albaranes de entrega sin vincular. '
                    .'La OC sola no dice cuál es: hay que elegirlo.',
                $libres,
                $tomados,
            );
        }

        return $this->veredictoUnico($documento, $libres->first(), "orden de compra {$oc}, albarán de entrega único");
    }

    /**
     * Albaranes de ENTREGA libres —sin otro documento ni otro DTE que los reclame, y no de
     * otro cliente— de la MISMA sala que el CCF, cuya OC es casi igual a la suya
     * ({@see OrdenCompra::casiIgual()}) y no es la de otro CCF vigente: ese albarán es del
     * otro, aunque las órdenes se parezcan. La sala del CCF es la de su sucursal o, si no la
     * tiene, la que trae su OC. Sin sala no se busca: sin ella «casi igual» es cualquiera.
     *
     * @return Collection<int, PpqAlbaran>
     */
    private function conOrdenCasiIgual(CobroDocumento $documento, string $oc): Collection
    {
        $sala = Sala::normalizar($documento->dte?->clienteSucursal?->codigo) ?? OrdenCompra::salaDesde($oc);
        if ($sala === null) {
            return collect();
        }

        return PpqAlbaran::query()
            ->deEntrega()
            ->whereNotIn('id', CobroDocumento::whereNotNull('ppq_albaran_id')->whereKeyNot($documento->id)->select('ppq_albaran_id'))
            ->where(fn ($q) => $q->whereNull('dte_id')->orWhere('dte_id', $documento->dte_id ?? 0))
            ->where(fn ($q) => $q->whereNull('cliente_sucursal_id')
                ->orWhereHas('clienteSucursal', fn ($s) => $s->where('cliente_id', $documento->cliente_id)))
            // La sala puede venir en su columna o solo en el número (AC01/0918/00/9633).
            ->where(fn ($q) => $q->whereIn('sala_codigo', array_unique([$sala, ltrim($sala, '0')]))
                ->orWhereNull('sala_codigo')->orWhere('sala_codigo', ''))
            ->whereRaw("LENGTH(REPLACE(REPLACE(numero_orden_compra, '-', ''), ' ', '')) = ?", [strlen($oc)])
            ->orderBy('id')
            ->get()
            ->filter(fn (PpqAlbaran $a) => Sala::normalizar($a->sala_codigo ?: Albaran::salaDesdeNumero($a->numero_albaran)) === $sala
                && OrdenCompra::casiIgual($oc, $a->numero_orden_compra)
                && ! $this->otrosCcfConLaOrden($documento, OrdenCompra::normalizar($a->numero_orden_compra))->exists())
            ->values();
    }

    /**
     * Los OTROS CCF vigentes con esta orden de compra. No cuenta el invalidado, ni el
     * refacturado: su venta la factura ahora el CCF nuevo.
     *
     * @return Builder<CobroDocumento>
     */
    private function otrosCcfConLaOrden(CobroDocumento $documento, string $oc): Builder
    {
        return CobroDocumento::where('tipo_dte', '03')
            ->where('id', '!=', $documento->id)
            ->whereHas('dte', fn ($q) => $q->whereRaw("REPLACE(REPLACE(numero_orden_compra, '-', ''), ' ', '') = ?", [$oc])
                ->where('estado', '!=', EstadoDte::Invalidado->value))
            ->whereNotIn('dte_id', app(Refacturacion::class)->ccfRefacturados());
    }

    /**
     * Lo que los items PPQ del circuito anterior dicen del albarán de ESTE CCF.
     *
     * Devuelve:
     *   · null — no hay evidencia utilizable: se sigue con la lógica de siempre;
     *   · ['albaran' => …, 'lotes' => …] — un único albarán de ENTREGA, sin contradicción
     *     de identidad ni de OC y sin otro documento que lo reclame (las contradicciones de
     *     importe, sala, cliente y período las aplica después {@see veredictoUnico()});
     *   · ['revisar' => motivo, 'candidatos' => …] — la evidencia existe pero se contradice.
     *
     * Solo para CCF locales con DTE y OC. La identidad es la de {@see IdentidadPpq}: el
     * `dte_id` del item o, en los snapshots de Gmail, el número de control COMPLETO
     * normalizado. Nunca el correlativo, el importe, la fecha ni la sala.
     *
     * @return array{albaran?: PpqAlbaran, lotes?: string, revisar?: string, candidatos?: Collection<int, PpqAlbaran>}|null
     */
    private function evidenciaPpq(CobroDocumento $documento): ?array
    {
        $dte = $documento->dte_id === null ? null : $documento->dte;

        if ($dte === null || $documento->tipo_dte !== '03' || $dte->tipo_dte?->value !== '03') {
            return null;
        }

        $oc = OrdenCompra::normalizar($dte->numero_orden_compra);
        $clave = IdentidadPpq::normalizar($dte->numero_control);

        // Seguimiento y DTE tienen que ser el mismo documento; si no, no hay identidad.
        if ($oc === '' || $clave === null || (IdentidadPpq::normalizar($documento->numero_control) !== $clave || $documento->ejercicio_control !== EjercicioControl::de($dte->fecha_emision))) {
            return null;
        }

        $items = PpqItem::query()->where('ejercicio_control', $documento->ejercicio_control)
            ->where(fn ($q) => $q->where('dte_id', $dte->id)
                ->orWhere(IdentidadPpq::columnaNormalizada(), $clave))
            ->with('lote:id,referencia')
            ->orderBy('id')
            ->get();

        // SEGUNDA IDENTIDAD. El mismo número de control puede existir en dos ambientes
        // ({@see IdentidadPpq}), así que en un snapshot sin `dte_id` el número solo no
        // acredita este DTE: hace falta el código de generación o el sello, iguales. Se
        // comparan tal cual, en mayúsculas y sin espacios alrededor; nada más laxo.
        $comparable = fn ($v): ?string => filled($v) ? strtoupper(trim((string) $v)) : null;
        $codigoDte = $comparable($dte->codigo_generacion);
        $selloDte = $comparable($dte->sello_recepcion);
        $contradice = fn ($delItem, ?string $delDte): bool => $comparable($delItem) !== null && $delDte !== null
            && $comparable($delItem) !== $delDte;
        $confirma = fn ($delItem, ?string $delDte): bool => $comparable($delItem) !== null && $comparable($delItem) === $delDte;

        // Un item que se dice el mismo documento por una llave y otro por otra no es
        // evidencia de nada: se muestra, no se usa. Vale también para los items con
        // `dte_id` exacto: un código o sello poblado que no es el del DTE los contradice.
        $contradictorios = $items->filter(fn (PpqItem $i) => ($i->dte_id !== null && (int) $i->dte_id !== (int) $dte->id)
            || (filled($i->numero_control) && IdentidadPpq::normalizar($i->numero_control) !== $clave)
            || (filled($i->tipo_dte) && $i->tipo_dte !== '03')
            || $contradice($i->codigo_generacion, $codigoDte)
            || $contradice($i->sello_recepcion, $selloDte));
        if ($contradictorios->isNotEmpty()) {
            return [
                'revisar' => 'Un item PPQ del circuito anterior mezcla la identidad de este CCF con la de otro documento '
                    .'(dte, número, código de generación o sello distintos); no se usa su albarán sin revisarlo.',
                'candidatos' => PpqAlbaran::whereIn('id', $contradictorios->pluck('ppq_albaran_id')->filter()->unique())->get(),
            ];
        }

        $conAlbaran = $items->filter(fn (PpqItem $i) => $i->tieneAlbaran());
        if ($conAlbaran->isEmpty()) {
            return null;
        }

        $ids = $conAlbaran->pluck('ppq_albaran_id')->unique()->values();
        if ($ids->count() > 1) {
            return [
                'revisar' => 'Los lotes PPQ del circuito anterior guardaron '.$ids->count().' albaranes distintos para este CCF.',
                'candidatos' => PpqAlbaran::whereIn('id', $ids)->get(),
            ];
        }

        // Borrado (dado de baja) o de un tipo que no prueba entrega: no es evidencia.
        $albaran = PpqAlbaran::find($ids->first());
        if ($albaran === null || ! $albaran->esDeEntrega()) {
            return null;
        }

        // OC presente y distinta en el item o en el albarán: contradicción positiva.
        $ocDistinta = $conAlbaran->contains(fn (PpqItem $i) => ($o = OrdenCompra::normalizar($i->numero_orden_compra)) !== '' && $o !== $oc);
        if ($ocDistinta || OrdenCompra::normalizar($albaran->numero_orden_compra) !== $oc) {
            return [
                'revisar' => "El lote PPQ guardó el albarán {$albaran->numero_albaran}, pero su orden de compra no es la "
                    ."del documento ({$oc}).",
                'candidatos' => collect([$albaran]),
            ];
        }

        // Solo acreditan los items de tipo 03, con OC PROPIA igual a la del DTE y con identidad
        // completa: `dte_id` exacto, o snapshot con código de generación o sello iguales.
        // Sin eso no es evidencia automática: se sigue con la lógica de la OC.
        // Un item SIN tipo no dice que sea un CCF: tampoco acredita.
        $usables = $conAlbaran->filter(fn (PpqItem $i) => $i->tipo_dte === '03'
            && OrdenCompra::normalizar($i->numero_orden_compra) === $oc
            && ((int) $i->dte_id === (int) $dte->id
                || $confirma($i->codigo_generacion, $codigoDte)
                || $confirma($i->sello_recepcion, $selloDte)));
        if ($usables->isEmpty()) {
            return null;
        }

        $ajenos = PpqItem::where('ppq_albaran_id', $albaran->id)
            ->whereNotIn('id', $items->pluck('id'))
            ->orderBy('id')
            ->pluck('numero_control');
        if ($ajenos->isNotEmpty()) {
            // Dos números como muestra y el total: el motivo tiene que caber en 255.
            $muestra = $ajenos->filter()->unique()->values();
            $lista = $muestra->take(2)->implode(', ').($muestra->count() > 2 ? ' y '.($muestra->count() - 2).' más' : '');

            return [
                'revisar' => "El albarán {$albaran->numero_albaran} guardado en PPQ también figura en items de otros documentos ("
                    .$lista.').',
                'candidatos' => collect([$albaran]),
            ];
        }

        return [
            'albaran' => $albaran,
            'lotes' => $this->referenciaLotes($usables),
        ];
    }

    /**
     * Procedencia BREVE para el motivo: los dos primeros lotes (por orden de item), cada
     * uno con su nombre acortado ({@see PpqLote::nombrePpq()}, sin repetir «PPQ») y su id, y
     * cuántos más hay. `vinculacion_motivo` es VARCHAR(255) y aplicar() lo persiste; el id
     * deja rastrear el lote aunque la referencia se recorte. Ej.: «PPQ-JUNIO (#12), PPQ Julio
     * (#15) y 3 más».
     *
     * @param  Collection<int, PpqItem>  $items
     */
    private function referenciaLotes(Collection $items): string
    {
        $lotes = $items
            ->map(fn (PpqItem $i) => ['id' => (int) $i->ppq_lote_id, 'ref' => $i->lote instanceof PpqLote && filled($i->lote->referencia) ? $i->lote->nombrePpq() : null])
            ->unique('id')
            ->values();

        $texto = $lotes->take(2)
            ->map(fn (array $l) => $l['ref'] !== null ? Str::limit($l['ref'], 44).' (#'.$l['id'].')' : 'PPQ #'.$l['id'])
            ->implode(', ');

        return $lotes->count() > 2 ? $texto.' y '.($lotes->count() - 2).' más' : $texto;
    }

    /**
     * Comprueba el candidato único contra lo que podría CONTRADECIRLO. Si algo no cuadra,
     * el resultado es «revisar» con el motivo; nunca un vínculo silencioso.
     *
     * @return array{estado: EstadoVinculacionAlbaran, albaran_id: ?int, motivo: ?string, candidatos: array<int, array<string, mixed>>}
     */
    private function veredictoUnico(CobroDocumento $documento, PpqAlbaran $albaran, string $porque): array
    {
        $contradicciones = $this->contradicciones($documento, $albaran);
        $ocupado = CobroDocumento::where('ppq_albaran_id', $albaran->id)->where('id', '!=', $documento->id)->first();
        if ($ocupado !== null) {
            $contradicciones[] = 'el albarán ya está vinculado a '.$ocupado->numero_control;
        }

        // La unicidad se comprueba contra TODOS los CCF vigentes, no solo los 500 visibles ni
        // los aún no vinculados. El importe no decide cuál de dos facturas es la buena.
        $oc = OrdenCompra::normalizar($albaran->numero_orden_compra);
        if ($oc !== '') {
            $competidores = $this->otrosCcfConLaOrden($documento, $oc)->pluck('numero_control');
            if ($competidores->isNotEmpty()) {
                $contradicciones[] = 'otros CCF comparten la orden de compra: '.$competidores->implode(', ');
            }
        }

        if ($contradicciones !== []) {
            return $this->revisar(
                'Coincide por '.$porque.', pero algo no cuadra: '.implode('; ', $contradicciones).'.',
                collect([$albaran]),
            );
        }

        return [
            'estado' => EstadoVinculacionAlbaran::Vinculado,
            'albaran_id' => $albaran->id,
            'motivo' => 'Coincidencia única por '.$porque.'.',
            'candidatos' => [$this->resumen($albaran)],
        ];
    }

    /**
     * Lo que descartaría un candidato que por lo demás parecía el correcto.
     *
     * Ninguna de estas comprobaciones crea un vínculo: solo pueden impedirlo. Un dato que
     * no alcanza para afirmar sí alcanza para dudar, y dudar es barato.
     *
     * @return array<int, string>
     */
    public function contradicciones(CobroDocumento $documento, PpqAlbaran $albaran): array
    {
        $problemas = [];

        if ($albaran->dte_id !== null && $albaran->dte_id !== $documento->dte_id) {
            $problemas[] = 'el albarán apunta explícitamente a otro DTE';
        }
        $devoluciones = app(DevolucionesAlbaran::class);
        $notas = $devoluciones->analizar($documento, $albaran)['notas'];
        $diferencia = $devoluciones->diferencia($documento, $albaran, $notas);
        if ($diferencia === null) {
            $problemas[] = 'falta un importe para comprobar el documento y el albarán';
        } elseif ($notas->isEmpty() ? Dinero::comparar($diferencia, '0') !== 0
            : (Dinero::comparar($diferencia, '-0.01') < 0 || Dinero::comparar($diferencia, '0.01') > 0)) {
            $problemas[] = $notas->isEmpty()
                ? 'el importe del CCF ('.$documento->monto.') difiere del albarán ('.$albaran->monto_albaran.') menos sus devoluciones; diferencia restante: '.$diferencia.'; revisar la evidencia, no deducir una NC de la resta'
                : 'el importe del albarán ('.$albaran->monto_albaran.') difiere de lo esperado tras las devoluciones; diferencia contra lo esperado: '.$diferencia.'; revisar la evidencia';
        }

        // SALA: la de la OC del documento contra la de la OC del albarán y la del número.
        $salaDocumento = OrdenCompra::salaDesde($documento->dte?->numero_orden_compra);
        $salaAlbaran = $albaran->sala_codigo ?: Albaran::salaDesdeNumero($albaran->numero_albaran);

        if (filled($salaDocumento) && filled($salaAlbaran) && $salaDocumento !== $salaAlbaran) {
            $problemas[] = "el documento es de la sala {$salaDocumento} y el albarán de la {$salaAlbaran}";
        }

        // PROVEEDOR/CLIENTE: la sucursal del albarán tiene que ser de este cliente.
        if ($albaran->cliente_sucursal_id !== null) {
            $albaran->loadMissing('clienteSucursal:id,cliente_id,nombre');
            $deOtroCliente = $albaran->clienteSucursal !== null
                && $albaran->clienteSucursal->cliente_id !== $documento->cliente_id;

            if ($deOtroCliente) {
                $problemas[] = 'el albarán pertenece a una sucursal de otro cliente';
            }
        }

        // PERÍODO: no identifica, pero un albarán de otro trimestre para la misma OC no se
        // vincula solo.
        if ($documento->fecha_emision !== null && $albaran->fecha_albaran !== null) {
            $dias = abs($albaran->fecha_albaran->diffInDays($documento->fecha_emision));

            if ($dias > self::DIAS_PLAUSIBLES) {
                $problemas[] = 'el albarán es de '.$albaran->fecha_albaran->format('d/m/Y')
                    .' y el documento de '.$documento->fecha_emision->format('d/m/Y')
                    .' ('.(int) $dias.' días de diferencia)';
            }
        }

        // TIPO: solo el albarán de ENTREGA respalda una factura. Uno de crédito (avería,
        // devolución) pertenece al circuito de notas de crédito, que es otro.
        if (! $albaran->esDeEntrega()) {
            $problemas[] = 'el albarán es de tipo '.($albaran->tipo_codigo ?: 'desconocido')
                .', que no prueba una entrega';
        }

        return $problemas;
    }

    /**
     * @param  Collection<int, PpqAlbaran>  $candidatos
     * @param  Collection<int, string>|null  $tomados
     * @return array{estado: EstadoVinculacionAlbaran, albaran_id: ?int, motivo: ?string, candidatos: array<int, array<string, mixed>>}
     */
    private function revisar(string $motivo, Collection $candidatos, ?Collection $tomados = null): array
    {
        return [
            'estado' => EstadoVinculacionAlbaran::Revisar,
            'albaran_id' => null,
            'motivo' => $motivo,
            'candidatos' => $candidatos
                ->map(fn (PpqAlbaran $a) => $this->resumen($a) + ['tomado_por' => $tomados?->get($a->id)])
                ->values()
                ->all(),
        ];
    }

    /**
     * Lo mínimo de un albarán para poder elegirlo desde la pantalla sin abrir otra.
     *
     * @return array<string, mixed>
     */
    private function resumen(PpqAlbaran $albaran): array
    {
        return [
            'id' => $albaran->id,
            'numero' => $albaran->numero_albaran,
            'tipo' => $albaran->tipo_codigo,
            'sala' => $albaran->sala_codigo,
            'fecha' => $albaran->fecha_albaran?->format('d/m/Y'),
            'monto' => $albaran->monto_albaran === null ? null : (string) $albaran->monto_albaran,
            'orden_compra' => $albaran->numero_orden_compra,
        ];
    }

    /**
     * Mismos candidatos aunque las claves vengan en otro orden.
     *
     * Una columna JSON de MySQL guarda las claves reordenadas (por largo y luego
     * alfabéticamente), así que lo leído de `vinculacion_candidatos` nunca es `===` al
     * arreglo recién calculado aunque diga exactamente lo mismo. SQLite guarda el texto
     * tal cual y por eso no se notaba en la suite.
     */
    private function mismosCandidatos(?array $guardados, ?array $nuevos): bool
    {
        $normalizar = function (mixed $valor) use (&$normalizar): mixed {
            if (! is_array($valor)) {
                return $valor;
            }

            $valor = array_map($normalizar, $valor);
            if (! array_is_list($valor)) {
                ksort($valor);
            }

            return $valor;
        };

        return $normalizar($guardados) === $normalizar($nuevos);
    }

    /**
     * Aplica el veredicto al documento y deja constancia. Devuelve el estado resultante.
     *
     * Escribir el motivo y los candidatos SIEMPRE —también cuando el vínculo sale limpio—
     * es lo que permite auditar después por qué se decidió así, sin tener que recalcularlo
     * con datos que para entonces ya cambiaron.
     *
     * `$soloSiCambia` es para la corrida AUTOMÁTICA: un documento que sigue «revisar» o
     * «sin albarán» entra de nuevo en cada pasada porque `ppq_albaran_id` sigue null, y sin
     * este resguardo reescribiría `vinculado_en` con el mismo veredicto cada hora. Compara
     * también los candidatos: dos albaranes distintos pueden producir el mismo motivo
     * «hay 2 candidatos», y la cola de revisión debe mostrar los actuales. El botón manual no lo usa: una persona que pide
     * revisar espera que quede constancia de cuándo lo hizo, aunque el resultado sea igual.
     */
    public function aplicar(CobroDocumento $documento, ?User $usuario = null, bool $soloSiCambia = false): EstadoVinculacionAlbaran
    {
        return DB::transaction(function () use ($documento, $usuario, $soloSiCambia) {
            $documento = CobroDocumento::lockForUpdate()->findOrFail($documento->id);
            $veredicto = $this->auditar($documento);
            if ($veredicto['albaran_id'] !== null) {
                $albaran = PpqAlbaran::lockForUpdate()->findOrFail($veredicto['albaran_id']);
                // Lectura actual bajo el bloqueo del albarán: dos solicitudes simultáneas
                // no pueden apropiarse de la misma entrega.
                $ocupado = CobroDocumento::where('ppq_albaran_id', $albaran->id)
                    ->where('id', '!=', $documento->id)->lockForUpdate()->first();
                if ($ocupado !== null) {
                    $veredicto = $this->revisar('El albarán ya fue vinculado a '.$ocupado->numero_control.'.', collect([$albaran]));
                } else {
                    app(DevolucionesAlbaran::class)->analizar($documento, $albaran, bloquear: true);
                    $bajoBloqueo = $this->veredictoUnico($documento, $albaran, 'identidad comprobada bajo bloqueo del albarán');
                    // Si la comprobación bajo bloqueo confirma EXACTAMENTE el mismo vínculo,
                    // se guarda el porqué de la auditoría (vínculo explícito, OC o lote PPQ),
                    // que es la evidencia; si da otra cosa, gana la comprobación nueva.
                    $confirma = $bajoBloqueo['estado'] === EstadoVinculacionAlbaran::Vinculado
                        && $bajoBloqueo['albaran_id'] === $veredicto['albaran_id'];
                    $veredicto = $confirma ? $veredicto : $bajoBloqueo;
                }
            }

            if ($veredicto['estado'] === EstadoVinculacionAlbaran::Vinculado) {
                app(DevolucionesAlbaran::class)->vincular($documento, $albaran);
            }

            // La columna es VARCHAR(255) y el motivo puede listar muchos CCF de la misma OC.
            // Se recorta SOLO al guardar (auditar() lo sigue dando entero); el comienzo
            // conserva la categoría y los candidatos se guardan completos.
            $motivoGuardado = CobroDocumento::recortarTextos([
                'vinculacion_motivo' => $veredicto['motivo'],
            ])['vinculacion_motivo'];

            if ($soloSiCambia
                && $documento->vinculacion_estado === $veredicto['estado']
                && $documento->ppq_albaran_id === $veredicto['albaran_id']
                && $documento->vinculacion_motivo === $motivoGuardado
                && $this->mismosCandidatos($documento->vinculacion_candidatos, $veredicto['candidatos'] ?: null)) {
                return $veredicto['estado'];
            }

            $documento->forceFill([
                'ppq_albaran_id' => $veredicto['albaran_id'],
                'vinculacion_estado' => $veredicto['estado']->value,
                'vinculacion_motivo' => $motivoGuardado,
                'vinculacion_candidatos' => $veredicto['candidatos'] ?: null,
                'vinculado_en' => now(),
                'vinculado_por' => $usuario?->id,
            ])->save();

            return $veredicto['estado'];
        }, 3);
    }

    /**
     * Vínculo elegido A MANO, saltándose la ambigüedad. Es la salida de «Revisar
     * vinculación»: una persona mira los candidatos y decide.
     *
     * Queda registrado quién y cuándo, y el motivo dice explícitamente que fue una
     * decisión humana: que un vínculo sea manual no lo hace menos válido, pero sí
     * distinto de uno que el sistema pudo afirmar solo.
     */
    public function vincularAMano(CobroDocumento $documento, PpqAlbaran $albaran, User $usuario, ?string $nota = null): void
    {
        DB::transaction(function () use ($documento, $albaran, $usuario, $nota) {
            $documento = CobroDocumento::lockForUpdate()->findOrFail($documento->id);
            if ($documento->estaInvalidado()) {
                throw ValidationException::withMessages(['ppq_albaran_id' => 'El CCF fue invalidado en Hacienda: vincule el albarán al CCF que lo reemplazó.']);
            }
            if (($nuevo = app(Refacturacion::class)->refacturadoEn($documento->dte_id)) !== null) {
                throw ValidationException::withMessages(['ppq_albaran_id' => 'El CCF se refacturó en el '.$nuevo.': vinculá el albarán al '.$nuevo.'.']);
            }
            if (trim((string) $nota) === '') {
                throw ValidationException::withMessages(['nota' => 'Indique la evidencia que respalda esta vinculación.']);
            }
            // MOVER el albarán de un CCF ya presentado o cobrado cambiaría el respaldo de algo
            // que el cliente ya recibió: eso no se hace desde un clic.
            $anterior = $documento->ppq_albaran_id === null ? null : PpqAlbaran::find($documento->ppq_albaran_id);
            if ($anterior !== null && $anterior->id !== $albaran->id && ! $this->albaranMovible($documento)) {
                throw ValidationException::withMessages(['ppq_albaran_id' => 'El CCF ya está en una solicitud o tiene pagos: su albarán no se cambia desde aquí.']);
            }
            $albaran = PpqAlbaran::lockForUpdate()->findOrFail($albaran->id);
            $ocupado = CobroDocumento::where('ppq_albaran_id', $albaran->id)->where('id', '!=', $documento->id)->lockForUpdate()->exists();
            if ($ocupado || ! $albaran->esDeEntrega()
                || ($albaran->dte_id !== null && $albaran->dte_id !== $documento->dte_id)
                || ($albaran->clienteSucursal !== null && $albaran->clienteSucursal->cliente_id !== $documento->cliente_id)) {
                throw ValidationException::withMessages(['ppq_albaran_id' => 'El albarán está ocupado, pertenece a otro documento/cliente o no es de entrega. Revise su origen antes de vincular.']);
            }
            $contradicciones = $this->contradicciones($documento, $albaran);
            app(DevolucionesAlbaran::class)->vincular($documento, $albaran);

            $motivo = 'Vinculado a mano por '.$usuario->name
                .($contradicciones === [] ? '.' : ', pese a: '.implode('; ', $contradicciones).'.')
                .($nota ? ' Nota: '.$nota : '');

            $documento->forceFill([
                'ppq_albaran_id' => $albaran->id,
                'vinculacion_estado' => EstadoVinculacionAlbaran::Vinculado->value,
                'vinculacion_motivo' => $motivo,
                'vinculacion_candidatos' => [$this->resumen($albaran)],
                'vinculado_en' => now(),
                'vinculado_por' => $usuario->id,
            ])->save();

            $salaAntes = $anterior === null ? null : ($anterior->sala_codigo ?: Albaran::salaDesdeNumero($anterior->numero_albaran));
            $salaDespues = $albaran->sala_codigo ?: Albaran::salaDesdeNumero($albaran->numero_albaran);

            $documento->eventos()->create([
                'tipo' => TipoEventoCobro::Vinculacion->value,
                'origen' => 'manual',
                'fecha' => today()->toDateString(),
                'detalle' => 'Albarán '.($anterior?->numero_albaran ?? 'ninguno').' → '.$albaran->numero_albaran
                    .' (sala '.($salaAntes ?? '—').' → '.($salaDespues ?? '—').'). '.$nota,
                'user_id' => $usuario->id,
                'datos' => [
                    'albaran_anterior_id' => $anterior?->id,
                    'albaran_anterior' => $anterior?->numero_albaran,
                    'albaran_id' => $albaran->id,
                    'albaran' => $albaran->numero_albaran,
                    'sala_anterior' => $salaAntes,
                    'sala_nueva' => $salaDespues,
                    'contradicciones' => $contradicciones,
                ],
            ]);

            activity('cobros_vinculacion')
                ->performedOn($documento)
                ->causedBy($usuario)
                ->withProperties([
                    'albaran_id' => $albaran->id,
                    'albaran_numero' => $albaran->numero_albaran,
                    'antes' => ['albaran_id' => $anterior?->id, 'albaran_numero' => $anterior?->numero_albaran, 'sala' => $salaAntes],
                    'despues' => ['albaran_id' => $albaran->id, 'albaran_numero' => $albaran->numero_albaran, 'sala' => $salaDespues],
                    'contradicciones' => $contradicciones,
                    'nota' => $nota,
                ])
                ->log('vinculó a mano el albarán del documento de cobro');
        }, 3);
    }

    /**
     * ¿Se le puede cambiar el albarán? Solo si el CCF no está en una solicitud ni tiene
     * pagos (ni siquiera en revisión): ahí el vínculo ya respalda algo presentado o cobrado.
     */
    public function albaranMovible(CobroDocumento $documento): bool
    {
        return $documento->presentacion_estado === EstadoPresentacionCobro::SinPresentar
            && $documento->pago_estado === EstadoPagoCobro::Pendiente
            && ! $documento->tienePagosEnRevision();
    }

    /** La entrega ya elegida se conserva cuando una AC04 llega en otra corrida. */
    public function actualizarDevoluciones(CobroDocumento $documento): void
    {
        DB::transaction(function () use ($documento) {
            $documento = CobroDocumento::lockForUpdate()->findOrFail($documento->id);
            if ($documento->tipo_dte !== '03' || $documento->estaInvalidado() || $documento->ppq_albaran_id === null) {
                return;
            }
            $entrega = PpqAlbaran::lockForUpdate()->find($documento->ppq_albaran_id);
            if ($entrega !== null && $entrega->esDeEntrega()
                && ($entrega->dte_id === null || $entrega->dte_id === $documento->dte_id)) {
                app(DevolucionesAlbaran::class)->vincular($documento, $entrega);
            }
        }, 3);
    }

    /**
     * Audita en bloque, sin escribir. Devuelve el recuento por estado y el detalle, que es
     * lo que se mira ANTES de dejar que la vinculación corra sola.
     *
     * @param  Collection<int, CobroDocumento>  $documentos
     * @return array{resumen: array<string, int>, detalle: array<int, array<string, mixed>>}
     */
    public function auditarLote(Collection $documentos): array
    {
        $resumen = ['vinculado' => 0, 'sin_albaran' => 0, 'revisar' => 0];
        $detalle = [];

        foreach ($documentos as $documento) {
            $veredicto = $this->auditar($documento);
            $resumen[$veredicto['estado']->value]++;
            $detalle[] = [
                'documento' => $documento,
                'estado' => $veredicto['estado'],
                'motivo' => $veredicto['motivo'],
                'candidatos' => $veredicto['candidatos'],
            ];
        }

        return ['resumen' => $resumen, 'detalle' => $detalle];
    }

    /** Fecha de referencia para los cálculos de plausibilidad. Aislada para las pruebas. */
    protected function hoy(): Carbon
    {
        return Carbon::today();
    }
}

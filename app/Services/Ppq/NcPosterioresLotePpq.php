<?php

namespace App\Services\Ppq;

use App\Enums\Cobros\TipoEventoCobro;
use App\Enums\EstadoDte;
use App\Enums\TipoDte;
use App\Models\Cliente;
use App\Models\Cobros\CobroDocumento;
use App\Models\Cobros\CobroEvento;
use App\Models\Dte;
use App\Models\NcExportacionItem;
use App\Models\PpqItem;
use App\Models\PpqLote;
use App\Models\User;
use App\Services\Cobros\CrearPpqDesdeSeguimiento;
use App\Services\Cobros\ElegibilidadPpqSeguimiento;
use App\Services\Cobros\NcDescontadaEnPagoNeto;
use App\Services\Dte\Refacturacion;
use App\Support\EjercicioControl;
use App\Support\IdentidadPpq;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Incorpora NC posteriores al armado, en su lote editable o en el próximo PPQ del cliente.
 * Ninguna que el cliente ya descontó ni con un pago en revisión ({@see sinPagoRegistrado()}).
 */
class NcPosterioresLotePpq
{
    /** {@see motivos()}: el cliente ya la descontó en un pago. */
    public const YA_DESCONTADA = 'ya la descontó Calleja en un pago: no se puede presentar otra vez.';

    /** {@see motivos()}: tiene un pago en revisión. */
    public const PAGO_EN_REVISION = 'tiene un pago en revisión: hay que decidir ese pago en Cobros primero.';

    /** NC aceptadas de los CCF de este lote que todavía no ocupan un PPQ vigente. */
    public function notas(PpqLote $lote): Collection
    {
        $ids = $lote->items()->where('tipo_dte', '03')->whereNotNull('dte_id')->pluck('dte_id');

        return $this->disponibles(Dte::sinNcProntoPago()->whereIn('dte_relacionado_id', $ids)->where('tipo_dte', '05')
            ->where('estado', EstadoDte::Aceptado->value)->whereNotNull('sello_recepcion')->orderBy('id')->get());
    }

    /**
     * NC del cliente emitidas DESPUÉS de que su CCF viajó en un lote ya presentado: van en el
     * próximo PPQ que se arme (decisión del usuario, 06/10/2026).
     *
     * Para no barrer historia vieja hacia un PPQ nuevo, la NC tiene que haberse aceptado
     * después de armado ese lote y no haber salido ya en un archivo de NC (nc_exportacion_items).
     *
     * @return Collection<int, Dte>
     */
    public function sueltasDelCliente(Cliente $cliente): Collection
    {
        // Las que el TXT devolvió (PendientesDelTxt): el lote del que salieron ya no las retiene.
        $devueltaDe = self::devueltasPorTxt($cliente->id);
        $devueltas = $this->disponibles(Dte::sinNcProntoPago()->where('cliente_id', $cliente->id)->where('tipo_dte', '05')
            ->whereKey(array_keys($devueltaDe))->where('estado', EstadoDte::Aceptado->value)->whereNotNull('sello_recepcion')->get(), $devueltaDe);
        $notas = $this->disponibles(Dte::sinNcProntoPago()->where('cliente_id', $cliente->id)->where('tipo_dte', '05')
            ->where('estado', EstadoDte::Aceptado->value)->whereNotNull('sello_recepcion')
            ->whereNotNull('dte_relacionado_id')
            ->whereNotIn('id', NcExportacionItem::query()->select('dte_id'))
            ->orderBy('id')->get());
        if ($notas->isEmpty()) {
            return $devueltas->sortBy('id')->values();
        }
        $ids = $notas->pluck('dte_relacionado_id')->unique();
        $lotes = PpqLote::whereHas('items', fn ($q) => $q->where('tipo_dte', '03')->whereIn('dte_id', $ids))
            ->with('items')->get();
        $presentados = collect();   // dte_id del CCF => cuándo se armó el primer lote presentado
        $armados = collect();
        foreach ($lotes as $lote) {
            $admite = $this->admite($lote);
            foreach ($lote->items->where('tipo_dte', '03')->pluck('dte_id')->filter() as $id) {
                if ($admite) {
                    $armados->put($id, true);
                } elseif (! $presentados->has($id) || $lote->created_at?->lt($presentados->get($id))) {
                    $presentados->put($id, $lote->created_at);
                }
            }
        }

        return $notas->filter(function (Dte $nc) use ($presentados, $armados) {
            if (! $presentados->has($nc->dte_relacionado_id) || $armados->has($nc->dte_relacionado_id)) {
                return false;
            }
            $armadoEn = $presentados->get($nc->dte_relacionado_id);
            $aceptadaEn = $nc->fecha_procesamiento_mh ?? $nc->created_at;

            return $armadoEn === null || ($aceptadaEn !== null && $aceptadaEn->gt($armadoEn));
        })->merge($devueltas)->unique('id')->sortBy('id')->values();
    }

    /**
     * NC que un TXT devolvió para el próximo PPQ (eventos `txt-…-nc-{id}` en su CCF), con los
     * lotes de los que salieron. Lo usan este servicio y el exportador del quedan.
     *
     * @return array<int, array<int, int>> id de la NC => ids de los lotes de los que se devolvió
     */
    public static function devueltasPorTxt(?int $clienteId = null): array
    {
        $devueltas = [];
        CobroEvento::where('tipo', TipoEventoCobro::Nota->value)->where('referencia_linea', 'like', 'txt-%-nc-%')
            ->when($clienteId !== null, fn ($q) => $q->whereHas('documento', fn ($d) => $d->where('cliente_id', $clienteId)))
            ->get(['datos'])
            ->each(function (CobroEvento $evento) use (&$devueltas) {
                $nc = (int) ($evento->datos['nc_dte_id'] ?? 0);
                if ($nc > 0) {
                    $devueltas[$nc][] = (int) ($evento->datos['ppq_lote_id'] ?? 0);
                }
            });

        return $devueltas;
    }

    /**
     * Las que pueden entrar: sin ocupar un lote vigente (por id o número normalizado, incluso en
     * items sin DTE vinculado) y sin pago registrado ({@see sinPagoRegistrado()}).
     *
     * Tampoco la que anula un CCF refacturado ({@see Refacturacion}), desde que se prepara y
     * aunque todavía no esté aceptada: el CCF viejo y su nota se cancelan entre sí y la venta va
     * en el CCF nuevo. Agregarla a mano sigue posible, por si el cliente la pide.
     *
     * @param  array<int, array<int, int>>  $devueltaDe  lotes que ya no retienen cada NC ({@see devueltasPorTxt()})
     */
    private function disponibles(Collection $notas, array $devueltaDe = []): Collection
    {
        if ($notas->isEmpty()) {
            return $notas;
        }
        $anuladoras = app(Refacturacion::class)->ncAnuladoras()->whereIn('subject_id', $notas->pluck('id')->all())
            ->pluck('subject_id')->map(fn ($id) => (int) $id)->flip();
        $notas = $notas->reject(fn (Dte $nc) => $anuladoras->has($nc->id))->values();
        if ($notas->isEmpty()) {
            return $notas;
        }
        $ocupados = PpqItem::whereHas('lote')->get(['ppq_lote_id', 'dte_id', 'numero_control', 'ejercicio_control']);
        $porDte = $ocupados->whereNotNull('dte_id')->groupBy('dte_id')->map(fn ($items) => $items->pluck('ppq_lote_id')->map(fn ($id) => (int) $id));
        $porControl = $ocupados->groupBy(fn ($item) => EjercicioControl::llave($item->numero_control, $item->ejercicio_control) ?? '')
            ->map(fn ($items) => $items->pluck('ppq_lote_id')->map(fn ($id) => (int) $id));

        return $this->sinPagoRegistrado($notas->reject(function ($nc) use ($porDte, $porControl, $devueltaDe) {
            $llave = EjercicioControl::llave($nc->numero_control, EjercicioControl::de($nc->fecha_emision));
            $lotes = $porDte->get($nc->id, collect())->merge($llave !== null ? $porControl->get($llave, collect()) : collect());

            return $lotes->diff($devueltaDe[$nc->id] ?? [])->isNotEmpty();
        })->values());
    }

    /**
     * Quita las NC que el cliente ya descontó o que tienen un pago en revisión
     * ({@see motivos()}): ninguna vuelve sola a un PPQ, ni al armarlo desde Cobros
     * ({@see CrearPpqDesdeSeguimiento}), ni suelta del cliente, ni al completar un lote.
     *
     * @param  Collection<int, Dte>  $notas
     * @return Collection<int, Dte>
     */
    public function sinPagoRegistrado(Collection $notas): Collection
    {
        if ($notas->isEmpty()) {
            return $notas;
        }
        $motivos = $this->motivos($notas);

        return $notas->reject(fn (Dte $nc) => isset($motivos[$nc->id]))->values();
    }

    /**
     * Por qué cada NC no puede ir en un PPQ, ni sola ni agregada a mano desde la búsqueda.
     * Presentarla otra vez la descontaría dos veces; el portal la rechaza porque ya está en
     * un quedan (Melqui, 14/12/2026).
     *
     * Ya descontada es: su documento en Cobros (por dte_id, o por número y ejercicio) tiene pago
     * registrado, con la misma regla de los CCF ({@see ElegibilidadPpqSeguimiento::pagoAdmitePpq()}),
     * o el TXT en formato neto la descontó en la línea de su CCF en un lote, aunque ese lote se
     * haya borrado después ({@see NcDescontadaEnPagoNeto}). Con un pago EN REVISIÓN tampoco va:
     * si ese pago resulta bueno, también estaría descontada. Sin documento en Cobros o con el
     * pago pendiente sigue entrando, como las que el TXT devolvió ({@see devueltasPorTxt()}).
     *
     * @param  Collection<int, Dte>  $notas
     * @return array<int, string> id de la NC => el porqué, para seguir a «Esa nota de crédito …»
     */
    public function motivos(Collection $notas): array
    {
        return $this->motivosPorIdentidad($notas->mapWithKeys(fn (Dte $nc) => [$nc->id => [
            'dte_id' => (int) $nc->id,
            'numero_control' => $nc->numero_control,
            'ejercicio' => EjercicioControl::de($nc->fecha_emision),
            'cliente_id' => (int) $nc->cliente_id,
        ]])->all());
    }

    /** {@see motivos()} de un solo documento; el que no es una NC no tiene. */
    public function motivo(Dte $dte): ?string
    {
        return $dte->getAttribute('tipo_dte') === TipoDte::NotaCredito ? ($this->motivos(collect([$dte]))[$dte->id] ?? null) : null;
    }

    /**
     * La misma regla para una NC que llega por correo, sin DTE (snapshot de Gmail): por su
     * número normalizado y ejercicio, y del cliente si se sabe. Si ese número es de una NC de
     * este sistema, cuenta también su pago neto en los lotes donde viajó.
     */
    public function motivoPorIdentidad(string $numeroControl, int $ejercicio, ?int $clienteId): ?string
    {
        return $this->motivosPorNumero([['numero_control' => $numeroControl, 'ejercicio' => $ejercicio, 'cliente_id' => $clienteId]])[0] ?? null;
    }

    /**
     * {@see motivoPorIdentidad()} de varias a la vez, como las fichas de Gmail de la búsqueda.
     *
     * @param  array<int|string, array{numero_control: string, ejercicio: int, cliente_id: ?int}>  $notas
     * @return array<int|string, string> misma clave => el porqué
     */
    public function motivosPorNumero(array $notas): array
    {
        $locales = IdentidadPpq::dtesLocales(array_map(fn (array $nc) => [$nc['numero_control'], $nc['ejercicio']], $notas));

        return $this->motivosPorIdentidad(array_map(function (array $nc) use ($locales) {
            $local = $locales[EjercicioControl::llave($nc['numero_control'], $nc['ejercicio'])] ?? null;

            return $nc + ['dte_id' => $local?->getAttribute('tipo_dte') === TipoDte::NotaCredito ? (int) $local->id : null];
        }, $notas));
    }

    /**
     * @param  array<int|string, array{dte_id: ?int, numero_control: ?string, ejercicio: ?int, cliente_id: ?int}>  $notas
     * @return array<int|string, string>
     */
    private function motivosPorIdentidad(array $notas): array
    {
        if ($notas === []) {
            return [];
        }
        $ids = array_values(array_filter(array_column($notas, 'dte_id')));
        $claves = IdentidadPpq::claves(array_column($notas, 'numero_control'));
        $elegibilidad = app(ElegibilidadPpqSeguimiento::class);
        $documentos = CobroDocumento::where('tipo_dte', '05')
            ->where(fn ($q) => $q->whereIn('dte_id', $ids)->orWhereIn('numero_control_norm', $claves))
            ->withExists(['eventos as pago_en_revision' => fn ($e) => $e->enRevision()])
            ->get();
        $pagadas = $documentos->reject(fn (CobroDocumento $doc) => $elegibilidad->pagoAdmitePpq($doc));
        $enRevision = $documentos->filter(fn (CobroDocumento $doc) => (bool) $doc->getAttribute('pago_en_revision'));
        // Los renglones de los lotes donde viajaron, también los borrados: ahí quedó el pago neto de
        // su CCF. Por dte_id o por número, que es como viaja la que entró por Gmail.
        $descontadas = $ids === [] ? [] : app(NcDescontadaEnPagoNeto::class)->enLotes(PpqItem::whereIn('ppq_lote_id',
            PpqItem::where('tipo_dte', '05')->where(fn ($q) => $q->whereIn('dte_id', $ids)
                ->orWhereIn(IdentidadPpq::columnaNormalizada(), $claves))->select('ppq_lote_id'))->get());

        $motivos = [];
        foreach ($notas as $clave => $nc) {
            $llave = EjercicioControl::llave($nc['numero_control'], $nc['ejercicio']);
            $suyo = fn (CobroDocumento $doc) => ($nc['dte_id'] !== null && (int) $doc->dte_id === $nc['dte_id'])
                || ($llave !== null && ($nc['cliente_id'] === null || (int) $doc->cliente_id === $nc['cliente_id'])
                    && EjercicioControl::llave($doc->numero_control_norm, $doc->getAttribute('ejercicio_control')) === $llave);
            if (($nc['dte_id'] !== null && isset($descontadas[$nc['dte_id']])) || $pagadas->contains($suyo)) {
                $motivos[$clave] = self::YA_DESCONTADA;
            } elseif ($enRevision->contains($suyo)) {
                $motivos[$clave] = self::PAGO_EN_REVISION;
            }
        }

        return $motivos;
    }

    /** Permite incorporar NC solamente antes de la presentación o el cobro del lote. */
    public function admite(PpqLote $lote): bool
    {
        if ($lote->trashed() || ! $lote->estado->esEditable()) {
            return false;
        }
        $lote->load('items');
        $real = app(EstadoRealLotePpq::class)->calcular(collect([$lote]))[$lote->id];

        return in_array($real['estado']['key'], ['armado', 'anterior'], true);
    }

    /** Agrega las NC pendientes bajo bloqueo del lote y devuelve cuántas incorporó. */
    public function agregar(PpqLote $lote, ?User $usuario = null): int
    {
        return DB::transaction(function () use ($lote) {
            $actual = PpqLote::whereKey($lote->id)->lockForUpdate()->first();
            if (! $actual || ! $this->admite($actual)) {
                return 0;
            }
            $notas = $this->notas($actual);
            foreach ($notas as $nc) {
                $actual->items()->create(self::datosItemNc($nc));
            }

            return $notas->count();
        });
    }

    /** Incorpora una NC recién aceptada a los lotes editables de su CCF. */
    public function alAceptarse(Dte $nc): void
    {
        if ($nc->tipo_dte !== TipoDte::NotaCredito || $nc->estado !== EstadoDte::Aceptado || ! $nc->dte_relacionado_id) {
            return;
        }
        $lotes = PpqLote::whereHas('items', fn ($q) => $q->where('tipo_dte', '03')->where('dte_id', $nc->dte_relacionado_id))->orderBy('id')->get();
        foreach ($lotes as $lote) {
            $this->agregar($lote);
        }
    }

    /** Datos comunes del item de NC, tanto al armar como al completar el PPQ. */
    public static function datosItemNc(Dte $nc): array
    {
        return [
            'dte_id' => $nc->id,
            'origen' => 'local',
            'numero_control' => $nc->numero_control,
            'codigo_generacion' => $nc->codigo_generacion,
            'sello_recepcion' => $nc->sello_recepcion,
            'tipo_dte' => '05',
            'fecha_documento' => $nc->fecha_emision,
            'sin_albaran' => true,
            'numero_orden_compra' => $nc->numero_orden_compra,
            'monto_dte' => $nc->total_pagar,
        ];
    }
}

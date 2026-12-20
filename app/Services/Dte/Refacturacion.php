<?php

namespace App\Services\Dte;

use App\Enums\Cobros\EstadoPagoCobro;
use App\Enums\Cobros\EstadoVinculacionAlbaran;
use App\Enums\Cobros\TipoEventoCobro;
use App\Enums\EstadoDte;
use App\Enums\TipoDte;
use App\Enums\TipoImpuesto;
use App\Enums\TipoNotaCredito;
use App\Exceptions\Dte\OrdenCompraRequeridaException;
use App\Models\Cobros\CobroDocumento;
use App\Models\Dte;
use App\Models\DteAlbaran;
use App\Models\DteLinea;
use App\Models\PpqAlbaran;
use App\Models\PpqItem;
use App\Models\PpqLote;
use App\Models\User;
use App\Observers\DteObserver;
use App\Services\Cobros\DevolucionesAlbaran;
use App\Services\Cobros\VinculadorAlbaranes;
use App\Services\Ppq\NcPosterioresLotePpq;
use App\Services\Rutas\FacturarPedido;
use App\Support\Dinero;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Throwable;

/**
 * REFACTURAR un CCF de un mes anterior que el cliente no pudo registrar.
 *
 * El CCF viejo (X) se anula con una nota de crédito (Z, modalidad «otro») por LO QUE LE FALTA
 * ({@see loQueFalta()}), que lo deja en $0.00, y la venta entera se vuelve a facturar en un CCF
 * nuevo (Y) con fecha de hoy. Lo que falta es todo X o, si ya tiene notas parciales que el
 * cliente descontó en Cobros, X menos esas notas, que quedan como están
 * ({@see motivoPorNotasPrevias()}). Acá solo se PREPARA: quedan los borradores (o se eligen
 * los que ya existían) y la relación entre los tres. No se emite nada; cada uno se emite
 * desde su ficha, como siempre.
 *
 * DÓNDE SE GUARDA, sin columna nueva: en la bitácora de copias
 * ({@see CopiaDeAceptadoTardio::BITACORA}), una anotación por documento para leerla por su
 * subject, sin consultas JSON:
 *   · REFACTURADO, en X: {ccf_nuevo_id, nc_id, motivo, notas_previas} (las notas parciales
 *     ya descontadas con las que se contó; sin la clave, ninguna);
 *   · REFACTURA, en Y: {ccf_id};
 *   · ANULA, en Z: {ccf_id, ccf_nuevo_id};
 *   · COMPLETADA, en X: {albaran_id, ccf_nuevo_id, nc_id}, cuando su albarán de Cobros pasó a Y.
 * Esa bitácora ES ESTADO OPERATIVO y no se depura: sin ANULA, Z entraría sola a un PPQ.
 *
 * Los candados que cuidan la relación después de prepararla:
 *   · {@see motivoParaNoEmitir()}: una Z o una Y que alguien editó y ya no cuadra con X, o
 *     una Z cuyas parciales dejaron de estar descontadas, no se genera, firma ni transmite;
 *   · {@see motivoParaNoDuplicar()}: un X ya refacturado no se vuelve a duplicar.
 */
class Refacturacion
{
    public const REFACTURADO = 'Se refacturó: lo anula una nota de crédito y la venta pasa a otro CCF.';

    public const REFACTURA = 'Refactura otro CCF.';

    public const ANULA = 'Anula un CCF que se refacturó.';

    public const COMPLETADA = 'Refacturación completa: el albarán pasó al CCF nuevo.';

    /** Lo que manda el formulario cuando el CCF nuevo se hace en este paso. */
    public const DUPLICAR = 'duplicar';

    public function __construct(
        private readonly DteBorradorService $borradores,
        private readonly SaldoMontoCcf $saldos,
    ) {}

    // ─────────────────────────── Preparar ───────────────────────────

    /**
     * Deja lista la refacturación de X: el CCF nuevo (duplicado ahora o uno que ya existía),
     * la nota que anula X (exacta, o una que ya existía) y las anotaciones. Todo o nada: si
     * algo no cuadra, no queda ningún documento ni anotación nueva. Si Y y Z ya estaban
     * aceptados, `completar` trae el motivo por el que el albarán no pasó (null si pasó).
     * `notas_previas`: las parciales ya descontadas con las que se contó (vacío si ninguna).
     *
     * @param  int|string  $ccfNuevo  id de uno de {@see candidatos()} o {@see DUPLICAR}
     * @param  int|null  $ncExistente  id de {@see ncCandidatas()}, si la nota ya está hecha
     * @return array{ccf_nuevo: Dte, nc: Dte, notas_previas: Collection<int, Dte>, ccf_creado: bool, nc_creada: bool, completar: ?string}
     *
     * @throws ValidationException con la clave del campo: ccf_nuevo, nc_existente o refacturar
     */
    public function preparar(Dte $ccf, int|string $ccfNuevo, string $motivo, User $usuario, ?int $ncExistente = null): array
    {
        $idNuevo = $ccfNuevo === self::DUPLICAR ? null : (int) $ccfNuevo;

        $resultado = DB::transaction(function () use ($ccf, $idNuevo, $motivo, $usuario, $ncExistente) {
            // Candados en orden de id, siempre el mismo: dos toques seguidos se ponen en fila
            // en X, y el segundo ya ve la refacturación del primero.
            $ids = array_values(array_unique(array_filter([$ccf->id, $idNuevo, $ncExistente])));
            sort($ids);
            $bloqueados = collect();
            foreach ($ids as $id) {
                $bloqueados->put($id, Dte::whereKey($id)->lockForUpdate()->first());
            }

            $x = $bloqueados->get($ccf->id);
            $this->validarCcf($x);
            [$nc, $previas] = $this->validarNotas($x, $ncExistente !== null ? $bloqueados->get($ncExistente) : null, $ncExistente !== null);

            // El CCF nuevo de una vez anterior que sigue valiendo (por ejemplo, cayó solo la
            // nota): es la venta, y otro la facturaría dos veces. Se usa ese o ninguno.
            $previo = $this->ccfNuevoVivo($x);
            if ($previo !== null && $previo->id !== $idNuevo) {
                $this->rechazar('ccf_nuevo', 'El CCF nuevo ya existe: es el '.$this->nombre($previo)
                    .', de cuando se empezó a refacturar. Elegilo en vez de hacer otro; si no sirve, '
                    .($previo->esEditable() ? 'borralo' : 'invalidalo').' antes de refacturar.');
            }

            $y = $idNuevo === null ? $this->duplicar($x, $usuario) : $bloqueados->get($idNuevo);
            $this->validarCcfNuevo($x, $y, $idNuevo === null);

            $z = $nc ?? $this->ncExacta($x, $y, $previas, $usuario);

            $this->anotar($x, self::REFACTURADO, ['ccf_nuevo_id' => $y->id, 'nc_id' => $z->id, 'motivo' => trim($motivo),
                'notas_previas' => $previas->pluck('id')->all()], $usuario);
            $this->anotar($y, self::REFACTURA, ['ccf_id' => $x->id], $usuario);
            $this->anotar($z, self::ANULA, ['ccf_id' => $x->id, 'ccf_nuevo_id' => $y->id], $usuario);

            return ['ccf_nuevo' => $y->refresh(), 'nc' => $z->refresh(), 'notas_previas' => $previas,
                'ccf_creado' => $idNuevo === null, 'nc_creada' => $nc === null];
        });

        // Con los dos ya aceptados no queda nada por emitir: el albarán pasa en este mismo paso.
        $aceptados = $resultado['ccf_nuevo']->getAttribute('estado') === EstadoDte::Aceptado
            && $resultado['nc']->getAttribute('estado') === EstadoDte::Aceptado;
        $resultado['completar'] = $aceptados ? $this->completar($ccf->refresh(), $usuario) : null;

        return $resultado;
    }

    /** X: un CCF aceptado de verdad por Hacienda, sin invalidar y sin una refacturación vigente. */
    private function validarCcf(?Dte $x): void
    {
        if ($x === null || $x->getAttribute('tipo_dte') !== TipoDte::CreditoFiscal || ! $x->aceptadoRealmentePorMh() || $x->tieneEventoInvalidacion()) {
            $this->rechazar('refacturar', 'Solo se refactura un CCF aceptado por Hacienda y sin invalidar.');
        }

        if ($vigente = $this->vigente($x)) {
            $this->rechazar('refacturar', 'Este CCF ya se está refacturando: el CCF nuevo es el '.$this->nombre($vigente['ccf_nuevo'])
                .' y la nota de crédito, la '.$this->nombre($vigente['nc']).'. Seguí desde la ficha de cada uno.');
        }

        $borrador = $x->notas()->where('tipo_dte', TipoDte::NotaCredito->value)
            ->where('estado', EstadoDte::Borrador->value)->orderBy('id')->first();
        if ($borrador !== null) {
            $this->rechazar('refacturar', 'Hay un borrador de nota de crédito para este CCF (#'.$borrador->getKey().'): borralo antes de refacturar.');
        }

        if ($motivo = $this->motivoPorPagos($x)) {
            $this->rechazar('refacturar', $motivo);
        }

        if ($lote = $this->loteEditable($x)) {
            $this->rechazar('refacturar', 'El '.$this->nombre($x).' está en el PPQ #'.$lote->id
                .', que todavía admite cambios: sacalo primero del PPQ #'.$lote->id.'.');
        }
    }

    /**
     * Lo que el cliente ya pagó de X, o está por decidirse, no se anula con una nota: al
     * refacturar y, otra vez, al emitir la nota (`$alEmitir`: el pago pudo llegar en el medio).
     * null si nada.
     */
    private function motivoPorPagos(Dte $x, bool $alEmitir = false): ?string
    {
        $cobros = CobroDocumento::where('dte_id', $x->id)->where('tipo_dte', TipoDte::CreditoFiscal->value)
            ->withExists(['eventos as pago_en_revision' => fn ($e) => $e->enRevision()])->get();
        foreach ($cobros as $cobro) {
            if ($cobro->getAttribute('pago_estado') !== EstadoPagoCobro::Pendiente || Dinero::comparar($cobro->monto_pagado ?? '0', '0') !== 0) {
                return $alEmitir
                    ? 'Esta nota no se emite: el '.$this->nombre($x).' ya tiene un pago registrado en Cobros y no se puede anular. Borrala.'
                    : 'El '.$this->nombre($x).' ya tiene un pago registrado en Cobros: no se puede anular.';
            }
            if ($cobro->getAttribute('pago_en_revision')) {
                return $alEmitir
                    ? 'Esta nota no se emite todavía: el '.$this->nombre($x).' tiene un pago en revisión en Cobros. Decidí ese pago y volvé a emitir esta nota.'
                    : 'El '.$this->nombre($x).' tiene un pago en revisión en Cobros: decidí ese pago primero.';
            }
        }

        return null;
    }

    /**
     * Las notas que X ya tiene. Con la que lo deja en $0.00 y se eligió, se usa esa
     * ({@see motivoNotaElegida()}). Si no, la nota se hace ahora por lo que falta: las vigentes
     * quedan como están, y solo se puede si el cliente ya descontó cada una
     * ({@see motivoPorNotasPrevias()}) y la nota cabe ({@see motivoPorLoQueFalta()}). Devuelve
     * la nota elegida (null si hay que hacerla) y las notas previas.
     *
     * @return array{0: ?Dte, 1: Collection<int, Dte>}
     */
    private function validarNotas(Dte $x, ?Dte $nc, bool $seEligio): array
    {
        $vigentes = $this->saldos->notasVigentes($x);

        if ($seEligio) {
            $motivo = $nc === null ? 'Esa nota de crédito no es la que deja al '.$this->nombre($x).' en $0.00: no sirve para refacturarlo.'
                : $this->motivoNotaElegida($x, $nc, $vigentes);
            if ($motivo !== null) {
                $this->rechazar('nc_existente', $motivo);
            }
            if ($lote = $this->loteEditable($nc)) {
                $this->rechazar('nc_existente', 'La '.$this->nombre($nc).' está en el PPQ #'.$lote->id
                    .', que todavía admite cambios: sacá la NC del PPQ #'.$lote->id.'.');
            }

            return [$nc, $vigentes->reject(fn (Dte $v) => $v->id === $nc->id)->values()];
        }

        $candidata = $this->ncCandidatas($x)->first();
        if ($candidata !== null) {
            $otras = $vigentes->reject(fn (Dte $v) => $v->id === $candidata->id)->values();
            $this->rechazar('refacturar', 'Este CCF ya tiene la '.$this->nombre($candidata).', que lo deja en $0.00'
                .($otras->isEmpty() ? '' : ' junto con '.$this->nombres($otras).', que el cliente ya descontó')
                .': elegí «Usar la nota que ya hiciste» en vez de hacer otra.');
        }

        if ($motivo = $this->motivoPorNotasPrevias($x, $vigentes) ?? $this->motivoPorLoQueFalta($x, $vigentes)) {
            $this->rechazar('refacturar', $motivo);
        }

        return [null, $vigentes];
    }

    /**
     * Por qué `$nc`, ya hecha, no puede ser la nota que anula X, o null si puede. Tiene que ser
     * la vigente MÁS NUEVA de X, aceptada de verdad, igual a lo que le falta después de las
     * demás ({@see loQueFalta()}), con las demás ya descontadas por el cliente
     * ({@see motivoPorNotasPrevias()}), y sin ningún pago en Cobros: el CCF nuevo va por la
     * venta entera, así que una nota que el cliente ya descontó se le descontaría dos veces.
     *
     * @param  Collection<int, Dte>  $vigentes  las notas vigentes de X
     */
    private function motivoNotaElegida(Dte $x, Dte $nc, Collection $vigentes): ?string
    {
        $otras = $vigentes->reject(fn (Dte $v) => $v->id === $nc->id)->values();
        if (! $vigentes->contains('id', $nc->id) || $otras->contains(fn (Dte $v) => $v->id > $nc->id)
            || ! $nc->aceptadoRealmentePorMh() || $this->comparar($nc, $this->loQueFalta($x, $otras)) !== []) {
            return 'Esa nota de crédito no es la que deja al '.$this->nombre($x).' en $0.00: no sirve para refacturarlo.';
        }
        if ($motivo = $this->motivoPorNotasPrevias($x, $otras) ?? $this->motivoPorLoQueFalta($x, $otras)) {
            return $motivo;
        }

        $doc = $this->cobroDeNota($nc);
        if ($doc?->getAttribute('pago_en_revision') || app(NcPosterioresLotePpq::class)->motivo($nc) === NcPosterioresLotePpq::PAGO_EN_REVISION) {
            return 'La '.$this->nombre($nc).' tiene un pago en revisión en Cobros: si el cliente la descontó, no puede ser la nota que anula el CCF, '
                .'porque el CCF nuevo va por la venta entera. Decidí ese pago primero.';
        }
        if (($doc !== null && ($doc->getAttribute('pago_estado') !== EstadoPagoCobro::Pendiente || Dinero::comparar($doc->monto_pagado ?? '0', '0') !== 0))
            || app(NcPosterioresLotePpq::class)->motivo($nc) !== null) {
            return 'El cliente ya descontó la '.$this->nombre($nc).' en Cobros: no puede ser la nota que anula el CCF, '
                .'porque el CCF nuevo va por la venta entera y se le descontaría dos veces.';
        }

        return null;
    }

    /**
     * Por qué las notas vigentes de X (sin la que lo anula) no dejan refacturarlo, o null si
     * no tiene o si el cliente ya descontó cada una: solo así la nota de la refacturación va por
     * lo que falta y nada se descuenta dos veces. «Ya descontada» es aceptada por Hacienda,
     * «Pagada» en Cobros (un faltante o una diferencia no dicen cuánto descontó), dada por
     * descontada por la regla de los PPQ ({@see NcPosterioresLotePpq::motivos()}), sin un pago
     * en revisión y fuera de un PPQ que todavía se arma. Si X no está en Cobros no se puede
     * saber. Al refacturar y, otra vez, al emitir la nota (`$alEmitir`: un pago pudo deshacerse
     * en el medio), con lo que hay que hacer en cada caso.
     *
     * @param  Collection<int, Dte>  $previas
     */
    private function motivoPorNotasPrevias(Dte $x, Collection $previas, bool $alEmitir = false): ?string
    {
        if ($previas->isEmpty()) {
            return null;
        }
        $una = $previas->count() === 1;
        if (! CobroDocumento::where('dte_id', $x->id)->where('tipo_dte', TipoDte::CreditoFiscal->value)->exists()) {
            return $alEmitir
                ? 'Esta nota no se emite: el '.$this->nombre($x).' ya no está en Cobros, y no se puede saber si el cliente descontó '
                    .$this->nombres($previas).'. Revisalo en Cobros.'
                : 'Este CCF ya tiene '.($una ? 'una nota de crédito vigente que no lo deja' : 'notas de crédito vigentes que no lo dejan')
                    .' en $0.00 ('.$this->nombres($previas).') y no está en Cobros: no se puede saber si el cliente ya '.($una ? 'la' : 'las')
                    .' descontó, así que «Refacturar» no sirve. Hacelo a mano: la nota de crédito por lo que le falta en '
                    .'«Otra nota de crédito para este CCF» y el CCF nuevo con «Duplicar».';
        }

        // Cada caso: qué pasa con la nota y qué hacer, sin repetir la instrucción.
        $dice = fn (string $que, string $hacer) => $alEmitir
            ? 'Esta nota no se emite todavía: '.lcfirst($que).'. '.$hacer.' y volvé a emitir esta nota.'
            : $que.'. '.$hacer.' y volvé a tocar «Refacturar».';
        $motivos = app(NcPosterioresLotePpq::class)->motivos($previas);
        $docs = CobroDocumento::where('tipo_dte', TipoDte::NotaCredito->value)->whereIn('dte_id', $previas->pluck('id'))
            ->withExists(['eventos as pago_en_revision' => fn ($e) => $e->enRevision()])->get()->keyBy('dte_id');
        foreach ($previas->sortBy('id') as $nc) {
            $nombre = 'La '.$this->nombre($nc);
            $monto = ' ($'.number_format((float) $nc->total_pagar, 2).')';
            $doc = $docs->get($nc->id);
            if (! $nc->aceptadoRealmentePorMh()) {
                return $dice($nombre.' de este CCF todavía está en camino a Hacienda', 'Esperá a que la acepte');
            }
            if ($doc?->getAttribute('pago_en_revision') || ($motivos[$nc->id] ?? null) === NcPosterioresLotePpq::PAGO_EN_REVISION) {
                return $alEmitir ? $dice($nombre.' de este CCF tiene un pago en revisión en Cobros', 'Decidí ese pago')
                    : $nombre.' de este CCF tiene un pago en revisión en Cobros: decidí ese pago primero.';
            }
            $estado = $doc?->getAttribute('pago_estado');
            if (in_array($estado, [EstadoPagoCobro::Parcial, EstadoPagoCobro::Diferencia], true)) {
                return $dice($nombre.$monto.' de este CCF figura en Cobros como «'.$estado->label().'», con $'
                    .number_format((float) $doc->monto_pagado, 2).' cobrados'.($alEmitir ? ', y' : ':').' no se sabe si el cliente la descontó entera',
                    'Resolvelo en Cobros');
            }
            if ($estado !== EstadoPagoCobro::Pagado || ($motivos[$nc->id] ?? null) !== NcPosterioresLotePpq::YA_DESCONTADA) {
                if (! $alEmitir && ($noCuadra = $this->motivoNotaQueNoCuadra($x, $nc, $previas))) {
                    return $noCuadra;
                }

                return $alEmitir
                    ? $dice($nombre.$monto.' de este CCF todavía no la descontó el cliente en Cobros', 'Esperá a que llegue su pago en el TXT')
                    : $nombre.$monto.' de este CCF todavía no la descontó el cliente en Cobros, y solo se refactura un CCF cuyas notas el cliente ya descontó. '
                        .'Esperá a que llegue su pago en el TXT y volvé a tocar «Refacturar».';
            }
            if ($lote = $this->loteEditable($nc)) {
                return $alEmitir
                    ? $dice($nombre.' de este CCF está en el PPQ #'.$lote->id.', que todavía admite cambios', 'Sacala del PPQ #'.$lote->id)
                    : $nombre.' de este CCF está en el PPQ #'.$lote->id.', que todavía admite cambios: sacala del PPQ #'.$lote->id.' primero.';
            }
        }

        return null;
    }

    /**
     * Si `$nc`, sin descontar, es la última nota de X y le falta o le sobra menos de un dólar
     * para ser la que lo anula, no es una parcial que vaya a llegar en el TXT: es la que se hizo
     * a mano para anularlo y no cuadra. Dice cuánto tendría que ser y qué hacer; null si no.
     *
     * @param  Collection<int, Dte>  $vigentes
     */
    private function motivoNotaQueNoCuadra(Dte $x, Dte $nc, Collection $vigentes): ?string
    {
        $otras = $vigentes->reject(fn (Dte $v) => $v->id === $nc->id)->values();
        if ($otras->contains(fn (Dte $v) => $v->id > $nc->id)) {
            return null;
        }
        $exacta = $this->loQueFalta($x, $otras)['total a pagar'];
        $diferencia = Dinero::restar((string) $nc->total_pagar, $exacta);
        if (Dinero::comparar($diferencia, '0') === 0 || Dinero::comparar(ltrim($diferencia, '-'), '1.00') > 0) {
            return null;
        }

        return 'La '.$this->nombre($nc).' ($'.number_format((float) $nc->total_pagar, 2).') no cuadra con lo que le falta a este CCF: tendría que ser por $'
            .number_format((float) $exacta, 2).($otras->isEmpty() ? '' : ', junto con '.$this->nombres($otras).', que el cliente ya descontó')
            .'. Así no lo deja en $0.00: invalidala y volvé a tocar «Refacturar», que hace la nota exacta.';
    }

    /**
     * Por qué la nota por lo que le falta a X no se puede hacer, aunque el cliente ya descontó
     * las previas, o null si se puede: ya no le falta nada, o su retención no cabe. Cada nota
     * retiene el 1 % de su propia base redondeado, y con la parcial y lo que falta por encima de
     * $100 las dos pueden redondear para arriba y pasar la retención del CCF: la nota exacta no
     * cabe, y bajarla deja un saldo que no es solo un centavo. Eso lo decide la contadora.
     *
     * @param  Collection<int, Dte>  $previas
     */
    private function motivoPorLoQueFalta(Dte $x, Collection $previas): ?string
    {
        if ($previas->isEmpty()) {
            return null;
        }
        $falta = $this->loQueFalta($x, $previas);
        if (Dinero::comparar($falta['total'], '0') <= 0) {
            return 'Este CCF ya quedó en $'.number_format((float) $this->residuo($x, $previas), 2).' con '.$this->nombres($previas)
                .', que el cliente ya descontó: no queda nada por anular ni por refacturar.';
        }
        $queda = $this->residuo($x, $previas, 'iva_retenido');
        if (Dinero::comparar($falta['IVA retenido'], $queda) > 0) {
            return 'No se puede refacturar este CCF: la nota por lo que le falta retendría $'.number_format((float) $falta['IVA retenido'], 2)
                .' de IVA, y al CCF solo le quedan $'.number_format((float) $queda, 2).' de retención después de '.$this->nombres($previas)
                .'. Es por el redondeo de la retención de cada nota, y así la nota no cabe en el CCF. Consultalo con la contadora antes de hacer nada a mano.';
        }

        return null;
    }

    /** El documento de Cobros de una nota, con `pago_en_revision`; null si no tiene. */
    private function cobroDeNota(Dte $nc): ?CobroDocumento
    {
        return CobroDocumento::where('tipo_dte', TipoDte::NotaCredito->value)->where('dte_id', $nc->id)
            ->withExists(['eventos as pago_en_revision' => fn ($e) => $e->enRevision()])->first();
    }

    /** Y: la misma venta que X (mismo cliente, sala, orden de compra y montos), aceptada o en borrador. */
    private function validarCcfNuevo(Dte $x, ?Dte $y, bool $recienHecho): void
    {
        if (! $recienHecho && ($y === null || ! $this->candidatos($x)->contains('id', $y->id))) {
            $this->rechazar('ccf_nuevo', 'Elegí uno de los CCF de la lista, o «Hacer el CCF nuevo ahora».');
        }

        if ($y->tieneEventoInvalidacion()) {
            $this->rechazar('ccf_nuevo', 'El '.$this->nombre($y).' tiene una invalidación: no puede ser el CCF nuevo.');
        }
        if (! in_array($y->getAttribute('estado'), [EstadoDte::Borrador, EstadoDte::Aceptado], true)) {
            $this->rechazar('ccf_nuevo', 'El '.$this->nombre($y).' todavía está en camino a Hacienda: esperá a que lo acepte y volvé a intentar.');
        }

        if (! $this->mismaVenta($y, $x)) {
            $this->rechazar('ccf_nuevo', 'El '.$this->nombre($y).' no es del mismo cliente, sala y orden de compra que el '.$this->nombre($x).'.');
        }

        if ($diferencias = $this->diferencias($y, $x)) {
            $this->rechazar('ccf_nuevo', $recienHecho
                ? 'El CCF nuevo no sale con los mismos montos que el '.$this->nombre($x).' (cambió: '.implode(', ', $diferencias).'). '
                    .'Seguramente cambió el descuento del cliente: hacelo con «Duplicar» y corregilo a mano.'
                : 'El '.$this->nombre($y).' no tiene los mismos montos que el '.$this->nombre($x).' (cambió: '.implode(', ', $diferencias).'): no es la misma venta.');
        }
    }

    /** El CCF nuevo, duplicado ahora. Sus errores van debajo de la elección del CCF nuevo. */
    private function duplicar(Dte $x, User $usuario): Dte
    {
        try {
            return $this->borradores->duplicarCcf($x, $usuario);
        } catch (OrdenCompraRequeridaException $e) {
            $this->rechazar('ccf_nuevo', 'No se pudo hacer el CCF nuevo: '.$e->getMessage());
        } catch (ValidationException $e) {
            $this->rechazar('ccf_nuevo', 'No se pudo hacer el CCF nuevo: '.implode(' ', collect($e->errors())->flatten()->all()));
        }
    }

    /**
     * La nota que deja a X en $0.00: un concepto por cada bolsa de lo que le falta
     * ({@see loQueFalta()}: gravado, exento, no sujeto) por su monto NETO, es decir después del
     * descuento global.
     *
     * Si el perfil del cliente le da un porcentaje de descuento a la modalidad «otro», la nota
     * lo aplica sobre su propio subtotal; entonces cada concepto va por el neto ÷ (1 − %) y, con
     * una sola bolsa, se prueba ±5 centavos hasta que el neto quede igual (como la nota de un
     * ajuste de Cobros). Al final tiene que cuadrar campo por campo con lo que falta y caber en
     * el saldo de X; si no, nada queda creado.
     *
     * @param  Collection<int, Dte>  $previas
     */
    private function ncExacta(Dte $x, Dte $y, Collection $previas, User $usuario): Dte
    {
        $falta = $this->loQueFalta($x, $previas);
        $texto = $this->concepto($x, $y, $previas);

        /** @var array<string, DteLinea> $lineas */
        $lineas = [];
        try {
            $z = $this->borradores->crearNotaCredito($x, ['tipo' => TipoNotaCredito::Otro->value, 'motivo' => $texto], $usuario);
            foreach ($this->netosPorBolsa($falta) as $impuesto => $neto) {
                $lineas[$impuesto] = $this->borradores->agregarConceptoNotaCredito($z, [
                    'descripcion' => $texto, 'monto' => $neto, 'tipo_impuesto' => $impuesto,
                ]);
            }
        } catch (ValidationException $e) {
            $this->rechazar('refacturar', 'No se pudo hacer la nota de crédito: '.implode(' ', collect($e->errors())->flatten()->all()));
        }

        $porcentaje = (string) $z->refresh()->descuento_porcentaje_aplicado;
        if ($lineas !== [] && Dinero::comparar($porcentaje, '0') > 0) {
            $factor = Dinero::restar('1', Dinero::dividir($porcentaje, '100'));
            foreach ($this->netosPorBolsa($falta) as $impuesto => $neto) {
                $lineas[$impuesto]->update(['precio_unitario' => Dinero::redondear(Dinero::dividir($neto, $factor))]);
            }
            $this->borradores->recalcular($z);

            // Con una sola bolsa, el redondeo del descuento puede correr el neto un centavo:
            // se prueba alrededor del centro hasta que cuadre. El control final decide.
            if (count($lineas) === 1) {
                $linea = $lineas[array_key_first($lineas)];
                $centro = (string) $linea->precio_unitario;
                foreach (['-0.01', '0.01', '-0.02', '0.02', '-0.03', '0.03', '-0.04', '0.04', '-0.05', '0.05'] as $delta) {
                    if ($this->comparar($z, $falta) === []) {
                        break;
                    }
                    $linea->update(['precio_unitario' => Dinero::redondear(Dinero::sumar($centro, $delta))]);
                    $this->borradores->recalcular($z);
                }
            }
        }

        $z->refresh();
        $diferencias = $this->comparar($z, $falta);
        $exceso = $this->saldos->exceso($z);
        if ($lineas === [] || $diferencias !== [] || $exceso !== null) {
            $this->rechazar('refacturar', 'No se pudo armar una nota de crédito que deje el '.$this->nombre($x).' exactamente en $0.00'
                .($diferencias !== [] ? ' (no cuadra: '.implode(', ', $diferencias).')' : '').'. '
                .($exceso !== null ? $exceso.' ' : '')
                .'Hacé la nota a mano en «Otra nota de crédito para este CCF», por $'.number_format((float) $falta['total a pagar'], 2)
                .', y después volvé a «Refacturar» para elegirla.');
        }

        return $z;
    }

    /**
     * El texto de la nota (motivo y concepto): qué anula, después de qué parciales y dónde se
     * refactura. El concepto va en una columna de 255: con muchas parciales no se nombran una
     * por una, se cuentan.
     *
     * @param  Collection<int, Dte>  $previas
     */
    private function concepto(Dte $x, Dte $y, Collection $previas): string
    {
        $donde = ': '.(filled($y->numero_control) ? 'se refacturó en el CCF '.$y->numero_control : 'se refactura en un CCF nuevo');
        if ($previas->isEmpty()) {
            return 'Anulación total del CCF '.$this->numeroFiscal($x).$donde;
        }

        $numeros = $previas->map(fn (Dte $nc) => $this->numeroFiscal($nc))->values();
        $texto = 'Anulación del saldo del CCF '.$this->numeroFiscal($x).', después de '
            .($numeros->count() === 1 ? 'la NC '.$numeros->first() : 'las NC '.$numeros->slice(0, -1)->implode(', ').' y '.$numeros->last()).$donde;

        return mb_strlen($texto) <= 255 ? $texto
            : 'Anulación del saldo del CCF '.$this->numeroFiscal($x).', después de '.$numeros->count().' notas de crédito ya descontadas'.$donde;
    }

    /**
     * Monto NETO de cada bolsa de lo que falta (lo que vale después del descuento global), solo
     * las que tienen algo.
     *
     * @param  array<string, string>  $falta  {@see loQueFalta()}
     * @return array<string, string> [valor de TipoImpuesto => neto]
     */
    private function netosPorBolsa(array $falta): array
    {
        $netos = [
            TipoImpuesto::Gravado->value => $falta['gravado'],
            TipoImpuesto::Exento->value => $falta['exento'],
            TipoImpuesto::NoSujeto->value => $falta['no sujeto'],
        ];

        return array_filter($netos, fn (string $n) => Dinero::comparar($n, '0') > 0);
    }

    // ─────────────────────────── Completar ───────────────────────────

    /**
     * Pasa el albarán de entrega (AC01) de X a Y cuando Hacienda ya aceptó a los dos, Y y Z.
     * Devuelve null si quedó completa (o ya lo estaba), o el motivo por el que todavía no; en
     * ese caso no movió nada y la ficha de X ofrece reintentarlo.
     *
     * Es una excepción, a propósito, a que el albarán de un CCF presentado no se mueve
     * ({@see VinculadorAlbaranes::albaranMovible()}): X puede estar presentado desde su mes,
     * pero ya no vale nada (la nota lo dejó en $0.00), no tiene pagos ni pagos en revisión, ni
     * devoluciones AC04 (salvo las de sus notas parciales ya descontadas, que se quedan con X).
     * Y en cambio tiene que estar libre: sin presentar, sin pagos y sin otro albarán.
     *
     * El AC01 sale del vínculo de Cobros de X o, si no lo tiene, del único renglón de X en un
     * PPQ. Se suelta de X con los mismos campos que la liberación de un CCF invalidado y se
     * vincula a Y a mano ({@see VinculadorAlbaranes::vincularAMano()}), en nombre de quien
     * refacturó, con todos sus controles. Si X no tenía AC01, queda completa igual: Y lo toma
     * por su orden de compra en la sincronización, o a mano en «Elegir albarán». Al final, los
     * envíos del pedido que estaban en X pasan a Y.
     */
    public function completar(Dte $ccf, ?User $usuario = null): ?string
    {
        try {
            $resultado = DB::transaction(fn () => $this->pasarAlbaran($ccf, $usuario));
        } catch (ValidationException $e) {
            // La vinculación a mano de Y no aceptó el albarán: la transacción deshizo lo de X.
            return 'No se pudo pasar el albarán al CCF nuevo: '.implode(' ', collect($e->errors())->flatten()->all());
        }

        if (! is_array($resultado)) {
            return $resultado;
        }

        // Lo que llegó de la fábrica para X ya está facturado en Y. Si falla, no deshace el paso
        // del albarán: se reporta, y los envíos siguen facturados en X, a la vista.
        try {
            DB::transaction(fn () => FacturarPedido::pasarAlCcfQueCorrige($resultado['x'], $resultado['y'], 'refacturación', $resultado['quien']));
        } catch (Throwable $e) {
            report($e);
        }

        return null;
    }

    /**
     * Al quedar aceptado un documento: si es la Y o la Z de una refacturación, intenta
     * completarla. Lo llama {@see DteObserver} después del alta en Cobros, para que Y ya tenga
     * su documento de cobro. Si todavía falta algo, no hace nada: la ficha de X dice qué.
     */
    public function alAceptarse(Dte $dte): void
    {
        if (! in_array($dte->getAttribute('tipo_dte'), [TipoDte::CreditoFiscal, TipoDte::NotaCredito], true)) {
            return;
        }

        $anotacion = $this->anotaciones($dte, [self::REFACTURA, self::ANULA])->last();
        $x = $anotacion !== null ? Dte::find((int) ($anotacion->properties['ccf_id'] ?? 0)) : null;
        if ($x !== null) {
            $this->completar($x);
        }
    }

    /**
     * El paso en sí, dentro de la transacción de {@see completar()}.
     *
     * @return array{x: Dte, y: Dte, quien: ?User}|string|null lo hecho; el motivo; null si ya estaba completa
     *
     * @throws ValidationException si {@see VinculadorAlbaranes::vincularAMano()} no acepta el albarán
     */
    private function pasarAlbaran(Dte $ccf, ?User $usuario): array|string|null
    {
        // El candado de X pone en fila los dos avisos de aceptación (Y y Z) y el botón.
        $x = Dte::whereKey($ccf->id)->lockForUpdate()->first();
        $paso = $x !== null ? $this->revisar($x, $usuario, bloquear: true) : 'Este CCF no se está refacturando.';
        if (! is_array($paso)) {
            return $paso;
        }
        ['y' => $y, 'z' => $z, 'docX' => $docX, 'docY' => $docY, 'albaran' => $albaran, 'quien' => $quien] = $paso;

        if ($albaran !== null) {
            /** @var CobroDocumento $docY */
            /** @var User $quien */
            if ($docX !== null && (int) $docX->ppq_albaran_id === (int) $albaran->id) {
                $this->soltar($docX, $albaran, $y, $z, $quien);
            }
            if ((int) $docY->ppq_albaran_id !== (int) $albaran->id) {
                app(VinculadorAlbaranes::class)->vincularAMano($docY, $albaran, $quien,
                    'Refactura del CCF '.$x->correlativoCorto().' (NC '.$z->correlativoCorto().').');
            }
        }

        $this->anotar($x, self::COMPLETADA, ['albaran_id' => $albaran?->id, 'ccf_nuevo_id' => $y->id, 'nc_id' => $z->id], $quien);

        return ['x' => $x, 'y' => $y, 'quien' => $quien];
    }

    /**
     * Todo lo que se revisa antes de pasar el albarán de X a Y, sin mover nada. Con `bloquear`
     * (dentro de la transacción de {@see pasarAlbaran()}) pone candado en los documentos de
     * Cobros y en el albarán; sin él, solo lee, para la ficha ({@see queFalta()}). Devuelve lo
     * necesario para pasarlo, el motivo por el que no se puede, o null si ya estaba completa.
     *
     * @return array{y: Dte, z: Dte, docX: ?CobroDocumento, docY: ?CobroDocumento, albaran: ?PpqAlbaran, quien: ?User}|string|null
     */
    private function revisar(Dte $x, ?User $usuario, bool $bloquear): array|string|null
    {
        $refacturacion = $this->deDocumento($x);
        if ($refacturacion === null || $refacturacion['rol'] !== 'refacturado') {
            return 'Este CCF no se está refacturando.';
        }
        if ($refacturacion['completada']) {
            return null;
        }

        $y = $refacturacion['ccf_nuevo'];
        $z = $refacturacion['nc'];
        if ($motivo = $this->motivoParaNoCompletar($x, $y, $z)) {
            return $motivo;
        }
        // En un PPQ que todavía se arma, X viajaría con su AC01 y el CCF nuevo también: se
        // cobraría dos veces. La nota no lo sigue a ese PPQ (no entra sola a ninguno).
        if ($lote = $this->loteEditable($x)) {
            return 'El '.$this->nombre($x).' está en el PPQ #'.$lote->id.', que todavía admite cambios: sacalo del PPQ #'
                .$lote->id.' antes de pasar el albarán al CCF nuevo.';
        }
        /** @var Dte $y */
        /** @var Dte $z */
        $docs = CobroDocumento::whereIn('dte_id', [$x->id, $y->id])->where('tipo_dte', TipoDte::CreditoFiscal->value)
            ->orderBy('id')->when($bloquear, fn (Builder $q) => $q->lockForUpdate())->get();
        $docX = $docs->firstWhere('dte_id', $x->id);
        $docY = $docs->firstWhere('dte_id', $y->id);

        $albaran = $this->albaranDe($x, $docX, $bloquear);
        if (is_string($albaran)) {
            return $albaran;
        }
        $quien = $usuario ?? $this->quienRefacturo($x);

        if ($albaran !== null) {
            if ($motivo = $this->motivoParaNoPasar($x, $y, $docX, $docY, $albaran, $refacturacion['notas_previas'])) {
                return $motivo;
            }
            if ($quien === null) {
                return 'No se sabe quién refacturó este CCF: el albarán pasa cuando alguien toque «Pasar el albarán al CCF nuevo», a su nombre.';
            }
        }

        return ['y' => $y, 'z' => $z, 'docX' => $docX, 'docY' => $docY, 'albaran' => $albaran, 'quien' => $quien];
    }

    /**
     * Por qué la refacturación de este CCF todavía no está completa, para la ficha: lo mismo
     * que diría «Pasar el albarán al CCF nuevo», sin mover nada. null si ya está completa.
     */
    public function queFalta(Dte $ccf): ?string
    {
        $paso = $this->revisar($ccf, null, bloquear: false);

        return is_array($paso)
            ? 'El albarán todavía no pasó al CCF nuevo: falta tocar «Pasar el albarán al CCF nuevo».'
            : $paso;
    }

    /** Lo que tiene que pasar en Hacienda antes de mover el albarán. */
    private function motivoParaNoCompletar(Dte $x, ?Dte $y, ?Dte $z): ?string
    {
        if ($y === null || $z === null || $y->trashed() || $z->trashed()) {
            return 'Se borró el CCF nuevo o la nota de crédito: volvé a tocar «Refacturar».';
        }
        foreach ([$y, $z] as $doc) {
            if ($doc->tieneEventoInvalidacion() || ! $doc->sigueFacturado()) {
                return 'El '.$this->nombre($doc).' ya no vale ante Hacienda (rechazado o invalidado): volvé a tocar «Refacturar».';
            }
        }
        $faltan = array_values(array_filter([$y, $z], fn (Dte $doc) => ! $doc->aceptadoRealmentePorMh()));
        if ($faltan !== []) {
            return 'Falta que Hacienda acepte '.implode(' y ', array_map(fn (Dte $doc) => 'el '.$this->nombre($doc), $faltan))
                .'. Cuando los acepte, el albarán pasa solo al CCF nuevo.';
        }
        // Lo que queda es nada o el centavo que el redondeo del IVA no deja anular: lo que
        // tenía que dejar una nota por lo que falta después de las otras.
        $otras = $this->saldos->notasVigentes($x)->reject(fn (Dte $nc) => $nc->id === $z->id)->values();
        $saldo = $this->saldos->saldo($x);
        if (Dinero::comparar($saldo, '0') < 0
            || Dinero::comparar($saldo, Dinero::restar($this->residuo($x, $otras), $this->loQueFalta($x, $otras)['total'])) !== 0) {
            return 'La '.$this->nombre($z).' todavía no deja al '.$this->nombre($x).' en $0.00: revisá sus notas de crédito.';
        }
        if (! $this->sinNotas($y)) {
            return 'El '.$this->nombre($y).' tiene notas de crédito: ya no vale por toda la venta. Revisá sus notas antes de pasarle el albarán.';
        }

        return null;
    }

    /**
     * El AC01 de X: el de su documento de Cobros o, si no tiene, el único que guardó su renglón
     * en un PPQ. null si no tiene; el motivo (texto) si hay más de uno o no es de entrega.
     */
    private function albaranDe(Dte $x, ?CobroDocumento $docX, bool $bloquear = true): PpqAlbaran|string|null
    {
        $id = $docX?->ppq_albaran_id;
        if ($id === null) {
            $ids = PpqItem::whereHas('lote')->where('tipo_dte', TipoDte::CreditoFiscal->value)->where('dte_id', $x->id)
                ->whereNotNull('ppq_albaran_id')->distinct()->pluck('ppq_albaran_id');
            if ($ids->count() > 1) {
                return 'El '.$this->nombre($x).' tiene '.$ids->count().' albaranes distintos en sus PPQ: elegí a mano en Cobros cuál va con el CCF nuevo.';
            }
            $id = $ids->first();
        }
        if ($id === null) {
            return null;
        }

        $albaran = PpqAlbaran::whereKey($id)->when($bloquear, fn (Builder $q) => $q->lockForUpdate())->first();
        if ($albaran === null || ! $albaran->esDeEntrega()) {
            return 'El albarán del '.$this->nombre($x).' no es de entrega (AC01): pasalo a mano en Cobros.';
        }

        return $albaran;
    }

    /**
     * Lo que en Cobros impide mover el AC01 de X a Y, o null si se puede. Las AC04 de X que ya
     * tienen su nota entre las parciales descontadas con las que se refacturó no frenan: esa
     * devolución ya se acreditó y se cobró, y se queda con X.
     *
     * @param  list<int>  $previas  ids de esas notas
     */
    private function motivoParaNoPasar(Dte $x, Dte $y, ?CobroDocumento $docX, ?CobroDocumento $docY, PpqAlbaran $albaran, array $previas): ?string
    {
        // Ya está en Y y no en X (una refacturación anterior con el mismo Y lo pasó): no hay
        // nada que mover, aunque Y ya esté presentado.
        if ($docY !== null && (int) $docY->ppq_albaran_id === (int) $albaran->id && (int) $docX?->ppq_albaran_id !== (int) $albaran->id) {
            return null;
        }
        if ($docX !== null) {
            $saldados = CobroDocumento::idsSaldadosConNcEntre(CobroDocumento::whereKey($docX->id));
            if (! in_array((int) $docX->id, $saldados, true) || $docX->tienePagosEnRevision()) {
                return 'El '.$this->nombre($x).' tiene pagos o pagos en revisión en Cobros: su albarán no se mueve. Resolvelo en Cobros.';
            }
            $devoluciones = app(DevolucionesAlbaran::class);
            $ac04 = $devoluciones->vinculadas($docX);
            $resueltas = $devoluciones->ncPorAlbaran($ac04)->filter(fn (DteAlbaran $a) => in_array((int) $a->dte_id, $previas, true));
            if ($ac04->reject(fn (PpqAlbaran $a) => $resueltas->has($a->numero_albaran))->isNotEmpty()) {
                return 'El '.$this->nombre($x).' tiene devoluciones (AC04) vinculadas: pasá el albarán a mano en Cobros.';
            }
        }
        if ($docY === null) {
            return 'El '.$this->nombre($y).' todavía no está en Cobros: cuando entre, falta tocar «Pasar el albarán al CCF nuevo».';
        }
        if (! app(VinculadorAlbaranes::class)->albaranMovible($docY)) {
            return 'El '.$this->nombre($y).' ya está en una solicitud o tiene pagos en Cobros: su albarán no se cambia desde acá.';
        }
        if ($docY->ppq_albaran_id !== null && (int) $docY->ppq_albaran_id !== (int) $albaran->id) {
            return 'El '.$this->nombre($y).' ya tiene otro albarán en Cobros: revisá cuál es el correcto.';
        }
        $tercero = CobroDocumento::where('ppq_albaran_id', $albaran->id)->whereKeyNot(array_filter([$docX?->id, $docY->id]))->first();
        if ($tercero !== null) {
            return 'El albarán '.$albaran->numero_albaran.' ya está vinculado a '.$tercero->correlativoCorto().' en Cobros: revisalo a mano.';
        }

        return null;
    }

    /** Suelta el AC01 de X, con los mismos campos que la liberación de un CCF invalidado, y deja rastro. */
    private function soltar(CobroDocumento $docX, PpqAlbaran $albaran, Dte $y, Dte $z, User $quien): void
    {
        $docX->forceFill([
            'ppq_albaran_id' => null,
            'vinculacion_estado' => EstadoVinculacionAlbaran::SinAlbaran->value,
            'vinculacion_motivo' => 'Albarán pasado al CCF '.$y->correlativoCorto().': se refacturó con la NC '.$z->correlativoCorto().'.',
            'vinculado_en' => now(),
        ])->save();

        $docX->eventos()->create([
            'tipo' => TipoEventoCobro::Vinculacion->value,
            'origen' => 'manual',
            'fecha' => today()->toDateString(),
            'detalle' => 'Albarán '.$albaran->numero_albaran.' → ninguno: pasó al CCF '.$y->correlativoCorto()
                .', que refactura a este (NC '.$z->correlativoCorto().').',
            'user_id' => $quien->id,
            'datos' => [
                'albaran_anterior_id' => $albaran->id,
                'albaran_anterior' => $albaran->numero_albaran,
                'albaran_id' => null,
                'ccf_nuevo_id' => $y->id,
                'nc_id' => $z->id,
            ],
        ]);

        activity('cobros_vinculacion')->performedOn($docX)->causedBy($quien)
            ->withProperties(['albaran_id' => $albaran->id, 'ccf_nuevo_id' => $y->id, 'nc_id' => $z->id])
            ->log('pasó el albarán al CCF que refactura este CCF');
    }

    /** Quien tocó «Refacturar»: en su nombre se vincula el albarán cuando lo pasa la aceptación. */
    private function quienRefacturo(Dte $x): ?User
    {
        $causante = Activity::query()->where('log_name', CopiaDeAceptadoTardio::BITACORA)
            ->where('description', self::REFACTURADO)->where('subject_type', $x->getMorphClass())->where('subject_id', $x->id)
            ->orderByDesc('id')->value('causer_id');

        return $causante !== null ? User::find($causante) : null;
    }

    // ─────────────────────────── Candados ───────────────────────────

    /**
     * Por qué este documento no se puede generar, o null si se puede. Una nota que anula un
     * CCF refacturado tiene que seguir dejándolo en $0.00 sola, y el CCF nuevo en borrador
     * tiene que seguir siendo la misma venta: alguien pudo editarlos después de prepararlos, y
     * un pago de Cobros pudo deshacerse o llegar otra nota después de generarlos. Lo llaman,
     * junto al freno de las copias, la generación, la firma, la transmisión y los lotes de
     * contingencia ({@see DteGeneracionService}, {@see DteFirmaService},
     * {@see DteTransmisionService}, {@see DteTransmisionResiliente}, {@see LoteDteService}).
     */
    public function motivoParaNoEmitir(Dte $dte): ?string
    {
        if (! $dte->exists || ! in_array($dte->getAttribute('tipo_dte'), [TipoDte::CreditoFiscal, TipoDte::NotaCredito], true)) {
            return null;
        }

        $anotacion = $this->anotaciones($dte, [self::REFACTURA, self::ANULA])->last();
        $x = $anotacion !== null ? Dte::withTrashed()->find((int) ($anotacion->properties['ccf_id'] ?? 0)) : null;
        if ($x === null) {
            return null;
        }

        // Si X se volvió a refacturar con otro par, este quedó de una vez anterior: emitirlo
        // facturaría (o anularía) la venta dos veces. Manda la última refacturación de X.
        $esNota = $anotacion->description === self::ANULA;
        $refacturado = $this->anotaciones($x, [self::REFACTURADO])->last();
        $actual = $refacturado?->properties[$esNota ? 'nc_id' : 'ccf_nuevo_id'] ?? null;
        if ($actual !== null && (int) $actual !== (int) $dte->id) {
            $otro = Dte::withTrashed()->find((int) $actual);
            $ahora = $otro !== null ? ' (ahora es '.($esNota ? 'la ' : 'el ').$this->nombre($otro).')' : '';

            return $esNota
                ? 'Esta nota ya no es la de la refacturación del '.$this->nombre($x).$ahora.': borrala para no anularlo dos veces.'
                : 'Este CCF ya no es el CCF nuevo de la refacturación del '.$this->nombre($x).$ahora.': borralo para no facturar la venta dos veces.';
        }

        if ($esNota) {
            // Las otras notas vigentes de X tienen que ser las mismas que al refacturar: las
            // parciales ya descontadas con las que se contó, o ninguna.
            $previas = array_map('intval', $refacturado?->properties['notas_previas'] ?? []);
            $otras = $this->saldos->notasVigentes($x)->reject(fn (Dte $nc) => $nc->id === $dte->id)->values();
            if ($nueva = $otras->first(fn (Dte $nc) => ! in_array($nc->id, $previas, true))) {
                return 'La '.$this->nombre($nueva).' ($'.number_format((float) $nueva->total_pagar, 2).') ya descuenta del '.$this->nombre($x)
                    .' desde que se refacturó: esta nota ya no lo deja en $0.00. Borrala y volvé a tocar «Refacturar» en la ficha de ese CCF.';
            }
            if (($caida = collect($previas)->first(fn (int $id) => ! $otras->contains('id', $id))) !== null) {
                $cayo = Dte::withTrashed()->find($caida);

                return ($cayo !== null ? 'La '.$this->nombre($cayo) : 'Una nota parcial').', con la que se contó al refacturar el '.$this->nombre($x)
                    .', ya no vale: esta nota, hecha por lo que le faltaba, ya no lo deja en $0.00. Borrala y volvé a tocar «Refacturar» en la ficha de ese CCF.';
            }
            if ($diferencias = $this->comparar($dte, $this->loQueFalta($x, $otras))) {
                return 'Esta nota anula el '.$this->nombre($x).' para refacturarlo y ya no lo deja en $0.00 (cambió: '
                    .implode(', ', $diferencias).'). Borrala y volvé a tocar «Refacturar» en la ficha de ese CCF.';
            }

            return $this->motivoPorNotasPrevias($x, $otras, alEmitir: true) ?? $this->motivoPorPagos($x, alEmitir: true);
        }

        if (! $this->mismaVenta($dte, $x)) {
            return 'Este CCF refactura el '.$this->nombre($x).' y ya no es del mismo cliente, sala u orden de compra. '
                .'Corregilo, o borralo y volvé a refacturar.';
        }
        if ($diferencias = $this->diferencias($dte, $x)) {
            return 'Este CCF refactura el '.$this->nombre($x).' y ya no tiene sus mismos montos (cambió: '
                .implode(', ', $diferencias).'). Corregilo para que sea la misma venta, o borralo y volvé a refacturar.';
        }

        return null;
    }

    /** Por qué X no se puede duplicar, o null si se puede: ya tiene un CCF nuevo que vale. */
    public function motivoParaNoDuplicar(Dte $dte): ?string
    {
        $nuevo = $dte->exists ? $this->ccfNuevoVivo($dte) : null;

        return $nuevo === null ? null
            : 'Este CCF ya se refacturó en el '.$this->nombre($nuevo).': otra copia facturaría la venta dos veces.';
    }

    /**
     * Por qué X no lleva otra nota de crédito, o null si puede: mientras se refactura, la que
     * lo anula es la de la refacturación. Lo llama {@see DteBorradorService::crearNotaCredito()}.
     */
    public function motivoParaOtraNota(Dte $ccf): ?string
    {
        $vigente = $ccf->exists ? $this->vigente($ccf) : null;
        if ($vigente === null) {
            return null;
        }

        return 'Este CCF se está refacturando con la '.$this->nombre($vigente['nc']).': '
            .($vigente['nc']->esEditable() ? 'seguí desde esa nota, o borrala antes de hacer otra.' : 'esa nota ya lo anula y no lleva otra.');
    }

    // ─────────────────────────── Lecturas ───────────────────────────

    /**
     * Lo que la ficha necesita saber de este documento: qué papel tiene en una refacturación
     * (`rol`: 'refacturado' si es X, 'refactura' si es Y, 'anula' si es Z) y los otros dos.
     * `notas_previas` (ids de las parciales ya descontadas con las que se contó) se sabe desde X
     * y desde la nota. `completada`, `albaran_pasado` y `motivo` solo desde X; `completada` es de ESTE
     * par (Y y Z, los dos): si se refacturó otra vez porque el primer par se cayó, la anterior
     * no cuenta. `albaran_pasado`: al completarse, X tenía un albarán y pasó a Y (sin albarán,
     * queda completa igual y no hubo nada que pasar). Una consulta a la bitácora; otra para los
     * documentos, solo si hay algo.
     *
     * @return array{rol: string, ccf: ?Dte, ccf_nuevo: ?Dte, nc: ?Dte, completada: bool, albaran_pasado: bool, motivo: ?string, notas_previas: list<int>}|null
     */
    public function deDocumento(Dte $dte): ?array
    {
        if (! $dte->exists) {
            return null;
        }

        $anotaciones = $this->anotaciones($dte, [self::REFACTURADO, self::REFACTURA, self::ANULA, self::COMPLETADA]);
        $ultima = $anotaciones->whereIn('description', [self::REFACTURADO, self::REFACTURA, self::ANULA])->last();
        if ($ultima === null) {
            return null;
        }

        $datos = $ultima->properties;
        $ids = array_filter([(int) ($datos['ccf_id'] ?? 0), (int) ($datos['ccf_nuevo_id'] ?? 0), (int) ($datos['nc_id'] ?? 0)]);
        $docs = Dte::withTrashed()->whereKey($ids)->get()->keyBy('id');
        $doc = fn (string $clave) => $docs->get((int) ($datos[$clave] ?? 0));

        // La nota que anula: las parciales con las que se contó están en la anotación de X.
        $previas = match ($ultima->description) {
            self::REFACTURADO => $datos['notas_previas'] ?? [],
            self::ANULA => $doc('ccf_id') === null ? [] : ($this->anotaciones($doc('ccf_id'), [self::REFACTURADO])
                ->last(fn (Activity $a) => (int) ($a->properties['nc_id'] ?? 0) === (int) $dte->id)?->properties['notas_previas'] ?? []),
            default => [],
        };

        $completada = $ultima->description !== self::REFACTURADO ? null
            : $anotaciones->last(fn (Activity $a) => $a->description === self::COMPLETADA
                && (int) ($a->properties['ccf_nuevo_id'] ?? 0) === (int) ($datos['ccf_nuevo_id'] ?? 0)
                && (int) ($a->properties['nc_id'] ?? 0) === (int) ($datos['nc_id'] ?? 0));

        return match ($ultima->description) {
            self::REFACTURADO => ['rol' => 'refacturado', 'ccf' => $dte, 'ccf_nuevo' => $doc('ccf_nuevo_id'), 'nc' => $doc('nc_id'),
                'completada' => $completada !== null, 'albaran_pasado' => ($completada?->properties['albaran_id'] ?? null) !== null,
                'motivo' => $datos['motivo'] ?? null, 'notas_previas' => array_map('intval', $previas)],
            self::REFACTURA => ['rol' => 'refactura', 'ccf' => $doc('ccf_id'), 'ccf_nuevo' => $dte, 'nc' => null, 'completada' => false, 'albaran_pasado' => false, 'motivo' => null, 'notas_previas' => []],
            default => ['rol' => 'anula', 'ccf' => $doc('ccf_id'), 'ccf_nuevo' => $doc('ccf_nuevo_id'), 'nc' => $dte, 'completada' => false, 'albaran_pasado' => false, 'motivo' => null, 'notas_previas' => array_map('intval', $previas)],
        };
    }

    /** Subconsulta: ids de las notas que anulan un CCF refacturado. Para `whereNotIn('id', …)`. */
    public function ncAnuladoras(): Builder
    {
        return $this->sujetos(self::ANULA);
    }

    /**
     * Subconsulta: ids de los CCF refacturados cuyo albarán ya pasó al CCF nuevo, mientras el
     * CCF nuevo y la nota sigan valiendo (si se invalidan los dos, el viejo vuelve a valer solo
     * y a llevar su albarán). Para `whereNotIn('dte_id', …)`; si la columna admite NULL, junto
     * a `whereNull`, porque un NULL fuera del NOT IN también se descarta.
     */
    public function ccfRefacturados(): Builder
    {
        return $this->sujetos(self::COMPLETADA)
            ->whereIn('properties->ccf_nuevo_id', Dte::query()->select('id')->cuentaComoFacturado())
            ->whereIn('properties->nc_id', Dte::query()->select('id')->cuentaComoFacturado());
    }

    /**
     * Subconsulta: ids de los CCF que se están refacturando o ya se refacturaron, mientras su
     * CCF nuevo siga valiendo ({@see ccfNuevoVivo()}): la venta está en el CCF nuevo, así que
     * el viejo no entra a un PPQ. Para `whereNotIn('dte_id', …)`, como {@see ccfRefacturados()}.
     */
    public function ccfEnRefacturacion(): Builder
    {
        return $this->sujetos(self::REFACTURADO)
            ->whereIn('properties->ccf_nuevo_id', Dte::query()->select('id')->cuentaComoFacturado());
    }

    /**
     * Si este CCF ya se refacturó del todo (su albarán pasó al CCF nuevo, y el CCF nuevo y la
     * nota siguen valiendo), el nombre del CCF nuevo para decírselo a la persona («CCF 12»);
     * null si no. Una consulta a la bitácora; otra para los documentos, solo si hay algo.
     */
    public function refacturadoEn(?int $ccfId): ?string
    {
        $completadas = $ccfId === null ? collect() : Activity::query()
            ->where('log_name', CopiaDeAceptadoTardio::BITACORA)->where('description', self::COMPLETADA)
            ->where('subject_type', (new Dte)->getMorphClass())->where('subject_id', $ccfId)
            ->orderByDesc('id')->get(['id', 'properties']);
        if ($completadas->isEmpty()) {
            return null;
        }
        $ids = $completadas->flatMap(fn (Activity $a) => [(int) ($a->properties['ccf_nuevo_id'] ?? 0), (int) ($a->properties['nc_id'] ?? 0)]);
        $vivos = Dte::whereKey($ids->filter()->unique()->all())->cuentaComoFacturado()->get()->keyBy('id');
        $vigente = $completadas->first(fn (Activity $a) => $vivos->has((int) ($a->properties['ccf_nuevo_id'] ?? 0))
            && $vivos->has((int) ($a->properties['nc_id'] ?? 0)));

        return $vigente !== null ? $this->nombre($vivos->get((int) $vigente->properties['ccf_nuevo_id'])) : null;
    }

    /**
     * Los CCF que pueden ser el nuevo de X. Solo se PROPONEN: elige la persona, porque un
     * importe y una orden de compra iguales no prueban que sea la misma venta.
     *   · las copias de X (anotadas al duplicarlo), en cualquier estado;
     *   · los CCF del mismo cliente, sala y orden de compra, con el mismo total a pagar,
     *     hechos después de X.
     * Ni invalidados, ni rechazados, ni borrados, ni el CCF nuevo de otra refacturación, ni
     * uno con notas de crédito que ya le descuentan: ese no vale por toda la venta.
     *
     * @return Collection<int, Dte>
     */
    public function candidatos(Dte $ccf): Collection
    {
        $morph = $ccf->getMorphClass();
        $copias = Activity::query()->select('subject_id')->where('log_name', CopiaDeAceptadoTardio::BITACORA)
            ->where('description', CopiaDeAceptadoTardio::COPIADO)->where('subject_type', $morph)
            ->where('properties->original_id', $ccf->id)->whereNotNull('subject_id');
        $deOtra = $this->sujetos(self::REFACTURA)->where('properties->ccf_id', '!=', $ccf->id);

        $candidatos = Dte::query()
            ->where('tipo_dte', TipoDte::CreditoFiscal->value)
            ->whereKeyNot($ccf->id)
            ->cuentaComoFacturado()
            ->where(fn (Builder $q) => $q->whereIn('id', $copias)->orWhere(fn (Builder $igual) => $igual
                ->where('cliente_id', $ccf->cliente_id)
                ->where('cliente_sucursal_id', $ccf->cliente_sucursal_id)
                ->where('numero_orden_compra', $ccf->numero_orden_compra)
                ->where('total_pagar', $ccf->total_pagar)
                ->where('id', '>', $ccf->id)
                ->whereDate('fecha_emision', '>=', $ccf->fecha_emision)))
            ->whereNotIn('id', $deOtra)
            ->orderByDesc('id')
            ->get();
        $saldos = $this->saldos->saldos($candidatos);

        return $candidatos->filter(fn (Dte $y) => $this->sinNotas($y, $saldos[$y->id]))->values();
    }

    /** El CCF no tiene notas de crédito que le descuenten: su saldo es todo su total. */
    private function sinNotas(Dte $ccf, ?string $saldo = null): bool
    {
        return Dinero::comparar($saldo ?? $this->saldos->saldo($ccf), Dinero::redondear($ccf->monto_total_operacion ?? '0')) === 0;
    }

    /**
     * La nota que X ya tiene y que sirve para refacturarlo: su última vigente, si es la que lo
     * anula ({@see motivoNotaElegida()}). Ninguna, o esa.
     *
     * @return Collection<int, Dte>
     */
    public function ncCandidatas(Dte $ccf): Collection
    {
        $vigentes = $this->saldos->notasVigentes($ccf);
        $ultima = $vigentes->sortBy('id')->last();

        return $ultima !== null && $this->motivoNotaElegida($ccf, $ultima, $vigentes) === null ? collect([$ultima]) : collect();
    }

    /**
     * Lo que la sección «Refacturar» de la ficha dice antes del toque, sin crear nada: las
     * notas vigentes que quedan como están (sin la ya hecha que se ofrece, `$notaHecha`), por
     * qué no se puede refacturar si alguna no sirve ({@see motivoPorNotasPrevias()}) o la nota
     * no cabe ({@see motivoPorLoQueFalta()}), el total a pagar de la nota que se haría
     * ({@see loQueFalta()}), la resta a la vista (el total a pagar de X menos el de las
     * previas, que no es el de la nota: cada una retiene sobre su base) y lo que le queda a X
     * después de todas (el centavo que el redondeo del IVA no deja anular, o nada).
     *
     * @return array{previas: Collection<int, Dte>, motivo: ?string, monto: string, resta: string, residuo: string}
     */
    public function notasPrevias(Dte $x, ?Dte $notaHecha): array
    {
        $previas = $this->saldos->notasVigentes($x)->reject(fn (Dte $nc) => $nc->id === $notaHecha?->id)->values();
        $falta = $this->loQueFalta($x, $previas);

        return [
            'previas' => $previas,
            // Ser candidata ya exige que las demás estén descontadas.
            'motivo' => $notaHecha !== null ? null : ($this->motivoPorNotasPrevias($x, $previas) ?? $this->motivoPorLoQueFalta($x, $previas)),
            'monto' => $falta['total a pagar'],
            'resta' => $this->residuo($x, $previas, 'total_pagar'),
            'residuo' => Dinero::redondear(Dinero::restar($this->residuo($x, $previas), $falta['total'])),
        ];
    }

    /**
     * Lo que le queda a X después de estas notas: en su total o en otra columna (por ejemplo,
     * la retención).
     *
     * @param  Collection<int, Dte>  $notas
     */
    public function residuo(Dte $x, Collection $notas, string $columna = 'monto_total_operacion'): string
    {
        return Dinero::redondear($notas->reduce(fn (string $queda, Dte $nc) => Dinero::restar($queda, (string) ($nc->getAttribute($columna) ?? '0')),
            (string) ($x->getAttribute($columna) ?? '0')));
    }

    /**
     * En qué no cuadra `$doc` con el CCF: los montos NETOS de cada bolsa, el IVA, la retención
     * y los totales. El subtotal y los totales por bolsa no se comparan: son antes del
     * descuento global, y la nota puede llevar otro porcentaje que el CCF.
     *
     * @return list<string> las etiquetas de lo que no cuadra; vacío si cuadra
     */
    public function diferencias(Dte $doc, Dte $ccf): array
    {
        return $this->comparar($doc, $this->montos($ccf));
    }

    /**
     * Lo que tiene que llevar la nota que deja X en $0.00, con las etiquetas de
     * {@see diferencias()}: sin notas previas, X entero; con ellas, cada bolsa neta de X menos
     * la de las notas. El IVA y la retención los calcula la nota sobre su propio gravado, como
     * cualquier nota:
     *   · el IVA es el 13 % de su gravado, redondeado, y no siempre da el IVA de X menos el de
     *     las notas. Si da un centavo más, la nota pasaría el IVA que le queda a X: el gravado
     *     baja de a un centavo hasta que no lo pase. X queda con lo que el redondeo no deja
     *     anular (un centavo, por lo general; {@see notasPrevias()} lo dice);
     *   · la retención no se resta: cada nota retiene por su propia base (si el CCF retuvo y la
     *     base pasa del umbral, como en DteBorradorService), así que una parcial chica no retiene
     *     y la nota por lo que falta retiene sobre su base. Si no cabe, no se refactura
     *     ({@see motivoPorLoQueFalta()}).
     * El total es la suma de las bolsas y el IVA; el total a pagar, el total menos la retención.
     *
     * @param  Collection<int, Dte>  $previas
     * @return array<string, string> etiqueta => monto
     */
    public function loQueFalta(Dte $x, Collection $previas): array
    {
        $falta = $this->montos($x);
        if ($previas->isEmpty()) {
            return $falta;
        }

        foreach ($previas as $nc) {
            foreach ($this->montos($nc) as $etiqueta => $monto) {
                $falta[$etiqueta] = Dinero::redondear(Dinero::restar($falta[$etiqueta], $monto));
            }
        }
        $tasa = (string) config('dte.iva_tasa', 0.13);
        $iva = fn (string $gravado) => Dinero::redondear(Dinero::multiplicar($gravado, $tasa));
        while (Dinero::comparar($falta['gravado'], '0') > 0 && Dinero::comparar($iva($falta['gravado']), $falta['IVA']) > 0) {
            $falta['gravado'] = Dinero::redondear(Dinero::restar($falta['gravado'], '0.01'));
        }
        $falta['IVA'] = Dinero::comparar($falta['gravado'], '0') > 0 ? $iva($falta['gravado']) : '0.00';
        $falta['total'] = Dinero::redondear(Dinero::sumar(Dinero::sumar($falta['gravado'], $falta['IVA']),
            Dinero::sumar($falta['exento'], $falta['no sujeto'])));
        $retiene = (bool) $x->aplica_retencion_iva
            && Dinero::comparar($falta['gravado'], (string) config('dte.retencion_iva_umbral', 100)) > 0;
        $falta['IVA retenido'] = $retiene
            ? Dinero::redondear(Dinero::multiplicar($falta['gravado'], (string) config('dte.retencion_iva_tasa', 0.01)))
            : '0.00';
        $falta['total a pagar'] = Dinero::redondear(Dinero::restar($falta['total'], $falta['IVA retenido']));

        return $falta;
    }

    /**
     * Los montos que se comparan de un CCF o una nota, redondeados.
     *
     * @return array<string, string> etiqueta => monto
     */
    private function montos(Dte $d): array
    {
        return array_map(fn (string $monto) => Dinero::redondear($monto), [
            'gravado' => Dinero::restar($d->total_gravado ?? '0', $d->descuento_gravado ?? '0'),
            'exento' => Dinero::restar($d->total_exento ?? '0', $d->descuento_exento ?? '0'),
            'no sujeto' => Dinero::restar($d->total_no_sujeto ?? '0', $d->descuento_no_sujeto ?? '0'),
            'IVA' => (string) ($d->iva ?? '0'),
            'IVA retenido' => (string) ($d->iva_retenido ?? '0'),
            'total' => (string) ($d->monto_total_operacion ?? '0'),
            'total a pagar' => (string) ($d->total_pagar ?? '0'),
        ]);
    }

    /**
     * En qué no cuadra `$doc` con los montos esperados.
     *
     * @param  array<string, string>  $esperado  etiqueta => monto
     * @return list<string>
     */
    private function comparar(Dte $doc, array $esperado): array
    {
        $montos = $this->montos($doc);

        return array_keys(array_filter($esperado, fn (string $monto, string $etiqueta) => Dinero::comparar($montos[$etiqueta], $monto) !== 0, ARRAY_FILTER_USE_BOTH));
    }

    // ─────────────────────────── Internos ───────────────────────────

    /**
     * La refacturación vigente de X: la última anotada cuyo CCF nuevo y nota siguen vivos (ni
     * borrados, ni invalidados, ni rechazados).
     *
     * @return array{ccf_nuevo: Dte, nc: Dte}|null
     */
    private function vigente(Dte $x): ?array
    {
        $anotaciones = $this->anotaciones($x, [self::REFACTURADO]);
        if ($anotaciones->isEmpty()) {
            return null;
        }

        $ids = $anotaciones->flatMap(fn (Activity $a) => [(int) ($a->properties['ccf_nuevo_id'] ?? 0), (int) ($a->properties['nc_id'] ?? 0)]);
        $docs = Dte::whereKey($ids->filter()->unique()->all())->get()->keyBy('id');

        foreach ($anotaciones->reverse() as $anotacion) {
            $y = $docs->get((int) ($anotacion->properties['ccf_nuevo_id'] ?? 0));
            $z = $docs->get((int) ($anotacion->properties['nc_id'] ?? 0));
            if ($y?->sigueFacturado() && $z?->sigueFacturado()) {
                return ['ccf_nuevo' => $y, 'nc' => $z];
            }
        }

        return null;
    }

    /**
     * El CCF nuevo de alguna refacturación de X que todavía vale (ni borrado, ni rechazado,
     * ni invalidado), aunque su nota se haya caído: mientras exista, la venta está en él. El
     * más reciente; null si no hay. Lo mismo que {@see ccfEnRefacturacion()}, para uno solo.
     */
    public function ccfNuevoVivo(Dte $x): ?Dte
    {
        $ids = $this->anotaciones($x, [self::REFACTURADO])
            ->map(fn (Activity $a) => (int) ($a->properties['ccf_nuevo_id'] ?? 0))->filter();
        if ($ids->isEmpty()) {
            return null;
        }

        $vivos = Dte::whereKey($ids->unique()->all())->cuentaComoFacturado()->get()->keyBy('id');

        return $vivos->get($ids->reverse()->first(fn (int $id) => $vivos->has($id)));
    }

    /**
     * X está en Cobros o viajó en un PPQ: entonces tiene (o puede tener) un albarán de entrega
     * que pasa al CCF nuevo. Un cliente sin Cobros no tiene nada que pasar. Para los textos.
     */
    public function llevaCobros(Dte $x): bool
    {
        return CobroDocumento::where('dte_id', $x->id)->where('tipo_dte', TipoDte::CreditoFiscal->value)->exists()
            || PpqItem::whereHas('lote')->where('tipo_dte', TipoDte::CreditoFiscal->value)->where('dte_id', $x->id)->exists();
    }

    /** El primer PPQ que todavía admite cambios y tiene a este documento. */
    private function loteEditable(Dte $dte): ?PpqLote
    {
        $lotes = app(NcPosterioresLotePpq::class);

        return PpqLote::whereHas('items', fn ($q) => $q->where('tipo_dte', $dte->getAttribute('tipo_dte')->value)->where('dte_id', $dte->id))
            ->orderBy('id')->get()
            ->first(fn (PpqLote $lote) => $lotes->admite($lote));
    }

    /** Mismo cliente, sala y orden de compra que X. */
    private function mismaVenta(Dte $y, Dte $x): bool
    {
        return (int) $y->cliente_id === (int) $x->cliente_id
            && (int) $y->cliente_sucursal_id === (int) $x->cliente_sucursal_id
            && (string) $y->numero_orden_compra === (string) $x->numero_orden_compra;
    }

    private function anotar(Dte $dte, string $descripcion, array $datos, ?User $usuario): void
    {
        activity(CopiaDeAceptadoTardio::BITACORA)->performedOn($dte)->causedBy($usuario)->withProperties($datos)->log($descripcion);
    }

    /**
     * @param  list<string>  $descripciones
     * @return Collection<int, Activity>
     */
    private function anotaciones(Dte $dte, array $descripciones): Collection
    {
        return Activity::query()
            ->where('log_name', CopiaDeAceptadoTardio::BITACORA)
            ->where('subject_type', $dte->getMorphClass())
            ->where('subject_id', $dte->id)
            ->whereIn('description', $descripciones)
            ->orderBy('id')
            ->get(['id', 'description', 'properties']);
    }

    /** Los documentos con esta anotación. Sin NULL: dentro de un NOT IN anularía el filtro entero. */
    private function sujetos(string $descripcion): Builder
    {
        return Activity::query()->select('subject_id')
            ->where('log_name', CopiaDeAceptadoTardio::BITACORA)
            ->where('description', $descripcion)
            ->where('subject_type', (new Dte)->getMorphClass())
            ->whereNotNull('subject_id');
    }

    /** «CCF 450» o «NC 12» con número de control; «CCF borrador #id» sin él. */
    public function nombre(Dte $dte): string
    {
        $tipo = $dte->getAttribute('tipo_dte') === TipoDte::NotaCredito ? 'NC' : 'CCF';

        return filled($dte->numero_control) ? $tipo.' '.$dte->correlativoCorto() : $tipo.' borrador #'.$dte->id;
    }

    /**
     * «la NC 12» o «la NC 12 y la NC 13».
     *
     * @param  Collection<int, Dte>  $notas
     */
    public function nombres(Collection $notas): string
    {
        return $notas->map(fn (Dte $nc) => 'la '.$this->nombre($nc))->implode(' y ');
    }

    /** El número que va en un documento fiscal: el de control, completo. */
    private function numeroFiscal(Dte $dte): string
    {
        return $dte->numero_control ?? $dte->numero_interno ?? '#'.$dte->id;
    }

    /** @throws ValidationException */
    private function rechazar(string $campo, string $mensaje): never
    {
        throw ValidationException::withMessages([$campo => $mensaje]);
    }
}

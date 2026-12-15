<?php

namespace App\Services\Cobros;

use App\Enums\Cobros\EstadoPagoCobro;
use App\Enums\EstadoDte;
use App\Models\Cobros\CobroDocumento;
use App\Models\Dte;
use App\Models\PpqItem;
use App\Support\Dinero;
use App\Support\EjercicioControl;
use App\Support\IdentidadPpq;
use Illuminate\Support\Collection;

/**
 * ¿El cliente ya descontó esta NC en el pago NETO de su CCF? La única respuesta para la lista
 * de lo que no cuadra del TXT ({@see PendientesDelTxt}, que es también la regla de «Dejar
 * listos», {@see ReenviarPendientesTxt}) y para el Excel «desde inicio» ({@see EstadoCobroDesdeInicio}).
 *
 * El TXT de pagos llega en dos formatos ({@see CobroDocumento::facturadoEfectivo()}). En el
 * separado la NC trae su propia línea y queda conciliada en su renglón: eso lo miran los
 * llamadores, como siempre. En el neto hay una sola línea CF por el CCF menos sus NC y la NC
 * no trae línea. Acá: si lo que el TXT pagó del CCF en un lote cuadra, con la tolerancia de
 * Cobros ({@see CobroDocumento::estadoDePago()}), con el CCF menos sus NC de ESE lote, y no
 * con el CCF completo, esas NC ya se descontaron. Pagado por el CCF completo, la NC sigue
 * pendiente; un pago que no cuadra con ninguno de los dos también (se revisa a mano).
 *
 * Solo lee. Un renglón sin `dte_id` (snapshot de Gmail) se cruza con su DTE local por número
 * y ejercicio ({@see IdentidadPpq::dtesLocales()}): la NC, para saber de qué CCF es, y el CCF,
 * por el número de ese CCF. Sin DTE local de la NC no se sabe de qué CCF es y no entra.
 */
class NcDescontadaEnPagoNeto
{
    /**
     * @param  Collection<int, PpqItem>  $items  renglones de uno o varios lotes
     * @return array<int, true> dte_id de las NC descontadas en el pago neto de su CCF
     */
    public function enLotes(Collection $items): array
    {
        // La NC de cada renglón (id del renglón => id de la NC), por su dte_id o por número y ejercicio.
        $filasNc = $items->filter(fn (PpqItem $i) => $i->esNc());
        $locales = IdentidadPpq::dtesLocales($filasNc->whereNull('dte_id')->map(fn (PpqItem $i) => [$i->numero_control, $i->getAttribute('ejercicio_control')]));
        $ncDe = $filasNc->mapWithKeys(fn (PpqItem $i) => [$i->id => $i->dte_id
            ?? ($locales[EjercicioControl::llave($i->numero_control, $i->getAttribute('ejercicio_control'))] ?? null)?->id])->filter()->all();
        if ($ncDe === []) {
            return [];
        }
        // NC vigentes y de su CCF (id y llave de número y ejercicio). Las de pronto pago no: van en
        // la línea QD, no en la del CCF.
        $ccfDe = Dte::sinNcProntoPago()->whereKey(array_values(array_unique($ncDe)))->where('tipo_dte', '05')
            ->where('estado', '!=', EstadoDte::Invalidado->value)->whereNotNull('dte_relacionado_id')
            ->with('dteRelacionado:id,numero_control,fecha_emision')->get(['id', 'dte_relacionado_id'])
            ->mapWithKeys(fn (Dte $nc) => [$nc->id => ['id' => (int) $nc->dte_relacionado_id, 'llave' => $nc->dteRelacionado === null ? null
                : EjercicioControl::llave($nc->dteRelacionado->getAttribute('numero_control'), EjercicioControl::de($nc->dteRelacionado->getAttribute('fecha_emision')))]])
            ->all();

        $descontadas = [];
        foreach ($items->groupBy('ppq_lote_id') as $delLote) {
            foreach ($delLote as $ccf) {
                if ($ccf->esNc() || ! $ccf->tieneCobroRegistrado() || $ccf->monto_pagado === null) {
                    continue;
                }
                // Las NC de este CCF: por su dte_id o, en un renglón sin él, por número y ejercicio.
                $llave = EjercicioControl::llave($ccf->numero_control, $ccf->getAttribute('ejercicio_control'));
                $notas = $delLote->filter(function (PpqItem $i) use ($ncDe, $ccfDe, $ccf, $llave) {
                    $suCcf = isset($ncDe[$i->id]) ? ($ccfDe[$ncDe[$i->id]] ?? null) : null;

                    return $suCcf !== null && ($ccf->dte_id !== null ? $suCcf['id'] === (int) $ccf->dte_id
                        : $llave !== null && $suCcf['llave'] === $llave);
                });
                if ($notas->isEmpty()) {
                    continue;
                }
                $total = Dinero::redondear($ccf->monto_dte ?? '0');
                $neto = $notas->reduce(fn (string $saldo, PpqItem $nota) => Dinero::restar($saldo, $nota->monto_dte ?? '0'), $total);
                if (CobroDocumento::estadoDePago($neto, $ccf->monto_pagado) === EstadoPagoCobro::Pagado
                    && CobroDocumento::estadoDePago($total, $ccf->monto_pagado) !== EstadoPagoCobro::Pagado) {
                    foreach ($notas as $nota) {
                        $descontadas[(int) $ncDe[$nota->id]] = true;
                    }
                }
            }
        }

        return $descontadas;
    }
}

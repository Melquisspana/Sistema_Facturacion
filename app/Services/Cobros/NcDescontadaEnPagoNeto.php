<?php

namespace App\Services\Cobros;

use App\Enums\Cobros\EstadoPagoCobro;
use App\Enums\EstadoDte;
use App\Models\Cobros\CobroDocumento;
use App\Models\Dte;
use App\Models\PpqItem;
use App\Support\Dinero;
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
 * Solo lee. Los renglones sin `dte_id` no entran: sin el DTE no se sabe de qué CCF es la NC.
 */
class NcDescontadaEnPagoNeto
{
    /**
     * @param  Collection<int, PpqItem>  $items  renglones de uno o varios lotes
     * @return array<int, true> dte_id de las NC descontadas en el pago neto de su CCF
     */
    public function enLotes(Collection $items): array
    {
        $ncIds = $items->filter(fn (PpqItem $i) => $i->esNc() && $i->dte_id !== null)->pluck('dte_id')->unique()->values();
        if ($ncIds->isEmpty()) {
            return [];
        }
        // NC vigentes y de su CCF. Las de pronto pago no: van en la línea QD, no en la del CCF.
        $ccfDe = Dte::sinNcProntoPago()->whereKey($ncIds->all())->where('tipo_dte', '05')
            ->where('estado', '!=', EstadoDte::Invalidado->value)->whereNotNull('dte_relacionado_id')
            ->pluck('dte_relacionado_id', 'id');

        $descontadas = [];
        foreach ($items->groupBy('ppq_lote_id') as $delLote) {
            foreach ($delLote as $ccf) {
                if ($ccf->esNc() || $ccf->dte_id === null || ! $ccf->tieneCobroRegistrado() || $ccf->monto_pagado === null) {
                    continue;
                }
                $notas = $delLote->filter(fn (PpqItem $i) => $i->esNc() && (int) ($ccfDe[$i->dte_id] ?? 0) === (int) $ccf->dte_id);
                if ($notas->isEmpty()) {
                    continue;
                }
                $total = Dinero::redondear($ccf->monto_dte ?? '0');
                $neto = $notas->reduce(fn (string $saldo, PpqItem $nota) => Dinero::restar($saldo, $nota->monto_dte ?? '0'), $total);
                if (CobroDocumento::estadoDePago($neto, $ccf->monto_pagado) === EstadoPagoCobro::Pagado
                    && CobroDocumento::estadoDePago($total, $ccf->monto_pagado) !== EstadoPagoCobro::Pagado) {
                    foreach ($notas as $nota) {
                        $descontadas[(int) $nota->dte_id] = true;
                    }
                }
            }
        }

        return $descontadas;
    }
}

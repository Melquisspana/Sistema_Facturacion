<?php

namespace App\Services\Planilla;

use App\Models\Planilla\PlanillaAnticipo;
use App\Models\Planilla\PlanillaEmpleado;
use App\Services\Gastos\Dinero;

/**
 * Los datos del comprobante de adelanto, y en particular su resta.
 *
 * ═══════ La resta, que es lo único delicado ═══════
 *
 *     saldo pendiente anterior  +  este adelanto  =  nuevo saldo por descontar
 *
 * «Pendiente anterior» NO es la suma de lo que se le ha adelantado alguna vez. Es lo
 * que queda vivo: importe menos lo ya recuperado, anticipo por anticipo. La diferencia
 * no es cosmética —es la diferencia entre un papel correcto y uno que le reclama a la
 * persona dinero que ya devolvió—.
 *
 * Ejemplo del caso que lo destapa: se le adelantaron 60, se le descontaron 20 en la
 * quincena pasada y hoy se le entregan 40.
 *
 *     por suma de adelantos (MAL):   60 + 40 = 100
 *     por saldo pendiente (BIEN):    40 + 40 =  80
 *
 * El anticipo del que ya se recuperó todo desaparece de la cuenta: su pendiente es
 * cero y no tiene por qué seguir apareciendo.
 *
 * ═══════ Reimprimirlo da el mismo papel ═══════
 *
 * La resta es la del día en que se entregó, que es la que se firmó: no cuenta los
 * adelantos anotados después ni lo que se descontó desde entonces. Si algo se descontó,
 * va dicho aparte, con lo que queda hoy, para que la suma cierre siempre. La cambia
 * solo lo que deshace algo de antes: anular la planilla que descontó, o borrar o revertir
 * un adelanto anterior.
 *
 * ═══════ El dinero se registra UNA vez ═══════
 *
 * Este servicio no mueve dinero: lee. Entregar el adelanto crea un pago de Gastos
 * —el dinero que sale hoy— y la ficha del anticipo enlazada a ese pago. Cuando después
 * se descuenta en una quincena, el descuento CONSUME la ficha mediante una aplicación:
 * no sale dinero otra vez ni aparece un segundo gasto. Es el control de anticipos que
 * ya existía, con un papel para firmar delante.
 */
final class ComprobanteAdelanto
{
    /**
     * Lo que necesita el comprobante, todo en centavos.
     *
     *     pendiente_anterior + este_adelanto = nuevo_saldo
     *     nuevo_saldo − ya_descontado        = queda
     *
     * Cuentan este y los que la persona ya debía al recibirlo, en la misma moneda: los
     * anotados después llevan su propio comprobante.
     *
     * @return array{pendiente_anterior: int, este_adelanto: int, nuevo_saldo: int, ya_descontado: int, queda: int}
     */
    public function resta(PlanillaEmpleado $empleado, PlanillaAnticipo $anticipo): array
    {
        $previos = PlanillaAnticipo::where('planilla_empleado_id', $empleado->id)
            ->where('moneda', $anticipo->moneda)
            ->where('id', '<', $anticipo->id)
            ->get();

        $hoy = $previos->sum(fn (PlanillaAnticipo $a) => $a->pendiente());
        // Lo que se les descontó después de entregar este todavía se debía ese día.
        $despues = $previos->sum(fn (PlanillaAnticipo $a) => $a->aplicaciones()
            ->where('created_at', '>', $anticipo->created_at)
            ->pluck('importe')
            ->sum(fn (string $importe) => Dinero::centavos($importe)));

        $este = Dinero::centavos((string) $anticipo->importe);
        $nuevo = $hoy + $despues + $este;
        $queda = $hoy + $anticipo->pendiente();

        return [
            'pendiente_anterior' => $hoy + $despues,
            'este_adelanto' => $este,
            'nuevo_saldo' => $nuevo,
            'ya_descontado' => $nuevo - $queda,
            'queda' => $queda,
        ];
    }

    /** Número visible del comprobante. Se deriva del id: no hay un correlativo fiscal. */
    public function folio(PlanillaAnticipo $anticipo): string
    {
        return $anticipo->fecha->format('Y').'-ADEL-'.str_pad((string) $anticipo->id, 3, '0', STR_PAD_LEFT);
    }
}

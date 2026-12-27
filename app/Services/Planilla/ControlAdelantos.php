<?php

namespace App\Services\Planilla;

use App\Models\Planilla\PlanillaAnticipo;
use App\Models\Planilla\PlanillaEmpleado;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Quién debe adelantos y cuánto, para la pantalla «Adelantos».
 *
 * No hay una cuenta nueva: suma {@see PlanillaAnticipo::pendiente()}, lo mismo que la
 * planilla deja descontar. Por eso un descuento en borrador todavía no baja la deuda, y el
 * de una planilla anulada vuelve a ella.
 */
final class ControlAdelantos
{
    /**
     * Todas las personas con algún adelanto anotado, por nombre; también quien ya no trabaja.
     *
     * @return Collection<int, array{empleado: PlanillaEmpleado, adelantos: Collection<int, PlanillaAnticipo>, debe: array<string, int>}>
     */
    public function porPersona(): Collection
    {
        return PlanillaAnticipo::conSaldos()->orderByDesc('fecha')->orderByDesc('id')->get()
            ->groupBy('planilla_empleado_id')
            ->map(fn (Collection $suyos) => [
                'empleado' => $suyos->first()->empleado,
                'adelantos' => $suyos,
                'debe' => $this->debe($suyos),
            ])
            ->sortBy(fn (array $persona) => Str::lower(Str::ascii($persona['empleado']->nombre)))
            ->values();
    }

    /**
     * Lo que queda por descontar, en centavos y por moneda: dos distintas no se suman.
     * Vacío si no queda nada.
     *
     * @param  Collection<int, PlanillaAnticipo>  $adelantos
     * @return array<string, int>
     */
    public function debe(Collection $adelantos): array
    {
        return $adelantos->groupBy('moneda')
            ->map(fn (Collection $deUna) => $deUna->sum(fn (PlanillaAnticipo $a) => $a->pendiente()))
            ->filter()
            ->all();
    }
}

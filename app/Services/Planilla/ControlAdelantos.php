<?php

namespace App\Services\Planilla;

use App\Models\Planilla\PlanillaAnticipo;
use App\Models\Planilla\PlanillaEmpleado;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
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
     * @return Collection<int, array{empleado: PlanillaEmpleado, adelantos: EloquentCollection<int, PlanillaAnticipo>, debe: array<string, int>}>
     */
    public function porPersona(): Collection
    {
        $adelantos = PlanillaAnticipo::conSaldos()->orderByDesc('fecha')->orderByDesc('id')->get()->groupBy('planilla_empleado_id')->all();

        return PlanillaEmpleado::whereKey(array_keys($adelantos))->get()
            ->sortBy(fn (PlanillaEmpleado $empleado) => Str::lower(Str::ascii($empleado->nombre)))
            ->map(fn (PlanillaEmpleado $empleado) => [
                'empleado' => $empleado,
                'adelantos' => $adelantos[$empleado->id],
                'debe' => $this->debe($adelantos[$empleado->id]),
            ])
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

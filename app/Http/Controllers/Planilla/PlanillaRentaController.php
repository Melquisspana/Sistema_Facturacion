<?php

namespace App\Http\Controllers\Planilla;

use App\Http\Controllers\Controller;
use App\Models\Planilla\PlanillaEmpleado;
use App\Models\Planilla\PlanillaRentaAcumulado;
use App\Services\Planilla\AcumuladoRenta;
use Illuminate\Http\Request;

/**
 * Renta antes del sistema: lo gravado y lo retenido de cada persona en el año, en los
 * meses que no están en ninguna planilla. El recálculo de junio y diciembre lo necesita.
 *
 * Son sueldos: además de `planilla.gestionar` exige `planilla.salarios`, en la ruta y
 * acá.
 */
class PlanillaRentaController extends Controller
{
    public function index(Request $request, AcumuladoRenta $acumulados)
    {
        $this->autorizar($request);

        $hoy = now();
        $anios = range(2025, $hoy->year);
        // En enero todavía se cierra el año que terminó: la última quincena de diciembre lo pide.
        $anio = in_array((int) $request->query('anio'), $anios, true) ? (int) $request->query('anio')
            : ($hoy->month === 1 ? $hoy->year - 1 : $hoy->year);

        // Cuando la persona no tiene ninguna quincena en el sistema ese año, se propone
        // hasta el recálculo que viene.
        $corte = $anio === $hoy->year && $hoy->toDateString() < $anio.'-06-16' ? $anio.'-06-16' : $anio.'-12-16';

        // La última quincena de junio puede hacerse ya en julio, con quien se fue en esos días.
        $finDeJunio = $hoy->format('Y-m') === $anio.'-07' ? $anio.'-07-31' : $anio.'-06-30';

        $confirmadas = PlanillaRentaAcumulado::where('anio', $anio)->with('registrador:id,name')->get()->keyBy('planilla_empleado_id');

        $personas = PlanillaEmpleado::where('con_descuentos_ley', true)
            // Quien ya tiene su cifra de ese año aparece siempre, para poder corregirla. De los
            // demás, solo a quien se la puede pedir un recálculo: de quien se fue, el que se fue en
            // junio o de diciembre en adelante; y quien entró después no tiene nada de ese año.
            ->where(fn ($q) => $q->whereIn('id', $confirmadas->keys())
                ->orWhere(fn ($q) => $q
                    ->where(fn ($q) => $q->where(fn ($q) => $q->where('activo', true)->whereNull('baja_el'))
                        ->orWhereDate('baja_el', '>=', $anio.'-12-01')
                        ->orWhere(fn ($q) => $q->whereDate('baja_el', '>=', $anio.'-06-01')->whereDate('baja_el', '<=', $finDeJunio)))
                    ->where(fn ($q) => $q->whereNull('alta_el')->orWhereDate('alta_el', '<=', $anio.'-12-31'))))
            ->orderBy('nombre')
            ->get()
            ->map(fn (PlanillaEmpleado $e) => [
                'empleado' => $e,
                'confirmada' => $confirmadas->get($e->id),
                // Quien se fue antes de diciembre solo pudo estar en el recálculo de junio.
                'propuesta' => $acumulados->propuesta($e, $anio, $e->baja_el !== null && $e->baja_el < $anio.'-12-01' ? $anio.'-06-16' : $corte),
            ]);

        return view('planilla.renta', ['anio' => $anio, 'anios' => $anios, 'personas' => $personas]);
    }

    public function store(Request $request, AcumuladoRenta $acumulados)
    {
        $this->autorizar($request);

        $fila = $acumulados->confirmar($request->user(), $request->only([
            'planilla_empleado_id', 'anio', 'hasta', 'gravado', 'renta_retenida', 'observaciones',
        ]));

        return redirect()->route('planilla.renta.index', ['anio' => $fila->anio])
            ->with('status', 'Renta antes del sistema de '.$fila->empleado->nombre.' confirmada para '.$fila->anio.'.');
    }

    private function autorizar(Request $request): void
    {
        abort_unless($request->user()->can('planilla.gestionar') && $request->user()->can('planilla.salarios'), 403);
    }
}

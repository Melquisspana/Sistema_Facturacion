<?php

namespace App\Services\Planilla;

use App\Models\Planilla\Planilla;
use App\Models\Planilla\PlanillaAnticipo;
use App\Models\Planilla\PlanillaEmpleado;
use App\Support\HoraNegocio;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * La quincena que toca hacer: cuál es, cómo va, cuándo se paga y desde cuándo se avisa.
 *
 * Reglas del dueño, 26/12/2026: se paga el 15 y el último día del mes; si cae domingo, el sábado. Se
 * avisa dos días de trabajo antes, y el sábado se trabaja. No conoce feriados.
 *
 * Es la de hoy, o la anterior si quedó sin hacer. Solo mira la quincena normal de todos: una
 * mensual, una fuera de calendario o un aguinaldo no la reemplazan. No guarda nada ni toca
 * ninguna cuenta: solo cantidades, sin nombres ni importes.
 */
final class QuincenaQueToca
{
    public function __construct(
        private PeriodoPlanilla $periodos,
        private PrepararPlanilla $preparar,
    ) {}

    /**
     * Null si en esa quincena no entra nadie. `estado`: `falta` (no se hizo o se anuló),
     * `a_medias` (borrador) o `lista` (confirmada). `avisar`: todavía no está y ya llegó el
     * día de avisar. `atrasada`: todavía no está y ya pasó el día de pago.
     *
     * @return array{periodo: string, desde: string, hasta: string, nombre: string, etiqueta: string, fecha_pago: CarbonImmutable, avisar_desde: CarbonImmutable, estado: 'falta'|'a_medias'|'lista', planilla: ?Planilla, con_adelanto: int, avisar: bool, atrasada: bool}|null
     */
    public function buscar(): ?array
    {
        return $this->anteriorSinHacer() ?? $this->deHoy();
    }

    /**
     * La de hoy, aunque la anterior siga sin hacer: el correo sale por cada quincena.
     *
     * @return array{periodo: string, desde: string, hasta: string, nombre: string, etiqueta: string, fecha_pago: CarbonImmutable, avisar_desde: CarbonImmutable, estado: 'falta'|'a_medias'|'lista', planilla: ?Planilla, con_adelanto: int, avisar: bool, atrasada: bool}|null
     */
    public function deHoy(): ?array
    {
        $hoy = $this->hoy();

        return $this->mirar($this->periodos->para('quincenal', $hoy), $hoy);
    }

    /**
     * La anterior a la de hoy, solo si quedó sin hacer.
     *
     * @return array{periodo: string, desde: string, hasta: string, nombre: string, etiqueta: string, fecha_pago: CarbonImmutable, avisar_desde: CarbonImmutable, estado: 'falta'|'a_medias'|'lista', planilla: ?Planilla, con_adelanto: int, avisar: bool, atrasada: bool}|null
     */
    public function anteriorSinHacer(): ?array
    {
        $hoy = $this->hoy();
        $deHoy = $this->periodos->para('quincenal', $hoy);
        $anterior = $this->periodos->para('quincenal', CarbonImmutable::parse($deHoy['desde'])->subDay());

        // Con el sistema recién empezado no se reclama una quincena de antes de usarlo.
        if (! $this->quincenas()->whereDate('desde', '<=', $anterior['desde'])->exists()) {
            return null;
        }

        $pendiente = $this->mirar($anterior, $hoy);

        return $pendiente !== null && $pendiente['estado'] !== 'lista' ? $pendiente : null;
    }

    private function hoy(): CarbonImmutable
    {
        return CarbonImmutable::parse(HoraNegocio::fechaHoy());
    }

    /**
     * @param  array{periodo: string, desde: string, hasta: string, nombre: string, etiqueta: string}  $quincena
     * @return array{periodo: string, desde: string, hasta: string, nombre: string, etiqueta: string, fecha_pago: CarbonImmutable, avisar_desde: CarbonImmutable, estado: 'falta'|'a_medias'|'lista', planilla: ?Planilla, con_adelanto: int, avisar: bool, atrasada: bool}|null
     */
    private function mirar(array $quincena, CarbonImmutable $hoy): ?array
    {
        if (! $this->entran($quincena)->exists()) {
            return null;
        }

        // Una anulada no cuenta: vuelve a faltar.
        $planilla = $this->quincenas()->where('periodo', $quincena['periodo'])->where('estado', '!=', 'anulada')->first();
        $estado = match ($planilla?->estado) {
            'confirmada' => 'lista',
            'borrador' => 'a_medias',
            default => 'falta',
        };

        $ultimo = CarbonImmutable::parse($quincena['hasta']);
        $pago = $ultimo->isSunday() ? HoraNegocio::diaDeTrabajoAnterior($ultimo) : $ultimo;
        $aviso = HoraNegocio::diaDeTrabajoAnterior(HoraNegocio::diaDeTrabajoAnterior($pago));
        // La que se le puso a la planilla, si ya tiene una. El aviso sale igual con el calendario.
        $pago = $planilla?->fecha_pago ? CarbonImmutable::parse($planilla->fecha_pago) : $pago;

        return $quincena + [
            'fecha_pago' => $pago,
            'avisar_desde' => $aviso,
            'estado' => $estado,
            'planilla' => $planilla,
            'con_adelanto' => $this->conAdelanto($quincena, $planilla),
            'avisar' => $estado !== 'lista' && $hoy >= $aviso,
            'atrasada' => $estado !== 'lista' && $hoy > $pago,
        ];
    }

    /**
     * La quincena normal de todos, sin los pagos de una persona.
     *
     * @return Builder<Planilla>
     */
    private function quincenas(): Builder
    {
        return Planilla::where('tipo_periodo', 'quincenal')->where('clase', 'regular')->where('individual_de', 0);
    }

    /**
     * Quiénes entran, con la misma regla con la que se arma la planilla.
     *
     * @param  array{desde: string, hasta: string}  $quincena
     * @return Builder<PlanillaEmpleado>
     */
    private function entran(array $quincena): Builder
    {
        return $this->preparar->entranEn(PlanillaEmpleado::query(), (new Planilla)->forceFill([
            'clase' => 'regular', 'tipo_periodo' => 'quincenal', 'desde' => $quincena['desde'], 'hasta' => $quincena['hasta'],
        ]));
    }

    /**
     * Cuántas personas de la quincena tienen algún adelanto con saldo. La consulta descarta
     * los ya devueltos, que son casi todos; cuánto queda lo dice {@see PlanillaAnticipo::pendiente()}.
     * El que ya está puesto en la planilla, aunque sea una parte, no queda por descontar.
     *
     * @param  array{desde: string, hasta: string}  $quincena
     */
    private function conAdelanto(array $quincena, ?Planilla $planilla): int
    {
        return PlanillaAnticipo::whereIn('planilla_empleado_id', $this->entran($quincena)->select('id'))
            ->when($planilla, fn ($q) => $q->whereDoesntHave('conceptos', fn ($c) => $c
                ->where('destino', 'anticipo')
                ->whereHas('detalle', fn ($d) => $d->where('planilla_id', $planilla->id))))
            ->where('importe', '>', fn ($q) => $q->from('planilla_anticipo_aplicaciones as a')
                ->selectRaw('coalesce(sum(a.importe), 0)')
                ->whereColumn('a.planilla_anticipo_id', 'planilla_anticipos.id'))
            ->get()
            ->filter(fn (PlanillaAnticipo $a) => $a->pendiente() > 0)
            ->unique('planilla_empleado_id')
            ->count();
    }
}

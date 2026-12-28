<?php

namespace App\Models\Planilla;

use App\Models\User;
use App\Services\Planilla\AnularPlanilla;
use App\Services\Planilla\IndemnizacionBaja;
use App\Services\Planilla\PeriodoPlanilla;
use App\Services\Planilla\PrepararPlanilla;
use App\Services\Planilla\VacacionesAnuales;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * La planilla de un período.
 *
 * En BORRADOR se edita libremente y no debe nada: no existe ninguna obligación, no
 * hay nada que pagar y cambiar un importe no tiene consecuencias. CONFIRMADA genera
 * sus obligaciones UNA sola vez y deja de editarse.
 *
 * No calcula nada legal. Los importes los escribe una persona.
 */
class Planilla extends Model
{
    protected $table = 'planillas';

    protected $guarded = ['id'];

    public const TIPOS_PERIODO = [
        'semanal' => 'Semanal',
        'quincenal' => 'Quincenal (dos por mes)',
        'mensual' => 'Mensual',
    ];

    public const CLASES = [
        'regular' => 'Normal',
        'extraordinaria' => 'Fuera de calendario',
        'aguinaldo' => 'Aguinaldo',
        'quincena25' => 'Quincena 25',
        'vacaciones' => 'Vacaciones',
        // De una sola persona y solo desde su baja: no se abren desde «Generar planilla».
        'indemnizacion' => 'Indemnización',
        'renuncia' => 'Prestación por renuncia',
    ];

    public const ESTADOS = [
        'borrador' => 'Borrador',
        'confirmada' => 'Confirmada',
        'anulada' => 'Anulada',
    ];

    protected function casts(): array
    {
        return [
            'desde' => 'date', 'hasta' => 'date', 'fecha_pago' => 'date',
            'confirmada_at' => 'datetime', 'anulada_at' => 'datetime',
        ];
    }

    /**
     * El período como se lee: «2026-11-Q1». Una anulada que dejó libre su lugar en la
     * clave única guarda «2026-11-Q1-A{id}» ({@see AnularPlanilla},
     * {@see PrepararPlanilla::abrir()}); en la lista, la ficha, los impresos y los mensajes
     * sigue siendo el período que fue. La clave guardada: `getRawOriginal('periodo')`.
     */
    protected function periodo(): Attribute
    {
        return Attribute::get(fn (?string $valor, array $fila) => $valor !== null && ($fila['estado'] ?? null) === 'anulada'
            ? Str::chopEnd($valor, '-A'.($fila['id'] ?? ''))
            : $valor);
    }

    /**
     * Qué vez se hace esta quincena o mensual: 1 la primera; 2, 3… si se volvió a hacer
     * después de anular la anterior ({@see PrepararPlanilla::abrir()}). Va en los impresos:
     * los de la anulada, quizá ya firmados, no se confunden con los de la nueva.
     */
    public function vez(): int
    {
        if ($this->esIndividual()) {
            return 1;
        }

        // Las de antes del mismo período son anuladas: otra no habría dejado hacer esta.
        return 1 + self::where('tipo_periodo', $this->tipo_periodo)
            ->where(fn ($q) => $q->where('periodo', $this->periodo)->orWhere('periodo', 'like', $this->periodo.'-A%'))
            ->where('clase', $this->clase)
            ->where('individual_de', 0)
            ->where('id', '<', $this->id)
            ->count();
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(PlanillaDetalle::class, 'planilla_id')->orderBy('nombre_snapshot');
    }

    public function registrador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }

    public function borrador(): bool
    {
        return $this->estado === 'borrador';
    }

    public function confirmada(): bool
    {
        return $this->estado === 'confirmada';
    }

    /**
     * La persona de un pago individual (vacaciones, indemnización). Las planillas de varios guardan 0 en
     * `individual_de`, así que no la tienen.
     */
    public function individual(): BelongsTo
    {
        return $this->belongsTo(PlanillaEmpleado::class, 'individual_de');
    }

    /**
     * Pago de vacaciones: siempre de UNA persona y anual. En pantalla no se le muestra
     * tipo de período ni mes: `tipo_periodo` y `periodo` son solo su clave técnica.
     */
    public function esVacaciones(): bool
    {
        return $this->clase === VacacionesAnuales::CLASE;
    }

    /** Indemnización por despido o prestación por renuncia: de UNA persona, desde su baja. */
    public function esIndemnizacion(): bool
    {
        return IndemnizacionBaja::es((string) $this->clase);
    }

    /**
     * Pago de una sola persona (vacaciones, indemnización): sin formato de planilla. En
     * pantalla no lleva tipo de período ni mes; `tipo_periodo` y `periodo` son su clave técnica.
     */
    public function esIndividual(): bool
    {
        return $this->esVacaciones() || $this->esIndemnizacion();
    }

    /**
     * Aguinaldo o Quincena 25: no pagan tiempo y llevan UN solo monto por persona. Se arman
     * en borrador para imprimirlas, cambiar el monto a quien la empresa le da más que lo de
     * ley y recién ahí generarlas (Melqui, 11/12 y 14/12/2026).
     */
    public function esAguinaldoOQuincena25(): bool
    {
        return in_array($this->clase, ['aguinaldo', 'quincena25'], true);
    }

    /**
     * Cómo se nombra en pantalla: «Pago de vacaciones de Ana», «Pago de indemnización de
     * Ana», «Prestación por renuncia de Ana» o «Planilla 2026-11-Q1».
     */
    public function nombreDelPago(): string
    {
        if ($this->esVacaciones()) {
            return $this->nombreDeVacaciones();
        }

        if ($this->esIndemnizacion()) {
            $persona = $this->individual ?? $this->detalles->first()?->empleado;

            return IndemnizacionBaja::titulo($this->clase, $persona?->nombre);
        }

        return 'Planilla '.$this->periodo;
    }

    /**
     * La misma en palabras, sin el código (que queda solo en el número del recibo): «Primera quincena
     * de enero», «Aguinaldo 2026», «Pago de vacaciones de Ana». Sin año, porque donde va están las
     * fechas; el aguinaldo y la Quincena 25 lo llevan, como en la hoja.
     */
    public function nombreEnPalabras(): string
    {
        return match (true) {
            $this->esIndividual() => $this->nombreDelPago(),
            $this->esAguinaldoOQuincena25() => self::CLASES[$this->clase].' '.CarbonImmutable::parse($this->fecha_pago ?? $this->hasta)->year,
            default => app(PeriodoPlanilla::class)->para($this->tipo_periodo, CarbonImmutable::parse($this->desde))['nombre'],
        };
    }

    /**
     * Con el año, para donde las fechas no están al lado: un aviso, o una lista con planillas de
     * varios años. El año sale del código: una semana puede cruzarlo.
     */
    public function nombreConAnio(): string
    {
        return $this->nombreEnPalabras()
            .($this->esIndividual() || $this->esAguinaldoOQuincena25() ? '' : ' de '.substr((string) $this->getAttribute('periodo'), 0, 4));
    }

    /**
     * La persona de un pago de vacaciones. Los de antes de los pagos individuales tienen
     * `individual_de` en 0: si eran de una sola persona, es esa; si eran de varias, ninguna.
     */
    public function personaDeVacaciones(): ?PlanillaEmpleado
    {
        if (! $this->esVacaciones()) {
            return null;
        }

        return $this->individual ?? ($this->detalles->count() === 1 ? $this->detalles->first()->empleado : null);
    }

    /** «Pago de vacaciones de Ana Pérez». */
    public function nombreDeVacaciones(): string
    {
        $persona = $this->personaDeVacaciones();

        if ($persona !== null) {
            return 'Pago de vacaciones de '.$persona->nombre;
        }

        // Solo las de antes, que pagaban a varios en una misma hoja.
        return $this->detalles->count() > 1 ? 'Pago de vacaciones de '.$this->detalles->count().' personas' : 'Pago de vacaciones';
    }

    /**
     * El año de servicio que paga, para un pago de vacaciones.
     *
     * @return array{desde: CarbonImmutable, hasta: CarbonImmutable}|null
     */
    public function anioDeServicio(): ?array
    {
        $persona = $this->personaDeVacaciones();

        if ($persona === null || $this->desde === null) {
            return null;
        }

        $vacaciones = app(VacacionesAnuales::class);
        $linea = $this->detalles->firstWhere('planilla_empleado_id', $persona->id);

        // El que quedó escrito al confirmar; sin confirmar, se calcula.
        return $linea !== null
            ? $vacaciones->anioDeLinea($linea, $this->desde->toImmutable())
            : $vacaciones->anioDeServicio($persona, $this->desde->toImmutable());
    }

    /**
     * Cómo se lee el período, en palabras. En vacaciones, el año de servicio; en la
     * indemnización, el tiempo de servicio.
     */
    public function periodoEnPalabras(): string
    {
        if ($this->esIndemnizacion()) {
            $linea = $this->detalles->first();
            $servicio = $linea === null ? null : app(IndemnizacionBaja::class)->servicioDeLinea($linea);

            return $servicio === null ? 'Tiempo de servicio sin fecha de ingreso'
                : 'Tiempo de servicio: del '.$servicio['desde']->format('d/m/Y').' al '.$servicio['hasta']->format('d/m/Y');
        }

        if ($this->esVacaciones()) {
            // Las de antes con varias personas: cada una tenía su año, que va en su recibo.
            if ($this->personaDeVacaciones() === null && $this->detalles->count() > 1) {
                return 'Vacaciones de varias personas, cada una con su año de servicio';
            }

            $anio = $this->anioDeServicio();

            return $anio === null ? 'Año de servicio sin fecha de ingreso'
                : 'Año de servicio: del '.$anio['desde']->format('d/m/Y').' al '.$anio['hasta']->format('d/m/Y');
        }

        return $this->desde?->format('d/m/Y').' al '.$this->hasta?->format('d/m/Y');
    }
}

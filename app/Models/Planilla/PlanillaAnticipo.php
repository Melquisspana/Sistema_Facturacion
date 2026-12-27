<?php

namespace App\Models\Planilla;

use App\Models\Gastos\Pago;
use App\Models\User;
use App\Services\Gastos\Dinero;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Dinero que ya se le entregó a alguien y que se va a recuperar por planilla.
 *
 * Existe como FILA y no como texto porque una referencia escrita no impide nada: en la
 * quincena siguiente alguien vuelve a escribir «recibo 148» y el mismo anticipo se
 * descuenta dos veces. Con la fila, lo que queda por recuperar es una resta:
 *
 *      pendiente = importe − aplicaciones vigentes
 *
 * `pago_id` enlaza con el pago REAL de Gastos cuando existe, y es único: ese pago no
 * puede quedar registrado como dos anticipos. Cuando el anticipo se entregó fuera del
 * sistema, `pago_id` es NULL y `referencia` lo describe —pero el control sigue siendo
 * el importe y sus aplicaciones, no el texto—.
 */
class PlanillaAnticipo extends Model
{
    protected $table = 'planilla_anticipos';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['fecha' => 'date', 'importe' => 'decimal:2'];
    }

    /** @return BelongsTo<PlanillaEmpleado, $this> */
    public function empleado(): BelongsTo
    {
        return $this->belongsTo(PlanillaEmpleado::class, 'planilla_empleado_id');
    }

    /** @return BelongsTo<Pago, $this> */
    public function pago(): BelongsTo
    {
        return $this->belongsTo(Pago::class, 'pago_id');
    }

    public function registrador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }

    /** @return HasMany<PlanillaConcepto, $this> */
    public function conceptos(): HasMany
    {
        return $this->hasMany(PlanillaConcepto::class, 'planilla_anticipo_id');
    }

    /**
     * Lo que ya descontaron de él las planillas confirmadas.
     *
     * @return HasMany<PlanillaAnticipoAplicacion, $this>
     */
    public function aplicaciones(): HasMany
    {
        return $this->hasMany(PlanillaAnticipoAplicacion::class, 'planilla_anticipo_id');
    }

    /**
     * Con todo lo que hace falta para sumar y contar la historia de MUCHOS a la vez, sin una
     * consulta por fila. Con esto cargado, {@see pendiente()} suma lo cargado.
     *
     * @param  Builder<self>  $query
     */
    public function scopeConSaldos(Builder $query): void
    {
        $query->with('aplicaciones', 'pago', 'registrador', 'conceptos.detalle.planilla.individual');
    }

    /**
     * Lo ya recuperado, en centavos.
     *
     * `$bloquear` es para quien va a decidir con este número dentro de una transacción
     * (confirmar una planilla): en MySQL una lectura sin candado devuelve la foto que la
     * transacción tomó al empezar y no ve la aplicación que otra confirmación acaba de
     * dejar; con candado lee lo último confirmado.
     */
    public function recuperado(bool $bloquear = false): int
    {
        $importes = $this->sumaLoCargado($bloquear)
            ? $this->aplicaciones->pluck('importe')
            : $this->aplicaciones()->when($bloquear, fn ($q) => $q->lockForUpdate())->pluck('importe');

        return $importes->sum(fn ($v) => Dinero::centavos((string) $v));
    }

    /**
     * Lo que todavía queda por recuperar, en centavos. Nunca negativo.
     *
     * LA ÚNICA REGLA de «cuánto le queda por devolver»: la usan el comprobante, la lista
     * de anticipos y la planilla. Un anticipo cuyo pago se revirtió no es dinero
     * entregado y no deja nada por devolver.
     */
    public function pendiente(bool $bloquear = false): int
    {
        if ($this->pagoRevertido($bloquear)) {
            return 0;
        }

        return max(Dinero::centavos((string) $this->importe) - $this->recuperado($bloquear), 0);
    }

    /**
     * ¿Salió por un pago de Gastos que después se revirtió? Se lee de la base, no de la
     * relación cargada: el pago pudo revertirse mientras tanto. Solo la lista de adelantos,
     * que los trae todos recién leídos ({@see scopeConSaldos()}), usa lo cargado.
     */
    public function pagoRevertido(bool $bloquear = false): bool
    {
        if ($this->sumaLoCargado($bloquear)) {
            return $this->pago_id !== null && ($this->pago === null || $this->pago->revertido_at !== null);
        }

        return $this->pago_id !== null && ! Pago::whereKey($this->pago_id)
            ->whereNull('revertido_at')
            ->when($bloquear, fn ($q) => $q->lockForUpdate())
            ->exists();
    }

    /** Quien va a decidir con candado nunca se queda con lo cargado: lee de la base. */
    private function sumaLoCargado(bool $bloquear): bool
    {
        return ! $bloquear && $this->relationLoaded('aplicaciones');
    }

    /** ¿De dónde salió el dinero? Solo para mostrarlo. */
    public function origen(): string
    {
        if ($this->pago_id !== null) {
            return 'Pago #'.$this->pago_id.($this->pago === null ? '' : ' del '.CarbonImmutable::parse($this->pago->fecha)->format('d/m/Y'));
        }

        return filled($this->referencia) ? 'Fuera del sistema · '.$this->referencia : 'Fuera del sistema';
    }
}

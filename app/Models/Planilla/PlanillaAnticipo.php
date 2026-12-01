<?php

namespace App\Models\Planilla;

use App\Models\Gastos\Pago;
use App\Models\User;
use App\Services\Gastos\Dinero;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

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

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(PlanillaEmpleado::class, 'planilla_empleado_id');
    }

    public function pago(): BelongsTo
    {
        return $this->belongsTo(Pago::class, 'pago_id');
    }

    public function registrador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }

    public function conceptos(): HasMany
    {
        return $this->hasMany(PlanillaConcepto::class, 'planilla_anticipo_id');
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
        return DB::table('planilla_anticipo_aplicaciones')
            ->where('planilla_anticipo_id', $this->id)
            ->when($bloquear, fn ($q) => $q->lockForUpdate())
            ->pluck('importe')
            ->sum(fn ($v) => Dinero::centavos((string) $v));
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
     * relación cargada: el pago pudo revertirse mientras tanto.
     */
    public function pagoRevertido(bool $bloquear = false): bool
    {
        return $this->pago_id !== null && ! Pago::whereKey($this->pago_id)
            ->whereNull('revertido_at')
            ->when($bloquear, fn ($q) => $q->lockForUpdate())
            ->exists();
    }

    /** ¿De dónde salió el dinero? Solo para mostrarlo. */
    public function origen(): string
    {
        if ($this->pago_id !== null) {
            return 'Pago #'.$this->pago_id.' del '.$this->pago?->fecha?->format('d/m/Y');
        }

        return filled($this->referencia) ? 'Fuera del sistema · '.$this->referencia : 'Fuera del sistema';
    }
}

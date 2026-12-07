<?php

namespace App\Models;

use App\Support\HoraNegocio;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $inicio
 * @property Carbon|null $cese
 */
class Contingencia extends Model
{
    protected $table = 'contingencias';

    protected $fillable = ['tipo', 'motivo', 'origen', 'inicio', 'cese', 'estado', 'activa_unica', 'activada_por', 'cerrada_por'];

    protected function casts(): array
    {
        return ['tipo' => 'integer', 'inicio' => 'datetime', 'cese' => 'datetime'];
    }

    /** @return HasMany<Dte, $this> */
    public function dtes(): HasMany
    {
        return $this->hasMany(Dte::class);
    }

    public function eventos(): HasMany
    {
        return $this->hasMany(ContingenciaEvento::class);
    }

    /**
     * Las que Hacienda tiene o va a recibir en un aviso: con documentos o con algún aviso
     * armado. Una que terminó sin nada de eso nunca se avisa (preparar() no arma nada).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeConAviso(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereHas('dtes')->orWhereHas('eventos'));
    }

    /**
     * Otra contingencia cuyo período se toca con el de esta, si esta terminara en $cese.
     * Cuentan las activas, que todavía pueden sumar documentos, y las terminadas con aviso.
     * Los extremos cuentan: el aviso lleva las horas al segundo y no se sabe si Hacienda los
     * cuenta, así que entre dos períodos tiene que haber por lo menos un segundo (simulacro,
     * F15). La tabla no distingue emisor ni ambiente: se compara con todas (lado seguro).
     */
    public function vecinaEncimada(CarbonInterface $cese): ?self
    {
        return self::query()->whereKeyNot($this->getKey())
            ->where('inicio', '<=', HoraNegocio::aLocal($cese))
            ->where(fn (Builder $q) => $q->whereNull('cese')
                ->orWhere(fn (Builder $q) => $q->where('cese', '>=', HoraNegocio::aLocal($this->inicio))->conAviso()))
            ->orderBy('inicio')->first();
    }

    public function activadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activada_por');
    }

    public function cerradaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cerrada_por');
    }
}

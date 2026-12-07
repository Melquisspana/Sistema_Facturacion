<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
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

    public function activadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activada_por');
    }

    public function cerradaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cerrada_por');
    }
}

<?php

namespace App\Models\Planilla;

use Illuminate\Database\Eloquent\Model;

/**
 * Lo que una planilla confirmada recuperó de un anticipo. La escribe solo la confirmación
 * y la borra solo anular o borrar esa planilla: acá se lee, para sumar saldos sin una
 * consulta por fila ({@see PlanillaAnticipo::conSaldos()}).
 */
class PlanillaAnticipoAplicacion extends Model
{
    protected $table = 'planilla_anticipo_aplicaciones';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['importe' => 'decimal:2', 'created_at' => 'datetime'];
    }
}

<?php

namespace App\Models;

use App\Support\Dte\OrdenProductosOc;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;

/** Un producto de un envío de la fábrica: la línea del pedido y cuánto llevó (siempre > 0). */
class PedidoSalaEnvioLinea extends Model
{
    public $timestamps = false;

    protected $table = 'pedido_sala_envio_lineas';

    protected $fillable = ['pedido_sala_linea_id', 'cantidad'];

    protected function casts(): array
    {
        return ['cantidad' => 'decimal:4', 'pedido_sala_linea_id' => 'integer'];
    }

    public function envio(): BelongsTo
    {
        return $this->belongsTo(PedidoSalaEnvio::class, 'pedido_sala_envio_id');
    }

    /** @return BelongsTo<PedidoSalaLinea, $this> */
    public function linea(): BelongsTo
    {
        return $this->belongsTo(PedidoSalaLinea::class, 'pedido_sala_linea_id');
    }

    /**
     * En el orden de la hoja del cliente, como las líneas del pedido
     * ({@see PedidoSalaLinea::enOrdenDeLaHoja()}): con `linea.producto` cargado con su
     * código de barras y su nombre.
     *
     * @template TQuery of Builder|Relation
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function enOrdenDeLaHoja(Builder|Relation $query): Builder|Relation
    {
        $query->orderBy('id')->afterQuery(fn (Collection $lineas) => OrdenProductosOc::ordenar($lineas, fn (self $l) => $l->linea?->producto));

        return $query;
    }

    /** La cantidad sin ceros de más: «12», «2.5». */
    public function cantidadLegible(): string
    {
        return PedidoSalaLinea::legible((string) $this->cantidad);
    }
}

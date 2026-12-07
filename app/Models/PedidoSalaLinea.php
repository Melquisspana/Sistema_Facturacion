<?php

namespace App\Models;

use App\Support\Dte\OrdenProductosOc;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;

/**
 * Un producto de un pedido de sala.
 *
 *  - Lo mandado sale SOLO de la suma de las líneas de los envíos vigentes
 *    ({@see mandado()}); la columna `cantidad_enviada` quedó sin uso, en NULL.
 *  - `motivo_no_enviado`: por qué no va lo que falta, opcional. Es el motivo OFICIAL del
 *    faltante vigente: lo escribe la fábrica al mandar, nunca el borrador.
 *  - `va_borrador` / `motivo_borrador`: lo que la fábrica va marcando en la hoja antes de
 *    mandar.
 *
 * Las cuentas van con bcmath a escala 4, nunca con float.
 *
 * @property string $cantidad con el cast decimal:4 llega como texto («12.0000»)
 */
class PedidoSalaLinea extends Model
{
    protected $table = 'pedido_sala_lineas';

    protected $fillable = ['producto_id', 'cantidad', 'motivo_no_enviado', 'va_borrador', 'motivo_borrador'];

    protected function casts(): array
    {
        return ['cantidad' => 'decimal:4', 'va_borrador' => 'decimal:4', 'producto_id' => 'integer'];
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(PedidoSala::class, 'pedido_sala_id');
    }

    /** @return BelongsTo<Producto, $this> */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class)->withTrashed();
    }

    /**
     * En el orden de la hoja del cliente ({@see OrdenProductosOc::ordenar()}), el mismo del
     * catálogo de «Sacar pedido» y del CCF; lo que no tiene lugar, al final por nombre. Se
     * ordenan al traerlas: con `producto` cargado con su código de barras y su nombre. Con el
     * mismo lugar y nombre, por id. Va en un `with` (`'lineas' => PedidoSalaLinea::enOrdenDeLaHoja(...)`)
     * o sobre una consulta de líneas.
     *
     * @template TQuery of Builder|Relation
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function enOrdenDeLaHoja(Builder|Relation $query): Builder|Relation
    {
        $query->orderBy('id')->afterQuery(fn (Collection $lineas) => OrdenProductosOc::ordenar($lineas, fn (self $l) => $l->producto));

        return $query;
    }

    /** Lo que llevaron los envíos vigentes de esta línea. */
    public function envioLineasVigentes(): HasMany
    {
        return $this->hasMany(PedidoSalaEnvioLinea::class, 'pedido_sala_linea_id')
            ->whereHas('envio', fn (Builder $q) => $q->whereNull('anulado_en'));
    }

    /** Lo que ya salió, con la relación cargada (sin consultar por línea si viene precargada). */
    public function mandado(): string
    {
        $total = '0.0000';
        foreach ($this->envioLineasVigentes as $l) {
            $total = bcadd($total, (string) $l->cantidad, 4);
        }

        return $total;
    }

    /** Lo que falta mandar: lo pedido menos lo mandado. */
    public function pendiente(): string
    {
        return bcsub((string) $this->cantidad, $this->mandado(), 4);
    }

    public function tienePendiente(): bool
    {
        return bccomp($this->pendiente(), '0', 4) === 1;
    }

    /**
     * Lo que va en la caja que se está armando: lo marcado en la hoja o, sin marcar, todo lo
     * que falta (como lo muestra la hoja). Lo usan la «Orden para la caja» y el correo diario.
     */
    public function vaEnLaCaja(): string
    {
        return $this->va_borrador !== null ? bcadd((string) $this->va_borrador, '0', 4) : $this->pendiente();
    }

    /** Lo que falta en esa caja: lo que falta mandar menos lo que va. */
    public function faltaEnLaCaja(): string
    {
        return bcsub($this->pendiente(), $this->vaEnLaCaja(), 4);
    }

    /** La cantidad sin ceros de más: «12», «2.5». */
    public function cantidadLegible(): string
    {
        return self::legible((string) $this->cantidad);
    }

    /** Cualquier cantidad a escala 4 sin ceros de más, con separador de miles. */
    public static function legible(string $cantidad): string
    {
        return rtrim(rtrim(number_format((float) $cantidad, 4, '.', ','), '0'), '.');
    }
}

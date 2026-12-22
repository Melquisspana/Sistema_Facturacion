<?php

namespace App\Models;

use App\Enums\EstadoDte;
use App\Enums\EstadoPedidoWeb;
use App\Enums\TipoDte;
use App\Support\HoraNegocio;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $pagado_en
 */
class PedidoWeb extends Model
{
    protected $table = 'pedidos_web';

    protected $fillable = [
        'web_id', 'codigo', 'idioma', 'pagado_en', 'alerta', 'total_centavos', 'moneda',
        'cliente_nombre', 'cliente_correo', 'cliente_telefono', 'entrega_tipo',
        'departamento_codigo', 'municipio', 'direccion', 'notas', 'regalo',
        'cajitas_detalle', 'lineas', 'pasarela', 'referencia', 'estado',
        'motivo_revision', 'pedido_sala_id', 'informado_preparando_en',
        'dte_id', 'factura_correo_en', 'informado_factura_en',
        'lista_en', 'entregado_en', 'estado_por_informar', 'estado_informado_en',
    ];

    protected $hidden = ['cliente_nombre', 'cliente_correo', 'cliente_telefono', 'direccion', 'notas', 'regalo'];

    protected function casts(): array
    {
        return [
            'web_id' => 'integer',
            'total_centavos' => 'integer',
            'pagado_en' => 'datetime',
            'informado_preparando_en' => 'datetime',
            'factura_correo_en' => 'datetime',
            'informado_factura_en' => 'datetime',
            'lista_en' => 'datetime',
            'entregado_en' => 'datetime',
            'estado_informado_en' => 'datetime',
            'estado' => EstadoPedidoWeb::class,
            'cliente_telefono' => 'encrypted',
            'direccion' => 'encrypted',
            'notas' => 'encrypted',
            'regalo' => 'encrypted:array',
            'cajitas_detalle' => 'array',
            'lineas' => 'array',
        ];
    }

    /** Una factura que sigue «facturando», o un pedido pagado sin factura, pasado este tiempo está trabado. */
    public const MINUTOS_TRABADO = 30;

    /**
     * Días corridos, desde el día del pago, para entregar un pedido por ruta. Es lo que promete
     * la página («10 días como máximo», `diasEntrega` de su src/lib/esquema.js): si cambia allá,
     * cambia acá.
     */
    public const DIAS_ENTREGA_RUTA = 10;

    /**
     * Lo que la oficina tiene que mirar: «Requieren atención» en la lista y el aviso de
     * pedidos web. Para revisar, alertas, avisos rechazados, la factura que sigue
     * «facturando» y el pedido importado que no se facturó. Por updated_at: si la factura
     * falla se revierte sin tocar el pedido, y Reintentar sí lo mueve, así un pedido viejo
     * recién reintentado no cuenta como trabado. También el pedido por ruta que pasó su fecha
     * sin entregarse: la misma regla de {@see entregaVencida()}, escrita para la base.
     *
     * @param  Builder<PedidoWeb>  $q
     */
    public function scopeRequiereAtencion(Builder $q): Builder
    {
        $trabado = now()->subMinutes(self::MINUTOS_TRABADO);
        // El tope ya pasó si el día del pago es anterior a «hoy − 10» en El Salvador. Va como
        // texto y en app.timezone, que es como se guarda pagado_en: Laravel no convierte la zona.
        $pagadoAntesDe = HoraNegocio::hoy()->subDays(self::DIAS_ENTREGA_RUTA)
            ->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');

        return $q->where(fn (Builder $q) => $q->where('estado', EstadoPedidoWeb::ParaRevisar)
            ->orWhere('alerta', '<>', '')->orWhereNotNull('motivo_revision')
            ->orWhere(fn (Builder $q) => $q->whereIn('estado', [EstadoPedidoWeb::Facturando, EstadoPedidoWeb::Importado])
                ->where('updated_at', '<', $trabado))
            ->orWhere(fn (Builder $q) => $q->where('entrega_tipo', 'ruta')->whereNull('entregado_en')
                ->where('pagado_en', '<', $pagadoAntesDe)
                ->whereHas('pedidoSala', fn (Builder $q) => $q->vigentes())
                ->whereDoesntHave('dte', fn (Builder $q) => $q->where('estado', EstadoDte::Invalidado))));
    }

    /** @return BelongsTo<PedidoSala, $this> */
    public function pedidoSala(): BelongsTo
    {
        return $this->belongsTo(PedidoSala::class);
    }

    public function dte(): BelongsTo
    {
        return $this->belongsTo(Dte::class);
    }

    public function facturaLista(): bool
    {
        return $this->estado === EstadoPedidoWeb::Facturado
            && $this->dte?->estado === EstadoDte::Aceptado
            && $this->dte?->tipo_dte === TipoDte::Factura;
    }

    /**
     * Hasta qué día hay que entregarlo (AAAA-MM-DD): el del pago en El Salvador más
     * {@see DIAS_ENTREGA_RUTA}, domingos incluidos. Es la fecha que ven el vendedor y la oficina.
     * Null si recoge, si ya no hay nada que entregar o si todavía no tiene zona. En listas,
     * cargar antes `pedidoSala` y `dte`, también para {@see entregaVencida()}.
     */
    public function entregaHasta(): ?string
    {
        return $this->porEntregarEnRuta() && $this->pedidoSala?->ruta_id !== null ? $this->topeDeEntrega() : null;
    }

    /** La fecha que se le manda a la página: la misma, mientras no haya pasado. */
    public function entregaEstimada(): ?string
    {
        $hasta = $this->entregaHasta();

        return $hasta !== null && $hasta >= HoraNegocio::fechaHoy() ? $hasta : null;
    }

    /**
     * Pasó el tope sin entregarse. No mira la zona: la página promete los 10 días a todos y,
     * pasados, le muestra el atraso al comprador aunque el pedido siga «Por asignar». La misma
     * regla, para la base, está en {@see scopeRequiereAtencion()}.
     */
    public function entregaVencida(): bool
    {
        return $this->porEntregarEnRuta() && $this->topeDeEntrega() < HoraNegocio::fechaHoy();
    }

    /** Por ruta y sin entregar, con su pedido vigente y sin la factura invalidada. */
    private function porEntregarEnRuta(): bool
    {
        return $this->entrega_tipo === 'ruta' && $this->entregado_en === null
            && $this->pedidoSala?->estaVigente() === true
            && $this->dte?->getAttribute('estado') !== EstadoDte::Invalidado;
    }

    private function topeDeEntrega(): string
    {
        return HoraNegocio::aLocal($this->pagado_en)->addDays(self::DIAS_ENTREGA_RUTA)->toDateString();
    }
}

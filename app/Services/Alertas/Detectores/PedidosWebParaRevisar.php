<?php

namespace App\Services\Alertas\Detectores;

use App\Enums\EstadoPedidoWeb;
use App\Models\PedidoWeb;
use App\Services\Alertas\Detector;
use App\Services\Alertas\Hallazgo;
use App\Support\HoraNegocio;
use Carbon\CarbonInterface;

/**
 * Pedidos de la tienda web que no se facturaron solos (ADR 0011): no cumplieron un
 * candado, Hacienda rechazó la factura, la factura lleva más de media hora sin salir
 * (sigue «facturando») o el pedido pagado lleva más de media hora sin factura. También los
 * de ruta que pasaron su fecha de entrega sin entregarse. Es la misma regla de «Requieren
 * atención» ({@see PedidoWeb::scopeRequiereAtencion()}), así el botón lleva a una lista
 * donde el pedido aparece arriba. El aviso nombra solo los códigos de pedido: ni el cliente,
 * ni montos, ni el motivo, que queda guardado en el pedido.
 */
class PedidosWebParaRevisar implements Detector
{
    private const NOMBRADOS = 3;

    public function tipo(): string
    {
        return 'pedidos_web_para_revisar';
    }

    public function nombre(): string
    {
        return 'Pedidos web para revisar';
    }

    public function aplica(): bool
    {
        return true;
    }

    /** Una factura que sigue «facturando» pasado este tiempo está trabada (sin correlativo, firmador caído…). */
    public const MINUTOS_TRABADO = PedidoWeb::MINUTOS_TRABADO;

    public function revisar(): ?Hallazgo
    {
        $pendientes = PedidoWeb::query()->requiereAtencion()->orderBy('id')
            ->get(['id', 'codigo', 'estado', 'alerta', 'motivo_revision', 'pagado_en', 'updated_at']);
        $n = $pendientes->count();

        if ($n === 0) {
            return null;
        }

        $codigos = $pendientes->take(self::NOMBRADOS)->pluck('codigo')->implode(', ');

        return new Hallazgo(
            titulo: $n === 1 ? '1 pedido web requiere atención' : $n.' pedidos web requieren atención',
            detalle: 'Pedidos: '.$codigos.($n > self::NOMBRADOS ? ' y '.($n - self::NOMBRADOS).' más.' : '.'),
            queHacer: 'En la lista de pedidos web, revisá el motivo y las alertas de cada uno. '
                .'El que dice «Se pasó la fecha» ya pasó su fecha de entrega: hay que entregarlo.',
            conteo: $n,
            desde: $pendientes->map($this->desde(...))->min(),
            enlace: 'facturacion.pedidos-web.index',
        );
    }

    /**
     * Desde cuándo pide atención. El facturado sin alerta ni motivo está solo por su fecha de
     * entrega: desde que empezó el día siguiente al tope. Los demás, desde su último movimiento.
     */
    private function desde(PedidoWeb $pedido): ?CarbonInterface
    {
        if ($pedido->getAttribute('estado') === EstadoPedidoWeb::Facturado && blank($pedido->alerta) && $pedido->motivo_revision === null) {
            return HoraNegocio::aLocal($pedido->pagado_en)->startOfDay()->addDays(PedidoWeb::DIAS_ENTREGA_RUTA + 1);
        }

        return $pedido->updated_at;
    }
}

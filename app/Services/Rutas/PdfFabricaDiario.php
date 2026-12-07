<?php

namespace App\Services\Rutas;

use App\Enums\OrigenPedidoSala;
use App\Models\PedidoSalaEnvio;
use App\Models\PedidoSalaEnvioLinea;
use App\Services\Dte\DtePdfService;
use App\Support\NombreEmpresa;
use Barryvdh\DomPDF\Facade\Pdf;

class PdfFabricaDiario
{
    public function html(array $contenido): string
    {
        $fabrica = app(PedidosFabrica::class);
        $hojas = [];
        $envios = PedidoSalaEnvio::with(['lineas' => PedidoSalaEnvioLinea::enOrdenDeLaHoja(...), 'lineas.linea.producto:id,codigo_barra,nombre,codigo'])
            ->whereIn('id', $contenido['envios_ids'])->orderBy('id')->get();
        foreach ($envios as $envio) {
            $pedido = $envio->pedido;
            $pedido->load($fabrica->relaciones(conSala: true));
            $hojas[] = ['pedido' => $pedido, 'envio' => $envio,
                'web' => $pedido->origen === OrigenPedidoSala::Web,
                'corrige' => $fabrica->corrigeA($pedido, $envio)] + $fabrica->faltanteAlEnvio($pedido, $envio);
        }

        return view('fabrica.pedidos.resumen-diario-pdf', [
            'contenido' => $contenido, 'renglones' => ResumenDiarioPedidos::renglones($contenido), 'hojas' => $hojas,
            'empresa' => NombreEmpresa::actual(), 'logo' => app(DtePdfService::class)->logoSrc(),
        ])->render();
    }

    public function binario(array $contenido): string
    {
        return Pdf::loadHTML($this->html($contenido))->setPaper('letter')->output();
    }
}

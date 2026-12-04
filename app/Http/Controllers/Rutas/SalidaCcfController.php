<?php

namespace App\Http\Controllers\Rutas;

use App\Http\Controllers\Controller;
use App\Models\SalidaRuta;
use App\Models\SalidaRutaEntrega;
use App\Services\Dte\DtePdfService;
use Symfony\Component\HttpFoundation\Response;

/**
 * El PDF de un CCF de la salida: al tocar la tarjeta se abre en otra ventana, `inline`
 * (03/12/2026). Antes se descargaba (04/11/2026), pero en el iPhone, con el sistema instalado
 * como app, un PDF descargado queda a pantalla completa sin forma de guardarlo, mandarlo ni
 * volver; la ventana aparte trae su botón de compartir. Es la misma representación de
 * Facturación ({@see DtePdfService}).
 *
 * Solo sirve CCF que van en ESTA salida (la entrega se busca dentro de la salida: otra da
 * 404). Basta `rutas.ver`, que ya ve la hoja completa. El vendedor baja los suyos desde «Por
 * entregar». Un CCF invalidado sale con su cinta de «invalidado».
 */
class SalidaCcfController extends Controller
{
    public function show(SalidaRuta $salida, SalidaRutaEntrega $entrega, DtePdfService $pdf): Response
    {
        $dte = $entrega->dte ?? abort(404);

        return $pdf->pdf($dte)->stream($pdf->nombre($dte));
    }
}

<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SinInternetController extends Controller
{
    public function __invoke(Request $request): Response
    {
        // «Entrá por la red del local» es solo de la oficina (06/12/2026). El vendedor es quien
        // ve «Clientes» (`rutas.pedidos.ver`) en su layout del teléfono por no tener `rutas.ver`:
        // el mismo criterio de rutas/clientes/index y show.
        $usuario = $request->user();
        $redLocal = ! ($usuario->can('rutas.pedidos.ver') && ! $usuario->can('rutas.ver'));

        $url = config('dte.contingencia.url_local', '');
        $urlLocal = $redLocal && is_string($url) && filter_var($url, FILTER_VALIDATE_URL)
            && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https'
            ? $url : null;

        return response()->view('sin-internet', compact('redLocal', 'urlLocal'))
            ->header('Cache-Control', 'no-store, private');
    }
}

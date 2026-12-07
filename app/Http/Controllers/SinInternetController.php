<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SinInternetController extends Controller
{
    public function __invoke(Request $request): Response
    {
        // «Entrá por la red del local» es solo de la oficina (06/12/2026).
        $redLocal = $request->user()->veRedDelLocal();

        $url = config('dte.contingencia.url_local', '');
        $urlLocal = $redLocal && is_string($url) && filter_var($url, FILTER_VALIDATE_URL)
            && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https'
            ? $url : null;

        return response()->view('sin-internet', compact('redLocal', 'urlLocal'))
            ->header('Cache-Control', 'no-store, private');
    }
}

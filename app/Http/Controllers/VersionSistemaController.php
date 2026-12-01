<?php

namespace App\Http\Controllers;

use App\Support\VersionSistema;
use Illuminate\Http\JsonResponse;

/**
 * La versión del sistema, para que la app del teléfono sepa si su página quedó vieja
 * ({@see VersionSistema}). Solo la versión: nada de la persona ni de su sesión. Pide sesión
 * como el resto; sin ella, el 401 no es una versión y la página no hace nada.
 */
class VersionSistemaController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['version' => (string) config('app.version')])
            ->header('Cache-Control', 'no-store, private');
    }
}

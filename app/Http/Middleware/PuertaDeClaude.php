<?php

namespace App\Http\Middleware;

use App\Enums\ModuloSistema;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Los candados de la ruta por la que entra Claude, en este orden:
 *
 *  1. 404 si falta configurar la IP o la clave, si la conexión no viene de la IP exacta del
 *     puente o si el módulo está apagado. Para cualquier otro, la ruta no existe.
 *  2. 401 si la clave no es la del puente. En el servidor solo está su SHA-256.
 *
 * Se mira REMOTE_ADDR y no `$request->ip()`: detrás de un proxy de confianza esa sale de
 * X-Forwarded-For, que escribe quien manda el pedido.
 */
class PuertaDeClaude
{
    public function handle(Request $request, Closure $next): Response
    {
        // El puente no es un navegador: ningún error puede salir como página o redirección.
        $request->headers->set('Accept', 'application/json');

        $puente = trim((string) config('claude.puente_ip'));
        $huella = strtolower(trim((string) config('claude.clave_sha256')));

        abort_unless($puente !== '' && $huella !== ''
            && $request->server->get('REMOTE_ADDR') === $puente
            && ModuloSistema::BorradoresClaude->activo(), 404);

        $clave = (string) $request->bearerToken();
        abort_unless($clave !== '' && hash_equals($huella, hash('sha256', $clave)), 401, 'Falta la clave o no es la correcta.');

        return $next($request);
    }
}

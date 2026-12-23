<?php

/*
|--------------------------------------------------------------------------
| Claude deja créditos fiscales en borrador
|--------------------------------------------------------------------------
| La ruta POST /api/claude/borradores (App\Http\Middleware\PuertaDeClaude). Solo deja un
| borrador; lo revisa y lo emite una persona. Con la IP o la clave vacías contesta 404,
| esté como esté el interruptor.
*/

return [

    // Se prende y se apaga desde Configuración › Módulos (App\Enums\ModuloSistema::BorradoresClaude).
    'borradores_enabled' => (bool) env('CLAUDE_BORRADORES_ENABLED', false),

    // La IP exacta del puente, el único que puede entrar. Es la de la conexión, no la que
    // diga una cabecera.
    'puente_ip' => env('CLAUDE_PUENTE_IP'),

    // SHA-256 (en hexadecimal) de la clave del puente. La clave en claro vive solo en el
    // puente, nunca acá ni en la base.
    'clave_sha256' => env('CLAUDE_CLAVE_SHA256'),

];

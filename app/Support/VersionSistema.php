<?php

namespace App\Support;

/**
 * La versión del sistema que ve la app del teléfono (30/11/2026): sirve para saber si la página
 * abierta quedó vieja después de una subida (ver layouts/partials/version-nueva).
 *
 * Junta dos cosas: el manifiesto de Vite, que cambia cuando cambian el CSS o el JS, y la
 * etiqueta de la imagen (`r-<commit>`, APP_IMAGE_TAG de compose.yaml), que cambia en cada
 * subida, también en las que solo tocan PHP o vistas. Se calcula en config/app.php: en
 * producción `config:cache` la deja fija al arrancar el contenedor, así que ningún pedido lee
 * archivos ni consulta la base para saberla.
 */
final class VersionSistema
{
    /** Doce caracteres de un hash; vacía si no hay manifiesto ni etiqueta (nada que comparar). */
    public static function calcular(string $manifiesto, string $etiqueta): string
    {
        $contenido = is_file($manifiesto) ? (string) file_get_contents($manifiesto) : '';
        if ($contenido === '' && $etiqueta === '') {
            return '';
        }

        return substr(hash('sha256', $contenido."\n".$etiqueta), 0, 12);
    }
}

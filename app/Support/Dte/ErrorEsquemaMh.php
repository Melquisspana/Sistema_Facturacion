<?php

namespace App\Support\Dte;

use Illuminate\Support\Str;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\JsonPointer;

/**
 * Un error del esquema del MH dicho para quien factura: qué dato es, cuánto debe medir, cuánto
 * mide y dónde se corrige.
 *
 * Solo están los datos que alguien escribe en una pantalla (cliente, sala, empresa y producto).
 * De lo demás devuelve null y el validador deja el texto original: un error que nadie previó no
 * puede perder su detalle. No decide qué es válido; eso lo sigue diciendo el esquema.
 */
final class ErrorEsquemaMh
{
    private const CLIENTE = 'Se corrige en la ficha del cliente.';

    // El JSON no dice si el dato vino de la sala o del cliente (ver MapeadorDteSalida::receptor()).
    private const SALA = 'Se corrige en la sala de entrega o, si el documento no tiene sala, en la ficha del cliente.';

    // Con una sala elegida, el correo o el teléfono que ella no tiene se toma del cliente.
    private const CONTACTO = 'Se corrige en la sala de entrega o, si no hay sala o ahí está vacío, en la ficha del cliente.';

    private const EMPRESA = 'Se corrige en Configuración › Empresa emisora.';

    // La línea guarda una copia del producto: corregirlo no cambia la que ya está en el documento.
    private const PRODUCTO = 'Se corrige en Productos; después quitá la línea del documento y volvé a agregarla.';

    /** Lugar del dato en el JSON => [cómo se llama, dónde se corrige]. La N es la línea. */
    private const DATOS = [
        '/receptor/numDocumento' => ['el número de documento del cliente', self::CLIENTE],
        '/receptor/nrc' => ['el NRC del cliente', self::CLIENTE],
        '/receptor/nombre' => ['el nombre del cliente', self::CLIENTE],
        '/receptor/descActividad' => ['la actividad económica del cliente', self::CLIENTE],
        '/receptor/nombreComercial' => ['el nombre de la sala o el nombre comercial del cliente', self::SALA],
        '/receptor/direccion/complemento' => ['la dirección de la sala o del cliente', self::SALA],
        '/receptor/complemento' => ['la dirección de la sala o del cliente', self::SALA],
        '/receptor/telefono' => ['el teléfono de la sala o del cliente', self::CONTACTO],
        '/receptor/correo' => ['el correo de la sala o del cliente', self::CONTACTO],
        // Bloque del evento de invalidación.
        '/documento/numDocumento' => ['el número de documento del cliente', self::CLIENTE],
        '/documento/nombre' => ['el nombre del cliente', self::CLIENTE],
        '/documento/telefono' => ['el teléfono del cliente', self::CLIENTE],
        '/documento/correo' => ['el correo del cliente', self::CLIENTE],
        '/emisor/nit' => ['el NIT de la empresa', self::EMPRESA],
        '/emisor/nrc' => ['el NRC de la empresa', self::EMPRESA],
        '/emisor/nombre' => ['la razón social de la empresa', self::EMPRESA],
        '/emisor/nombreComercial' => ['el nombre comercial de la empresa', self::EMPRESA],
        '/emisor/descActividad' => ['la actividad económica de la empresa', self::EMPRESA],
        '/emisor/direccion/complemento' => ['la dirección de la empresa', self::EMPRESA],
        '/emisor/telefono' => ['el teléfono de la empresa', self::EMPRESA],
        '/emisor/correo' => ['el correo de la empresa', self::EMPRESA],
        '/cuerpoDocumento/N/codigo' => ['el código interno del producto', self::PRODUCTO],
        '/cuerpoDocumento/N/uniMedida' => ['la unidad de medida del producto', self::PRODUCTO],
    ];

    /** Datos que se eligen de una lista: medir letras no le dice nada a la persona. */
    private const DE_LISTA = ['/receptor/descActividad', '/emisor/descActividad', '/cuerpoDocumento/N/uniMedida'];

    public static function enEspanol(ValidationError $error): ?string
    {
        $ruta = $error->data()->fullPath();
        $linea = ($ruta[0] ?? null) === 'cuerpoDocumento' && isset($ruta[1]) ? (int) $ruta[1] : null;
        if ($linea !== null) {
            $ruta[1] = 'N';
        }
        $lugar = JsonPointer::pathToString($ruta);
        if (! isset(self::DATOS[$lugar])) {
            return null;
        }
        [$dato, $donde] = self::DATOS[$lugar];
        if ($linea !== null) {
            $dato .= self::deLaLinea($error->data()->root(), $linea);
        }

        $args = $error->args();
        $regla = $error->keyword();
        $problema = match (true) {
            in_array($lugar, self::DE_LISTA, true) => in_array($regla, ['minLength', 'minimum', 'maximum'], true)
                ? "{$dato} no está en la lista de Hacienda: elegí otra."
                : null,
            $regla === 'maxLength' => "{$dato} debe tener hasta {$args['max']} caracteres y tiene {$args['length']}.",
            $regla === 'minLength' && $args['length'] > 0 => "{$dato} debe tener {$args['min']} caracteres o más y tiene {$args['length']}.",
            $regla === 'minLength', $regla === 'type' && $error->data()->value() === null => "falta {$dato}.",
            default => null,
        };

        return $problema === null ? null : Str::ucfirst($problema).' '.$donde;
    }

    /** El orden de las líneas puede cambiar al generar, así que va también el nombre del producto. */
    private static function deLaLinea(mixed $documento, int $indice): string
    {
        $descripcion = data_get($documento, "cuerpoDocumento.{$indice}.descripcion");

        return ' de la línea '.($indice + 1).(is_string($descripcion) && trim($descripcion) !== '' ? ' ('.Str::limit($descripcion, 60).')' : '');
    }
}

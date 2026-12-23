<?php

namespace App\Support\Dte;

use Illuminate\Support\Arr;

/**
 * Lo que contesta Hacienda, siempre como texto. Puede mandar objetos donde se espera un
 * texto, o un texto suelto donde se espera una lista: sale tal cual (el objeto, en JSON), sin
 * dar error y sin perderse.
 */
final class TextoRespuestaMh
{
    public static function de(mixed $valor): string
    {
        return trim(is_array($valor)
            ? (string) json_encode($valor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : (string) $valor);
    }

    /**
     * Las observaciones, sin las vacías.
     *
     * @return list<string>
     */
    public static function observaciones(mixed $valor): array
    {
        return array_values(array_filter(array_map(self::de(...), Arr::wrap($valor)), fn (string $observacion) => $observacion !== ''));
    }
}

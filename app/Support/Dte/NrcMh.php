<?php

namespace App\Support\Dte;

use Illuminate\Database\Query\Expression;

/**
 * NRC (Número de Registro de Contribuyente) en el formato del MH.
 *
 * El esquema oficial lo exige SOLO con dígitos, de 2 a 8 (`^[0-9]{2,8}$`). En la
 * tarjeta de IVA viene con guion («123456-7») y así se cargaba: Hacienda rechazó un
 * CCF con «#/receptor/nrc no cumple el formato». Las copias locales del esquema no
 * traen el patrón, por eso la validación local no lo atrapaba.
 *
 * Regla única para el alta del cliente, el JSON del DTE y la búsqueda: se quitan
 * guiones y espacios; vacío queda null. Letras u otros caracteres NO se quitan:
 * los rechaza la validación del cliente en vez de cambiar el número en silencio.
 */
final class NrcMh
{
    /** Patrón del esquema del MH para el NRC. */
    public const PATRON = '/^[0-9]{2,8}$/';

    /**
     * Espacios y cualquier guion: el común y los que deja un PDF o Word al copiar
     * (U+2010 a U+2015, como la raya «–», y el signo menos U+2212). Los buscadores de las
     * pantallas de emisión repiten este mismo patrón en JavaScript.
     */
    private const SEPARADORES = '/[\s\-\x{2010}-\x{2015}\x{2212}]+/u';

    public static function normalizar(?string $nrc): ?string
    {
        if ($nrc === null) {
            return null;
        }
        $limpio = preg_replace(self::SEPARADORES, '', $nrc) ?? '';

        return $limpio === '' ? null : $limpio;
    }

    /**
     * El JSON de un DTE con el NRC del emisor y del receptor en el formato del MH. Es para
     * el JSON ya guardado que se firma sin volver a pasar por el mapeador: uno generado
     * antes de esta regla lleva «123456-7». Lo demás del documento no se toca.
     *
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    public static function enJson(array $json): array
    {
        foreach (['emisor', 'receptor'] as $parte) {
            if (isset($json[$parte]['nrc']) && is_string($json[$parte]['nrc'])) {
                $json[$parte]['nrc'] = self::normalizar($json[$parte]['nrc']);
            }
        }

        return $json;
    }

    /**
     * Para buscar: la columna del NRC sin guion. Los clientes cargados antes de esta regla
     * siguen guardados «123456-7» hasta que alguien los edite; comparada así contra los
     * dígitos buscados, se encuentran igual que los nuevos.
     */
    public static function columnaSinGuion(string $columna = 'nrc'): Expression
    {
        return new Expression("REPLACE({$columna}, '-', '')");
    }
}

<?php

namespace App\Support\Dte;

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

    public static function normalizar(?string $nrc): ?string
    {
        if ($nrc === null) {
            return null;
        }
        $limpio = preg_replace('/[\s-]+/u', '', $nrc) ?? '';

        return $limpio === '' ? null : $limpio;
    }
}

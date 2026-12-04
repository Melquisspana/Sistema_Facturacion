<?php

namespace App\Rules;

use App\Support\Dinero;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Un monto o una cantidad escritos con notación científica («1e3», «1.5E+3», «1e-5000») se
 * rechazan como un número mal escrito. Va junto a `numeric`, que sí los acepta.
 *
 * Las cuentas exactas del sistema (BCMath, {@see Dinero}) no entienden la «e» y
 * daban error 500, y desde Laravel 12.74 leer un exponente enorme guardado en una columna con
 * cast `decimal` también revienta. Nadie escribe así un monto a mano: es un error de tipeo o
 * un envío armado.
 *
 * Solo mira textos. Un número que ya llegó decodificado (JSON) no trae la «e» escrita.
 */
final class SinNotacionCientifica implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && preg_match('/e/i', $value) === 1) {
            $fail('El campo :attribute tiene que ser un número común, sin la letra e (por ejemplo, 1500.25).');
        }
    }
}

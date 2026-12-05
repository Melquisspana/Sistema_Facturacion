<?php

namespace Tests\Unit\Rules;

use App\Rules\SinNotacionCientifica;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * La regla rechaza lo que el sistema no puede contar con BCMath: un texto con la letra e y
 * también un número ya decodificado (JSON) que, al pasarlo a texto, vuelve a traer la e
 * ((string) 0.00001 da «1.0E-5») o que no es finito (1e400 en JSON llega como INF).
 */
class SinNotacionCientificaTest extends TestCase
{
    /** @return array<string, array{0: mixed}> */
    public static function rechazados(): array
    {
        return [
            'texto con exponente' => ['1e3'],
            'texto con exponente en mayúscula' => ['1.5E+3'],
            'número chico que como texto lleva la e' => [0.00001],
            'número grande que como texto lleva la e' => [1.0e20],
            'infinito' => [INF],
            'infinito negativo' => [-INF],
            'no es un número' => [NAN],
        ];
    }

    #[DataProvider('rechazados')]
    public function test_rechaza(mixed $valor): void
    {
        $this->assertSame(
            ['El campo :attribute tiene que ser un número común, sin la letra e (por ejemplo, 1500.25).'],
            $this->fallas($valor),
        );
    }

    /** @return array<string, array{0: mixed}> */
    public static function aceptados(): array
    {
        return [
            'texto común' => ['1500.25'],
            'entero' => [1500],
            'número con decimales' => [2.5],
            'número chico que como texto no lleva la e' => [0.0001],
            'cero' => [0.0],
        ];
    }

    #[DataProvider('aceptados')]
    public function test_acepta(mixed $valor): void
    {
        $this->assertSame([], $this->fallas($valor));
    }

    /** @return list<string> */
    private function fallas(mixed $valor): array
    {
        $fallas = [];
        (new SinNotacionCientifica)->validate('monto', $valor, function (string $mensaje) use (&$fallas): void {
            $fallas[] = $mensaje;
        });

        return $fallas;
    }
}

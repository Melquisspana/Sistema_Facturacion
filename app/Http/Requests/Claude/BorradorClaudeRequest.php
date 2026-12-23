<?php

namespace App\Http\Requests\Claude;

use App\Services\Dte\BorradorDeClaude;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * La forma del pedido de Claude. Lo que no está acá se ignora: la condición, el descuento,
 * la retención, la fecha, el ambiente y las observaciones los pone el sistema.
 *
 * Que el cliente, la sala, los productos y la orden existan y calcen lo decide
 * {@see BorradorDeClaude}, que contesta con el mismo formato.
 */
class BorradorClaudeRequest extends FormRequest
{
    /** La autorización es del middleware `claude.puerta`, no de acá. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            // Alcanza para los 60 productos dichos de corrido. Va a la bitácora, en JSON.
            'mensaje' => ['bail', 'required', 'string', 'max:3000'],
            'cliente' => ['bail', 'required', 'string', 'max:200'],
            'sala' => ['bail', 'nullable', 'string', 'max:200'],
            'orden_compra' => ['bail', 'nullable', 'string', 'max:50'],
            'productos' => ['bail', 'required', 'array', 'list', 'max:60'],
            'productos.*.producto' => ['bail', 'required', 'string', 'max:200'],
            // `numeric` además de `integer`: un `true` pasaría por un 1.
            'productos.*.cantidad' => ['bail', 'required', 'numeric', 'integer', 'between:1,999999'],
            // Solo para comparar con el del sistema, que guarda menos decimales que estos.
            'productos.*.precio' => ['bail', 'nullable', 'decimal:0,8', 'gt:0'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'mensaje' => 'Falta la frase con la que se pidió, o pasa de 3000 letras.',
            'cliente' => '¿Para qué cliente es? Va el nombre, el NIT o el NRC, en 200 letras como mucho.',
            'sala' => '¿Para qué sala es? Va el nombre o el código, en 200 letras como mucho.',
            'orden_compra' => '¿Qué orden de compra lleva? Tiene 50 letras como mucho.',
            'productos' => '¿Qué productos y cuántos de cada uno? Entran de 1 a 60.',
            'productos.*.producto' => '¿Qué producto es? Va el nombre o el código, en 200 letras como mucho.',
            'productos.*.cantidad' => '¿Cuántos son? La cantidad es un número entero, de 1 a 999999.',
            'productos.*.precio' => 'El precio es un número mayor que cero, sin IVA, con 8 decimales como mucho.',
        ];
    }

    /** El mismo formato que cualquier otra duda: el puente no tiene que entender los errores de Laravel. */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json(
            BorradorDeClaude::falta(BorradorDeClaude::preguntasDe($validator->errors()->messages())), 422
        ));
    }
}

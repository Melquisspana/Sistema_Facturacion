<?php

namespace App\Http\Requests\Productos;

use App\Enums\TipoImpuesto;
use App\Enums\TipoProducto;
use App\Models\Producto;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProductoRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Gestión de productos (crear/editar): permiso productos.gestionar (solo admin).
        // Autoriza ANTES de validar, así un rol sin permiso recibe 403 y no una
        // validación 302. El controlador vuelve a autorizar (defensa en profundidad).
        return (bool) $this->user()?->can('productos.gestionar');
    }

    public function rules(): array
    {
        $productoId = $this->route('producto')?->id;

        return [
            'codigo' => [
                'required', 'string', 'max:50',
                Rule::unique('productos', 'codigo')->whereNull('deleted_at')->ignore($productoId),
            ],
            // Opcional, pero único cuando viene lleno (nullable corta las reglas si va vacío).
            'codigo_barra' => [
                'nullable', 'string', 'min:6', 'max:50',
                Rule::unique('productos', 'codigo_barra')->whereNull('deleted_at')->ignore($productoId),
            ],
            // Orden de la orden de compra (App\Support\Dte\OrdenProductosOc). Vacío: al final.
            'posicion_oc' => ['nullable', 'integer', 'min:1', 'max:999'],
            'nombre' => ['required', 'string', 'max:255'],
            'descripcion' => ['nullable', 'string', 'max:1000'],
            'tipo_producto' => ['required', Rule::in(array_column(TipoProducto::cases(), 'value'))],
            'unidad_medida_id' => ['required', 'exists:unidades_medida,id'],
            'precio_unitario' => ['required', 'numeric', 'min:0'],
            'tipo_impuesto' => ['required', Rule::in(array_column(TipoImpuesto::cases(), 'value'))],
            'maneja_inventario' => ['boolean'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
            'activo' => ['required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'codigo.unique' => 'Ya existe un producto con ese código interno.',
            'codigo_barra.unique' => 'Ya existe un producto con ese código de barra.',
            'tipo_producto.in' => 'El tipo de producto debe ser un valor válido del catálogo.',
            'tipo_impuesto.in' => 'El tipo de impuesto debe ser gravado, exento o no sujeto.',
            'unidad_medida_id.exists' => 'La unidad de medida seleccionada no es válida.',
            'precio_unitario.min' => 'El precio no puede ser negativo.',
            'posicion_oc.integer' => 'La posición en la orden de compra tiene que ser un número entero.',
            'posicion_oc.min' => 'La posición en la orden de compra va de 1 a 999.',
            'posicion_oc.max' => 'La posición en la orden de compra va de 1 a 999.',
        ];
    }

    /**
     * La regla unique de arriba deja afuera los productos eliminados, pero los índices
     * únicos de la base los cuentan: sin este aviso, guardar el código de uno eliminado
     * terminaba en un error 500.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($validator) {
            foreach (['codigo', 'codigo_barra'] as $campo) {
                if ($validator->errors()->has($campo)) {
                    continue;
                }
                $aviso = Producto::avisoCodigoOcupado($campo, $this->input($campo), $this->route('producto')?->id);
                if ($aviso !== null) {
                    $validator->errors()->add($campo, $aviso);
                }
            }
        });
    }

    protected function prepareForValidation(): void
    {
        $limpio = [];
        foreach ($this->all() as $clave => $valor) {
            if (is_string($valor)) {
                $valor = trim($valor);
                if ($valor === '') {
                    $valor = null;
                }
            }
            $limpio[$clave] = $valor;
        }

        $limpio['activo'] = $this->boolean('activo');
        $limpio['maneja_inventario'] = $this->boolean('maneja_inventario');

        $this->merge($limpio);
    }
}

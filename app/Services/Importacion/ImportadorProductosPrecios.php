<?php

namespace App\Services\Importacion;

use App\Enums\TipoImpuesto;
use App\Enums\TipoProducto;
use App\Models\Cliente;
use App\Models\Producto;
use App\Models\ProductoPrecioCliente;
use App\Models\UnidadMedida;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

/**
 * Importa productos y su PRECIO ESPECIAL para un cliente desde CSV.
 *
 * - Crea/actualiza el producto por código interno (producto.codigo).
 * - Guarda el precio del archivo como precio especial del cliente en
 *   producto_precios_cliente (sin duplicar el activo).
 * - Solo importa filas con precio numérico; las demás se ignoran.
 * - Una fila con «activo» en No (el archivo de «Exportar» trae también los inactivos) se
 *   ignora: caía sobre el precio vigente y le ponía el precio y la fecha del inactivo.
 * - El precio general del producto, su tipo, impuesto, inventario y si está activo solo se
 *   fijan al CREARLO (no se pisan si ya existe).
 * Idempotente.
 */
class ImportadorProductosPrecios
{
    private const ALIAS = [
        'codigo_interno' => 'codigo',
        'codigo' => 'codigo',
        'codigo_de_barra' => 'codigo_barra',
        'codigo_barra' => 'codigo_barra',
        'descripcion_de_producto' => 'descripcion',
        'descripcion' => 'descripcion',
        'producto' => 'descripcion',
        'factor_de_empaque' => 'empaque',
        'empaque' => 'empaque',
        'fecha_de_inicio' => 'fecha_inicio',
        'fecha_inicio' => 'fecha_inicio',
        'costo_nuevo_unidad_libra_precio' => 'precio',
        'precio' => 'precio',
        'precio_calleja' => 'precio',
        'costo' => 'precio',
        'activo' => 'activo',
    ];

    public function __construct(private readonly LectorCsv $lector) {}

    public function importar(Cliente $cliente, string $ruta): ResultadoImportacion
    {
        $resultado = new ResultadoImportacion;
        $filas = $this->lector->leer($ruta, self::ALIAS);

        $unidadId = UnidadMedida::where('codigo', '59')->value('id')
            ?? UnidadMedida::whereNotNull('codigo')->value('id')
            ?? UnidadMedida::query()->value('id');

        foreach ($filas as $registro) {
            $resultado->leidas++;
            $numero = $resultado->leidas;

            $codigo = $registro['codigo'] ?? '';
            $descripcion = $registro['descripcion'] ?? '';
            // La celda vacía llega como '': cuenta como sin código de barra, igual que sin la
            // columna (antes la fila entraba con el código interno vacío).
            $barra = ($registro['codigo_barra'] ?? '') !== '' ? $registro['codigo_barra'] : null;
            $precio = $this->parsearPrecio($registro['precio'] ?? '');
            $etiqueta = $descripcion !== '' ? $descripcion : ($codigo !== '' ? $codigo : '(sin nombre)');

            if (mb_strtolower($registro['activo'] ?? '') === 'no') {
                $resultado->ignorada($numero, $etiqueta, 'Precio inactivo en el archivo: no se toca el precio vigente.');

                continue;
            }
            if ($precio === null) {
                $resultado->ignorada($numero, $etiqueta, 'Precio vacío o no numérico.');

                continue;
            }
            if ($codigo === '' && $barra === null) {
                $resultado->ignorada($numero, $etiqueta, 'Sin código interno ni código de barra.');

                continue;
            }

            // Producto por código interno (o por barra si no hay código).
            $producto = $codigo !== ''
                ? Producto::firstOrNew(['codigo' => $codigo])
                : (Producto::where('codigo_barra', $barra)->first() ?? new Producto);

            $creado = ! $producto->exists;

            $producto->codigo = $codigo !== '' ? $codigo : ($producto->codigo ?? $barra);
            $producto->nombre = $descripcion !== '' ? $descripcion : ($producto->nombre ?? $codigo);
            // $barra ya es null si la celda vino vacía: un «0» se guarda como el código que trae
            // la fila (con ?: se perdía y la fila no se encontraba al volver a importar).
            $producto->codigo_barra = $barra ?? $producto->codigo_barra;
            $producto->unidad_medida_id = $producto->unidad_medida_id ?? $unidadId;
            if (! empty($registro['empaque'])) {
                $producto->observaciones = 'Empaque: '.$registro['empaque'];
            }
            // El archivo es de precios: no dice tipo, impuesto, inventario ni si el producto
            // está activo. Esos valores van solo al crearlo; a uno que ya existe se le dejan
            // los suyos (un exento no pasa a gravado, un inactivo no vuelve al catálogo).
            if ($creado) {
                $producto->tipo_producto = TipoProducto::Bien->value;
                $producto->tipo_impuesto = TipoImpuesto::Gravado->value;
                $producto->maneja_inventario = false;
                $producto->activo = true;
                $producto->precio_unitario = $precio; // general solo al crear
            }

            // La búsqueda de arriba no ve los eliminados, pero los índices únicos de la base
            // sí: un código que ya tiene otro producto deja la fila con error (antes la
            // importación entera fallaba). Un eliminado nunca se recupera ni se pisa acá.
            $choque = $this->codigoOcupado($producto, $codigo);
            if ($choque === null) {
                try {
                    $producto->save();
                } catch (UniqueConstraintViolationException $e) {
                    // Otra importación o pantalla guardó el mismo código entre la revisión y
                    // este guardado: el índice único frenó el duplicado.
                    $choque = $this->codigoOcupado($producto, $codigo) ?? throw $e;
                }
            }
            if ($choque !== null) {
                $resultado->error($numero, $etiqueta, $choque);

                continue;
            }

            // Precio especial del cliente (sin duplicar el activo). Conserva el
            // precio anterior para mostrarlo en el reporte. Se actualiza el vigente: tomar
            // uno viejo inactivo lo reactivaba al lado del otro y el CCF seguía con aquel.
            $clave = ['producto_id' => $producto->id, 'cliente_id' => $cliente->id, 'cliente_sucursal_id' => null];
            $precioRegistro = ProductoPrecioCliente::where($clave)->orderByDesc('activo')->orderByDesc('id')->first()
                ?? new ProductoPrecioCliente($clave);
            $precioAnterior = $precioRegistro->exists ? (float) $precioRegistro->precio : null;

            $precioRegistro->fill([
                'precio' => $precio,
                'activo' => true,
                'fecha_inicio' => $this->parsearFecha($registro['fecha_inicio'] ?? null),
            ])->save();

            // Si ya había otro activo repetido, deja de estarlo (queda en la bitácora del precio).
            ProductoPrecioCliente::where($clave)->whereKeyNot($precioRegistro->id)->where('activo', true)->get()
                ->each(fn (ProductoPrecioCliente $repetido) => $repetido->update(['activo' => false]));

            $detallePrecio = $precioAnterior !== null && abs($precioAnterior - $precio) > 0.00001
                ? sprintf('Precio %s: $%.4f → $%.4f', $cliente->nombre, $precioAnterior, $precio)
                : sprintf('Precio %s: $%.4f', $cliente->nombre, $precio);
            // El precio entra, pero el producto sigue fuera del catálogo: no se puede facturar.
            if (! $producto->activo) {
                $detallePrecio .= ' (el producto está inactivo: activalo en Productos si se vuelve a vender)';
            }

            $creado
                ? $resultado->creada($numero, $producto->nombre, $detallePrecio)
                : $resultado->actualizada($numero, $producto->nombre, $detallePrecio);
        }

        return $resultado;
    }

    /**
     * Aviso si otro producto, eliminado incluido, ya tiene el código interno o el de barra.
     * Primero el de barra: una fila sin código interno usa el de barra en su lugar, y el aviso
     * tiene que hablar del código que trae la fila.
     */
    private function codigoOcupado(Producto $producto, string $codigoDeLaFila): ?string
    {
        $aviso = Producto::avisoCodigoOcupado('codigo_barra', $producto->codigo_barra, $producto->id);
        if ($aviso !== null) {
            return $aviso;
        }

        $aviso = Producto::avisoCodigoOcupado('codigo', $producto->codigo, $producto->id);

        return $aviso !== null && $codigoDeLaFila === ''
            ? 'La fila no trae código interno y usa el código de barra en su lugar. '.$aviso
            : $aviso;
    }

    private function parsearPrecio(string $valor): ?float
    {
        $valor = str_replace([',', '$', ' '], ['.', '', ''], trim($valor));
        if ($valor === '' || ! is_numeric($valor) || (float) $valor <= 0) {
            return null;
        }

        return round((float) $valor, 4);
    }

    private function parsearFecha(?string $valor): ?string
    {
        $valor = trim((string) $valor);
        if ($valor === '') {
            return null;
        }

        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'm/d/Y'] as $formato) {
            try {
                return Carbon::createFromFormat($formato, $valor)->toDateString();
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }
}

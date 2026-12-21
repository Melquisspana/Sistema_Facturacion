<?php

namespace App\Http\Requests\Clientes;

use App\Enums\CondicionPago;
use App\Enums\FormaCobroEntrega;
use App\Enums\TamanioContribuyente;
use App\Enums\TipoCliente;
use App\Enums\TipoDocumentoCliente;
use App\Enums\TipoPersona;
use App\Models\Cliente;
use App\Services\Rutas\PedidosSala;
use App\Support\Dte\NrcMh;
use App\Support\Dui;
use App\Support\Ubicacion\CoherenciaUbicacion;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validación de clientes (crear y actualizar).
 *
 * La obligatoriedad de los campos depende de `tipo_cliente`:
 * - Contribuyente (nacional, CCF): NRC, NIT, actividad económica y país El
 *   Salvador. Departamento y municipio se exigen SOLO si declara que no tendrá
 *   salas (ver `sin_salas`): en ese caso su propia ubicación es la que viaja en
 *   el CCF. Si va a tener salas, la ubicación se carga en la sala y es la sala
 *   la que valida `ValidacionPreJsonService` al generar.
 * - Consumidor final (nacional, Factura): país El Salvador; departamento y
 *   municipio OPCIONALES (la Factura 01 no valida ubicación del receptor), pero
 *   si se indican el municipio debe pertenecer al departamento. NRC NO
 *   requerido; documento opcional (DUI/NIT/otro).
 * - Exportación (FEX): país extranjero; departamento/municipio no aplican;
 *   dirección o complemento obligatorio; actividad económica obligatoria (el
 *   esquema oficial exige descActividad del receptor); NRC NO requerido.
 *
 * `sin_salas` es un campo SOLO del formulario (no existe la columna): declara que
 * el cliente no tendrá salas. No se agrega a las reglas a propósito, para que
 * nunca llegue a validated() ni a Cliente::create().
 *
 * Código de país de El Salvador en CAT-020: SV.
 */
class ClienteRequest extends FormRequest
{
    private const PAIS_EL_SALVADOR = 'SV';

    public function authorize(): bool
    {
        // Gestión de clientes (crear/editar): permiso clientes.gestionar (solo admin).
        // Autoriza ANTES de validar, así un rol sin permiso recibe 403 y no una
        // validación 302. El controlador vuelve a autorizar (defensa en profundidad).
        //
        // Solo en el ALTA (POST), `clientes.alta` también vale, y únicamente con la tienda
        // nueva de un pedido por enlazar (ClientePolicy::create). Editar sigue igual.
        $usuario = $this->user();
        if ($usuario === null) {
            return false;
        }

        return $usuario->can('clientes.gestionar') || ($this->isMethod('POST') && $usuario->can('create', [
            Cliente::class, app(PedidosSala::class)->tiendaNuevaPorEnlazar($this->input('pedido_sala'), $usuario),
        ]));
    }

    public function rules(): array
    {
        $tipo = TipoCliente::tryFrom((string) $this->input('tipo_cliente'));
        $esNacional = $tipo?->esNacional() ?? false;
        $esExportacion = $tipo?->esExportacion() ?? false;
        $esContribuyente = $tipo === TipoCliente::Contribuyente;

        $clienteId = $this->route('cliente')?->id;
        $documento = $this->input('tipo_documento');

        $reglas = [
            // «Ya pagado» es solo del pedido web: como forma habitual de un cliente, sus salas se
            // entregarían sin cobro.
            'cobro_en_entrega' => ['nullable', Rule::enum(FormaCobroEntrega::class)->except(FormaCobroEntrega::YaPagado)],
            'codigo' => [
                'nullable', 'string', 'max:50',
                Rule::unique('clientes', 'codigo')->whereNull('deleted_at')->ignore($clienteId),
            ],
            'tipo_cliente' => ['required', Rule::in(array_column(TipoCliente::cases(), 'value'))],
            'tipo_persona' => [
                $esExportacion ? 'required' : 'nullable',
                Rule::in(array_column(TipoPersona::cases(), 'value')),
            ],
            'tipo_documento' => [
                ($esContribuyente || $esExportacion) ? 'required' : 'nullable',
                Rule::in(array_column(TipoDocumentoCliente::cases(), 'value')),
            ],
            'num_documento' => [
                'nullable', 'string', 'max:25',
                'required_with:tipo_documento',
                Rule::unique('clientes', 'num_documento')
                    ->where(fn ($q) => $q->where('tipo_documento', $documento))
                    ->whereNull('deleted_at')
                    ->ignore($clienteId),
            ],
            // Solo dígitos, de 2 a 8, como lo exige el esquema del MH. El guion y los
            // espacios ya se quitaron en prepareForValidation (NrcMh::normalizar).
            'nrc' => [
                $esContribuyente ? 'required' : 'nullable',
                'string', 'regex:'.NrcMh::PATRON,
            ],
            'nombre' => ['required', 'string', 'max:255'],
            'nombre_comercial' => ['nullable', 'string', 'max:255'],
            // La actividad económica es obligatoria para contribuyente (CCF) y para
            // exportación (el esquema FEX exige descActividad del receptor, CAT-019).
            'actividad_economica_id' => [
                ($esContribuyente || $esExportacion) ? 'required' : 'nullable',
                'exists:actividades_economicas,id',
            ],
            // Distrito (división 2024). Nullable para no bloquear clientes ya cargados;
            // si se indica, debe pertenecer al departamento elegido.
            'distrito_id' => [
                'nullable',
                Rule::exists('distritos', 'id')->where(
                    fn ($q) => $q->where('departamento_id', $this->input('departamento_id'))
                ),
            ],
            'direccion' => ['nullable', 'string', 'max:255'],
            'complemento_direccion' => ['nullable', 'string', 'max:255'],
            'correo' => ['nullable', 'email', 'max:255'],
            'telefono' => ['nullable', 'string', 'max:30', 'regex:/^[0-9()+\-\s]{7,30}$/'],
            'contacto_principal' => ['nullable', 'string', 'max:255'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
            // Configuración para CCF (preparación; sin lógica de DTE todavía).
            'requiere_orden_compra' => ['boolean'],
            'etiqueta_orden_compra' => ['nullable', 'string', 'max:100'],
            'observaciones_facturacion' => ['nullable', 'string', 'max:1000'],
            // Datos del cliente (no del documento).
            'tamanio_contribuyente' => ['nullable', Rule::in(array_column(TamanioContribuyente::cases(), 'value'))],
            // Porcentaje de descuento global (0–100), no monto.
            'descuento_global_default' => ['nullable', 'numeric', 'min:0', 'max:100'],
            // Condición de operación por defecto (CAT-016). Opcional: sin valor, el
            // documento cae al default de configuración. La sala puede sobreescribirla.
            'condicion_operacion_default' => ['nullable', Rule::in(array_column(CondicionPago::cases(), 'value'))],
            // Calculado automáticamente desde el tamaño (ver prepareForValidation);
            // el request no puede forzar un valor distinto al tamaño.
            'es_agente_retencion' => ['boolean'],
            'activo' => ['required', 'boolean'],
        ];

        // El número de documento también es obligatorio para contribuyente y exportación.
        if ($esContribuyente || $esExportacion) {
            $reglas['num_documento'][] = 'required';
        }

        // Formato/validez del documento según su tipo.
        if ($documento === TipoDocumentoCliente::Nit->value) {
            $reglas['num_documento'][] = 'regex:/^(\d{4}-\d{6}-\d{3}-\d|\d{14})$/';
        }
        if ($documento === TipoDocumentoCliente::Dui->value) {
            $reglas['num_documento'][] = function ($attr, $value, $fail) {
                if (! Dui::esValido((string) $value)) {
                    $fail('El DUI no es válido (formato o dígito verificador).');
                }
            };
        }

        // País / ubicación según tipo de cliente.
        if ($esNacional) {
            $reglas['pais_id'] = ['required', Rule::exists('paises', 'id')->where('codigo', self::PAIS_EL_SALVADOR)];

            // Departamento y municipio se exigen al contribuyente SOLO cuando declara
            // que no tendrá salas: ahí su propia ubicación es la que viaja en el CCF.
            // Si va a tener salas, la ubicación se carga en la sala (y es la sala la
            // que valida ValidacionPreJsonService al generar). El consumidor final
            // nunca la necesita. En todos los casos, si se indica municipio debe
            // pertenecer al departamento.
            // `sin_salas` es solo del formulario: no se valida ni se persiste.
            $exigeUbicacion = ($tipo?->requiereUbicacionNacional() ?? false) && $this->boolean('sin_salas');
            $reglas['departamento_id'] = [$exigeUbicacion ? 'required' : 'nullable', 'exists:departamentos,id'];
            $reglas['municipio_id'] = [
                $exigeUbicacion ? 'required' : 'nullable',
                Rule::exists('municipios', 'id')->where(
                    fn ($q) => $q->where('departamento_id', $this->input('departamento_id'))
                ),
            ];
        } elseif ($esExportacion) {
            $reglas['pais_id'] = ['required', Rule::exists('paises', 'id')->where(fn ($q) => $q->where('codigo', '!=', self::PAIS_EL_SALVADOR))];
            $reglas['departamento_id'] = ['nullable', 'exists:departamentos,id'];
            $reglas['municipio_id'] = ['nullable', 'exists:municipios,id'];
        } else {
            $reglas['pais_id'] = ['nullable', 'exists:paises,id'];
            $reglas['departamento_id'] = ['nullable', 'exists:departamentos,id'];
            $reglas['municipio_id'] = ['nullable', 'exists:municipios,id'];
        }

        return $reglas;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $tipo = TipoCliente::tryFrom((string) $this->input('tipo_cliente'));

            // Exportación: exigir dirección o complemento de dirección.
            if ($tipo === TipoCliente::Exportacion
                && blank($this->input('direccion'))
                && blank($this->input('complemento_direccion'))) {
                $validator->errors()->add(
                    'direccion',
                    'Para exportación debe indicar dirección o complemento de dirección.'
                );
            }

            // Coherencia del trío departamento → municipio 2024 → distrito. Las reglas de
            // campo solo garantizan que cada nivel sea del departamento; acá se exige que
            // el DISTRITO pertenezca al MUNICIPIO elegido (el par que rechaza Hacienda).
            if (! $validator->errors()->hasAny(['departamento_id', 'municipio_id', 'distrito_id'])) {
                $problema = CoherenciaUbicacion::problema(
                    $this->integer('departamento_id') ?: null,
                    $this->integer('municipio_id') ?: null,
                    $this->integer('distrito_id') ?: null,
                );
                if ($problema !== null) {
                    $validator->errors()->add('distrito_id', $problema);
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'pais_id.exists' => 'El país no es válido para el tipo de cliente seleccionado.',
            'municipio_id.exists' => 'El municipio seleccionado no pertenece al departamento elegido.',
            'distrito_id.exists' => 'El distrito seleccionado no pertenece al departamento elegido.',
            'nrc.required' => 'El NRC es obligatorio para un cliente contribuyente.',
            'nrc.regex' => 'El NRC lleva solo números, de 2 a 8. Si lo escribís con guion, se quita solo.',
            'departamento_id.required' => 'El departamento es obligatorio para un contribuyente sin salas.',
            'municipio_id.required' => 'El municipio es obligatorio para un contribuyente sin salas.',
            'tipo_documento.required' => 'El tipo de documento es obligatorio para este tipo de cliente.',
            'num_documento.required' => 'El número de documento es obligatorio.',
            'num_documento.required_with' => 'El número de documento es obligatorio cuando se indica un tipo de documento.',
            'num_documento.unique' => 'Ya existe un cliente con ese número de documento.',
            'codigo.unique' => 'Ya existe un cliente con ese código interno.',
            'actividad_economica_id.required' => 'La actividad económica es obligatoria para clientes contribuyentes y de exportación.',
        ];
    }

    protected function prepareForValidation(): void
    {
        // Sanitización básica: recortar espacios y normalizar vacíos a null.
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

        // NRC en el formato del MH: sin guiones ni espacios («123456-7» → «1234567»).
        // Se guarda así, y la regla de rules() exige solo dígitos.
        if (array_key_exists('nrc', $limpio)) {
            $limpio['nrc'] = is_string($limpio['nrc']) ? NrcMh::normalizar($limpio['nrc']) : $limpio['nrc'];
        }

        // Configuración de orden de compra: si la requiere y no se indicó
        // etiqueta, usar "Orden de compra" por defecto. Si no la requiere, no
        // se conserva etiqueta.
        $requiereOc = $this->boolean('requiere_orden_compra');
        $limpio['requiere_orden_compra'] = $requiereOc;
        if ($requiereOc) {
            $etiqueta = trim((string) ($limpio['etiqueta_orden_compra'] ?? ''));
            $limpio['etiqueta_orden_compra'] = $etiqueta !== '' ? $etiqueta : 'Orden de compra';
        } else {
            $limpio['etiqueta_orden_compra'] = null;
        }

        // El descuento del cliente nunca es negativo; vacío equivale a 0.00.
        $descuento = $limpio['descuento_global_default'] ?? null;
        $limpio['descuento_global_default'] = ($descuento === null || $descuento === '') ? '0.00' : $descuento;

        // La retención NO se marca manualmente: se deriva del tamaño de
        // contribuyente. Solo el "grande" es agente de retención. Se ignora
        // cualquier valor de es_agente_retencion enviado por el cliente.
        $tamanio = $limpio['tamanio_contribuyente'] ?? null;
        $limpio['es_agente_retencion'] = ($tamanio === TamanioContribuyente::Grande->value);

        $this->merge($limpio);
    }
}

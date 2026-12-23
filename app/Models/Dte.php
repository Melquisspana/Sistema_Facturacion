<?php

namespace App\Models;

use App\Enums\AmbienteHacienda;
use App\Enums\CondicionPago;
use App\Enums\EstadoDte;
use App\Enums\MotivoAnulacion;
use App\Enums\TipoAnulacionMh;
use App\Enums\TipoDte;
use App\Enums\TipoNotaCredito;
use App\Observers\DteObserver;
use App\Services\Dte\BorradorDeClaude;
use App\Services\Dte\ValidadorReglasInvalidacion;
use App\Support\Dinero;
use App\Support\Dte\PoliticaInvalidacion;
use App\Support\Dte\ReglaOrdenCompra;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use Spatie\Activitylog\Models\Activity;

/**
 * Documento Tributario Electrónico (en esta fase: borrador).
 * La inmutabilidad fuera de borrador la impone DteObserver + DtePolicy.
 */
#[ObservedBy([DteObserver::class])]
class Dte extends Model
{
    use SoftDeletes;

    protected $table = 'dtes';

    protected $fillable = [
        'contingencia_id', 'contingencia_evento_id',
        'tipo_dte', 'estado', 'ambiente', 'archivado', 'archivado_en',
        'tipo_modelo', 'tipo_operacion', 'tipo_contingencia', 'motivo_contingencia',
        'establecimiento_id', 'punto_venta_id', 'correlativo_id',
        'cliente_id', 'cliente_sucursal_id', 'dte_relacionado_id',
        // Consumidor final nombrado sin Cliente (factura de la tienda web, ADR 0011).
        'receptor_nombre', 'receptor_correo',
        'ejercicio', 'numero_control', 'numero_interno', 'codigo_generacion', 'sello_recepcion',
        'respuesta_mh', 'respuesta_mh_path', 'fecha_procesamiento_mh',
        'condicion_operacion', 'forma_pago', 'numero_orden_compra',
        'cod_incoterms', 'desc_incoterms', 'tipo_item_expor', 'recinto_fiscal', 'tipo_regimen', 'regimen',
        'fecha_emision', 'hora_emision', 'observaciones', 'motivo', 'tipo_nota_credito', 'sucursal_averia_id', 'moneda',
        'motivo_anulacion', 'observacion_anulacion', 'fecha_anulacion', 'invalidado_by',
        'codigo_generacion_invalidacion', 'tipo_anulacion', 'json_invalidacion_path', 'jws_invalidacion_path',
        'sello_invalidacion', 'respuesta_mh_invalidacion', 'respuesta_mh_invalidacion_path',
        'fecha_invalidacion', 'fecha_procesamiento_invalidacion',
        'total_no_sujeto', 'total_exento', 'total_gravado', 'total_exportacion',
        'descuento_no_sujeto', 'descuento_exento', 'descuento_gravado',
        'descuento_global', 'descuento_porcentaje_aplicado', 'total_descuento', 'subtotal', 'iva',
        'aplica_retencion_iva', 'iva_retenido', 'retencion_renta',
        'monto_total_operacion', 'total_antes_retencion', 'total_pagar', 'total_letras',
        'flete', 'seguro',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'tipo_dte' => TipoDte::class,
            'estado' => EstadoDte::class,
            'ambiente' => AmbienteHacienda::class,
            'condicion_operacion' => CondicionPago::class,
            'tipo_nota_credito' => TipoNotaCredito::class,
            'motivo_anulacion' => MotivoAnulacion::class,
            'fecha_anulacion' => 'datetime',
            'tipo_anulacion' => TipoAnulacionMh::class,
            'respuesta_mh_invalidacion' => 'array',
            'fecha_invalidacion' => 'datetime',
            'fecha_procesamiento_invalidacion' => 'datetime',
            'fecha_emision' => 'date',
            'fecha_procesamiento_mh' => 'datetime',
            'archivado' => 'boolean',
            'archivado_en' => 'datetime',
            'numero_sistema' => 'integer',
            'ejercicio' => 'integer',
            'respuesta_mh' => 'array',
            'aplica_retencion_iva' => 'boolean',
            'total_no_sujeto' => 'decimal:2',
            'total_exento' => 'decimal:2',
            'total_gravado' => 'decimal:2',
            'total_exportacion' => 'decimal:2',
            'descuento_no_sujeto' => 'decimal:2',
            'descuento_exento' => 'decimal:2',
            'descuento_gravado' => 'decimal:2',
            'descuento_global' => 'decimal:2',
            'descuento_porcentaje_aplicado' => 'decimal:2',
            'total_descuento' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'iva' => 'decimal:2',
            'iva_retenido' => 'decimal:2',
            'retencion_renta' => 'decimal:2',
            'monto_total_operacion' => 'decimal:2',
            'total_antes_retencion' => 'decimal:2',
            'total_pagar' => 'decimal:2',
            'flete' => 'decimal:2',
            'seguro' => 'decimal:2',
        ];
    }

    public function contingencia(): BelongsTo
    {
        return $this->belongsTo(Contingencia::class);
    }

    public function contingenciaEvento(): BelongsTo
    {
        return $this->belongsTo(ContingenciaEvento::class);
    }

    public function loteDte(): BelongsTo
    {
        return $this->belongsTo(LoteDte::class);
    }

    public function esTransitorio(): bool
    {
        return (bool) config('dte.contingencia.enabled', false)
            && $this->estado === EstadoDte::Firmado
            && $this->contingencia_id !== null
            && blank($this->sello_recepcion);
    }

    /**
     * Documentos de PRODUCCIÓN real (ambiente MH '01'), SIEMPRE, sin importar el
     * ambiente operativo de la instalación que consulta. Es el filtro de paneles
     * administrativos de negocio (Dashboard) y de invalidación real: ahí un CCF de
     * pruebas (ambiente 00) nunca debe contar ni aparecer.
     */
    public function scopeProduccion(Builder $q): Builder
    {
        return $q->where('ambiente', AmbienteHacienda::Produccion->value);
    }

    /**
     * Documentos del AMBIENTE OPERATIVO ACTUAL de ESTA instalación (config('dte.ambiente')):
     * '00' en desarrollo/APITEST, '01' en el servidor de producción. Es el filtro del
     * listado principal de Facturación (borradores incluidos, para poder seguir
     * trabajando): a diferencia de scopeProduccion(), NO fuerza siempre ambiente '01' —
     * eso solo aplica al Dashboard (negocio), no a la pantalla operativa donde se crean
     * y editan documentos.
     */
    public function scopeAmbienteOperativoActual(Builder $q): Builder
    {
        return $q->where('ambiente', (string) config('dte.ambiente'));
    }

    /**
     * Documentos de PRUEBA / piloto / simulación (ambiente MH '00'). No se muestran en
     * el listado principal; su acceso vive escondido en el panel de Auditoría.
     */
    public function scopePruebas(Builder $q): Builder
    {
        return $q->where('ambiente', AmbienteHacienda::Pruebas->value);
    }

    /** Único estado editable. */
    public function esEditable(): bool
    {
        return $this->estado === EstadoDte::Borrador;
    }

    /**
     * Base gravada neta de descuento y sin IVA. En la Factura (01) `total_gravado` ya
     * viene así de la calculadora; en CCF y NC es el gravado antes del descuento global,
     * que va aparte en `descuento_gravado`. La exportación no tiene gravado (da 0.00).
     */
    public function baseGravadaNeta(): string
    {
        if ($this->tipo_dte === TipoDte::Factura) {
            return Dinero::redondear((string) $this->total_gravado, 2);
        }

        return Dinero::redondear(Dinero::restar((string) $this->total_gravado, (string) $this->descuento_gravado), 2);
    }

    /**
     * Ventas antes del descuento global, como las declara el JSON: la suma de los ítems
     * (totalGravada, totalExenta y totalNoSuj). En la Factura (01) la venta gravada lleva
     * el IVA incluido, igual que su precio; en la exportación (11) es la venta exportada,
     * que el JSON también manda como totalGravada. Es lo que muestran el PDF y la pantalla.
     *
     * @return array{gravada: string, exenta: string, no_sujeta: string}
     */
    public function ventasAntesDelDescuento(): array
    {
        $suma = fn (callable $monto): string => Dinero::redondear(
            $this->lineas->reduce(fn (string $total, DteLinea $linea) => Dinero::sumar($total, $monto($linea)), '0'),
            2
        );

        return [
            'gravada' => $suma(fn (DteLinea $l): string => match ($this->tipo_dte) {
                TipoDte::Factura => Dinero::sumar((string) $l->venta_gravada, (string) $l->iva_linea),
                TipoDte::FacturaExportacion => (string) $l->venta_exportacion,
                default => (string) $l->venta_gravada,
            }),
            'exenta' => $suma(fn (DteLinea $l): string => (string) $l->venta_exenta),
            'no_sujeta' => $suma(fn (DteLinea $l): string => (string) $l->venta_no_sujeta),
        ];
    }

    /** Signo del documento en un total de ventas: la nota de crédito resta. */
    public function signoEnVentas(): int
    {
        return $this->tipo_dte === TipoDte::NotaCredito ? -1 : 1;
    }

    /** ¿Anulado/invalidado internamente? */
    public function esAnulado(): bool
    {
        return $this->estado === EstadoDte::Invalidado;
    }

    /**
     * ¿Ya tiene un evento de invalidación oficial registrado? (sello de invalidación
     * presente — en mock, ficticio marcado — o estado ya invalidado). Sirve de candado
     * de idempotencia para no invalidar dos veces.
     */
    public function tieneEventoInvalidacion(): bool
    {
        return filled($this->sello_invalidacion) || $this->esAnulado();
    }

    /**
     * ¿Este documento exige número de orden de compra? (regla única de dominio).
     * Solo aplica al CCF; delega en {@see ReglaOrdenCompra}.
     */
    public function requiereOrdenCompra(): bool
    {
        return ReglaOrdenCompra::requeridaParaDte($this);
    }

    public function establecimiento(): BelongsTo
    {
        return $this->belongsTo(Establecimiento::class);
    }

    public function puntoVenta(): BelongsTo
    {
        return $this->belongsTo(PuntoVenta::class);
    }

    public function correlativo(): BelongsTo
    {
        return $this->belongsTo(Correlativo::class);
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    /**
     * Historial de envíos por correo (manual) al cliente, más reciente primero.
     *
     * @return HasMany<DteEnvio, $this>
     */
    public function envios(): HasMany
    {
        return $this->hasMany(DteEnvio::class)->latest();
    }

    /** Sala/sucursal comercial del cliente (referencia, no receptor fiscal). */
    public function clienteSucursal(): BelongsTo
    {
        return $this->belongsTo(ClienteSucursal::class);
    }

    /** Documento original (para NC/ND). */
    public function dteRelacionado(): BelongsTo
    {
        return $this->belongsTo(Dte::class, 'dte_relacionado_id');
    }

    /**
     * ¿El documento fue ACEPTADO REALMENTE por Hacienda (no mock/simulado ni solo local)?
     * Requiere estado aceptado + sello de recepción real (no MOCK) + huella de procesamiento
     * del MH (fecha_procesamiento_mh). Las aceptaciones mock (sello "MOCK-…", sin
     * fecha_procesamiento_mh) NO cuentan: su codigoGeneracion no existe en el MH.
     */
    public function aceptadoRealmentePorMh(): bool
    {
        $sello = (string) $this->sello_recepcion;

        return $this->estado === EstadoDte::Aceptado
            && $sello !== ''
            && ! str_starts_with(strtoupper($sello), 'MOCK')
            && $this->fecha_procesamiento_mh !== null;
    }

    /**
     * La respuesta guardada de Hacienda, siempre como texto, para mostrarla. Una observación
     * que no vino como texto (el MH puede mandar objetos) sale tal cual, en JSON: ni rompe la
     * pantalla ni se pierde.
     *
     * @return array{estado: string, codigoMsg: string, descripcionMsg: string, clasificaMsg: string, observaciones: list<string>}
     */
    public function respuestaMhEnTexto(): array
    {
        $texto = fn (mixed $valor): string => trim(is_array($valor)
            ? (string) json_encode($valor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : (string) $valor);
        $dato = fn (string $clave): string => $texto(data_get($this->respuesta_mh, $clave));

        return [
            'estado' => $dato('estado'),
            'codigoMsg' => $dato('codigoMsg'),
            'descripcionMsg' => $dato('descripcionMsg'),
            'clasificaMsg' => $dato('clasificaMsg'),
            'observaciones' => collect(Arr::wrap(data_get($this->respuesta_mh, 'observaciones')))
                ->map($texto)->filter(fn (string $observacion) => $observacion !== '')->values()->all(),
        ];
    }

    /**
     * Por qué rechazó Hacienda el documento, en una línea: la descripción y las observaciones.
     * El único texto del motivo: lo muestran la ficha, «Pendientes de envío» y el pedido web.
     */
    public function motivoRechazo(): string
    {
        $respuesta = $this->respuestaMhEnTexto();
        // «Sin mensaje.» no lo dice Hacienda: es el relleno de DteTransmisionService cuando no manda descripción.
        $descripcion = $respuesta['descripcionMsg'] === 'Sin mensaje.' ? '' : $respuesta['descripcionMsg'];
        $partes = array_filter([$descripcion, implode('; ', $respuesta['observaciones'])]);

        return $partes !== [] ? implode(' — ', $partes) : 'sin motivo informado.';
    }

    /** ¿Ya tiene numeración global visible del sistema? (solo producción generada). */
    public function tieneNumeroSistema(): bool
    {
        return $this->numero_sistema !== null;
    }

    /**
     * Numeración GLOBAL VISIBLE para pantalla: "N.º 7". Nunca expone `dtes.id`, que es
     * solo la primary key técnica (para soporte/auditoría se muestra aparte y etiquetado).
     *
     * Sin número hay tres casos distintos que NO deben confundirse:
     *  - PRUEBAS/APITEST → "no aplica (pruebas)": la serie visible es solo de producción,
     *    así que estos documentos nunca tendrán número.
     *  - borrador de producción → "pendiente": lo tomará al generarse.
     *  - producción ya emitida sin número → "pendiente de asignar": son los documentos
     *    anteriores a esta funcionalidad, a la espera del backfill confirmado a mano.
     */
    public function etiquetaNumeroSistema(): string
    {
        if ($this->tieneNumeroSistema()) {
            return 'N.º '.$this->numero_sistema;
        }

        if ($this->ambiente?->esProduccion() !== true) {
            return 'no aplica (pruebas)';
        }

        return $this->esEditable() ? 'pendiente' : 'pendiente de asignar';
    }

    /**
     * Título del documento para encabezados: "Nota de Crédito N.º 7",
     * "Nota de Crédito (borrador)" o, sin número posible, con la aclaración del caso.
     */
    public function tituloDocumento(): string
    {
        $tipo = $this->tipo_dte->label();

        if ($this->tieneNumeroSistema()) {
            return $tipo.' N.º '.$this->numero_sistema;
        }

        if ($this->esEditable()) {
            return $tipo.' (borrador)';
        }

        return $tipo.($this->ambiente?->esProduccion() === true ? ' (sin N.º de sistema)' : ' (pruebas)');
    }

    /**
     * ¿Este documento se puede ARCHIVAR (retirar de la operación diaria)? Solo un DTE
     * RECHAZADO por Hacienda: nunca un aceptado, un invalidado, ni uno en curso
     * (borrador/generado/firmado/enviado). Archivar no borra ni libera correlativos.
     */
    public function esArchivable(): bool
    {
        return $this->estado === EstadoDte::Rechazado && ! $this->archivado;
    }

    /** ¿Está archivado? Un archivado no admite ninguna acción operativa. */
    public function estaArchivado(): bool
    {
        return (bool) $this->archivado;
    }

    /** Las NC de pronto pago ya fueron descontadas: no van en el PPQ ni en el quedan. */
    public function scopeSinNcProntoPago(Builder $q): Builder
    {
        return $q->where(fn (Builder $sub) => $sub
            ->where('tipo_dte', '!=', TipoDte::NotaCredito->value)
            ->orWhereNull('tipo_nota_credito')
            ->orWhere('tipo_nota_credito', '!=', TipoNotaCredito::ProntoPago->value));
    }

    /** Scope: ya generados o emitidos, con número de control o interno. Un borrador no tiene ninguno. */
    public function scopeConNumero(Builder $q): Builder
    {
        return $q->where(fn (Builder $sub) => $sub->whereNotNull('numero_control')->orWhereNotNull('numero_interno'));
    }

    /** Scope: documentos NO archivados (lo que se ve en la operación diaria). */
    public function scopeNoArchivados(Builder $q): Builder
    {
        return $q->where('archivado', false);
    }

    /** Scope: rechazados YA archivados (filtro dedicado del listado y auditoría). */
    public function scopeRechazadosArchivados(Builder $q): Builder
    {
        return $q->where('archivado', true)->where('estado', EstadoDte::Rechazado->value);
    }

    /**
     * Documentos que todavía ocupan un albarán: incluye borradores y rechazadas
     * sin archivar. No define el saldo fiscal; esa regla vive en SaldoMontoCcf.
     */
    public function scopeConsumeSaldoAcreditable(Builder $q): Builder
    {
        return $q->where('estado', '!=', EstadoDte::Invalidado->value)
            ->whereNot(fn (Builder $sub) => $sub
                ->where('estado', EstadoDte::Rechazado->value)
                ->where('archivado', true));
    }

    /** Scope: documentos ACEPTADOS REALMENTE por Hacienda (mismos criterios que aceptadoRealmentePorMh). */
    public function scopeAceptadoRealMh(Builder $q): Builder
    {
        return $q->where('estado', EstadoDte::Aceptado->value)
            ->whereNotNull('sello_recepcion')
            ->where('sello_recepcion', '!=', '')
            ->whereRaw('UPPER(sello_recepcion) NOT LIKE ?', ['MOCK%'])
            ->whereNotNull('fecha_procesamiento_mh');
    }

    /**
     * Scope: lo que Hacienda ya procesó de verdad: aceptados y los anulados que antes se
     * aceptaron (con sello real). Fuera borradores, generados, firmados, enviados sin
     * respuesta, rechazados y la anulación interna de un generado (sin sello). Es lo único
     * que ve Jefatura en Documentos fiscales (12/11/2026).
     */
    public function scopeProcesadoPorHacienda(Builder $q): Builder
    {
        return $q->whereIn('estado', [EstadoDte::Aceptado->value, EstadoDte::Invalidado->value])
            ->whereNotNull('sello_recepcion')
            ->where('sello_recepcion', '!=', '')
            ->whereRaw('UPPER(sello_recepcion) NOT LIKE ?', ['MOCK%'])
            ->whereNotNull('fecha_procesamiento_mh');
    }

    /** Lo mismo que {@see scopeProcesadoPorHacienda()} para un documento ya cargado. */
    public function procesadoPorHacienda(): bool
    {
        $sello = (string) $this->sello_recepcion;

        return in_array($this->estado, [EstadoDte::Aceptado, EstadoDte::Invalidado], true)
            && $sello !== ''
            && ! str_starts_with(strtoupper($sello), 'MOCK')
            && $this->fecha_procesamiento_mh !== null;
    }

    /**
     * El número corto del documento: el correlativo final del número de control sin ceros
     * («777»), el mismo que muestra Facturas por cobrar (CobroDocumento::correlativoCorto()).
     * Es lo que ve Jefatura en lugar del número de control (13/11/2026). Sin número de
     * control (borrador), el N.º del sistema.
     */
    public function correlativoCorto(): string
    {
        return preg_match('/(\d+)$/', (string) $this->numero_control, $m)
            ? (ltrim($m[1], '0') ?: '0')
            : $this->etiquetaNumeroSistema();
    }

    /**
     * Sala a la que CORRESPONDE una nota por avería. Puede no ser la sala receptora del
     * documento (esa es clienteSucursal, la del CCF relacionado): cuando la avería se
     * acredita contra un CCF de otra sala del mismo cliente, el producto dañado sigue
     * siendo de la sala de acá. Null en el resto de las modalidades.
     */
    public function sucursalAveria(): BelongsTo
    {
        return $this->belongsTo(ClienteSucursal::class, 'sucursal_averia_id');
    }

    /**
     * Albarán de crédito que originó esta nota de crédito (AC02 avería / AC04 devolución
     * y equivalentes de otros clientes). Solo lo tienen las NC de clientes con perfil
     * documental; en cualquier otro documento es null.
     */
    public function albaran(): HasOne
    {
        return $this->hasOne(DteAlbaran::class, 'dte_id');
    }

    /**
     * Renglón del lote de exportación en el que esta nota de crédito ya viajó al cliente.
     * Existe como relación —y no como bandera en `dtes`— para que «ya exportada» tenga una
     * sola fuente: la fila del lote. Null mientras la nota siga pendiente de enviar.
     */
    public function exportacionItem(): HasOne
    {
        return $this->hasOne(NcExportacionItem::class, 'dte_id');
    }

    /** Notas de crédito/débito que referencian a este documento. */
    public function notas(): HasMany
    {
        return $this->hasMany(Dte::class, 'dte_relacionado_id');
    }

    /**
     * Notas de crédito (05) y de débito (06) emitidas contra este documento que están
     * FISCALMENTE VIGENTES: aceptadas REALMENTE por Hacienda y no invalidadas.
     *
     * ── Por qué esta definición y no «cualquier relación» ─────────────────────
     * Reemplaza a la antigua `notasCreditoRelacionadas()`, que contaba cualquier nota
     * salvo las de borrador. Eso mezclaba hechos distintos: un rechazo, una firma mock o
     * una nota ya invalidada NO son una corrección fiscal viva, y el manual funcional
     * (págs. 13-16) prohíbe invalidar el documento original solo cuando existe una nota
     * VALIDADA vigente. `aceptadoRealMh()` es justamente ese criterio: estado aceptado,
     * sello real (no MOCK) y huella de procesamiento del MH; un estado Invalidado deja
     * de cumplirlo por sí solo.
     *
     * ── Qué NO filtra, deliberadamente ────────────────────────────────────────
     *  · `archivado`: archivar es un gesto de ORGANIZACIÓN interna, no una invalidación.
     *    Una nota aceptada y archivada sigue existiendo ante Hacienda y sigue bloqueando.
     *  · el AMBIENTE: la regla vale igual en apitest ('00') que en producción ('01'); la
     *    relación ya es entre documentos del mismo emisor y ambiente.
     *
     * Incluye la ND 06 porque el MODELO puede representar esa relación aunque el sistema
     * todavía no tenga flujo de emisión de notas de débito. LIMITACIÓN registrada: solo
     * se protege lo que `dte_relacionado_id` puede expresar — una nota emitida en OTRO
     * sistema contra este mismo documento no es visible aquí y no se puede detectar.
     *
     * Esta relación LISTA, no PROHÍBE. Responde «¿qué notas vigentes hay contra este
     * documento?» para cualquier tipo, porque la pregunta tiene sentido para cualquiera.
     * Convertir esa lista en un bloqueo es decisión de
     * {@see PoliticaInvalidacion::dependeDeNotasVigentes()}, que hoy solo
     * responde que sí para el CCF: poder representar una relación no acredita una
     * prohibición fiscal.
     */
    public function notasFiscalesVigentes(): HasMany
    {
        return $this->notas()
            ->whereIn('tipo_dte', [TipoDte::NotaCredito->value, TipoDte::NotaDebito->value])
            ->aceptadoRealMh();
    }

    /**
     * ¿Tiene al menos una nota de crédito/débito fiscalmente vigente en su contra?
     *
     * Es una pregunta DESCRIPTIVA, no el candado. Que exista una nota vigente no implica
     * que este documento no se pueda invalidar: quién depende de esas notas lo decide
     * {@see PoliticaInvalidacion::dependeDeNotasVigentes()} —hoy, solo
     * el CCF— y quién aplica esa decisión es
     * {@see ValidadorReglasInvalidacion::notasQueBloquean()}. Cuando sí
     * corresponde, el bloqueo no admite confirmación ni flag que lo salte.
     */
    public function tieneNotaFiscalVigente(): bool
    {
        // Un documento aún sin persistir no tiene clave con la que relacionar notas: sin
        // esta guarda la consulta buscaría `dte_relacionado_id is null` y arrastraría filas
        // ajenas.
        return $this->exists && $this->notasFiscalesVigentes()->exists();
    }

    /**
     * ¿Este documento está PROTEGIDO como evidencia (p.ej. cierre de una fase de
     * pruebas en APITEST) y por tanto NUNCA debe invalidarse —ni mock ni real— por
     * esta vía, sin excepción? Configurable por número de control o código de
     * generación (más estables que el id interno entre entornos/migraciones) vía
     * `config('dte.invalidacion.protegidos_numero_control' / 'protegidos_codigo_generacion')`.
     * Sin nada configurado, ningún documento está protegido (comportamiento anterior).
     *
     * La protección es un mecanismo ESPECÍFICO de apitest (ambiente '00': cierre de una
     * fase de pruebas). Un DTE de PRODUCCIÓN (ambiente '01') nunca puede quedar
     * protegido por esta vía, aunque su `numero_control` coincida con el de un
     * documento de apitest (mismo establecimiento/punto de venta, otro ambiente): el
     * ambiente forma parte de la identidad real del documento ante el MH.
     */
    public function estaProtegidoComoEvidencia(): bool
    {
        if ($this->ambiente !== AmbienteHacienda::Pruebas) {
            return false;
        }

        $numerosControl = self::normalizarListaProteccion(config('dte.invalidacion.protegidos_numero_control', []));
        $codigosGeneracion = self::normalizarListaProteccion(config('dte.invalidacion.protegidos_codigo_generacion', []));

        if (filled($this->numero_control) && in_array(strtoupper((string) $this->numero_control), $numerosControl, true)) {
            return true;
        }

        return filled($this->codigo_generacion) && in_array(strtoupper((string) $this->codigo_generacion), $codigosGeneracion, true);
    }

    /** @return array<int, string> */
    private static function normalizarListaProteccion(mixed $valores): array
    {
        return collect(is_array($valores) ? $valores : [])
            ->map(fn ($v) => strtoupper(trim((string) $v)))
            ->filter(fn ($v) => $v !== '')
            ->values()
            ->all();
    }

    public function lineas(): HasMany
    {
        return $this->hasMany(DteLinea::class)->orderBy('numero_linea');
    }

    /**
     * Lista de Empaque (módulo Exportaciones) desde la que se creó este DTE, si
     * fue creado por ese camino. Nullable: la mayoría de DTE no vienen de ahí.
     */
    public function exportacionOrigen(): HasOne
    {
        return $this->hasOne(Exportacion::class, 'dte_id');
    }

    public function historial(): HasMany
    {
        return $this->hasMany(DteEstadoHistorial::class)->orderByDesc('id');
    }

    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Usuario que anuló el documento (reutiliza invalidado_by). */
    public function anuladoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invalidado_by');
    }

    /** Los envíos de la fábrica que se facturaron en este CCF («Viene del pedido N»). */
    public function enviosPedido(): HasMany
    {
        return $this->hasMany(PedidoSalaEnvio::class, 'dte_id');
    }

    /**
     * El pedido de la tienda web que se facturó con esta Factura 01; null en cualquier otro.
     *
     * @return HasOne<PedidoWeb, $this>
     */
    public function pedidoWeb(): HasOne
    {
        return $this->hasOne(PedidoWeb::class, 'dte_id');
    }

    /**
     * La anotación de que este borrador lo dejó Claude, con lo que le pidieron; null en
     * cualquier otro documento ({@see BorradorDeClaude}).
     *
     * @return MorphOne<Activity, $this>
     */
    public function marcaDeClaude(): MorphOne
    {
        return $this->morphOne(Activity::class, 'subject')->where('log_name', BorradorDeClaude::BITACORA);
    }

    /**
     * La definición ÚNICA de «el envío ya está facturado»: el documento no está borrado
     * (suave) ni quedó invalidado o rechazado, que son finales. El borrador cuenta: ya
     * tiene dueño. Explícito sobre `deleted_at` para que valga también con `withTrashed`.
     */
    public function scopeCuentaComoFacturado(Builder $q): Builder
    {
        return $q->whereNull($q->getModel()->qualifyColumn('deleted_at'))
            ->whereNotIn($q->getModel()->qualifyColumn('estado'), [EstadoDte::Invalidado->value, EstadoDte::Rechazado->value]);
    }

    /** Lo mismo que {@see scopeCuentaComoFacturado()} con el documento ya cargado. */
    public function sigueFacturado(): bool
    {
        return ! $this->trashed() && ! in_array($this->estado, [EstadoDte::Invalidado, EstadoDte::Rechazado], true);
    }
}

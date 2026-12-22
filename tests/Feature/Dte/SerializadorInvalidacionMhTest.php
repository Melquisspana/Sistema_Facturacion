<?php

namespace Tests\Feature\Dte;

use App\DataTransferObjects\Dte\Salida\EventoInvalidacionData;
use App\Enums\AmbienteHacienda;
use App\Enums\EstadoDte;
use App\Enums\TipoAnulacionMh;
use App\Enums\TipoDte;
use App\Exceptions\Dte\DteNoSerializableException;
use App\Http\Requests\Dte\TransmitirInvalidacionRequest;
use App\Models\Cliente;
use App\Models\Dte;
use App\Models\Empresa;
use App\Models\Establecimiento;
use App\Models\PuntoVenta;
use App\Services\Dte\DteSchemaValidator;
use App\Services\Dte\Serializadores\SerializadorInvalidacionMh;
use App\Support\Dte\DocumentoIdentidadMh;
use App\Support\HoraNegocio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SerializadorInvalidacionMhTest extends TestCase
{
    use RefreshDatabase;

    /** Datos ficticios con la forma de una NC aceptada por apitest (sello/UUID/numero de control). */
    private const NC_CODIGO_GENERACION = '00000000-0000-4000-8000-000000000010';

    private const NC_SELLO = '2026000000000000000000000000000000000003'; // 40 chars

    private const NC_NUMERO_CONTROL = 'DTE-05-M001P001-000000000000020'; // 31 chars

    /**
     * NC tipo 05 ACEPTADA REALMENTE por el MH (in memory: relaciones seteadas y campos
     * de aceptación reales), sin persistir el DTE (mismo espíritu que los tests de
     * serializadores). No toca el flujo de generación/firma/transmisión.
     */
    private function ncAceptada(bool $aceptada = true): Dte
    {
        $empresa = Empresa::create([
            'razon_social' => 'Titular de Ejemplo',
            'nombre_comercial' => 'Dulces La Negrita',
            'nit' => '06140000000901',
            'nrc' => '1000017',
            'telefono' => '22220000',
            'correo' => 'facturacion@example.com',
            'ambiente' => '00',
            'activo' => true,
        ]);
        $estab = Establecimiento::create([
            'empresa_id' => $empresa->id, 'codigo' => 'M001', 'nombre' => 'Casa Matriz', 'activo' => true,
        ]);
        $pv = PuntoVenta::create([
            'establecimiento_id' => $estab->id, 'codigo' => 'P001', 'nombre' => 'Caja 1', 'activo' => true,
        ]);
        $cliente = Cliente::factory()->contribuyente()->create([
            'nombre' => 'Calleja, S.A. de C.V.',
            'num_documento' => '0614-555555-101-5',
            'telefono' => '22220001',
            'correo' => 'responsable@example.com',
        ]);

        // DTE en memoria (no persistido): así el serializador lee atributos + relaciones
        // sin depender del observer de inmutabilidad ni del flujo de emisión.
        $dte = new Dte([
            'tipo_dte' => TipoDte::NotaCredito->value,
            'ambiente' => AmbienteHacienda::Pruebas->value,
            'numero_control' => self::NC_NUMERO_CONTROL,
            'codigo_generacion' => self::NC_CODIGO_GENERACION,
            'sello_recepcion' => $aceptada ? self::NC_SELLO : null,
            'fecha_emision' => '2026-06-30',
            'hora_emision' => '22:26:52',
        ]);
        $dte->estado = $aceptada ? EstadoDte::Aceptado : EstadoDte::Generado;
        // aceptadoRealmentePorMh() exige huella de procesamiento real del MH.
        $dte->fecha_procesamiento_mh = $aceptada ? HoraNegocio::ahora()->format('Y-m-d H:i:s') : null;

        $estab->setRelation('empresa', $empresa);
        $dte->setRelation('establecimiento', $estab);
        $dte->setRelation('puntoVenta', $pv);
        $dte->setRelation('cliente', $cliente);

        return $dte;
    }

    private function evento(TipoAnulacionMh $tipo = TipoAnulacionMh::RescindirOperacion, ?string $reemplazo = null, ?string $motivo = null): EventoInvalidacionData
    {
        return new EventoInvalidacionData(
            tipoAnulacion: $tipo,
            nombreResponsable: 'Responsable de Prueba',
            tipoDocResponsable: '13',
            numDocResponsable: '040000000',
            nombreSolicita: 'Calleja Cuentas por Pagar',
            tipoDocSolicita: '36',
            numDocSolicita: '06145555551015',
            motivoAnulacion: $motivo,
            codigoGeneracionReemplazo: $reemplazo,
        );
    }

    public function test_evento_es_valido_contra_schema_v3(): void
    {
        $dte = $this->ncAceptada();
        $evento = app(SerializadorInvalidacionMh::class)->serializar($dte, $this->evento());

        $res = app(DteSchemaValidator::class)->validarInvalidacion($evento);

        $this->assertTrue($res['valido'], 'Errores: '.implode(' | ', $res['errores']));
    }

    public function test_usa_los_datos_reales_de_la_nc_en_el_bloque_documento(): void
    {
        $dte = $this->ncAceptada();
        $evento = app(SerializadorInvalidacionMh::class)->serializar($dte, $this->evento());

        $doc = $evento['documento'];
        $this->assertSame('05', $doc['tipoDte']);
        $this->assertSame(self::NC_CODIGO_GENERACION, $doc['codigoGeneracion']);
        $this->assertSame(self::NC_SELLO, $doc['selloRecibido']);
        $this->assertSame(self::NC_NUMERO_CONTROL, $doc['numeroControl']);
        $this->assertSame('2026-06-30', $doc['fecEmi']);
        // Receptor del DTE invalidado, NIT sin guiones.
        $this->assertSame('06145555551015', $doc['numDocumento']);
        $this->assertSame('Calleja, S.A. de C.V.', $doc['nombre']);
        // Emisor real.
        $this->assertSame('06140000000901', $evento['emisor']['nit']);
        $this->assertSame('M001', $evento['emisor']['codEstableMH']);
        $this->assertSame('P001', $evento['emisor']['codPuntoVentaMH']);
    }

    /** @return array<string, array{0: TipoDte, 1: array<string, string>, 2: string}> */
    public static function receptoresEmitidos(): array
    {
        return [
            'exportación con número tributario de letra' => [TipoDte::FacturaExportacion, ['tipoDocumento' => '37', 'numDocumento' => '1234567-K'], '1234567-K'],
            'exportación con pasaporte sin números' => [TipoDte::FacturaExportacion, ['tipoDocumento' => '03', 'numDocumento' => 'ABCDEF'], 'ABCDEF'],
            'factura con carnet de residente' => [TipoDte::Factura, ['tipoDocumento' => '02', 'numDocumento' => 'R-00123'], 'R-00123'],
            'factura vieja con el NIT con guiones' => [TipoDte::Factura, ['tipoDocumento' => '36', 'numDocumento' => '0614-555555-101-5'], '06145555551015'],
            'factura vieja con el DUI con guion' => [TipoDte::Factura, ['tipoDocumento' => '13', 'numDocumento' => '01234567-8'], '012345678'],
            'crédito fiscal, que emite solo el NIT' => [TipoDte::CreditoFiscal, ['nit' => '0614-555555-101-5'], '06145555551015'],
            'nota de crédito v4' => [TipoDte::NotaCredito, ['tipoDocumento' => '36', 'numDocumento' => '06145555551015'], '06145555551015'],
        ];
    }

    /**
     * El número del receptor va igual que en el documento que se invalida. Los signos se quitan
     * solo del NIT y del DUI: a un pasaporte le cambiaban el número, y si no tenía dígitos el
     * evento no se podía armar.
     *
     * @param  array<string, string>  $receptor
     */
    #[DataProvider('receptoresEmitidos')]
    public function test_el_numero_del_receptor_solo_pierde_los_signos_si_es_nit_o_dui(TipoDte $tipo, array $receptor, string $esperado): void
    {
        Storage::fake('local');
        $dte = $this->ncAceptada();
        $dte->tipo_dte = $tipo;
        $dte->json_generado_path = 'dte/json/emitido.json';
        Storage::disk('local')->put($dte->json_generado_path, json_encode([
            'emisor' => ['nit' => '06140000000901'],
            'receptor' => $receptor + ['nombre' => 'Cliente de prueba', 'telefono' => null, 'correo' => null],
        ]));

        $evento = app(SerializadorInvalidacionMh::class)->serializar($dte, $this->evento());

        $this->assertSame($esperado, $evento['documento']['numDocumento']);
        $res = app(DteSchemaValidator::class)->validarInvalidacion($evento);
        $this->assertTrue($res['valido'], 'Errores: '.implode(' | ', $res['errores']));
    }

    /** Sin el JSON emitido a mano se usa el del cliente, con la misma regla; el CCF y la nota siempre como NIT. */
    public function test_sin_el_json_emitido_el_numero_sale_del_cliente_con_la_misma_regla(): void
    {
        $dte = $this->ncAceptada();
        $dte->cliente->fill(['tipo_documento' => '37', 'num_documento' => '1234567-K']);
        $numero = fn () => app(SerializadorInvalidacionMh::class)->serializar($dte, $this->evento())['documento']['numDocumento'];

        $this->assertSame('1234567', $numero(), 'La nota de crédito identifica al receptor por el NIT.');

        $dte->tipo_dte = TipoDte::FacturaExportacion;
        $this->assertSame('1234567-K', $numero());
    }

    /** Normativa 2.0, Anexo V, campos 24-27 (p.124-125). Issue #54. */
    public function test_codigos_mh_del_evento_son_los_del_numero_de_control_del_dte(): void
    {
        $dte = $this->ncAceptada();
        $evento = app(SerializadorInvalidacionMh::class)->serializar($dte, $this->evento());

        // DTE-05-M001P001-…: establecimiento y punto de venta del documento invalidado.
        $this->assertSame(substr(self::NC_NUMERO_CONTROL, 7, 4), $evento['emisor']['codEstableMH']);
        $this->assertSame(substr(self::NC_NUMERO_CONTROL, 11, 4), $evento['emisor']['codPuntoVentaMH']);
        $this->assertNull($evento['emisor']['codEstable']);
        $this->assertNull($evento['emisor']['codPuntoVenta']);
    }

    public function test_codigos_mh_de_otro_punto_de_transmision_por_configuracion(): void
    {
        config(['dte.invalidacion.cod_estable_mh' => 'S002', 'dte.invalidacion.cod_punto_venta_mh' => 'P007']);

        $evento = app(SerializadorInvalidacionMh::class)->serializar($this->ncAceptada(), $this->evento());

        $this->assertSame('S002', $evento['emisor']['codEstableMH']);
        $this->assertSame('P007', $evento['emisor']['codPuntoVentaMH']);
    }

    public function test_codigos_mh_con_formato_invalido_detienen_el_evento(): void
    {
        config(['dte.invalidacion.cod_estable_mh' => 'X01', 'dte.invalidacion.cod_punto_venta_mh' => 'CAJA']);

        try {
            app(SerializadorInvalidacionMh::class)->serializar($this->ncAceptada(), $this->evento());
            $this->fail('Debió detener el evento por los códigos MH.');
        } catch (DteNoSerializableException $e) {
            $texto = implode(' ', $e->problemas);
            $this->assertStringContainsString('«X01»', $texto);
            $this->assertStringContainsString('«CAJA»', $texto);
        }
    }

    public function test_fecemi_del_evento_coincide_con_la_fecha_del_dte_no_con_now(): void
    {
        // REGRESIÓN (rechazo real anulardte codigoMsg 027 "[identificacion.fecEmi] DATO
        // NO COINCIDE CON DTE"): identificacion.fecEmi debe ser la fecha del DTE original
        // (2026-06-30), NO la fecha actual. Congelamos "now" en una fecha DISTINTA para
        // que el comportamiento anterior (now()) fallara.
        Carbon::setTestNow(Carbon::parse('2026-10-04 01:00:00', 'UTC'));
        try {
            $dte = $this->ncAceptada();
            $evento = app(SerializadorInvalidacionMh::class)->serializar($dte, $this->evento());

            $this->assertSame('2026-06-30', $evento['identificacion']['fecEmi'], 'fecEmi del evento debe ser la fecha del DTE, no now().');
            $this->assertSame($evento['documento']['fecEmi'], $evento['identificacion']['fecEmi'], 'identificacion.fecEmi y documento.fecEmi deben coincidir.');
            // horEmi SÍ es la del momento del evento (now); se documenta el comportamiento.
            $this->assertSame('19:00:00', $evento['identificacion']['horEmi']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_codigo_generacion_del_evento_es_uuid_nuevo_distinto_al_de_la_nc(): void
    {
        $dte = $this->ncAceptada();
        $serializador = app(SerializadorInvalidacionMh::class);

        $a = $serializador->serializar($dte, $this->evento());
        $b = $serializador->serializar($dte, $this->evento());

        $uuidEvento = $a['identificacion']['codigoGeneracion'];
        $this->assertMatchesRegularExpression(
            '/^[0-9A-F]{8}-[0-9A-F]{4}-4[0-9A-F]{3}-[89AB][0-9A-F]{3}-[0-9A-F]{12}$/',
            $uuidEvento
        );
        $this->assertNotSame(self::NC_CODIGO_GENERACION, $uuidEvento, 'El UUID del evento no debe ser el de la NC.');
        // Cada corrida genera un UUID nuevo.
        $this->assertNotSame($uuidEvento, $b['identificacion']['codigoGeneracion']);
    }

    public function test_estructura_tiene_exactamente_los_cuatro_bloques_requeridos(): void
    {
        $dte = $this->ncAceptada();
        $evento = app(SerializadorInvalidacionMh::class)->serializar($dte, $this->evento());

        $this->assertSame(['identificacion', 'emisor', 'documento', 'motivo'], array_keys($evento));
        // identificacion del evento con version 3 y fusion null.
        $this->assertSame(3, $evento['identificacion']['version']);
        $this->assertNull($evento['identificacion']['fusion']);
        $this->assertSame(2, $evento['motivo']['tipoAnulacion']);
    }

    public function test_no_agrega_propiedades_extra_fuera_del_schema(): void
    {
        $dte = $this->ncAceptada();
        $evento = app(SerializadorInvalidacionMh::class)->serializar($dte, $this->evento());

        // additionalProperties:false en cada bloque → validar detecta cualquier extra.
        $evento['documento']['campoInventado'] = 'x';
        $res = app(DteSchemaValidator::class)->validarInvalidacion($evento);

        $this->assertFalse($res['valido']);
        $this->assertNotEmpty($res['errores']);
    }

    /**
     * CAMBIO DE EXPECTATIVA (Manual Funcional v2.0, págs. impresas 13-16).
     *
     * Antes: `test_tipo_1_exige_documento_de_reemplazo` afirmaba que CUALQUIER motivo 1
     * exigía sustituto, y lo comprobaba justamente sobre una NC 05 — el único de los
     * cuatro tipos para el que la regla NO aplica. La fila NC de la matriz lleva
     * `codigoGeneracionR` en null en los TRES motivos: primero se invalida la nota y la
     * corrección se emite después.
     *
     * Ahora: sobre una NC, el motivo 1 serializa null y un sustituto enviado se RECHAZA.
     * La regla del motivo 1 con sustituto se prueba sobre FE/CCF/FEX en
     * {@see MatrizInvalidacionHaciendaTest}, que es donde sí corresponde.
     */
    public function test_nc_motivo_1_no_lleva_sustituto_y_serializa_null(): void
    {
        $dte = $this->ncAceptada();

        $evento = app(SerializadorInvalidacionMh::class)
            ->serializar($dte, $this->evento(TipoAnulacionMh::ErrorInformacion));

        $this->assertNull($evento['documento']['codigoGeneracionR']);
        $this->assertSame(1, $evento['motivo']['tipoAnulacion']);
    }

    public function test_nc_motivo_1_rechaza_un_sustituto_enviado(): void
    {
        $dte = $this->ncAceptada();

        try {
            app(SerializadorInvalidacionMh::class)->serializar(
                $dte,
                $this->evento(TipoAnulacionMh::ErrorInformacion, reemplazo: '00000000-0000-4000-8000-000000000015')
            );
            $this->fail('Debió rechazar el sustituto: la NC no admite documento de reemplazo en ningún motivo.');
        } catch (DteNoSerializableException $e) {
            $this->assertStringContainsString('no admite documento de reemplazo', implode(' ', $e->problemas));
        }
    }

    public function test_nc_motivo_3_exige_motivo_en_texto_y_sigue_sin_sustituto(): void
    {
        $dte = $this->ncAceptada();

        // Sin texto → falla.
        try {
            app(SerializadorInvalidacionMh::class)->serializar($dte, $this->evento(TipoAnulacionMh::Otro));
            $this->fail('El motivo 3 exige texto.');
        } catch (DteNoSerializableException $e) {
            $this->assertStringContainsString('texto', implode(' ', $e->problemas));
        }

        // Con texto → serializa, y el sustituto sigue en null (fila NC de la matriz).
        $evento = app(SerializadorInvalidacionMh::class)
            ->serializar($dte, $this->evento(TipoAnulacionMh::Otro, motivo: 'Nota emitida por duplicado.'));

        $this->assertNull($evento['documento']['codigoGeneracionR']);
        $this->assertSame('Nota emitida por duplicado.', $evento['motivo']['motivoAnulacion']);
    }

    public function test_tipo_2_no_lleva_documento_de_reemplazo(): void
    {
        $dte = $this->ncAceptada();
        $evento = app(SerializadorInvalidacionMh::class)->serializar($dte, $this->evento(TipoAnulacionMh::RescindirOperacion));

        $this->assertNull($evento['documento']['codigoGeneracionR']);
    }

    public function test_no_permite_invalidar_si_la_nc_no_esta_aceptada_por_mh(): void
    {
        $dte = $this->ncAceptada(aceptada: false); // estado generado, sin sello/fecha MH

        try {
            app(SerializadorInvalidacionMh::class)->serializar($dte, $this->evento());
            $this->fail('Debió lanzar DteNoSerializableException: la NC no está aceptada por el MH.');
        } catch (DteNoSerializableException $e) {
            $this->assertStringContainsString('aceptado realmente por Hacienda', implode(' ', $e->problemas));
        }
    }

    public function test_no_permite_invalidar_una_aceptacion_mock(): void
    {
        $dte = $this->ncAceptada();
        // Sello MOCK (aceptación simulada) → aceptadoRealmentePorMh() debe rechazarlo.
        $dte->sello_recepcion = 'MOCK-SIMULADO-ABCDEF0123456789';

        try {
            app(SerializadorInvalidacionMh::class)->serializar($dte, $this->evento());
            $this->fail('Debió rechazar una aceptación MOCK.');
        } catch (DteNoSerializableException $e) {
            $this->assertStringContainsString('aceptado realmente por Hacienda', implode(' ', $e->problemas));
        }
    }

    /**
     * REGRESIÓN: el .env de esta máquina tiene DTE_INVALIDACION_RESP_NOMBRE /
     * DTE_INVALIDACION_SOL_NOMBRE con "Titular Ejemplo PeÃ±a" — eso es
     * doble-codificación UTF-8 (bytes UTF-8 reinterpretados como Windows-1252 y
     * re-guardados como UTF-8) YA DENTRO del archivo .env, no un artefacto de la
     * consola de Windows. Esta prueba NO toca el .env: confirma que, cuando el nombre
     * llega CORRECTAMENTE codificado (como aquí, literal UTF-8 del propio archivo de
     * test), el serializador y el JSON final (mismo json_encode con
     * JSON_UNESCAPED_UNICODE que usa DteInvalidacionService::guardarArchivos) lo
     * conservan intacto y no introducen mojibake. El .env sigue pendiente de corregir
     * por separado (fuera del alcance de este cambio).
     */
    public function test_evento_serializado_conserva_utf8_correcto_en_nombre_responsable_y_solicitante(): void
    {
        $dte = $this->ncAceptada();
        $nombre = 'Titular de Ejemplo';
        $evento = new EventoInvalidacionData(
            tipoAnulacion: TipoAnulacionMh::RescindirOperacion,
            nombreResponsable: $nombre, tipoDocResponsable: '36', numDocResponsable: '06140000000901',
            nombreSolicita: $nombre, tipoDocSolicita: '36', numDocSolicita: '06140000000901',
        );

        $eventoJson = app(SerializadorInvalidacionMh::class)->serializar($dte, $evento);

        $this->assertSame($nombre, $eventoJson['motivo']['nombreResponsable']);
        $this->assertSame($nombre, $eventoJson['motivo']['nombreSolicita']);

        $codificado = (string) json_encode($eventoJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Titular de Ejemplo', $codificado);
        // Patrón de mojibake típico de la doble codificación UTF-8/Windows-1252: NO debe
        // aparecer en el JSON generado por el código (sí aparece hoy en el .env real).
        $this->assertStringNotContainsString('Ã¡', $codificado);
        $this->assertStringNotContainsString('Ã±', $codificado);
    }

    // ── Responsable y solicitante (Normativa 2.0, Anexo V, campos 112-117; issue #52) ──

    public function test_documentos_de_las_personas_salen_en_formato_mh(): void
    {
        $evento = new EventoInvalidacionData(
            tipoAnulacion: TipoAnulacionMh::RescindirOperacion,
            nombreResponsable: '  Persona Responsable  ', tipoDocResponsable: '13', numDocResponsable: '04000000-0',
            nombreSolicita: 'Cliente de Ejemplo', tipoDocSolicita: '36', numDocSolicita: '0614-555555-101-5',
        );

        $motivo = app(SerializadorInvalidacionMh::class)->serializar($this->ncAceptada(), $evento)['motivo'];

        $this->assertSame('Persona Responsable', $motivo['nombreResponsable']);
        $this->assertSame('04000000-0', $motivo['numDocResponsable']);
        $this->assertSame('06145555551015', $motivo['numDocSolicita']);
    }

    public function test_documento_invalido_del_solicitante_detiene_el_evento(): void
    {
        $evento = new EventoInvalidacionData(
            tipoAnulacion: TipoAnulacionMh::RescindirOperacion,
            nombreResponsable: 'Persona Responsable', tipoDocResponsable: '13', numDocResponsable: '040000000',
            nombreSolicita: 'Cliente de Ejemplo', tipoDocSolicita: '13', numDocSolicita: '1234',
        );

        try {
            app(SerializadorInvalidacionMh::class)->serializar($this->ncAceptada(), $evento);
            $this->fail('Debió detener el evento por el DUI del solicitante.');
        } catch (DteNoSerializableException $e) {
            $this->assertStringContainsString('El DUI de el solicitante', implode(' ', $e->problemas));
        }
    }

    public function test_solicitante_del_formulario_reemplaza_al_de_la_configuracion(): void
    {
        config(['dte.invalidacion.solicita' => ['nombre' => 'Solicitante Configurado', 'tipo_doc' => '13', 'num_doc' => '040000001']]);

        $this->assertSame(
            ['nombre' => 'Cliente de Ejemplo', 'tipo' => '36', 'numero' => '06145555551015'],
            TransmitirInvalidacionRequest::solicitanteDe(['solicitante_nombre' => ' Cliente de Ejemplo ', 'solicitante_tipo_doc' => '36', 'solicitante_num_doc' => '06145555551015']),
        );
        $this->assertSame(
            ['nombre' => 'Solicitante Configurado', 'tipo' => '13', 'numero' => '040000001'],
            TransmitirInvalidacionRequest::solicitanteDe(['solicitante_nombre' => '', 'solicitante_tipo_doc' => null]),
        );
    }

    public function test_reglas_de_documento_por_tipo_cat_022(): void
    {
        $this->assertSame([], DocumentoIdentidadMh::problemas('el solicitante', 'Nombre', '36', '061455555'));
        $this->assertSame([], DocumentoIdentidadMh::problemas('el solicitante', 'Nombre', '03', 'AB123456'));
        $this->assertNotSame([], DocumentoIdentidadMh::problemas('el solicitante', 'Nombre', '36', '0614555555'));
        $this->assertNotSame([], DocumentoIdentidadMh::problemas('el solicitante', 'Nombre', '99', '061455555'));
        $this->assertNotSame([], DocumentoIdentidadMh::problemas('el solicitante', str_repeat('a', 101), '03', 'AB1'));
        $this->assertNotSame([], DocumentoIdentidadMh::problemas('el solicitante', 'Nombre', '37', str_repeat('9', 21)));
    }
}

<?php

namespace Tests\Feature\Dte;

use App\DataTransferObjects\Dte\Salida\EventoInvalidacionData;
use App\Enums\EstadoDte;
use App\Enums\EstadoPedidoSala;
use App\Enums\EstadoPedidoWeb;
use App\Enums\TipoAnulacionMh;
use App\Enums\TipoDte;
use App\Exceptions\Dte\DteInvalidacionException;
use App\Exceptions\Dte\DteTransmisionException;
use App\Models\Cliente;
use App\Models\Dte;
use App\Models\Empresa;
use App\Models\Establecimiento;
use App\Models\PedidoSala;
use App\Models\PedidoSalaEnvio;
use App\Models\PedidoWeb;
use App\Models\PuntoVenta;
use App\Models\Ruta;
use App\Models\User;
use App\Services\Dte\BusquedaDocumentoReemplazo;
use App\Services\Dte\DteInvalidacionService;
use App\Services\Dte\DteTransmisionService;
use App\Services\Dte\ValidadorReglasInvalidacion;
use App\Services\Rutas\EntregasCcf;
use App\Support\HoraNegocio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class DteInvalidacionRealTest extends TestCase
{
    use RefreshDatabase;

    private const NC_CODIGO_GENERACION = '00000000-0000-4000-8000-000000000010';

    private const NC_SELLO = '2026000000000000000000000000000000000003';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        // Entorno "todo verde" para la transmisión real contra apitest (mockeado).
        config()->set('dte.invalidacion.mock', false);
        config()->set('dte.invalidacion.real_confirmation', true);
        config()->set('dte.firma.enabled', true);
        config()->set('dte.firma.mock', false);
        config()->set('dte.firma.nit', '06140000000901');
        config()->set('dte.firma.cert_password', 'secreto');
        config()->set('dte.transmision.ambiente', 'testing');
        config()->set('dte.transmision.test_enabled', true);
        config()->set('dte.ambientes.00.anulacion_url', 'https://apitest.dtes.mh.gob.sv/fesv/anulardte');
        // Credenciales FICTICIAS de apitest: estos tests mockean toda la red, pero
        // el servicio de autenticación aborta antes de llegar a ella si no hay
        // ninguna. Sin esto, la suite se pone roja en cualquier máquina sin
        // DTE_TEST_USER/DTE_TEST_PASSWORD en el .env — un rojo que no señala
        // ninguna regresión. Ver Tests\TestCase::credencialesApitestFicticias().
        $this->credencialesApitestFicticias();

    }

    /** Firmador + auth + anulardte mockeados (firma y transmisión reales NO ocurren). */
    private function fakeHttp(array $anulardteResponse): void
    {
        Http::fake([
            '*firmardocumento*' => Http::response(['status' => 'OK', 'body' => 'FAKE.JWS.SIGNATURE'], 200),
            '*seguridad/auth*' => Http::response(['status' => 'OK', 'body' => ['token' => 'Bearer FAKE-TOKEN']], 200),
            '*anulardte*' => Http::response($anulardteResponse, $anulardteResponse['_http'] ?? 200),
        ]);
    }

    private function ncAceptada(bool $aceptada = true, string $ambiente = '00'): Dte
    {
        $empresa = Empresa::create([
            'razon_social' => 'Titular de Ejemplo', 'nombre_comercial' => 'Dulces La Negrita',
            'nit' => '06140000000901', 'nrc' => '1000017', 'telefono' => '22220000',
            'correo' => 'facturacion@example.com', 'ambiente' => '00', 'activo' => true,
        ]);
        $estab = Establecimiento::create(['empresa_id' => $empresa->id, 'codigo' => 'M001', 'nombre' => 'Casa Matriz', 'activo' => true]);
        $pv = PuntoVenta::create(['establecimiento_id' => $estab->id, 'codigo' => 'P001', 'nombre' => 'Caja 1', 'activo' => true]);
        $cliente = Cliente::factory()->contribuyente()->create([
            'nombre' => 'Calleja, S.A. de C.V.', 'num_documento' => '0614-555555-101-5',
            'telefono' => '22220001', 'correo' => 'responsable@example.com',
        ]);

        return Dte::create([
            'tipo_dte' => TipoDte::NotaCredito->value,
            'estado' => $aceptada ? EstadoDte::Aceptado->value : EstadoDte::Generado->value,
            'ambiente' => $ambiente,
            'establecimiento_id' => $estab->id, 'punto_venta_id' => $pv->id, 'cliente_id' => $cliente->id,
            'numero_control' => 'DTE-05-M001P001-000000000000020',
            'codigo_generacion' => self::NC_CODIGO_GENERACION,
            'sello_recepcion' => $aceptada ? self::NC_SELLO : null,
            'respuesta_mh' => $aceptada ? ['estado' => 'PROCESADO', 'selloRecibido' => self::NC_SELLO] : null,
            'fecha_procesamiento_mh' => $aceptada ? HoraNegocio::ahora()->format('Y-m-d H:i:s') : null,
            'fecha_emision' => '2026-06-30', 'hora_emision' => '22:26:52',
        ]);
    }

    private function evento(): EventoInvalidacionData
    {
        return new EventoInvalidacionData(
            tipoAnulacion: TipoAnulacionMh::RescindirOperacion,
            nombreResponsable: 'Responsable de Prueba', tipoDocResponsable: '13', numDocResponsable: '040000000',
            nombreSolicita: 'Calleja CxP', tipoDocSolicita: '36', numDocSolicita: '06145555551015',
        );
    }

    private function servicio(): DteInvalidacionService
    {
        return app(DteInvalidacionService::class);
    }

    // ---------- Candados ----------

    public static function estadosDeNotaEnTramite(): array
    {
        return [['generado'], ['firmado'], ['enviado']];
    }

    private function otroDocumento(Dte $base, TipoDte $tipo, EstadoDte $estado): Dte
    {
        $otro = $base->replicate();
        $otro->tipo_dte = $tipo;
        $otro->estado = $estado;
        $otro->codigo_generacion = (string) Str::uuid();
        $otro->numero_control = 'DTE-'.$tipo->value.'-M001P001-'.str_pad((string) random_int(100, 999999), 15, '0', STR_PAD_LEFT);
        $otro->save();

        return $otro;
    }

    #[DataProvider('estadosDeNotaEnTramite')]
    public function test_nota_en_tramite_bloquea_invalidacion_ccf(string $estado): void
    {
        $nc = $this->ncAceptada();
        $ccf = $this->otroDocumento($nc, TipoDte::CreditoFiscal, EstadoDte::Aceptado);
        DB::table('dtes')->where('id', $nc->id)->update(['estado' => $estado, 'dte_relacionado_id' => $ccf->id]);
        $reglas = app(ValidadorReglasInvalidacion::class);
        $this->assertStringContainsString('todavía no tiene respuesta de Hacienda', implode(' ', $reglas->problemas($ccf, $this->evento())));
        $candados = $this->servicio()->evaluarCandados($ccf, $this->evento(), true, true);
        $this->assertTrue($candados['bloqueado']);
        $this->assertStringContainsString('todavía no tiene respuesta', implode(' ', $candados['razones']));
    }

    public function test_nota_de_debito_se_identifica_correctamente(): void
    {
        $nc = $this->ncAceptada();
        $ccf = $this->otroDocumento($nc, TipoDte::CreditoFiscal, EstadoDte::Aceptado);
        DB::table('dtes')->where('id', $nc->id)->update(['tipo_dte' => '06', 'dte_relacionado_id' => $ccf->id]);
        $mensaje = implode(' ', app(ValidadorReglasInvalidacion::class)->problemas($ccf, $this->evento()));
        $this->assertStringContainsString('nota de débito', $mensaje);
        $this->assertStringNotContainsString('nota de crédito', $mensaje);
    }

    public static function casosCcfInvalidado(): array
    {
        return [[true, false], [false, false], [true, true], [false, true]];
    }

    #[DataProvider('casosCcfInvalidado')]
    public function test_transmitir_nc_con_ccf_invalidado_no_envia(bool $mock, bool $soloSello): void
    {
        $nc = $this->ncAceptada();
        $ccf = $this->otroDocumento($nc, TipoDte::CreditoFiscal, $soloSello ? EstadoDte::Aceptado : EstadoDte::Invalidado);
        DB::table('dtes')->where('id', $ccf->id)->update(['sello_invalidacion' => 'SELLO-INVALIDACION']);
        DB::table('dtes')->where('id', $nc->id)->update(['estado' => 'firmado', 'dte_relacionado_id' => $ccf->id, 'sello_recepcion' => null, 'json_firmado_path' => 'dte/firmados/nota.jws']);
        Storage::disk('local')->put('dte/firmados/nota.jws', 'FAKE.JWS.SIGNATURE');
        config()->set('dte.transmision.mock', $mock);
        config()->set('dte.transmision.enabled', true);
        config()->set('dte.transmision.dry_run', false);
        config()->set('dte.transmision.real_confirmation', true);
        config()->set('dte.transmision.modo_operacion', 'principal');
        $this->fakeHttp(['estado' => 'PROCESADO']);
        $servicio = app(DteTransmisionService::class);
        $nc->refresh();
        $check = collect($servicio->preflight($nc)['checks'])->firstWhere('etiqueta', 'CCF de la nota vigente');
        $this->assertNotNull($check);
        $this->assertFalse($check['ok']);
        $this->assertFalse($servicio->preflight($nc)['listo']);
        try {
            $servicio->transmitir($nc);
            $this->fail('La nota no se puede transmitir.');
        } catch (DteTransmisionException $e) {
            $this->assertStringContainsString('El CCF de esta nota', $e->getMessage());
        }
        Http::assertNothingSent();
        $this->assertSame(EstadoDte::Firmado, $nc->refresh()->estado);
    }

    public function test_invalidacion_con_lock_ocupado_no_envia(): void
    {
        $dte = $this->ncAceptada();
        $lock = Cache::lock('dte-invalidacion:'.$dte->id, 120);
        $this->assertTrue($lock->get());
        Http::fake();
        try {
            $this->servicio()->transmitir($dte, $this->evento(), true, true);
            $this->fail('Debe impedir invalidaciones concurrentes.');
        } catch (DteInvalidacionException $e) {
            $this->assertStringContainsString('Ya hay una invalidación', $e->getMessage());
        } finally {
            $lock->release();
        }
        Http::assertNothingSent();
    }

    public function test_respuesta_tardia_conserva_evento_aceptado(): void
    {
        $dte = $this->ncAceptada();
        $aceptado = ['estado' => 'invalidado', 'sello_invalidacion' => 'SELLO-OTRO', 'codigo_generacion_invalidacion' => '00000000-0000-4000-8000-000000000099', 'json_invalidacion_path' => 'otro.json', 'jws_invalidacion_path' => 'otro.jws', 'respuesta_mh_invalidacion_path' => 'respuesta-otra.json', 'respuesta_mh_invalidacion' => json_encode(['resultado' => 'aceptado', 'selloRecibido' => 'SELLO-OTRO'])];
        Http::fake([
            '*firmardocumento*' => Http::response(['status' => 'OK', 'body' => 'FAKE.JWS.SIGNATURE']),
            '*seguridad/auth*' => Http::response(['status' => 'OK', 'body' => ['token' => 'Bearer FAKE']]),
            '*anulardte*' => function () use ($dte, $aceptado) {
                DB::table('dtes')->where('id', $dte->id)->update($aceptado);

                return Http::response(['estado' => 'RECHAZADO', 'descripcionMsg' => 'Respuesta tardía']);
            },
        ]);
        $resultado = $this->servicio()->transmitir($dte, $this->evento(), true, true);
        $fila = (array) DB::table('dtes')->where('id', $dte->id)->first();
        foreach ($aceptado as $campo => $valor) {
            // La columna JSON de MySQL reescribe el texto (espacios, orden): se compara el contenido.
            if ($campo === 'respuesta_mh_invalidacion') {
                $this->assertEquals(json_decode($valor, true), json_decode($fila[$campo], true), $campo);

                continue;
            }
            $this->assertSame($valor, $fila[$campo], $campo);
        }
        $this->assertTrue($resultado['invalidado']);
        $this->assertStringContainsString('se conservó', $resultado['mensaje']);
    }

    public function test_sustituto_reutilizado_bloquea_y_no_se_ofrece(): void
    {
        $base = $this->ncAceptada();
        $a = $this->otroDocumento($base, TipoDte::CreditoFiscal, EstadoDte::Invalidado);
        $b = $this->otroDocumento($base, TipoDte::CreditoFiscal, EstadoDte::Aceptado);
        $c = $this->otroDocumento($base, TipoDte::CreditoFiscal, EstadoDte::Aceptado);
        DB::table('dtes')->where('id', $a->id)->update(['sello_invalidacion' => 'SELLO-A', 'respuesta_mh_invalidacion' => json_encode(['codigoGeneracionR' => strtolower($c->codigo_generacion)])]);
        $evento = new EventoInvalidacionData(tipoAnulacion: TipoAnulacionMh::ErrorInformacion, codigoGeneracionReemplazo: strtoupper($c->codigo_generacion), nombreResponsable: 'Responsable', tipoDocResponsable: '13', numDocResponsable: '040000000', nombreSolicita: 'Solicitante', tipoDocSolicita: '13', numDocSolicita: '040000001');
        $problemas = app(ValidadorReglasInvalidacion::class)->problemas($b, $evento);
        $this->assertStringContainsString('ya se usó para invalidar', implode(' ', $problemas));
        $this->assertTrue($this->servicio()->evaluarCandados($b, $evento, true, true)['bloqueado']);
        $this->assertFalse(app(BusquedaDocumentoReemplazo::class)->buscar($b)->contains('id', $c->id));
    }

    /** Un envío de la fábrica facturado en ese CCF, como lo deja «Facturar» el pedido. */
    private function envioFacturadoEn(Dte $dte): PedidoSalaEnvio
    {
        $usuario = User::factory()->create(['activo' => true]);
        $sala = $dte->cliente->sucursales()->create(['nombre' => 'Sala de prueba Norte', 'codigo' => '9001']);
        $pedido = PedidoSala::create([
            'cliente_sucursal_id' => $sala->id, 'registrado_por' => $usuario->id,
            'fecha' => '2026-06-30', 'estado' => EstadoPedidoSala::Enviado,
        ]);

        return $pedido->envios()->create([
            'numero' => 1, 'clave' => (string) Str::uuid(), 'fecha' => '2026-06-30', 'registrado_por' => $usuario->id, 'dte_id' => $dte->id,
        ]);
    }

    public function test_la_invalidacion_con_reemplazo_pasa_lo_que_llego_de_la_fabrica_al_ccf_nuevo(): void
    {
        $base = $this->ncAceptada();
        $b = $this->otroDocumento($base, TipoDte::CreditoFiscal, EstadoDte::Aceptado);
        $c = $this->otroDocumento($base, TipoDte::CreditoFiscal, EstadoDte::Aceptado);
        $envio = $this->envioFacturadoEn($b);
        $evento = new EventoInvalidacionData(tipoAnulacion: TipoAnulacionMh::ErrorInformacion, codigoGeneracionReemplazo: strtoupper($c->codigo_generacion), nombreResponsable: 'Responsable', tipoDocResponsable: '13', numDocResponsable: '040000000', nombreSolicita: 'Solicitante', tipoDocSolicita: '13', numDocSolicita: '040000001');
        $this->fakeHttp(['estado' => 'PROCESADO', 'selloRecibido' => 'SELLO-INVALIDACION']);

        $this->servicio()->transmitir($b, $evento, true, true);

        $this->assertSame(EstadoDte::Invalidado, $b->refresh()->estado);
        // Lo que llegó del pedido sigue facturado, ahora en el CCF que reemplaza al invalidado.
        $this->assertSame($c->id, $envio->refresh()->dte_id);
        $this->assertTrue($envio->estaFacturado());
        $this->assertSame(0, PedidoSalaEnvio::porFacturar()->count());
        $log = Activity::where('description', 'el CCF que corrige se quedó con lo que llegó del pedido')->sole();
        $this->assertSame($b->id, $log->properties['dte_anterior']);
    }

    /** Un pedido web por ruta, pagado ahora, mandado por la fábrica y facturado en ese documento. */
    private function pedidoWebFacturadoEn(Dte $dte, array $extra = []): PedidoWeb
    {
        $pedido = PedidoSala::create([
            'origen' => 'web', 'ruta_id' => Ruta::create(['nombre' => 'Zona Inventada'])->id,
            'fecha' => HoraNegocio::fechaHoy(), 'estado' => EstadoPedidoSala::Enviado,
        ]);

        return PedidoWeb::create($extra + [
            'pedido_sala_id' => $pedido->id, 'dte_id' => $dte->id, 'web_id' => 1, 'codigo' => 'LN-TEST-0000-0001',
            'idioma' => 'es', 'pagado_en' => now(), 'alerta' => '', 'total_centavos' => 345, 'moneda' => 'USD',
            'cliente_nombre' => 'Compradora Inventada', 'cliente_correo' => 'compradora@example.test', 'cliente_telefono' => '70000000',
            'entrega_tipo' => 'ruta', 'cajitas_detalle' => [], 'lineas' => [], 'pasarela' => 'prueba',
            'estado' => EstadoPedidoWeb::Facturado, 'lista_en' => now(),
        ]);
    }

    /** Invalida la factura con otra que la reemplaza (motivo 1), como cuando se corrige un dato. */
    private function invalidarConReemplazo(Dte $dte, Dte $reemplazo): void
    {
        $this->fakeHttp(['estado' => 'PROCESADO', 'selloRecibido' => 'SELLO-INVALIDACION']);
        $this->servicio()->transmitir($dte, new EventoInvalidacionData(tipoAnulacion: TipoAnulacionMh::ErrorInformacion, codigoGeneracionReemplazo: $reemplazo->codigo_generacion, nombreResponsable: 'Responsable', tipoDocResponsable: '13', numDocResponsable: '040000000', nombreSolicita: 'Solicitante', tipoDocSolicita: '13', numDocSolicita: '040000001'), true, true);
        $this->assertSame(EstadoDte::Invalidado, $dte->refresh()->estado);
    }

    public function test_corregir_la_factura_de_un_pedido_web_sin_entregar_lo_deja_por_entregar_con_su_fecha(): void
    {
        $base = $this->ncAceptada();
        $vieja = $this->otroDocumento($base, TipoDte::Factura, EstadoDte::Aceptado);
        $nueva = $this->otroDocumento($base, TipoDte::Factura, EstadoDte::Aceptado);
        $web = $this->pedidoWebFacturadoEn($vieja);
        $tope = $web->entregaHasta();
        $this->assertNotNull($tope);

        $this->invalidarConReemplazo($vieja, $nueva);

        // La venta sigue viva: el vendedor lo ve con la factura nueva y la misma fecha.
        $web = $web->fresh();
        $this->assertSame($nueva->id, $web->dte_id);
        $this->assertSame($tope, $web->entregaHasta());
        $this->assertSame([$nueva->id], app(EntregasCcf::class)->pendientesWeb()->modelKeys());

        // Si se pasa la fecha, la oficina se entera, igual que el comprador.
        $this->travel(PedidoWeb::DIAS_ENTREGA_RUTA + 1)->days();
        $this->assertTrue($web->entregaVencida());
        $this->assertSame([$web->id], PedidoWeb::query()->requiereAtencion()->pluck('id')->all());

        $log = Activity::where('log_name', 'pedido_web')->sole();
        $this->assertSame($web->id, $log->subject_id);
        $this->assertSame(['dte_anterior' => $vieja->id, 'dte_id' => $nueva->id], $log->properties->sortKeys()->all());
    }

    public function test_rescindir_la_venta_de_un_pedido_web_no_le_cambia_la_factura_ni_lo_deja_vencido(): void
    {
        $factura = $this->otroDocumento($this->ncAceptada(), TipoDte::Factura, EstadoDte::Aceptado);
        $web = $this->pedidoWebFacturadoEn($factura);
        $this->fakeHttp(['estado' => 'PROCESADO', 'selloRecibido' => 'SELLO-INVALIDACION']);

        $this->servicio()->transmitir($factura, $this->evento(), true, true);

        $this->assertSame(EstadoDte::Invalidado, $factura->refresh()->estado);
        $this->travel(PedidoWeb::DIAS_ENTREGA_RUTA + 1)->days();
        $web = $web->fresh();
        $this->assertSame($factura->id, $web->dte_id);
        $this->assertFalse($web->entregaVencida());
        $this->assertSame(0, PedidoWeb::query()->requiereAtencion()->count());
    }

    public function test_corregir_la_factura_de_un_pedido_web_ya_entregado_no_lo_mueve(): void
    {
        $base = $this->ncAceptada();
        $vieja = $this->otroDocumento($base, TipoDte::Factura, EstadoDte::Aceptado);
        $web = $this->pedidoWebFacturadoEn($vieja, ['entregado_en' => now()]);

        $this->invalidarConReemplazo($vieja, $this->otroDocumento($base, TipoDte::Factura, EstadoDte::Aceptado));

        // «Deshacer» busca el pedido por la factura de la entrega: no puede cambiar.
        $this->assertSame($vieja->id, $web->fresh()->dte_id);
        $this->assertFalse(Activity::where('log_name', 'pedido_web')->exists());
    }

    public static function respuestasConReemplazoQueNoSeComprueban(): array
    {
        return [
            'sin sello' => [['estado' => 'PROCESADO', 'descripcionMsg' => 'RECIBIDO']],
            'de otro código' => [['estado' => 'PROCESADO', 'selloRecibido' => 'SELLO-OTRO', 'codigoGeneracion' => '00000000-0000-4000-8000-0000000000AA']],
        ];
    }

    /**
     * Si la invalidación no se guarda, el CCF sigue vigente: lo que llegó de la fábrica
     * facturado en él no puede pasar al reemplazo.
     *
     * @param  array<string, mixed>  $respuesta
     */
    #[DataProvider('respuestasConReemplazoQueNoSeComprueban')]
    public function test_invalidacion_sin_comprobar_no_pasa_lo_de_la_fabrica_al_reemplazo(array $respuesta): void
    {
        $base = $this->ncAceptada();
        $b = $this->otroDocumento($base, TipoDte::CreditoFiscal, EstadoDte::Aceptado);
        $c = $this->otroDocumento($base, TipoDte::CreditoFiscal, EstadoDte::Aceptado);
        $envio = $this->envioFacturadoEn($b);
        $evento = new EventoInvalidacionData(tipoAnulacion: TipoAnulacionMh::ErrorInformacion, codigoGeneracionReemplazo: strtoupper($c->codigo_generacion), nombreResponsable: 'Responsable', tipoDocResponsable: '13', numDocResponsable: '040000000', nombreSolicita: 'Solicitante', tipoDocSolicita: '13', numDocSolicita: '040000001');
        $this->fakeHttp($respuesta);

        $r = $this->servicio()->transmitir($b, $evento, true, true);

        $this->assertSame('aceptacion_sin_comprobar', $r['resultado']);
        $this->assertSame(EstadoDte::Aceptado, $b->refresh()->estado);
        $this->assertSame($b->id, $envio->refresh()->dte_id, 'Lo que llegó de la fábrica sigue en el CCF original.');
        $this->assertFalse(Activity::where('description', 'el CCF que corrige se quedó con lo que llegó del pedido')->exists());
    }

    public function test_invalidacion_real_guarda_codigo_del_sustituto(): void
    {
        $base = $this->ncAceptada();
        $b = $this->otroDocumento($base, TipoDte::CreditoFiscal, EstadoDte::Aceptado);
        $c = $this->otroDocumento($base, TipoDte::CreditoFiscal, EstadoDte::Aceptado);
        $evento = new EventoInvalidacionData(tipoAnulacion: TipoAnulacionMh::ErrorInformacion, codigoGeneracionReemplazo: strtoupper($c->codigo_generacion), nombreResponsable: 'Responsable', tipoDocResponsable: '13', numDocResponsable: '040000000', nombreSolicita: 'Solicitante', tipoDocSolicita: '13', numDocSolicita: '040000001');
        $this->fakeHttp(['estado' => 'PROCESADO', 'selloRecibido' => 'SELLO-INVALIDACION']);
        $this->servicio()->transmitir($b, $evento, true, true);
        $this->assertSame(strtoupper($c->codigo_generacion), $b->refresh()->respuesta_mh_invalidacion['codigoGeneracionR'] ?? null);
    }

    public function test_bloquea_si_faltan_las_confirmaciones(): void
    {
        Http::fake();
        $dte = $this->ncAceptada();

        try {
            $this->servicio()->transmitir($dte, $this->evento(), transmitirReal: false, confirmoInvalidar: false);
            $this->fail('Debió bloquear por falta de confirmaciones.');
        } catch (DteInvalidacionException $e) {
            $this->assertStringContainsString('--transmitir-real', $e->getMessage());
            $this->assertStringContainsString('--confirmo-invalidar', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_bloquea_produccion_por_defecto(): void
    {
        // El ambiente PROPIO del DTE (no una config operativa aparte) es lo que decide
        // el destino; con produccion_enabled=false (default) un DTE ambiente='01' se
        // bloquea sin importar el resto de candados. (Cobertura extendida de todas las
        // combinaciones flag/URL en DteInvalidacionProduccionTest.)
        Http::fake();
        $dte = $this->ncAceptada(ambiente: '01');

        $this->expectException(DteInvalidacionException::class);
        try {
            $this->servicio()->transmitir($dte, $this->evento(), true, true);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_bloquea_mock_activo(): void
    {
        Http::fake();
        config()->set('dte.invalidacion.mock', true);
        $dte = $this->ncAceptada();

        $this->expectException(DteInvalidacionException::class);
        $this->servicio()->transmitir($dte, $this->evento(), true, true);
    }

    public function test_bloquea_si_falta_real_confirmation(): void
    {
        Http::fake();
        config()->set('dte.invalidacion.real_confirmation', false);
        $dte = $this->ncAceptada();

        $this->expectException(DteInvalidacionException::class);
        $this->servicio()->transmitir($dte, $this->evento(), true, true);
    }

    public function test_bloquea_si_faltan_datos_responsable_o_solicitante(): void
    {
        Http::fake();
        $dte = $this->ncAceptada();
        $eventoSinResp = new EventoInvalidacionData(tipoAnulacion: TipoAnulacionMh::RescindirOperacion);

        $c = $this->servicio()->evaluarCandados($dte, $eventoSinResp, true, true);
        $this->assertTrue($c['bloqueado']);
        $this->assertStringContainsString('responsable', implode(' ', $c['razones']));
        $this->assertStringContainsString('solicitante', implode(' ', $c['razones']));
    }

    public function test_bloquea_si_la_nc_no_esta_aceptada_por_mh(): void
    {
        Http::fake();
        $dte = $this->ncAceptada(aceptada: false);

        $this->expectException(DteInvalidacionException::class);
        $this->servicio()->transmitir($dte, $this->evento(), true, true);
    }

    // ---------- Dry-run ----------

    public function test_dry_run_no_firma_ni_transmite(): void
    {
        Http::fake();
        $dte = $this->ncAceptada();

        $d = $this->servicio()->dryRun($dte, $this->evento(), true, true);

        $this->assertTrue($d['transmitiria']);
        $this->assertFalse($d['candados']['bloqueado']);
        $this->assertTrue($d['schema']['valido']);
        $this->assertSame('https://apitest.dtes.mh.gob.sv/fesv/anulardte', $d['endpoint']);
        $this->assertStringContainsString('JWS firmado', $d['cuerpo_envio']['documento']);
        Http::assertNothingSent();
        // No persistió nada.
        $dte->refresh();
        $this->assertNull($dte->sello_invalidacion);
    }

    // ---------- Transmisión (mockeada) ----------

    public function test_aceptado_guarda_columnas_y_cambia_estado_a_invalidado(): void
    {
        $this->fakeHttp([
            'estado' => 'PROCESADO',
            'selloRecibido' => 'SELLO-INVAL-REAL-XYZ',
            'descripcionMsg' => 'Recibido',
            'fhProcesamiento' => '01/07/2026 10:00:00',
        ]);
        $dte = $this->ncAceptada();

        $r = $this->servicio()->transmitir($dte, $this->evento(), true, true);

        $this->assertSame('aceptado', $r['resultado']);
        $this->assertTrue($r['invalidado']);

        $dte->refresh();
        $this->assertSame(EstadoDte::Invalidado, $dte->estado);
        $this->assertSame('SELLO-INVAL-REAL-XYZ', $dte->sello_invalidacion);
        $this->assertSame(TipoAnulacionMh::RescindirOperacion, $dte->tipo_anulacion);
        $this->assertNotNull($dte->codigo_generacion_invalidacion);
        $this->assertNotSame($dte->codigo_generacion, $dte->codigo_generacion_invalidacion);
        $this->assertNotNull($dte->fecha_procesamiento_invalidacion);
        $this->assertIsArray($dte->respuesta_mh_invalidacion);
        Storage::disk('local')->assertExists($dte->json_invalidacion_path);
        Storage::disk('local')->assertExists($dte->jws_invalidacion_path);
        Storage::disk('local')->assertExists($dte->respuesta_mh_invalidacion_path);
    }

    public function test_rechazado_guarda_respuesta_pero_no_cambia_estado(): void
    {
        $this->fakeHttp([
            '_http' => 400,
            'estado' => 'RECHAZADO',
            'descripcionMsg' => 'Documento ya invalidado',
            'observaciones' => ['Sello no corresponde'],
        ]);
        $dte = $this->ncAceptada();

        $r = $this->servicio()->transmitir($dte, $this->evento(), true, true);

        $this->assertSame('rechazado', $r['resultado']);
        $this->assertFalse($r['invalidado']);

        $dte->refresh();
        $this->assertSame(EstadoDte::Aceptado, $dte->estado);       // sin cambio
        $this->assertNull($dte->sello_invalidacion);                 // rechazado no trae sello
        $this->assertIsArray($dte->respuesta_mh_invalidacion);       // pero sí guarda el motivo
        $this->assertSame('rechazado', $dte->respuesta_mh_invalidacion['resultado']);
    }

    public function test_no_toca_evidencia_de_recepcion_original(): void
    {
        $this->fakeHttp([
            'estado' => 'PROCESADO', 'selloRecibido' => 'SELLO-INVAL-REAL-XYZ',
            'descripcionMsg' => 'Recibido', 'fhProcesamiento' => '01/07/2026 10:00:00',
        ]);
        $dte = $this->ncAceptada();
        $selloRec = $dte->sello_recepcion;
        $respRec = $dte->respuesta_mh;
        $fechaRec = $dte->fecha_procesamiento_mh;

        $this->servicio()->transmitir($dte, $this->evento(), true, true);

        $dte->refresh();
        $this->assertSame($selloRec, $dte->sello_recepcion);
        $this->assertSame($respRec, $dte->respuesta_mh);
        $this->assertEquals($fechaRec, $dte->fecha_procesamiento_mh);
        $this->assertNotSame($dte->sello_recepcion, $dte->sello_invalidacion);
    }

    public function test_permite_reintento_tras_rechazo_previo(): void
    {
        // Un rechazo anterior dejó evidencia (respuesta + codigo/paths) pero sello null y
        // estado aceptado. NO debe bloquear el reintento (solo bloquea sello aceptado /
        // estado Invalidado).
        $dte = $this->ncAceptada();
        $dte->respuesta_mh_invalidacion = ['resultado' => 'rechazado', 'descripcionMsg' => '[identificacion.fecEmi] DATO NO COINCIDE CON DTE'];
        $dte->codigo_generacion_invalidacion = '00000000-0000-4000-8000-000000000013';
        $dte->respuesta_mh_invalidacion_path = 'dte/invalidacion/respuestas/previo.json';
        $dte->tipo_anulacion = TipoAnulacionMh::RescindirOperacion->value;
        $dte->save();
        $dte->refresh();

        // No bloqueado por el rechazo previo.
        $c = $this->servicio()->evaluarCandados($dte, $this->evento(), true, true);
        $this->assertNotContains('El DTE ya tiene un evento de invalidación o está invalidado.', $c['razones']);
        $this->assertFalse($c['bloqueado']);

        // El reintento (ahora aceptado) invalida correctamente.
        $this->fakeHttp([
            'estado' => 'PROCESADO', 'selloRecibido' => 'SELLO-INVAL-REAL-XYZ',
            'descripcionMsg' => 'Recibido', 'fhProcesamiento' => '01/07/2026 10:00:00',
        ]);
        $r = $this->servicio()->transmitir($dte, $this->evento(), true, true);

        $this->assertSame('aceptado', $r['resultado']);
        $this->assertTrue($r['invalidado']);
    }

    public function test_bloquea_reintento_si_ya_tiene_sello_de_invalidacion(): void
    {
        // Ya invalidado realmente (sello presente): NO se reintenta.
        $dte = $this->ncAceptada();
        $dte->sello_invalidacion = 'SELLO-INVAL-REAL-YA';
        $dte->save();

        $this->expectException(DteInvalidacionException::class);
        $this->servicio()->transmitir($dte->refresh(), $this->evento(), true, true);
    }

    public function test_bloquea_reintento_si_estado_es_invalidado(): void
    {
        Http::fake();
        // Estado Invalidado (sin sello): igual se bloquea (esAnulado()).
        $dte = $this->ncAceptada();
        $dte->estado = EstadoDte::Invalidado->value;
        $dte->save();

        $c = $this->servicio()->evaluarCandados($dte->refresh(), $this->evento(), true, true);
        $this->assertTrue($c['bloqueado']);
        $this->assertContains('El DTE ya tiene un evento de invalidación o está invalidado.', $c['razones']);

        $this->expectException(DteInvalidacionException::class);
        try {
            $this->servicio()->transmitir($dte, $this->evento(), true, true);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_conserva_evidencia_de_intentos_rechazado_y_aceptado(): void
    {
        $dte = $this->ncAceptada();

        // anulardte: 1º RECHAZADO, 2º (reintento) ACEPTADO. (Http::fake gana el 1er
        // stub que matchea, por eso se usa una SECUENCIA y no dos fake() seguidos.)
        Http::fake([
            '*firmardocumento*' => Http::response(['status' => 'OK', 'body' => 'FAKE.JWS.SIGNATURE'], 200),
            '*seguridad/auth*' => Http::response(['status' => 'OK', 'body' => ['token' => 'Bearer FAKE']], 200),
            '*anulardte*' => Http::sequence()
                ->push(['estado' => 'RECHAZADO', 'descripcionMsg' => '[identificacion.fecEmi] DATO NO COINCIDE CON DTE'], 400)
                ->push(['estado' => 'PROCESADO', 'selloRecibido' => 'SELLO-INVAL-REAL-XYZ', 'descripcionMsg' => 'ok', 'fhProcesamiento' => '01/07/2026 10:00:00'], 200),
        ]);

        // Intento 1: RECHAZADO → deja evidencia en disco, sin cambiar estado.
        $this->servicio()->transmitir($dte, $this->evento(), true, true);
        $dte->refresh();
        $pathRechazo = $dte->respuesta_mh_invalidacion_path;
        Storage::disk('local')->assertExists($pathRechazo);
        $this->assertSame(EstadoDte::Aceptado, $dte->estado);

        // Intento 2 (reintento): ACEPTADO → nueva evidencia, sin borrar la anterior.
        $r2 = $this->servicio()->transmitir($dte, $this->evento(), true, true);
        $this->assertSame('aceptado', $r2['resultado']);
        $dte->refresh();
        $pathAcepta = $dte->respuesta_mh_invalidacion_path;

        $this->assertNotSame($pathRechazo, $pathAcepta, 'cada intento genera un archivo nuevo (codigoGeneracion distinto)');
        Storage::disk('local')->assertExists($pathRechazo); // evidencia del RECHAZO conservada
        Storage::disk('local')->assertExists($pathAcepta);   // evidencia de la ACEPTACIÓN
        $this->assertSame(EstadoDte::Invalidado, $dte->estado);
        $this->assertSame('SELLO-INVAL-REAL-XYZ', $dte->sello_invalidacion);
    }

    public function test_comando_real_muestra_mensaje_amable_si_ya_esta_invalidado(): void
    {
        $dte = $this->ncAceptada();
        $dte->estado = EstadoDte::Invalidado->value;
        $dte->sello_invalidacion = '2026000000000000000000000000000000000001';
        $dte->codigo_generacion_invalidacion = '00000000-0000-4000-8000-000000000014';
        $dte->tipo_anulacion = TipoAnulacionMh::RescindirOperacion->value;
        $dte->save();

        Http::fake();
        $this->artisan('dte:invalidacion-real', ['dte' => $dte->id])
            ->expectsOutputToContain('Este DTE ya fue invalidado oficialmente')
            ->assertExitCode(0);
        Http::assertNothingSent();
    }

    public function test_fecemi_del_evento_transmitido_coincide_con_la_fecha_del_dte(): void
    {
        // El cuerpo que viaja (evento firmado) debe llevar identificacion.fecEmi = fecha
        // del DTE. Aquí verificamos el evento serializado vía dry-run (sin firmar).
        Http::fake();
        $dte = $this->ncAceptada();

        $d = $this->servicio()->dryRun($dte, $this->evento(), true, true);

        $this->assertSame('2026-06-30', $d['evento']['identificacion']['fecEmi']);
        $this->assertSame('2026-06-30', $d['evento']['documento']['fecEmi']);
    }

    public function test_firma_y_transmision_se_mockean_via_http_fake(): void
    {
        $this->fakeHttp([
            'estado' => 'PROCESADO', 'selloRecibido' => 'SELLO-INVAL-REAL-XYZ',
            'descripcionMsg' => 'Recibido', 'fhProcesamiento' => '01/07/2026 10:00:00',
        ]);
        $dte = $this->ncAceptada();

        $this->servicio()->transmitir($dte, $this->evento(), true, true);

        // Se firmó (firmador), se autenticó (auth) y se transmitió (anulardte).
        Http::assertSent(fn ($req) => str_contains($req->url(), 'firmardocumento'));
        Http::assertSent(fn ($req) => str_contains($req->url(), 'anulardte'));
        // El JWS firmado viajó como `documento`.
        Http::assertSent(function ($req) {
            return str_contains($req->url(), 'anulardte') && ($req->data()['documento'] ?? null) === 'FAKE.JWS.SIGNATURE';
        });
    }

    // ---------- Auditoría de la transmisión real (activity log, simétrico al mock) ----------

    public function test_aceptado_registra_activity_log_con_datos_suficientes_y_sin_secretos(): void
    {
        $this->fakeHttp([
            'estado' => 'PROCESADO', 'selloRecibido' => 'SELLO-INVAL-REAL-XYZ',
            'descripcionMsg' => 'Recibido', 'fhProcesamiento' => '01/07/2026 10:00:00',
        ]);
        $dte = $this->ncAceptada();

        $this->servicio()->transmitir($dte, $this->evento(), true, true);

        $log = Activity::where('log_name', 'dte_invalidacion')->latest('id')->first();
        $this->assertNotNull($log, 'debe quedar un registro de auditoría de la transmisión real');
        $this->assertSame($dte->id, $log->subject_id);
        $this->assertStringContainsString('ACEPTÓ', $log->description);

        $props = $log->properties->toArray();
        $this->assertTrue($props['aceptado']);
        $this->assertSame('aceptado', $props['resultado_mh']);
        $this->assertSame(TipoAnulacionMh::RescindirOperacion->value, $props['tipo_anulacion']);
        $this->assertSame('00', $props['ambiente']);
        $this->assertSame('consola', $props['origen']); // corrido desde el test = fuera de una request web
        $this->assertArrayHasKey('fecha', $props);
        $this->assertArrayHasKey('codigo_generacion_evento', $props);

        // Nunca contraseñas, tokens ni JSON/JWS completo en la auditoría.
        $plano = json_encode($props);
        $this->assertStringNotContainsString('FAKE-TOKEN', (string) $plano);
        $this->assertStringNotContainsString('secreto', (string) $plano);
        $this->assertStringNotContainsString('FAKE.JWS.SIGNATURE', (string) $plano);
    }

    public function test_rechazado_tambien_registra_activity_log(): void
    {
        $this->fakeHttp([
            '_http' => 400, 'estado' => 'RECHAZADO', 'descripcionMsg' => 'Documento ya invalidado',
        ]);
        $dte = $this->ncAceptada();

        $this->servicio()->transmitir($dte, $this->evento(), true, true);

        $log = Activity::where('log_name', 'dte_invalidacion')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('RECHAZÓ', $log->description);
        $props = $log->properties->toArray();
        $this->assertFalse($props['aceptado']);
        $this->assertSame('rechazado', $props['resultado_mh']);
    }

    private function fakeHttpSinRespuesta(): void
    {
        Http::fake([
            '*firmardocumento*' => Http::response(['status' => 'OK', 'body' => 'FAKE.JWS.SIGNATURE'], 200),
            '*seguridad/auth*' => Http::response(['status' => 'OK', 'body' => ['token' => 'Bearer FAKE-TOKEN']], 200),
            '*anulardte*' => fn () => throw new ConnectionException('timeout'),
        ]);
    }

    /**
     * Hacienda no contesta: puede haberla tomado igual. No se toca el documento (sin sello no
     * hay invalidación), pero el intento queda anotado y se avisa que hay que verificar en el
     * portal antes de reintentar.
     */
    public function test_invalidacion_sin_respuesta_queda_anotada_sin_tocar_el_documento(): void
    {
        $this->fakeHttpSinRespuesta();
        $dte = $this->ncAceptada();
        $antes = $dte->refresh()->getAttributes();

        $r = $this->servicio()->transmitir($dte, $this->evento(), true, true);

        $this->assertSame('error_conexion', $r['resultado']);
        $this->assertFalse($r['invalidado']);
        $this->assertStringContainsString('verificá en el portal de Hacienda antes de reintentar', $r['mensaje']);
        $this->assertSame($antes, $dte->refresh()->getAttributes(), 'Sin respuesta no se marca nada en el documento.');

        $log = Activity::where('log_name', 'dte_invalidacion')->latest('id')->first();
        $this->assertNotNull($log, 'El intento sin respuesta queda anotado.');
        $this->assertSame($dte->id, $log->subject_id);
        $this->assertSame(DteInvalidacionService::SIN_RESPUESTA, $log->description);
        $this->assertNotEmpty($log->properties->get('codigo_generacion_evento'));
        $this->assertStringNotContainsString('FAKE-TOKEN', (string) json_encode($log->properties));
    }

    /**
     * Tras un envío sin respuesta, un reintento rechazado puede ser Hacienda diciendo «ese ya
     * lo invalidaste»: queda para revisión, no como un rechazo común, y el documento sigue
     * sin marcarse invalidado (no hay sello).
     */
    public function test_reintento_rechazado_tras_envio_sin_respuesta_queda_para_revision(): void
    {
        $envios = 0;
        Http::fake([
            '*firmardocumento*' => Http::response(['status' => 'OK', 'body' => 'FAKE.JWS.SIGNATURE'], 200),
            '*seguridad/auth*' => Http::response(['status' => 'OK', 'body' => ['token' => 'Bearer FAKE-TOKEN']], 200),
            '*anulardte*' => function () use (&$envios) {
                if (++$envios === 1) {
                    throw new ConnectionException('timeout');
                }

                return Http::response(['estado' => 'RECHAZADO', 'descripcionMsg' => 'Error en el documento'], 400);
            },
        ]);
        $dte = $this->ncAceptada();
        $this->assertSame('error_conexion', $this->servicio()->transmitir($dte, $this->evento(), true, true)['resultado']);

        $r = $this->servicio()->transmitir($dte->refresh(), $this->evento(), true, true);

        $this->assertSame('rechazado', $r['resultado']);
        $this->assertTrue($r['revisar']);
        $this->assertFalse($r['invalidado']);
        $this->assertStringContainsString('portal de Hacienda', $r['mensaje']);
        $dte->refresh();
        $this->assertSame(EstadoDte::Aceptado, $dte->estado);
        $this->assertNull($dte->sello_invalidacion);

        $log = Activity::where('log_name', 'dte_invalidacion')->latest('id')->first();
        $this->assertTrue($log->properties->get('revisar'));
    }

    /** Hacienda puede mandar un objeto donde va un texto, o un texto suelto en lugar de la lista. */
    public function test_un_rechazo_que_no_viene_como_texto_se_guarda_como_texto(): void
    {
        $dte = $this->ncAceptada();
        $casos = [
            [['descripcionMsg' => ['texto' => 'Motivo inventado'], 'observaciones' => [['campo' => 'motivo.tipoAnulacion']]],
                '{"texto":"Motivo inventado"}', ['{"campo":"motivo.tipoAnulacion"}']],
            [['descripcionMsg' => 'Motivo inventado', 'observaciones' => 'Observación suelta inventada'],
                'Motivo inventado', ['Observación suelta inventada']],
        ];
        foreach ($casos as [$respuesta, $descripcion, $observaciones]) {
            Http::swap(new Factory);
            $this->fakeHttp(['_http' => 400, 'estado' => 'RECHAZADO'] + $respuesta);

            $r = $this->servicio()->transmitir($dte->refresh(), $this->evento(), true, true);

            $this->assertSame('rechazado', $r['resultado']);
            $this->assertSame($descripcion, $r['mensaje']);
            $guardada = $dte->refresh()->respuesta_mh_invalidacion;
            $this->assertSame($descripcion, $guardada['descripcionMsg']);
            $this->assertSame($observaciones, $guardada['observaciones']);
            $this->assertSame(EstadoDte::Aceptado, $dte->estado);
            $this->artisan('dte:invalidacion-debug', ['dte' => $dte->id])->expectsOutputToContain($descripcion)->assertSuccessful();
        }
    }

    public function test_rechazo_que_dice_ya_invalidado_queda_para_revision(): void
    {
        $this->fakeHttp(['_http' => 400, 'estado' => 'RECHAZADO', 'descripcionMsg' => 'DOCUMENTO YA INVALIDADO']);
        $dte = $this->ncAceptada();

        $r = $this->servicio()->transmitir($dte, $this->evento(), true, true);

        $this->assertSame('rechazado', $r['resultado']);
        $this->assertTrue($r['revisar']);
        $this->assertSame(EstadoDte::Aceptado, $dte->refresh()->estado);
    }

    public function test_rechazo_comun_no_queda_para_revision(): void
    {
        $this->fakeHttp(['_http' => 400, 'estado' => 'RECHAZADO', 'descripcionMsg' => '[identificacion.fecEmi] DATO NO COINCIDE CON DTE']);
        $dte = $this->ncAceptada();

        $r = $this->servicio()->transmitir($dte, $this->evento(), true, true);

        $this->assertSame('rechazado', $r['resultado']);
        $this->assertFalse($r['revisar']);
    }

    // ---------- Identidad de la respuesta (mismo criterio que la emisión) ----------

    /**
     * Firmador, auth y anulardte simulados; la respuesta de anulardte se arma con el código
     * del evento que se firmó (el firmador lo recibe en `dteJson`), para poder probar una
     * respuesta que trae el código de ESTE evento.
     *
     * @param  callable(string $codigoEvento): array<string, mixed>  $respuesta
     */
    private function fakeHttpConEvento(callable $respuesta): void
    {
        $codigoEvento = '';
        Http::fake([
            '*firmardocumento*' => function ($req) use (&$codigoEvento) {
                $codigoEvento = (string) ($req->data()['dteJson']['identificacion']['codigoGeneracion'] ?? '');

                return Http::response(['status' => 'OK', 'body' => 'FAKE.JWS.SIGNATURE'], 200);
            },
            '*seguridad/auth*' => Http::response(['status' => 'OK', 'body' => ['token' => 'Bearer FAKE-TOKEN']], 200),
            '*anulardte*' => function () use (&$codigoEvento, $respuesta) {
                $cuerpo = $respuesta($codigoEvento);

                return Http::response($cuerpo, $cuerpo['_http'] ?? 200);
            },
        ]);
    }

    public static function respuestasDeEsteEventoYDocumento(): array
    {
        return [
            'con el código del evento' => ['evento'],
            'con el código del documento' => ['documento'],
            'sin código ni ambiente' => [null],
        ];
    }

    #[DataProvider('respuestasDeEsteEventoYDocumento')]
    public function test_invalidacion_con_sello_de_este_evento_y_ambiente_se_guarda(?string $codigo): void
    {
        $this->fakeHttpConEvento(fn (string $evento) => array_filter([
            'estado' => 'PROCESADO', 'selloRecibido' => 'SELLO-INVAL-REAL-XYZ',
            'descripcionMsg' => 'RECIBIDO', 'fhProcesamiento' => '01/07/2026 10:00:00',
            'ambiente' => $codigo === null ? null : '00',
            'codigoGeneracion' => match ($codigo) {
                'evento' => $evento,
                'documento' => strtolower(self::NC_CODIGO_GENERACION),
                default => null,
            },
        ]));
        $dte = $this->ncAceptada();

        $r = $this->servicio()->transmitir($dte, $this->evento(), true, true);

        $this->assertSame('aceptado', $r['resultado']);
        $this->assertTrue($r['invalidado']);
        $dte->refresh();
        $this->assertSame(EstadoDte::Invalidado, $dte->estado);
        $this->assertSame('SELLO-INVAL-REAL-XYZ', $dte->sello_invalidacion);
    }

    public static function respuestasQueNoSeComprueban(): array
    {
        $otro = '00000000-0000-4000-8000-0000000000AA';

        return [
            'aceptada sin sello' => [['estado' => 'PROCESADO', 'descripcionMsg' => 'RECIBIDO', 'ambiente' => '00'], 'sello'],
            'aceptada con sello vacío' => [['estado' => 'PROCESADO', 'selloRecibido' => '', 'ambiente' => '00'], 'sello'],
            'aceptada de otro código' => [['estado' => 'PROCESADO', 'selloRecibido' => 'SELLO-OTRO', 'ambiente' => '00', 'codigoGeneracion' => $otro], 'otro código'],
            'aceptada de otro ambiente' => [['estado' => 'PROCESADO', 'selloRecibido' => 'SELLO-OTRO', 'ambiente' => '01'], 'ambiente'],
            'rechazo de otro código' => [['_http' => 400, 'estado' => 'RECHAZADO', 'descripcionMsg' => 'No es de este', 'codigoGeneracion' => $otro], 'otro código'],
        ];
    }

    /** @param  array<string, mixed>  $respuesta */
    #[DataProvider('respuestasQueNoSeComprueban')]
    public function test_respuesta_que_no_se_comprueba_deja_el_documento_como_estaba(array $respuesta, string $falta): void
    {
        $this->fakeHttp($respuesta);
        $dte = $this->ncAceptada();
        $antes = $dte->refresh()->getAttributes();

        $r = $this->servicio()->transmitir($dte, $this->evento(), true, true);

        $this->assertFalse($r['invalidado']);
        $this->assertStringEndsWith('_sin_comprobar', $r['resultado']);
        $this->assertStringContainsString('no se guardó', $r['mensaje']);
        $this->assertSame('aceptado', $r['estado_dte']);
        $this->assertSame($antes, $dte->refresh()->getAttributes(), 'El documento queda exactamente como estaba.');

        $log = Activity::where('log_name', 'dte_invalidacion')->latest('id')->first();
        $this->assertNotNull($log, 'Lo que faltó queda en la bitácora.');
        $this->assertStringContainsString($falta, (string) $log->properties->get('falta'));
        $this->assertSame($dte->id, $log->subject_id);
    }
}

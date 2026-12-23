<?php

namespace Tests\Feature\Dte;

use App\Enums\EstadoDte;
use App\Exceptions\Dte\DteTransmisionDeshabilitadaException;
use App\Facades\Ajustes;
use App\Jobs\EnviarDteCorreo;
use App\Models\Cliente;
use App\Models\Contingencia;
use App\Models\ContingenciaEvento;
use App\Models\Correlativo;
use App\Models\Dte;
use App\Models\DteEnvio;
use App\Models\LoteDte;
use App\Models\Producto;
use App\Models\User;
use App\Services\Alertas\Avisador;
use App\Services\Alertas\Detectores\ContingenciaLotesRechazados;
use App\Services\Dte\DteBorradorService;
use App\Services\Dte\DteGeneracionService;
use App\Services\Dte\LoteDteService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\PreparaEmisorDte;
use Tests\TestCase;

class ContingenciaLotesTest extends TestCase
{
    use PreparaEmisorDte;
    use RefreshDatabase;

    private Contingencia $contingencia;

    private ContingenciaEvento $evento;

    private array $emisor;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-13 11:00:00', 'America/El_Salvador'));
        config(['dte.contingencia.enabled' => true, 'dte.storage.disk' => 'local',
            'dte.transmision.enabled' => true, 'dte.transmision.dry_run' => false,
            'dte.transmision.real_confirmation' => true, 'dte.transmision.ambiente' => 'testing',
            'dte.transmision.token' => 'Bearer TOKEN-INVENTADO', 'dte.firma.mock' => false]);
        Storage::fake('local');
        $this->seedCatalogosDte();
        $this->emisor = $this->crearEmisorDte();
        $this->emisor['empresa']->update(['nit' => '06141234561018', 'razon_social' => 'Emisor Inventado']);
        $this->contingencia = Contingencia::create(['tipo' => 3, 'origen' => 'manual', 'inicio' => '2026-10-13 08:00:00',
            'cese' => '2026-10-13 09:00:00', 'estado' => 'informada']);
        $this->evento = $this->contingencia->eventos()->create(['parte' => 1, 'codigo_generacion' => strtoupper((string) Str::uuid()),
            'estado' => 'recibido', 'sello_recibido' => 'SELLO-EVENTO-INVENTADO',
            'fecha_transmision' => '2026-10-13 09:30:00', 'fecha_procesamiento' => '2026-10-13 10:00:00']);
        $this->actingAs(User::factory()->create()->assignRole('administrador'));
        $this->simular();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function simular(array $consulta = [], bool $conexion = false): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            '*recepcionlote' => fn ($r) => Http::response(['estado' => 'RECIBIDO', 'codigoLote' => 'LOTE-'.$r['idEnvio']]),
            '*consultadtelote/*' => $conexion ? Http::failedConnection() : Http::response($consulta),
        ]);
    }

    private function documento(string $estado = 'firmado', string $tipo = '01'): Dte
    {
        $dte = Dte::create(['tipo_dte' => $tipo, 'ambiente' => '00', 'estado' => $estado,
            'establecimiento_id' => $this->emisor['estab']->id, 'punto_venta_id' => $this->emisor['pv']->id,
            'contingencia_id' => $this->contingencia->id, 'contingencia_evento_id' => $this->evento->id,
            'codigo_generacion' => strtoupper((string) Str::uuid()),
            'numero_control' => 'DTE-'.$tipo.'-M001P001-'.str_pad((string) (Dte::count() + 1), 15, '0', STR_PAD_LEFT),
            'fecha_emision' => '2026-10-13', 'hora_emision' => '08:30:00']);
        $dte->json_firmado_path = 'inventados/'.$dte->codigo_generacion.'.jws';
        $dte->save();
        Storage::put($dte->json_firmado_path, 'FIRMA.INVENTADA.'.$dte->codigo_generacion);

        return $dte;
    }

    private function service(): LoteDteService
    {
        return app(LoteDteService::class);
    }

    public function test_250_documentos_division_uuid_payload_y_no_duplicacion(): void
    {
        for ($i = 0; $i < 250; $i++) {
            $this->documento();
        }
        $this->service()->enviar($this->evento);
        $lotes = LoteDte::orderBy('id')->get();
        $this->assertSame([100, 100, 50], $lotes->pluck('cantidad')->all());
        foreach ($lotes as $lote) {
            $this->assertMatchesRegularExpression('/^[0-9A-F]{8}-[0-9A-F]{4}-4[0-9A-F]{3}-[89AB][0-9A-F]{3}-[0-9A-F]{12}$/', $lote->id_envio);
            $this->assertSame($lote->cantidad, $lote->dtes()->count());
            Http::assertSent(fn ($r) => $r['idEnvio'] === $lote->id_envio && count($r['documentos']) === $lote->cantidad
                && $r['nitEmisor'] === '06141234561018' && $r['ambiente'] === '00' && $r['version'] === 1);
        }
        $this->service()->enviar($this->evento);
        $this->assertSame(3, LoteDte::count());
        Http::assertSentCount(3);
    }

    /**
     * Simulacro del 17/11 (F8): al regularizarse por el lote, el cliente recibe solo el
     * documento completo, aunque ya le haya llegado el provisional. Al rechazado, nada.
     */
    public function test_al_regularizarse_por_el_lote_se_encola_el_completo_al_cliente(): void
    {
        Queue::fake();
        Ajustes::guardarComoSistema('correo.auto_envio', true);
        $cliente = Cliente::factory()->contribuyente()->create(['nombre' => 'Cliente de prueba', 'correo' => 'cliente@example.test']);
        $a = $this->documento();
        $r = $this->documento();
        foreach ([$a, $r] as $dte) {
            Dte::whereKey($dte->id)->update(['cliente_id' => $cliente->id]);
            $dte->envios()->create(['destinatario' => 'cliente@example.test', 'destinatarios' => ['cliente@example.test'],
                'canal' => DteEnvio::CANAL_CLIENTE, 'estado' => 'enviado', 'adjuntos' => DteEnvio::PDF_PROVISIONAL.', JSON']);
        }
        $this->service()->enviar($this->evento);
        $this->simular(['procesados' => [['codigoGeneracion' => $a->codigo_generacion, 'selloRecibido' => 'SELLO-INVENTADO-A',
            'fhProcesamiento' => '13/10/2026 11:05:00']],
            'rechazados' => [['codigoGeneracion' => $r->codigo_generacion, 'observaciones' => ['Motivo inventado']]]]);

        $this->service()->consultar(LoteDte::first());

        $this->assertSame(EstadoDte::Aceptado, $a->refresh()->estado);
        $this->assertSame(EstadoDte::Rechazado, $r->refresh()->estado);
        Queue::assertPushed(EnviarDteCorreo::class, 1);
        $this->assertSame(['enviado', 'pendiente'], $a->envios()->reorder('id')->pluck('estado')->all());
        $this->assertSame(1, $r->envios()->count());
    }

    public function test_consulta_mixta_por_codigo_no_index_y_regulariza(): void
    {
        $a = $this->documento();
        $r = $this->documento();
        $this->service()->enviar($this->evento);
        $this->simular(['procesados' => [['codigoGeneracion' => $a->codigo_generacion, 'index' => 2,
            'selloRecibido' => 'SELLO-INVENTADO-A', 'fhProcesamiento' => '13/10/2026 11:05:00']],
            'rechazados' => [['codigoGeneracion' => $r->codigo_generacion, 'index' => 1, 'observaciones' => ['Motivo inventado']]]]);
        $lote = LoteDte::first();
        $this->assertSame('procesado', $this->service()->consultar($lote)['resultado']);
        $this->assertSame(EstadoDte::Aceptado, $a->refresh()->estado);
        $this->assertSame('SELLO-INVENTADO-A', $a->sello_recepcion);
        $this->assertNotNull($a->fecha_procesamiento_mh);
        $this->assertSame(EstadoDte::Rechazado, $r->refresh()->estado);
        $this->assertSame(['Motivo inventado'], $r->respuesta_mh['observaciones']);
        $this->assertSame('regularizada', $this->contingencia->refresh()->estado);
        $this->assertSame(1, $lote->refresh()->procesados);
        $this->assertSame(1, $lote->rechazados);
        Storage::assertExists([$lote->respuesta_envio_path, $lote->respuesta_consulta_path]);
        $this->service()->consultar($lote);
        Http::assertSentCount(1);
    }

    public function test_consulta_vacia_en_proceso_y_error_conexion_se_repiten(): void
    {
        $dte = $this->documento();
        $this->service()->enviar($this->evento);
        $lote = LoteDte::first();
        foreach ([[], ['estado' => 'EN PROCESO', 'procesados' => [], 'rechazados' => []]] as $consulta) {
            $this->simular($consulta);
            $this->assertSame('recibido', $this->service()->consultar($lote)['resultado']);
            $this->assertSame(EstadoDte::Firmado, $dte->refresh()->estado);
        }
        $this->simular([], true);
        $this->assertSame('error_conexion', $this->service()->consultar($lote)['resultado']);
        $this->assertSame('recibido', $lote->refresh()->estado);
        $this->assertSame(3, $lote->consultas);
        $this->assertSame(EstadoDte::Firmado, $dte->refresh()->estado);
    }

    public function test_codigo_desconocido_duplicado_y_sin_sello_no_aplican(): void
    {
        $dte = $this->documento();
        $this->service()->enviar($this->evento);
        $this->simular(['procesados' => [
            ['codigoGeneracion' => 'DESCONOCIDO', 'index' => 1, 'selloRecibido' => 'OTRO'],
            ['codigoGeneracion' => $dte->codigo_generacion, 'selloRecibido' => 'SELLO'],
        ], 'rechazados' => [['codigoGeneracion' => $dte->codigo_generacion]]]);
        $this->service()->consultar(LoteDte::first());
        $this->assertSame(EstadoDte::Firmado, $dte->refresh()->estado);
        $this->simular(['procesados' => [['codigoGeneracion' => $dte->codigo_generacion]]]);
        $this->service()->consultar(LoteDte::first());
        $this->assertSame(EstadoDte::Firmado, $dte->refresh()->estado);
    }

    public function test_borde_72_h_desde_procesamiento_y_vencimiento(): void
    {
        $this->documento();
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:00', 'America/El_Salvador'));
        $this->assertSame('recibido', $this->service()->enviar($this->evento)[0]['resultado']);
        $this->documento();
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:01', 'America/El_Salvador'));
        try {
            $this->service()->enviar($this->evento);
            $this->fail('Debio bloquear el envio vencido');
        } catch (ValidationException) {
            $this->assertSame('vencida', $this->contingencia->refresh()->estado);
        }
        Http::assertSentCount(1);
        $this->get(route('facturacion.contingencia.pendientes'))->assertOk()->assertSee('Vencido');
    }

    public function test_plazo_usa_transmision_si_no_hay_procesamiento(): void
    {
        $this->evento->update(['fecha_procesamiento' => null]);
        $this->assertSame('2026-10-16 09:30:00', $this->service()->plazo($this->evento)->format('Y-m-d H:i:s'));
    }

    public function test_aceptados_no_se_reenvian_y_limite_configurable(): void
    {
        $aceptado = $this->documento('aceptado');
        for ($i = 0; $i < 3; $i++) {
            $this->documento();
        }
        config(['dte.contingencia.lote_max' => 2]);
        $this->service()->enviar($this->evento);
        $this->assertSame([2, 1], LoteDte::orderBy('id')->pluck('cantidad')->all());
        $this->assertNull($aceptado->refresh()->lote_dte_id);
    }

    public function test_evento_no_recibido_no_envia(): void
    {
        $this->documento();
        $this->evento->update(['estado' => 'preparado']);
        $this->expectException(ValidationException::class);
        try {
            $this->service()->enviar($this->evento);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_bandeja_permisos_contenido_y_interruptor(): void
    {
        $dte = $this->documento();
        $url = route('facturacion.contingencia.pendientes');
        $this->get($url)->assertOk()->assertSee('Pendientes de envío')->assertSee($dte->codigo_generacion)->assertSee('informado')->assertSee('72 h');
        $this->actingAs(User::factory()->create()->assignRole('facturacion'));
        $this->get($url)->assertForbidden();
        config(['dte.contingencia.enabled' => false]);
        $this->get($url)->assertNotFound();
        $this->artisan('dte:contingencia-lotes')->assertSuccessful();
        Http::assertNothingSent();
    }

    /** La bandeja mostraba solo las observaciones: con el motivo en la descripción no se veía nada. */
    public function test_la_bandeja_muestra_el_motivo_del_rechazo_venga_donde_venga(): void
    {
        $porMostrar = [
            ['descripcionMsg' => 'Motivo inventado en la descripción'],
            ['observaciones' => ['Observación inventada uno', ['campo' => 'receptor.nrc']]],
            [],
        ];
        $rechazados = array_map(fn (array $respuesta) => ['codigoGeneracion' => $this->documento()->codigo_generacion] + $respuesta, $porMostrar);
        $this->service()->enviar($this->evento);
        $this->simular(['procesados' => [], 'rechazados' => $rechazados]);
        $this->service()->consultar(LoteDte::sole());
        $this->assertSame(3, Dte::where('estado', EstadoDte::Rechazado->value)->count());

        $this->get(route('facturacion.contingencia.pendientes'))->assertOk()
            ->assertSee('Motivo de Hacienda: Motivo inventado en la descripción')
            ->assertSee('Motivo de Hacienda: Observación inventada uno; {"campo":"receptor.nrc"}')
            ->assertSee('Motivo de Hacienda: sin motivo informado.');
    }

    /** Hacienda puede mandar un objeto donde va un texto, o un texto suelto en lugar de la lista. */
    public function test_un_motivo_que_no_viene_como_texto_se_guarda_y_se_ve_en_la_bandeja(): void
    {
        $objeto = $this->documento();
        $suelto = $this->documento();
        $this->service()->enviar($this->evento);
        $this->simular(['procesados' => [], 'rechazados' => [
            ['codigoGeneracion' => $objeto->codigo_generacion, 'descripcionMsg' => ['texto' => 'Motivo inventado'], 'observaciones' => []],
            ['codigoGeneracion' => $suelto->codigo_generacion, 'descripcionMsg' => 'Motivo dos', 'observaciones' => 'Observación suelta inventada'],
        ]]);
        $this->service()->consultar(LoteDte::sole());
        $this->assertSame('{"texto":"Motivo inventado"}', $objeto->refresh()->respuesta_mh['descripcionMsg']);
        $this->assertSame(['Observación suelta inventada'], $suelto->refresh()->respuesta_mh['observaciones']);

        $this->get(route('facturacion.contingencia.pendientes'))->assertOk()
            ->assertSee('Motivo de Hacienda: {"texto":"Motivo inventado"}')
            ->assertSee('Motivo de Hacienda: Motivo dos — Observación suelta inventada');
    }

    public function test_el_motivo_de_un_lote_rechazado_entero_que_no_viene_como_texto_se_ve_en_la_bandeja(): void
    {
        $this->documento();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*recepcionlote' => Http::response(['estado' => 'RECHAZADO', 'mensaje' => ['texto' => 'Lote inventado'], 'observaciones' => 'Observación del lote'], 400)]);
        $this->assertSame('error', $this->service()->enviar($this->evento)[0]['resultado']);

        $this->get(route('facturacion.contingencia.pendientes'))->assertOk()
            ->assertSee('{"texto":"Lote inventado"}')
            ->assertSee('Observación del lote');
    }

    public function test_bandeja_sin_tabla_no_falla(): void
    {
        $real = Schema::getFacadeRoot();
        Schema::partialMock()->shouldReceive('hasTable')
            ->andReturnUsing(fn (string $tabla) => $tabla !== 'lotes_dte' && $real->hasTable($tabla));
        $this->get(route('facturacion.contingencia.pendientes'))->assertOk()->assertSee('falta habilitar');
    }

    public function test_emitir_corregido_reutiliza_ccf_y_codigo_nuevo_al_generar(): void
    {
        $dte = $this->documento('rechazado', '03');
        $cliente = Cliente::factory()->contribuyente()->create(['nombre' => 'Cliente Inventado']);
        Dte::whereKey($dte->id)->update(['cliente_id' => $cliente->id, 'condicion_operacion' => 1, 'estado' => 'borrador']);
        app(DteBorradorService::class)->agregarLineaDesdeProducto($dte->refresh(),
            Producto::factory()->create(['nombre' => 'Producto Inventado', 'precio_unitario' => 10]), cantidad: 2);
        Dte::whereKey($dte->id)->update(['estado' => 'rechazado']);
        $this->post(route('facturacion.contingencia.corregir', $dte))->assertRedirect();
        $nuevo = Dte::latest('id')->first();
        $this->assertNotSame($dte->id, $nuevo->id);
        $this->assertSame(EstadoDte::Borrador, $nuevo->estado);
        $this->assertSame($cliente->id, $nuevo->cliente_id);
        $this->assertSame(1, $nuevo->lineas()->count());
        $this->assertNull($nuevo->contingencia_id);
        $this->assertNull($nuevo->contingencia_evento_id);
        $this->assertNull($nuevo->lote_dte_id);
        Correlativo::create(['tipo_dte' => '03', 'establecimiento_id' => $this->emisor['estab']->id,
            'punto_venta_id' => $this->emisor['pv']->id, 'ambiente' => '00', 'ultimo_numero' => 1, 'activo' => true]);
        app(DteGeneracionService::class)->generar($nuevo);
        $this->assertNotSame($dte->codigo_generacion, $nuevo->refresh()->codigo_generacion);
        $this->assertNotNull($nuevo->codigo_generacion);
        $sinDuplicador = $this->documento('rechazado');
        $this->get(route('facturacion.contingencia.pendientes'))->assertSee('todavía no tiene duplicador');
        $this->post(route('facturacion.contingencia.corregir', $sinDuplicador))->assertStatus(422);
    }

    public function test_tarea_envia_consulta_y_no_envia_vencidos(): void
    {
        $this->documento();
        $this->artisan('dte:contingencia-lotes')->assertSuccessful();
        $this->assertSame(1, LoteDte::count());
        $this->assertSame(1, LoteDte::first()->consultas);
        $this->documento();
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:01', 'America/El_Salvador'));
        $this->simular();
        $this->artisan('dte:contingencia-lotes')->assertSuccessful();
        $this->assertSame('vencida', $this->contingencia->refresh()->estado);
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/recepcionlote'));
    }

    public function test_schedule_interruptor_y_sin_solapamiento(): void
    {
        $evento = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command ?? '', 'dte:contingencia-lotes'));
        $this->assertNotNull($evento);
        $this->assertSame('*/5 * * * *', $evento->expression);
        $this->assertTrue($evento->withoutOverlapping);
        config(['dte.contingencia.enabled' => false]);
        $this->assertFalse($evento->filtersPass($this->app));
        config(['dte.contingencia.enabled' => true]);
        $this->assertTrue($evento->filtersPass($this->app));
    }

    public function test_timeout_y_respuesta_incierta_conservan_uuid_payload_y_vinculos(): void
    {
        $dte = $this->documento();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*recepcionlote' => Http::failedConnection()]);
        $this->assertSame('error_conexion', $this->service()->enviar($this->evento)[0]['resultado']);
        $lote = LoteDte::first();
        $payload = Storage::get('dte/contingencia/lotes/'.$lote->id_envio.'.json');
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*recepcionlote' => Http::response(['estado' => 'RECIBIDO'])]);
        $this->assertSame('respuesta_incierta', $this->service()->enviar($this->evento)[0]['resultado']);
        $this->assertSame('pendiente', $lote->refresh()->estado);
        Storage::assertExists($lote->respuesta_envio_path);
        $this->simular();
        $this->assertSame('recibido', $this->service()->enviar($this->evento)[0]['resultado']);
        $this->assertSame(1, LoteDte::count());
        $this->assertSame($lote->id, $dte->refresh()->lote_dte_id);
        Http::assertSent(fn ($r) => json_encode($r->data(), JSON_THROW_ON_ERROR) === $payload);
    }

    public function test_consulta_parcial_se_completa_sin_reaplicar_aceptado(): void
    {
        $a = $this->documento();
        $b = $this->documento();
        $this->service()->enviar($this->evento);
        $procesado = ['codigoGeneracion' => $a->codigo_generacion, 'selloRecibido' => 'SELLO-A'];
        $this->simular(['procesados' => [$procesado]]);
        $this->service()->consultar(LoteDte::first());
        $this->assertSame('recibido', LoteDte::first()->estado);
        $this->assertSame('informada', $this->contingencia->refresh()->estado);
        $this->simular(['procesados' => [$procesado, ['codigoGeneracion' => $b->codigo_generacion, 'selloRecibido' => 'SELLO-B']]]);
        $this->assertSame('procesado', $this->service()->consultar(LoteDte::first())['resultado']);
        $this->assertSame('SELLO-A', $a->refresh()->sello_recepcion);
        $this->assertSame('SELLO-B', $b->refresh()->sello_recepcion);
        $this->assertSame(2, LoteDte::first()->procesados);
    }

    public function test_candados_compartidos_bloquean_envio_y_consulta(): void
    {
        $this->documento();
        $this->service()->enviar($this->evento);
        $lote = LoteDte::first();
        $this->simular();
        foreach (['dte.transmision.dry_run' => true, 'dte.transmision.real_confirmation' => false,
            'dte.firma.mock' => true, 'dte.transmision.enabled' => false] as $clave => $valor) {
            $anterior = config($clave);
            config([$clave => $valor]);
            try {
                $this->service()->consultar($lote);
                $this->fail('Debio bloquear la consulta');
            } catch (ValidationException) {
                Http::assertNothingSent();
            } finally {
                config([$clave => $anterior]);
            }
        }
        config(['dte.ambientes.00.consulta_lote_url' => 'https://impostor.invalid/consulta']);
        try {
            $this->service()->consultar($lote);
            $this->fail('Debio bloquear endpoint');
        } catch (DteTransmisionDeshabilitadaException) {
            Http::assertNothingSent();
        }
        $this->documento();
        config(['dte.firma.mock' => true]);
        $this->expectException(ValidationException::class);
        try {
            $this->service()->enviar($this->evento);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_lote_rechazado_libera_documentos_y_reenvia_con_otro_uuid_conservando_evidencia(): void
    {
        $documentos = collect([$this->documento(), $this->documento()]);
        $rechazo = ['estado' => 'RECHAZADO', 'mensaje' => 'Lote de prueba rechazado',
            'observaciones' => ['Revisar estructura inventada', ['detalle' => 'Observacion inventada']]];
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*recepcionlote' => Http::response($rechazo, 400)]);

        $this->assertSame('error', $this->service()->enviar($this->evento)[0]['resultado']);
        $primero = LoteDte::firstOrFail();
        $path = $primero->respuesta_envio_path;
        $this->assertSame('error', $primero->estado);
        $this->assertSame(2, $primero->cantidad);
        $this->assertSame($rechazo, $primero->respuesta_envio);
        Storage::assertExists($path);
        $evidencia = Storage::get($path);
        foreach ($documentos as $dte) {
            $this->assertNull($dte->refresh()->lote_dte_id);
            $this->assertSame(EstadoDte::Firmado, $dte->estado);
            $this->assertNull($dte->sello_recepcion);
        }
        $this->get(route('facturacion.contingencia.pendientes'))->assertOk()
            ->assertSee($primero->id_envio)->assertSee('Lote de prueba rechazado')
            ->assertSee('Revisar estructura inventada')->assertSee('Observacion inventada')
            ->assertSee('Enviar a Hacienda');

        $this->simular();
        $this->assertSame('recibido', $this->service()->enviar($this->evento)[0]['resultado']);
        $segundo = LoteDte::latest('id')->firstOrFail();
        $this->assertSame(2, LoteDte::count());
        $this->assertNotSame($primero->id_envio, $segundo->id_envio);
        $this->assertSame('recibido', $segundo->estado);
        $this->assertSame($documentos->pluck('id')->all(), $segundo->dtes()->orderBy('id')->pluck('id')->all());
        foreach ($documentos as $dte) {
            $this->assertSame($segundo->id, $dte->refresh()->lote_dte_id);
        }
        $this->assertSame('error', $primero->refresh()->estado);
        $this->assertSame(2, $primero->cantidad);
        $this->assertSame($rechazo, $primero->respuesta_envio);
        $this->assertSame($path, $primero->respuesta_envio_path);
        $this->assertSame($evidencia, Storage::get($path));
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['idEnvio'] === $segundo->id_envio
            && $r['documentos'] === $documentos->map(fn ($dte) => Storage::get($dte->json_firmado_path))->all());
        $this->get(route('facturacion.contingencia.pendientes'))->assertOk()
            ->assertSee($primero->id_envio)->assertSee('Lote de prueba rechazado');
    }

    // ─────────── Aceptación tardía por lote: el sello de Hacienda manda ───────────
    //
    // La consulta de un lote descartaba todo documento que ya no estuviera firmado, antes
    // de llegar a la regla compartida: un «procesado» con sello para un documento que acá
    // figuraba rechazado se perdía, y un lote cerrado ni se volvía a consultar.

    private function pasanMinutos(int $minutos): void
    {
        Carbon::setTestNow(Carbon::now()->addMinutes($minutos));
    }

    /** @return array<string, mixed> */
    private function procesado(Dte $dte, string $sello): array
    {
        return ['codigoGeneracion' => $dte->codigo_generacion, 'selloRecibido' => $sello, 'fhProcesamiento' => '13/10/2026 11:20:00'];
    }

    public function test_un_rechazado_que_el_lote_despues_informa_procesado_con_sello_queda_aceptado(): void
    {
        $r = $this->documento();
        $pendiente = $this->documento();
        $this->service()->enviar($this->evento);
        $lote = LoteDte::first();
        // Primera consulta: uno rechazado, el otro todavía en proceso. El lote sigue abierto.
        $this->simular(['rechazados' => [['codigoGeneracion' => $r->codigo_generacion, 'observaciones' => ['Motivo inventado']]]]);
        $this->assertSame('recibido', $this->service()->consultar($lote)['resultado']);
        $this->assertSame(EstadoDte::Rechazado, $r->refresh()->estado);

        // Segunda consulta: Hacienda lo informa procesado, con sello, para el mismo código.
        $this->simular(['procesados' => [$this->procesado($r, 'SELLO-INVENTADO-TARDIO')]]);
        $this->service()->consultar($lote);

        $r->refresh();
        $this->assertSame(EstadoDte::Aceptado, $r->estado);
        $this->assertSame('SELLO-INVENTADO-TARDIO', $r->sello_recepcion);
        $this->assertTrue($r->respuesta_mh['aceptacion_tardia']);
        $this->assertSame(['Motivo inventado'], $r->respuesta_mh['rechazo_anterior']['observaciones']);
        $this->assertSame(1, $r->historial()->where('estado_anterior', 'rechazado')->where('estado_nuevo', 'aceptado')->count());
        $this->assertSame(EstadoDte::Firmado, $pendiente->refresh()->estado);
        $this->assertSame(1, $lote->refresh()->procesados);
        $this->assertSame(0, $lote->rechazados);
    }

    public function test_un_lote_ya_cerrado_se_puede_volver_a_consultar_a_pedido_y_recupera_la_aceptacion(): void
    {
        $a = $this->documento();
        $r = $this->documento();
        $this->service()->enviar($this->evento);
        $lote = LoteDte::first();
        $this->simular(['procesados' => [$this->procesado($a, 'SELLO-INVENTADO-A')],
            'rechazados' => [['codigoGeneracion' => $r->codigo_generacion, 'observaciones' => ['Motivo inventado']]]]);
        $this->assertSame('procesado', $this->service()->consultar($lote)['resultado']);

        // Solo a pedido: la tarea programada no vuelve a preguntar por un lote cerrado.
        $this->simular(['procesados' => [$this->procesado($a, 'SELLO-INVENTADO-A'), $this->procesado($r, 'SELLO-INVENTADO-TARDIO')]]);
        $this->service()->consultar($lote->refresh());
        Http::assertNothingSent();
        $this->assertSame(EstadoDte::Rechazado, $r->refresh()->estado);

        $this->pasanMinutos(3);
        $this->post(route('facturacion.contingencia.lotes.consultar', $lote), ['reconciliar' => 1])->assertRedirect();

        $this->assertSame(EstadoDte::Aceptado, $r->refresh()->estado);
        $this->assertSame('SELLO-INVENTADO-TARDIO', $r->sello_recepcion);
        $this->assertSame('procesado', $lote->refresh()->estado);
        $this->assertSame(2, $lote->procesados);
        $this->assertSame(0, $lote->rechazados);
        // El que ya estaba aceptado no se toca ni deja ruido en la bitácora.
        $this->assertSame('SELLO-INVENTADO-A', $a->refresh()->sello_recepcion);
        $this->assertSame(1, $a->historial()->where('estado_nuevo', 'aceptado')->count());
        $this->assertDatabaseMissing('activity_log', ['log_name' => 'dte_transmision', 'subject_id' => $a->id]);
    }

    public function test_al_volver_a_consultar_lo_ambiguo_lo_ajeno_y_lo_sin_sello_no_cambian_un_rechazado(): void
    {
        $a = $this->documento();
        $r = $this->documento();
        $this->service()->enviar($this->evento);
        $lote = LoteDte::first();
        $this->simular(['procesados' => [$this->procesado($a, 'SELLO-INVENTADO-A')],
            'rechazados' => [['codigoGeneracion' => $r->codigo_generacion, 'observaciones' => ['Motivo inventado']]]]);
        $this->service()->consultar($lote);

        // Sin sello.
        $this->pasanMinutos(3);
        $this->simular(['procesados' => [['codigoGeneracion' => $r->codigo_generacion]]]);
        $this->service()->consultar($lote->refresh(), true);
        $this->assertSame(EstadoDte::Rechazado, $r->refresh()->estado);

        // En las dos listas a la vez.
        $this->pasanMinutos(3);
        $this->simular(['procesados' => [$this->procesado($r, 'SELLO-INVENTADO-TARDIO')],
            'rechazados' => [['codigoGeneracion' => $r->codigo_generacion]]]);
        $this->service()->consultar($lote->refresh(), true);
        $this->assertSame(EstadoDte::Rechazado, $r->refresh()->estado);

        // De un documento que no es de este lote.
        $this->pasanMinutos(3);
        $this->simular(['procesados' => [['codigoGeneracion' => strtoupper((string) Str::uuid()), 'selloRecibido' => 'SELLO-AJENO']]]);
        $this->service()->consultar($lote->refresh(), true);
        $this->assertSame(EstadoDte::Rechazado, $r->refresh()->estado);
        $this->assertNull($r->sello_recepcion);

        // Y un rechazo repetido no deja una anotación nueva cada vez.
        $this->pasanMinutos(3);
        $this->simular(['rechazados' => [['codigoGeneracion' => $r->codigo_generacion]]]);
        $this->service()->consultar($lote->refresh(), true);
        $this->assertDatabaseMissing('activity_log', ['log_name' => 'dte_transmision', 'subject_id' => $r->id]);
    }

    public function test_la_pantalla_ofrece_volver_a_consultar_solo_donde_hay_un_rechazado_en_un_lote_cerrado(): void
    {
        $a = $this->documento();
        $r = $this->documento();
        $this->service()->enviar($this->evento);
        $this->simular(['procesados' => [$this->procesado($a, 'SELLO-INVENTADO-A')],
            'rechazados' => [['codigoGeneracion' => $r->codigo_generacion, 'observaciones' => ['Motivo inventado']]]]);

        $this->get(route('facturacion.contingencia.pendientes'))->assertOk()->assertDontSee('Volver a consultar en Hacienda');

        $this->service()->consultar(LoteDte::first());

        $this->get(route('facturacion.contingencia.pendientes'))->assertOk()->assertSee('Volver a consultar en Hacienda');
    }

    public function test_volver_a_consultar_un_lote_cerrado_tiene_una_espera_y_el_pedido_de_mas_no_llega_a_hacienda(): void
    {
        $a = $this->documento();
        $r = $this->documento();
        $this->service()->enviar($this->evento);
        $lote = LoteDte::first();
        $this->simular(['procesados' => [$this->procesado($a, 'SELLO-INVENTADO-A')],
            'rechazados' => [['codigoGeneracion' => $r->codigo_generacion, 'observaciones' => ['Motivo inventado']]]]);
        $this->service()->consultar($lote);
        $this->pasanMinutos(3);

        // El primero entra.
        $this->simular(['rechazados' => [['codigoGeneracion' => $r->codigo_generacion]]]);
        $this->post(route('facturacion.contingencia.lotes.consultar', $lote), ['reconciliar' => 1])->assertSessionHas('status', 'procesado');
        Http::assertSentCount(1);
        $consultas = $lote->refresh()->consultas;
        $archivo = $lote->respuesta_consulta_path;
        $archivos = count(Storage::allFiles('dte/contingencia/lotes'));

        // El que llega enseguida no: ni pregunta a Hacienda ni escribe otro archivo.
        $this->pasanMinutos(1);
        $this->simular(['procesados' => [$this->procesado($r, 'SELLO-INVENTADO-TARDIO')]]);
        $this->post(route('facturacion.contingencia.lotes.consultar', $lote), ['reconciliar' => 1])
            ->assertSessionHas('status', 'Este lote ya se consultó hace un momento. Probá de nuevo en 1 minuto.');
        Http::assertNothingSent();
        $this->assertSame($consultas, $lote->refresh()->consultas);
        $this->assertSame($archivo, $lote->respuesta_consulta_path);
        $this->assertCount($archivos, Storage::allFiles('dte/contingencia/lotes'));
        $this->assertSame(EstadoDte::Rechazado, $r->refresh()->estado);

        // Pasada la espera, vuelve a entrar.
        $this->pasanMinutos(1);
        $this->post(route('facturacion.contingencia.lotes.consultar', $lote), ['reconciliar' => 1]);
        Http::assertSentCount(1);
        $this->assertSame(EstadoDte::Aceptado, $r->refresh()->estado);
    }

    public function test_la_consulta_de_un_lote_abierto_no_tiene_esa_espera(): void
    {
        $dte = $this->documento();
        $this->service()->enviar($this->evento);
        $lote = LoteDte::first();
        $this->simular([]);

        // La tarea programada y «Consultar resultado» siguen preguntando cuando les toca.
        $this->service()->consultar($lote);
        $this->service()->consultar($lote);

        Http::assertSentCount(2);
        $this->assertSame(EstadoDte::Firmado, $dte->refresh()->estado);
    }

    public function test_la_ruta_de_consultar_un_lote_tiene_un_limite_de_pedidos(): void
    {
        $ruta = app('router')->getRoutes()->getByName('facturacion.contingencia.lotes.consultar');

        $this->assertNotEmpty(array_filter($ruta->gatherMiddleware(), fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')));
    }

    // ─────────── Inicio de sesión caído o candado de seguridad en la tarea de lotes ───────────
    //
    // En el simulacro del 17/11/2026, sin poder iniciar sesión en Hacienda la tarea terminaba
    // con error en el primer aviso y no hacía lo demás, y el botón daba un error 500.

    /** Un lote ya recibido esperando su resultado, y otro documento todavía sin lote. */
    private function loteEnCursoYUnoSinLote(): array
    {
        $enLote = $this->documento();
        $this->service()->enviar($this->evento);

        return [$enLote, LoteDte::sole(), $this->documento()];
    }

    public function test_sin_poder_iniciar_sesion_la_tarea_avisa_sigue_con_lo_demas_y_termina_bien(): void
    {
        [$enLote, $lote, $sinLote] = $this->loteEnCursoYUnoSinLote();
        config(['dte.transmision.token' => '', 'dte.transmision.usuario_testing' => 'usuario-inventado',
            'dte.transmision.password_testing' => 'clave-inventada']);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            '*seguridad/auth' => Http::sequence()->pushFailedConnection()
                ->push(['status' => 'OK', 'body' => ['token' => 'TOKEN-INVENTADO-NUEVO']]),
            '*consultadtelote/*' => Http::response(['procesados' => [
                ['codigoGeneracion' => $enLote->codigo_generacion, 'selloRecibido' => 'SELLO-INVENTADO']]]),
        ]);

        $this->artisan('dte:contingencia-lotes')
            ->expectsOutputToContain('No se pudo iniciar sesión en Hacienda')
            ->assertSuccessful();

        // El lote nuevo quedó armado y sin salir, para la corrida siguiente.
        $nuevo = LoteDte::whereKeyNot($lote->id)->sole();
        $this->assertSame('pendiente', $nuevo->estado);
        $this->assertSame($nuevo->id, $sinLote->refresh()->lote_dte_id);
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/recepcionlote'));
        // Y la consulta del lote anterior se hizo igual.
        $this->assertSame(EstadoDte::Aceptado, $enLote->refresh()->estado);
        $this->assertSame('procesado', $lote->refresh()->estado);
    }

    public function test_sin_poder_iniciar_sesion_el_boton_de_enviar_dice_que_paso(): void
    {
        $this->documento();
        config(['dte.transmision.token' => '', 'dte.transmision.usuario_testing' => 'usuario-inventado',
            'dte.transmision.password_testing' => 'clave-inventada']);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*seguridad/auth' => Http::failedConnection()]);

        $this->post(route('facturacion.contingencia.lotes.enviar', $this->evento))->assertRedirect()
            ->assertSessionHasErrors(['contingencia' => 'No se pudo iniciar sesión en Hacienda. No se envió nada: probá de nuevo en unos minutos.']);
        $this->assertSame('pendiente', LoteDte::sole()->estado);
    }

    public function test_un_candado_de_seguridad_en_la_tarea_sale_con_su_mensaje_sin_frenar_lo_demas(): void
    {
        [$enLote, $lote] = $this->loteEnCursoYUnoSinLote();
        config(['dte.ambientes.00.lote_url' => 'https://impostor.invalid/recepcionlote']);
        $this->simular(['procesados' => [['codigoGeneracion' => $enLote->codigo_generacion, 'selloRecibido' => 'SELLO-INVENTADO']]]);

        $this->artisan('dte:contingencia-lotes')
            ->expectsOutputToContain('No se hizo ninguna petición ni se enviaron credenciales.')
            ->assertFailed();

        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'impostor'));
        $this->assertSame('procesado', $lote->refresh()->estado);
        $this->assertSame(EstadoDte::Aceptado, $enLote->refresh()->estado);
    }

    public function test_un_candado_de_seguridad_en_el_boton_muestra_su_mensaje_y_no_un_error_del_servidor(): void
    {
        $this->documento();
        config(['dte.ambientes.00.lote_url' => 'https://impostor.invalid/recepcionlote']);

        $this->post(route('facturacion.contingencia.lotes.enviar', $this->evento))->assertRedirect()
            ->assertSessionHasErrors('contingencia');
        $this->assertStringContainsString('No se hizo ninguna petición', session('errors')->first('contingencia'));
        Http::assertNothingSent();
    }

    // ─────────── Lote rechazado entero: espera, tope y aviso ───────────
    //
    // En el simulacro del 17/11/2026 un lote rechazado entero se volvía a mandar cada 5
    // minutos con otro idEnvio, sin tope, hasta vencer las 72 h (unos 860 intentos).

    private function haciendaRechazaLotes(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*recepcionlote' => Http::response(['estado' => 'RECHAZADO', 'mensaje' => 'Lote rechazado inventado'], 400)]);
    }

    public function test_un_lote_rechazado_entero_la_tarea_lo_reintenta_con_espera_creciente_hasta_un_tope(): void
    {
        $dte = $this->documento();
        $this->haciendaRechazaLotes();
        $this->artisan('dte:contingencia-lotes')->assertSuccessful();
        Http::assertSentCount(1);

        // Después del primer rechazo espera 15 minutos.
        $this->pasanMinutos(14);
        $this->artisan('dte:contingencia-lotes')->expectsOutputToContain('Hacienda rechazó el último lote')->assertSuccessful();
        Http::assertSentCount(1);
        $this->pasanMinutos(1);
        $this->artisan('dte:contingencia-lotes')->assertSuccessful();
        Http::assertSentCount(2);

        // Después del segundo, una hora.
        $this->pasanMinutos(59);
        $this->artisan('dte:contingencia-lotes')->assertSuccessful();
        Http::assertSentCount(2);
        $this->pasanMinutos(1);
        $this->artisan('dte:contingencia-lotes')->assertSuccessful();
        Http::assertSentCount(3);

        // Desde el tercero ya no lo reenvía sola: queda para una persona.
        $this->pasanMinutos(24 * 60);
        $this->artisan('dte:contingencia-lotes')->expectsOutputToContain('ya no los reenvía sola')->assertSuccessful();
        Http::assertSentCount(3);
        $this->assertSame(3, LoteDte::where('estado', 'error')->count());
        $this->assertNull($dte->refresh()->lote_dte_id);

        // El botón «Enviar a Hacienda» no espera.
        $this->simular();
        $this->post(route('facturacion.contingencia.lotes.enviar', $this->evento))->assertSessionHasNoErrors();
        $this->assertSame('recibido', $dte->refresh()->loteDte->estado);
    }

    /**
     * La tarea mira la espera y una persona aprieta «Enviar a Hacienda» en ese momento: el
     * lote del botón sale rechazado y libera sus documentos. La tarea no los vuelve a mandar
     * enseguida: la espera se decide de nuevo con el candado de la contingencia tomado.
     */
    public function test_un_rechazo_del_boton_mientras_corre_la_tarea_tambien_la_hace_esperar(): void
    {
        $dte = $this->documento();
        $this->haciendaRechazaLotes();
        $this->artisan('dte:contingencia-lotes')->assertSuccessful();
        Http::assertSentCount(1);
        $this->pasanMinutos(20);

        // Justo después de que la tarea calculó la espera, el botón manda otro lote y Hacienda lo rechaza.
        $boton = false;
        DB::listen(function ($consulta) use (&$boton) {
            if (! $boton && str_contains($consulta->sql, 'lotes_dte') && str_contains($consulta->sql, 'max(')) {
                $boton = true;
                $this->service()->enviar($this->evento);
            }
        });
        $this->artisan('dte:contingencia-lotes')->assertSuccessful();

        $this->assertTrue($boton);
        Http::assertSentCount(2);
        $this->assertSame(2, LoteDte::where('estado', 'error')->count());
        $this->assertSame(2, LoteDte::count());
        $this->assertNull($dte->refresh()->lote_dte_id);
    }

    public function test_mientras_espera_por_un_rechazo_un_lote_con_la_respuesta_perdida_sale_igual_con_su_idenvio(): void
    {
        config(['dte.contingencia.lote_max' => 1]);
        $rechazado = $this->documento();
        $perdido = $this->documento();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*recepcionlote' => Http::sequence()
            ->push(['estado' => 'RECHAZADO', 'mensaje' => 'Lote rechazado inventado'], 400)->pushFailedConnection()]);
        $this->artisan('dte:contingencia-lotes')->assertSuccessful();
        $pendiente = LoteDte::where('estado', 'pendiente')->sole();
        $this->assertSame($pendiente->id, $perdido->refresh()->lote_dte_id);

        $this->pasanMinutos(5);
        $this->simular();
        $this->artisan('dte:contingencia-lotes')->assertSuccessful();

        $this->assertSame('recibido', $pendiente->refresh()->estado);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/recepcionlote') && $r['idEnvio'] === $pendiente->id_envio);
        // El liberado por el rechazo sigue esperando su turno.
        $this->assertNull($rechazado->refresh()->lote_dte_id);
        $this->assertSame(2, LoteDte::count());
    }

    public function test_un_lote_rechazado_entero_abre_un_aviso_por_correo_hasta_que_sus_documentos_vuelven_a_salir(): void
    {
        $detector = collect(app(Avisador::class)->detectores())->first(fn ($d) => $d instanceof ContingenciaLotesRechazados);
        $this->assertNotNull($detector, 'El aviso por correo está registrado.');
        $this->assertTrue($detector->aplica());
        $this->documento();
        $this->documento();
        $this->assertNull($detector->revisar());

        $this->haciendaRechazaLotes();
        $this->service()->enviar($this->evento);
        $hallazgo = $detector->revisar();
        $this->assertSame(2, $hallazgo?->conteo);
        $this->assertSame('facturacion.contingencia.pendientes', $hallazgo->enlace);

        $this->simular();
        $this->service()->enviar($this->evento);
        $this->assertNull($detector->revisar());

        config(['dte.contingencia.enabled' => false]);
        $this->assertFalse($detector->aplica());
    }

    // ─────────── Hacienda ya tiene el lote (ensayo contra apitest del 26/11, F21) ───────────
    //
    // Se perdió la respuesta del primer envío y el reintento, con el mismo idEnvio y el mismo
    // payload, recibió esta respuesta. Antes caía en «respuesta_incierta»: el lote quedaba
    // pendiente, la tarea lo volvía a mandar cada 5 minutos para siempre y sus documentos no
    // recibían el sello hasta vencer las 72 h.

    /** Respuesta real de apitest al segundo envío del mismo lote. */
    private const LOTE_REPETIDO = ['version' => 1, 'ambiente' => '00', 'versionApp' => 1, 'estado' => 'RECHAZADO',
        'idEnvio' => null, 'codigoLote' => null, 'fhProcesamiento' => '26/11/2026 18:38:18', 'clasificaMsg' => '99',
        'codigoMsg' => '099', 'descripcionMsg' => 'YA EXISTE UN LOTE CON ESTE ID DE ENVIO'];

    private const YA_LO_TENIA = 'Hacienda ya tenía este lote: se consultan los documentos uno por uno.';

    /** El primer envío sale y se pierde su respuesta: el lote queda pendiente con su idEnvio. */
    private function loteConLaRespuestaPerdida(): LoteDte
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*recepcionlote' => Http::failedConnection()]);
        $this->assertSame('error_conexion', $this->service()->enviar($this->evento)[0]['resultado']);

        return LoteDte::sole();
    }

    private function haciendaContestaAlLote(array $cuerpo, int $status): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*recepcionlote' => Http::response($cuerpo, $status)]);
    }

    /**
     * La consulta individual por código de generación.
     *
     * @param  array<string, array<string, mixed>>  $porCodigo  respuesta por código; el que falta, «no lo tiene»
     */
    private function haciendaContestaPorDocumento(array $porCodigo): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*recepcion/consultadte' => fn ($r) => isset($porCodigo[$r['codigoGeneracion']])
            ? Http::response(['codigoGeneracion' => $r['codigoGeneracion']] + $porCodigo[$r['codigoGeneracion']])
            : Http::response([], 404)]);
    }

    /** @return array<string, array{int}> */
    public static function codigosDeLoteRepetido(): array
    {
        return ['208 de apitest' => [208], 'HTTP 200' => [200], 'HTTP 400' => [400], 'HTTP 409' => [409]];
    }

    #[DataProvider('codigosDeLoteRepetido')]
    public function test_si_hacienda_ya_tiene_el_lote_no_se_reenvia_ni_se_liberan_sus_documentos(int $status): void
    {
        $documentos = collect([$this->documento(), $this->documento()]);
        $lote = $this->loteConLaRespuestaPerdida();
        $payload = Storage::get('dte/contingencia/lotes/'.$lote->id_envio.'.json');

        $this->haciendaContestaAlLote(self::LOTE_REPETIDO, $status);
        $resultado = $this->service()->enviar($this->evento);

        $this->assertSame(['resultado' => 'recibido', 'mensaje' => self::YA_LO_TENIA], $resultado[0]);
        Http::assertSent(fn ($r) => $r['idEnvio'] === $lote->id_envio && json_encode($r->data(), JSON_THROW_ON_ERROR) === $payload);
        $lote->refresh();
        $this->assertSame('recibido', $lote->estado);
        $this->assertNull($lote->codigo_lote);
        // MySQL guarda el JSON con otro orden de claves: se compara el contenido, no el orden.
        $this->assertEquals(self::LOTE_REPETIDO, $lote->respuesta_envio);
        Storage::assertExists($lote->respuesta_envio_path);
        foreach ($documentos as $dte) {
            $this->assertSame($lote->id, $dte->refresh()->lote_dte_id);
            $this->assertSame(EstadoDte::Firmado, $dte->estado);
        }
        $this->assertDatabaseHas('activity_log', ['log_name' => 'dte_contingencia', 'subject_type' => LoteDte::class,
            'subject_id' => $lote->id, 'description' => 'Hacienda ya tenía este lote: se consultan los documentos uno por uno']);

        // Ni el botón ni la tarea vuelven a mandar el lote ni arman otro con sus documentos.
        $this->haciendaContestaPorDocumento([]);
        $this->post(route('facturacion.contingencia.lotes.enviar', $this->evento))->assertSessionHasNoErrors();
        $this->pasanMinutos(5);
        $this->artisan('dte:contingencia-lotes')->assertSuccessful();
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/recepcionlote'));
        $this->assertSame(1, LoteDte::count());
        $this->assertSame(0, LoteDte::where('estado', 'error')->count());
    }

    public function test_los_documentos_de_un_lote_que_hacienda_ya_tenia_se_resuelven_uno_por_uno(): void
    {
        Queue::fake();
        Ajustes::guardarComoSistema('correo.auto_envio', true);
        $cliente = Cliente::factory()->contribuyente()->create(['nombre' => 'Cliente de prueba', 'correo' => 'cliente@example.test']);
        $aceptado = $this->documento();
        $rechazado = $this->documento();
        $todavia = $this->documento();
        Dte::whereKey($aceptado->id)->update(['cliente_id' => $cliente->id]);
        $lote = $this->loteConLaRespuestaPerdida();
        $this->haciendaContestaAlLote(self::LOTE_REPETIDO, 208);
        $this->post(route('facturacion.contingencia.lotes.enviar', $this->evento))->assertSessionHas('status', self::YA_LO_TENIA);
        $this->get(route('facturacion.contingencia.pendientes'))->assertOk()->assertSee(self::YA_LO_TENIA)
            ->assertSee('Consultar resultado');

        // La tarea pregunta por cada documento. Uno procesado con sello, otro rechazado y
        // otro que todavía no aparece.
        $this->haciendaContestaPorDocumento([
            $aceptado->codigo_generacion => ['estado' => 'PROCESADO', 'selloRecibido' => 'SELLO-INVENTADO-A',
                'fhProcesamiento' => '13/10/2026 11:05:00', 'descripcionMsg' => 'RECIBIDO'],
            $rechazado->codigo_generacion => ['estado' => 'RECHAZADO', 'descripcionMsg' => 'Rechazo inventado',
                'observaciones' => ['Motivo inventado']],
        ]);
        $this->artisan('dte:contingencia-lotes')->assertSuccessful();

        Http::assertSentCount(3);
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/recepcionlote'));
        $this->assertSame(EstadoDte::Aceptado, $aceptado->refresh()->estado);
        $this->assertSame('SELLO-INVENTADO-A', $aceptado->sello_recepcion);
        Queue::assertPushed(EnviarDteCorreo::class, 1);
        $this->assertSame(EstadoDte::Rechazado, $rechazado->refresh()->estado);
        $this->assertSame(['Motivo inventado'], $rechazado->respuesta_mh['observaciones']);
        $this->assertSame(EstadoDte::Firmado, $todavia->refresh()->estado);
        $this->assertSame($lote->id, $todavia->lote_dte_id);
        $lote->refresh();
        $this->assertSame('recibido', $lote->estado);
        $this->assertSame([1, 1, 1], [$lote->procesados, $lote->rechazados, $lote->consultas]);
        $this->assertSame('informada', $this->contingencia->refresh()->estado);

        // La vuelta siguiente pregunta solo por el que faltaba, y el lote se cierra.
        $this->pasanMinutos(5);
        $this->haciendaContestaPorDocumento([$todavia->codigo_generacion => ['estado' => 'PROCESADO',
            'selloRecibido' => 'SELLO-INVENTADO-C', 'fhProcesamiento' => '13/10/2026 11:10:00']]);
        $this->artisan('dte:contingencia-lotes')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['codigoGeneracion'] === $todavia->codigo_generacion);
        $this->assertSame('SELLO-INVENTADO-C', $todavia->refresh()->sello_recepcion);
        $this->assertSame('procesado', $lote->refresh()->estado);
        $this->assertSame([2, 1], [$lote->procesados, $lote->rechazados]);
        $this->assertSame('regularizada', $this->contingencia->refresh()->estado);
        $this->assertSame(1, LoteDte::count());
    }

    public function test_otro_208_o_una_respuesta_rara_al_lote_sigue_en_duda_y_se_reintenta_con_el_mismo_idenvio(): void
    {
        $dte = $this->documento();
        $lote = $this->loteConLaRespuestaPerdida();
        foreach ([[['descripcionMsg' => 'OTRO MENSAJE INVENTADO'] + self::LOTE_REPETIDO, 208],
            [['codigoMsg' => '001'] + self::LOTE_REPETIDO, 208],
            [self::LOTE_REPETIDO, 500]] as [$cuerpo, $status]) {
            $this->haciendaContestaAlLote($cuerpo, $status);
            $this->assertSame('respuesta_incierta', $this->service()->enviar($this->evento)[0]['resultado']);
            $this->assertSame('pendiente', $lote->refresh()->estado);
            $this->assertSame($lote->id, $dte->refresh()->lote_dte_id);
        }

        $this->simular();
        $this->assertSame('recibido', $this->service()->enviar($this->evento)[0]['resultado']);
        Http::assertSent(fn ($r) => $r['idEnvio'] === $lote->id_envio);
        $this->assertSame(1, LoteDte::count());
    }
}

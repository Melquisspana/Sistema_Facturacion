<?php

namespace Tests\Feature\Dte;

use App\Enums\EstadoDte;
use App\Enums\TipoDte;
use App\Exceptions\Dte\DocumentoInmutableException;
use App\Facades\Ajustes;
use App\Jobs\EnviarDteCorreo;
use App\Models\Cliente;
use App\Models\Contingencia;
use App\Models\Correlativo;
use App\Models\Dte;
use App\Models\Producto;
use App\Models\User;
use App\Services\Alertas\Avisador;
use App\Services\Alertas\Detectores\ContingenciaManualSinTerminar;
use App\Services\Dte\ContingenciaAutomaticaService;
use App\Services\Dte\ContingenciaEventoService;
use App\Services\Dte\ContingenciaService;
use App\Services\Dte\DteBorradorService;
use App\Services\Dte\DteFirmaService;
use App\Services\Dte\DteGeneracionService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\PreparaEmisorDte;
use Tests\TestCase;

class ContingenciaAutomaticaTest extends TestCase
{
    use PreparaEmisorDte, RefreshDatabase;

    private User $usuario;

    private array $emisor;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-13 10:00:00', 'America/El_Salvador'));
        config(['dte.contingencia.enabled' => true, 'dte.storage.disk' => 'local',
            'dte.firma.enabled' => true, 'dte.firma.mock' => false,
            'dte.firma.nit' => '06141234561018', 'dte.firma.cert_password' => 'clave-inventada',
            'dte.transmision.enabled' => true, 'dte.transmision.real_confirmation' => true,
            'dte.transmision.dry_run' => false, 'dte.transmision.sistema_actual_activo' => false,
            'dte.transmision.modo_operacion' => 'principal', 'dte.transmision.ambiente' => 'testing',
            'dte.transmision.token' => 'Bearer INVENTADO', 'dte.transmision.usuario_testing' => 'usuario-inventado',
            'dte.transmision.password_testing' => 'clave-inventada',
            'dte.invalidacion.responsable' => ['nombre' => 'Responsable Inventado', 'tipo_doc' => '13', 'num_doc' => '12345678-9']]);
        Storage::fake('local');
        Queue::fake();
        $this->seedCatalogosDte();
        $this->emisor = $this->crearEmisorDte();
        $this->usuario = User::factory()->create()->assignRole('facturacion');
        $this->actingAs($this->usuario);
        $this->simular();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** $recepcion: código HTTP con que contesta la recepción; null = conexión cortada. */
    private function simular(bool $internet = true, bool $consultaIncierta = false, bool $mh = false, ?int $recepcion = null): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            '*generate_204' => $internet ? Http::response('', 204) : Http::failedConnection(),
            '*firmardocumento*' => function ($request) {
                $b64 = fn ($v) => rtrim(strtr(base64_encode(json_encode($v)), '+/', '-_'), '=');

                return Http::response(['status' => 'OK', 'body' => $b64(['alg' => 'RS512']).'.'.$b64($request['dteJson']).'.firma-inventada']);
            },
            '*recepciondte*' => $recepcion ? Http::response(['estado' => 'RECHAZADO', 'descripcionMsg' => 'Solicitud inventada'], $recepcion) : Http::failedConnection(),
            '*consultadte*' => $consultaIncierta ? Http::failedConnection() : Http::response([], 404),
            '*seguridad/auth' => $mh ? Http::response(['status' => 'OK', 'body' => ['token' => 'TOKEN-INVENTADO-NUEVO']]) : Http::failedConnection(),
            '*fesv/contingencia' => Http::response(['estado' => 'RECIBIDO', 'selloRecibido' => 'SELLO-INVENTADO', 'fechaHora' => '13/10/2026 22:00:00']),
        ]);
    }

    private function documento(bool $firmar = true): Dte
    {
        Correlativo::firstOrCreate(['tipo_dte' => '01', 'establecimiento_id' => $this->emisor['estab']->id,
            'punto_venta_id' => $this->emisor['pv']->id, 'ambiente' => '00'], ['ultimo_numero' => 0, 'activo' => true]);
        $borradores = app(DteBorradorService::class);
        $dte = $borradores->crearBorrador(['tipo_dte' => TipoDte::Factura,
            'cliente_id' => Cliente::factory()->contribuyente()->create(['correo' => 'cliente@example.test'])->id,
            'establecimiento_id' => $this->emisor['estab']->id, 'punto_venta_id' => $this->emisor['pv']->id]);
        $borradores->agregarLineaDesdeProducto($dte, Producto::factory()->create(['precio_unitario' => 10]), cantidad: 1);
        app(DteGeneracionService::class)->generar($dte->refresh());
        if ($firmar) {
            app(DteFirmaService::class)->firmar($dte);
        }

        return $dte->refresh();
    }

    public function test_entrada_inmediata_tipo_1_sin_permiso_y_misma_numeracion(): void
    {
        $dte = $this->documento(false);
        $codigo = $dte->codigo_generacion;
        $numero = $dte->numero_control;
        $original = Storage::get($dte->json_generado_path);
        $this->assertFalse($this->usuario->can('dte.contingencia'));
        $this->post(route('facturacion.firmar-transmitir', $dte))->assertRedirect()->assertSessionHas('status');
        $dte->refresh();
        $this->assertTrue($dte->esTransitorio());
        $this->assertSame($codigo, $dte->codigo_generacion);
        $this->assertSame($numero, $dte->numero_control);
        $this->assertSame(1, $dte->contingencia->tipo);
        $this->assertSame('automatica', $dte->contingencia->origen);
        $this->assertSame($this->usuario->id, $dte->contingencia->activada_por);
        $json = json_decode(Storage::get($dte->json_generado_path), true);
        $previo = json_decode($original, true);
        $previo['identificacion'] = array_replace($previo['identificacion'], ['tipoModelo' => 2, 'tipoOperacion' => 2,
            'tipoContingencia' => 1, 'motivoContin' => $dte->contingencia->motivo]);
        $this->assertSame($previo, $json);
        $payload = explode('.', Storage::get($dte->json_firmado_path))[1];
        $this->assertSame($json, json_decode(base64_decode(strtr($payload, '-_', '+/')), true));
        $this->assertCount(3, Http::recorded(fn ($r) => str_contains($r->url(), 'recepciondte')));
        $this->assertCount(3, Http::recorded(fn ($r) => str_contains($r->url(), 'consultadte')));
        $this->assertCount(2, Http::recorded(fn ($r) => str_contains($r->url(), 'firmardocumento')));
        $this->expectException(DocumentoInmutableException::class);
        $dte->update(['tipo_contingencia' => 3]);
    }

    public function test_sin_internet_tipo_3_desde_comando(): void
    {
        $dte = $this->documento();
        $this->simular(internet: false);
        $this->artisan('dte:transmitir', ['dte' => $dte->id])->assertSuccessful();
        $this->assertTrue($dte->refresh()->esTransitorio());
        $this->assertSame(3, $dte->contingencia->tipo);
    }

    /**
     * Un documento firmado con un JSON de antes de la regla del NRC (con guion) que pasa a
     * contingencia se vuelve a firmar desde ese JSON guardado. El nuevo sale con el NRC solo
     * con números: si no, Hacienda rechazaba el lote con «#/receptor/nrc no cumple el formato».
     */
    public function test_al_pasar_a_contingencia_el_nrc_del_json_guardado_sale_solo_con_numeros(): void
    {
        $dte = $this->documento();
        $json = json_decode(Storage::get($dte->json_generado_path), true);
        $json['emisor']['nrc'] = '765432-1';
        $json['receptor']['nrc'] = '123456-7';
        Storage::put($dte->json_generado_path, json_encode($json));

        $this->simular(internet: false);
        $this->artisan('dte:transmitir', ['dte' => $dte->id])->assertSuccessful();

        $this->assertTrue($dte->refresh()->esTransitorio());
        $nuevo = json_decode(Storage::get($dte->json_generado_path), true);
        $this->assertSame('7654321', $nuevo['emisor']['nrc']);
        $this->assertSame('1234567', $nuevo['receptor']['nrc']);
        $payload = explode('.', Storage::get($dte->json_firmado_path))[1];
        $this->assertSame($nuevo, json_decode(base64_decode(strtr($payload, '-_', '+/')), true));
    }

    public function test_consulta_incierta_no_activa_ni_refirma(): void
    {
        $dte = $this->documento();
        $ruta = $dte->json_firmado_path;
        $this->simular(consultaIncierta: true);
        $this->post(route('facturacion.firmar-transmitir', $dte))->assertSessionHas('error');
        $this->assertDatabaseCount('contingencias', 0);
        $this->assertSame($ruta, $dte->refresh()->json_firmado_path);
        Http::assertSentCount(1); // Consulta previa del documento ya firmado.
    }

    public function test_interruptor_apagado_no_activa_y_no_hace_sonda(): void
    {
        config(['dte.contingencia.enabled' => false]);
        $dte = $this->documento();
        $this->simular();
        $this->artisan('dte:transmitir', ['dte' => $dte->id])->assertFailed();
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        $this->assertDatabaseCount('contingencias', 0);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'generate_204') || str_contains($r->url(), '/auth'));
    }

    public function test_se_suma_a_activa_existente_sin_sonda(): void
    {
        $dte = $this->documento();
        $activa = app(ContingenciaService::class)->activar(4, 'Corte inventado', 'manual', null);
        $this->simular();
        $this->artisan('dte:transmitir', ['dte' => $dte->id])->assertSuccessful();
        $this->assertSame($activa->id, $dte->refresh()->contingencia_id);
        $this->assertDatabaseCount('contingencias', 1);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'generate_204'));
    }

    /** El MH rechaza un documento emitido antes del inicio de la contingencia (apitest, 19/10/2026). */
    public function test_el_inicio_retrocede_hasta_la_emision_del_documento_que_la_dispara(): void
    {
        $dte = $this->documento(); // emitido a las 10:00:00
        Carbon::setTestNow(Carbon::parse('2026-10-13 10:00:45', 'America/El_Salvador'));
        $this->artisan('dte:transmitir', ['dte' => $dte->id])->assertSuccessful();

        $json = json_decode(Storage::get($dte->refresh()->json_generado_path), true);
        $emision = Carbon::parse($json['identificacion']['fecEmi'].' '.$json['identificacion']['horEmi'], 'America/El_Salvador');
        $this->assertSame('2026-10-13 10:00:00', $dte->contingencia->inicio->format('Y-m-d H:i:s'));
        $this->assertTrue($emision->gte($dte->contingencia->inicio));
    }

    public function test_al_sumarse_a_una_activa_posterior_el_inicio_tambien_retrocede(): void
    {
        $dte = $this->documento(); // emitido a las 10:00:00
        Carbon::setTestNow(Carbon::parse('2026-10-13 10:05:00', 'America/El_Salvador'));
        $activa = app(ContingenciaService::class)->activar(1, 'Corte inventado', 'manual', null);
        $this->artisan('dte:transmitir', ['dte' => $dte->id])->assertSuccessful();

        $this->assertSame($activa->id, $dte->refresh()->contingencia_id);
        $this->assertSame('2026-10-13 10:00:00', $activa->refresh()->inicio->format('Y-m-d H:i:s'));
    }

    public function test_documento_emitido_hace_mas_del_tope_no_activa_ni_convierte(): void
    {
        $dte = $this->documento(); // emitido a las 10:00:00; tope por defecto, 10 minutos
        $firma = $dte->json_firmado_path;
        Carbon::setTestNow(Carbon::parse('2026-10-13 10:30:00', 'America/El_Salvador'));
        $this->artisan('dte:transmitir', ['dte' => $dte->id]);

        $this->assertDatabaseCount('contingencias', 0);
        $this->assertNull($dte->refresh()->contingencia_id);
        $this->assertSame($firma, $dte->json_firmado_path);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'generate_204'));
    }

    /**
     * Simulacro del 17/11 (F10): pasado el tope, la pantalla y la consola decían «NO se
     * activó ningún evento de contingencia (fase pendiente)», aunque la contingencia existe.
     * La causa de verdad es el tope de minutos desde la emisión, y eso es lo que se dice.
     */
    public function test_documento_fuera_del_tope_dice_por_que_no_paso_a_contingencia(): void
    {
        $dte = $this->documento(); // emitido a las 10:00:00; tope por defecto, 10 minutos
        Carbon::setTestNow(Carbon::parse('2026-10-13 10:30:00', 'America/El_Salvador'));

        $this->post(route('facturacion.firmar-transmitir', $dte))->assertRedirect()
            ->assertSessionHas('error', 'No se completó la transmisión: Hacienda no respondió. No pasó a contingencia porque '
                .'se emitió hace más de 10 minutos. El documento queda firmado; podés reintentar.');

        $this->simular();
        $this->artisan('dte:transmitir', ['dte' => $dte->id])
            ->expectsOutputToContain('No pasó a contingencia porque se emitió hace más de 10 minutos.')
            ->doesntExpectOutputToContain('fase')
            ->assertFailed();
        $this->assertNull($dte->refresh()->contingencia_id);
    }

    public function test_documento_viejo_no_se_suma_a_una_contingencia_activa(): void
    {
        $dte = $this->documento(); // emitido a las 10:00:00
        Carbon::setTestNow(Carbon::parse('2026-10-13 10:30:00', 'America/El_Salvador'));
        $activa = app(ContingenciaService::class)->activar(1, 'Corte inventado', 'manual', null);
        $this->artisan('dte:transmitir', ['dte' => $dte->id]);

        $this->assertNull($dte->refresh()->contingencia_id);
        $this->assertSame('2026-10-13 10:30:00', $activa->refresh()->inicio->format('Y-m-d H:i:s'));
    }

    public function test_dentro_del_tope_se_convierte_y_el_inicio_retrocede(): void
    {
        $dte = $this->documento(); // emitido a las 10:00:00
        Carbon::setTestNow(Carbon::parse('2026-10-13 10:09:59', 'America/El_Salvador'));
        $this->artisan('dte:transmitir', ['dte' => $dte->id])->assertSuccessful();

        $this->assertTrue($dte->refresh()->esTransitorio());
        $this->assertSame('2026-10-13 10:00:00', $dte->contingencia->inicio->format('Y-m-d H:i:s'));
    }

    // ─────────── Dos cortes seguidos (simulacro, F15) ───────────
    // El inicio retrocede hasta la emisión del documento, pero nunca hasta el fin de la
    // contingencia anterior ni antes: los dos períodos que se informan a Hacienda no se
    // enciman. El documento emitido hasta ese fin queda para revisión manual.

    private function aLas(string $hora): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-13 '.$hora, 'America/El_Salvador'));
    }

    /** Primer corte: empieza a las 10:00:20 (emisión del que lo dispara) y la reconexión lo cierra a las 10:05:00. */
    private function primerCorteCerradoALas1005(): Contingencia
    {
        $this->aLas('10:00:20');
        $dte = $this->documento();
        $this->aLas('10:00:45');
        $this->artisan('dte:transmitir', ['dte' => $dte->id])->assertSuccessful();
        $this->aLas('10:05:00');
        $this->simular(mh: true, recepcion: 400);
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        $primera = $dte->refresh()->contingencia;
        $this->assertSame('cerrada', $primera->estado);
        $this->assertSame('10:00:20', $primera->inicio->format('H:i:s'));
        $this->assertSame('10:05:00', $primera->cese->format('H:i:s'));
        $this->simular(); // Hacienda se vuelve a caer.

        return $primera;
    }

    public function test_dos_cortes_seguidos_el_documento_del_primer_corte_no_abre_otra_encimada(): void
    {
        $tardio = $this->documento(); // emitido a las 10:00:00, antes del primer corte
        $firma = $tardio->json_firmado_path;
        $this->primerCorteCerradoALas1005();

        $this->aLas('10:06:00');
        $this->post(route('facturacion.firmar-transmitir', $tardio))->assertRedirect()
            ->assertSessionHas('error', 'No se completó la transmisión: Hacienda no respondió. No pasó a contingencia porque '
                .'la contingencia anterior terminó a las 10:05:00 y este documento se emitió antes o en ese mismo segundo. '
                .'El documento queda firmado; podés reintentar.');

        $this->assertDatabaseCount('contingencias', 1);
        $this->assertNull($tardio->refresh()->contingencia_id);
        $this->assertSame($firma, $tardio->json_firmado_path);
        $this->assertSame(EstadoDte::Firmado, $tardio->estado);
        $this->assertDatabaseHas('activity_log', ['subject_id' => $tardio->id,
            'description' => 'Reintentos agotados con un documento emitido antes del fin de la contingencia anterior: revisión manual, sin contingencia automática']);
    }

    public function test_dos_cortes_seguidos_el_segundo_empieza_despues_del_primero(): void
    {
        $tardio = $this->documento(); // emitido a las 10:00:00, antes del primer corte
        $primera = $this->primerCorteCerradoALas1005();
        $this->aLas('10:05:30');
        $nuevo = $this->documento();
        $this->aLas('10:06:00');
        $this->artisan('dte:transmitir', ['dte' => $nuevo->id])->assertSuccessful();
        $segunda = $nuevo->refresh()->contingencia;
        // Lo de siempre: retrocede hasta la emisión del que la dispara, que es posterior al primer corte.
        $this->assertSame('10:05:30', $segunda->inicio->format('H:i:s'));

        // El documento del primer corte ya no la lleva atrás al sumarse.
        $this->aLas('10:06:30');
        $this->artisan('dte:transmitir', ['dte' => $tardio->id]);

        $this->assertTrue($segunda->refresh()->inicio->gt($primera->refresh()->cese),
            'La segunda empieza a las '.$segunda->inicio->format('H:i:s').', antes del fin de la primera.');
        $this->assertSame('10:05:30', $segunda->inicio->format('H:i:s'));
        $this->assertNull($tardio->refresh()->contingencia_id);
    }

    /**
     * El documento emitido hasta el fin de la anterior ya no puede pasar a contingencia: va
     * a la bandeja de revisión manual enseguida, sin esperar a cumplir el tope de minutos.
     */
    public function test_dos_cortes_seguidos_el_detenido_aparece_enseguida_para_revision_manual(): void
    {
        $tardio = $this->documento(); // emitido a las 10:00:00, antes del primer corte
        $this->primerCorteCerradoALas1005();
        $justo = $this->documento(); // emitido a las 10:05:00, en el mismo segundo del fin
        $this->aLas('10:05:30');
        $nuevo = $this->documento(); // emitido después del fin: todavía puede pasar a contingencia
        $this->aLas('10:06:00');
        $this->artisan('dte:transmitir', ['dte' => $tardio->id]);
        $this->assertNull($tardio->refresh()->contingencia_id);

        $this->assertEqualsCanonicalizing([$tardio->id, $justo->id],
            app(ContingenciaService::class)->documentosParaRevision()->pluck('id')->all());
        $this->actingAs(User::factory()->create()->assignRole('administrador'));
        $this->view('components.aviso-contingencia')->assertSee('Hay 2 documentos firmados sin enviar a Hacienda: revisalos');
        $this->get(route('facturacion.contingencia.pendientes'))->assertOk()
            ->assertSee($tardio->numero_control)->assertSee($justo->numero_control)->assertDontSee($nuevo->numero_control);
    }

    public function test_dos_cortes_seguidos_el_emitido_a_la_misma_hora_del_fin_tampoco_entra(): void
    {
        $this->primerCorteCerradoALas1005();
        $justo = $this->documento(); // emitido a las 10:05:00, en el mismo segundo del fin
        $this->aLas('10:06:00');
        // Con segundos y sin decir solo «antes»: con «a las 10:05» el motivo no se entendía.
        $this->artisan('dte:transmitir', ['dte' => $justo->id])
            ->expectsOutputToContain('No pasó a contingencia porque la contingencia anterior terminó a las 10:05:00 '
                .'y este documento se emitió antes o en ese mismo segundo.');

        $this->assertDatabaseCount('contingencias', 1);
        $this->assertNull($justo->refresh()->contingencia_id);
    }

    public function test_dos_cortes_seguidos_los_avisos_a_hacienda_no_se_enciman(): void
    {
        $tardio = $this->documento(); // emitido a las 10:00:00, antes del primer corte
        $primera = $this->primerCorteCerradoALas1005();
        $this->aLas('10:05:30');
        $nuevo = $this->documento();
        $this->aLas('10:06:00');
        $this->artisan('dte:transmitir', ['dte' => $nuevo->id])->assertSuccessful();
        $this->aLas('10:06:30');
        $this->artisan('dte:transmitir', ['dte' => $tardio->id]);
        $this->aLas('10:10:00');
        $this->simular(mh: true, recepcion: 400);
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        $segunda = $nuevo->refresh()->contingencia;
        $this->assertSame('cerrada', $segunda->estado);

        $this->simular();
        app(ContingenciaEventoService::class)->enviar($primera->refresh());
        app(ContingenciaEventoService::class)->enviar($segunda->refresh());

        // Lo que de verdad salió a Hacienda: el JSON firmado de cada aviso.
        $motivos = collect(Http::recorded(fn ($r) => str_contains($r->url(), 'fesv/contingencia')))
            ->map(fn ($par) => json_decode(base64_decode(strtr(explode('.', $par[0]['documento'])[1], '-_', '+/')), true)['motivo'])
            ->values();
        $this->assertCount(2, $motivos);
        $finPrimera = Carbon::parse($motivos[0]['fFin'].' '.$motivos[0]['hFin'], 'America/El_Salvador');
        $inicioSegunda = Carbon::parse($motivos[1]['fInicio'].' '.$motivos[1]['hInicio'], 'America/El_Salvador');
        $this->assertSame('10:05:00', $motivos[0]['hFin']);
        $this->assertSame('10:05:30', $motivos[1]['hInicio']);
        $this->assertTrue($inicioSegunda->gt($finPrimera));
    }

    /** Segundo corte: empieza a las 10:05:30 (emisión del que lo dispara); a las 10:06:00 sigue activo. */
    private function segundoCorteDesdeLas100530(): Contingencia
    {
        $this->aLas('10:05:30');
        $nuevo = $this->documento();
        $this->aLas('10:06:00');
        $this->artisan('dte:transmitir', ['dte' => $nuevo->id])->assertSuccessful();
        $segunda = $nuevo->refresh()->contingencia;
        $this->assertSame('activa', $segunda->estado);
        $this->assertSame('10:05:30', $segunda->inicio->format('H:i:s'));

        return $segunda;
    }

    private function reconexionALas1010(): void
    {
        $this->aLas('10:10:00');
        $this->simular(mh: true, recepcion: 400);
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        $this->simular();
    }

    /**
     * Corregir el cese tampoco encima los períodos (el aviso de la primera todavía no salió):
     * el cese de la primera queda antes de que empiece la segunda, activa o terminada.
     */
    public function test_dos_cortes_seguidos_corregir_el_cese_de_la_primera_no_la_encima_con_la_segunda(): void
    {
        $primera = $this->primerCorteCerradoALas1005(); // 10:00:20 a 10:05:00
        $segunda = $this->segundoCorteDesdeLas100530();
        $this->actingAs(User::factory()->create()->assignRole('administrador'));
        $url = route('facturacion.contingencia.actualizar', $primera);
        $encimada = 'Con ese cese se encimaría con la contingencia que empezó el 13/10/2026 a las 10:05:30, '
            .'y Hacienda podría rechazar el aviso. El cese tiene que quedar antes de esa hora.';

        $this->patch($url, ['cese' => '2026-10-13T10:05:45'])->assertSessionHasErrors(['cese' => $encimada]);

        $this->reconexionALas1010();
        $this->assertSame('cerrada', $segunda->refresh()->estado);
        $this->patch($url, ['cese' => '2026-10-13T10:07:00'])->assertSessionHasErrors(['cese' => $encimada]);
        $this->patch($url, ['cese' => '2026-10-13T10:05:30'])->assertSessionHasErrors(['cese' => $encimada]); // el mismo segundo
        $this->assertSame('10:05:00', $primera->refresh()->cese->format('H:i:s'));

        $this->patch($url, ['cese' => '2026-10-13T10:05:29'])->assertSessionHasNoErrors();
        $this->assertSame('10:05:29', $primera->refresh()->cese->format('H:i:s'));
    }

    /**
     * El aviso vuelve a mirar antes de armarse: si dos períodos quedaron encimados por un
     * camino sin control (datos de antes de este arreglo, dos pedidos a la vez), no se arma
     * ninguno de los dos avisos ni sale nada a Hacienda.
     */
    public function test_dos_cortes_seguidos_un_aviso_encimado_no_se_arma_ni_sale(): void
    {
        $primera = $this->primerCorteCerradoALas1005();
        $segunda = $this->segundoCorteDesdeLas100530();
        $this->reconexionALas1010();
        Contingencia::whereKey($primera->id)->update(['cese' => '2026-10-13 10:07:00']);

        foreach ([$primera, $segunda] as $contingencia) {
            try {
                app(ContingenciaEventoService::class)->enviar($contingencia->refresh());
                $this->fail('Salió un aviso encimado con otra contingencia.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('No se armó el aviso: su período se encima con el de otra contingencia', $e->getMessage());
            }
        }

        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'fesv/contingencia'));
        $this->assertSame(0, $primera->eventos()->count() + $segunda->eventos()->count());
    }

    public function test_dos_cortes_seguidos_con_la_contingencia_bloqueada_se_vuelve_a_mirar_el_fin_anterior(): void
    {
        $dte = $this->documento(); // emitido a las 10:00:00
        $this->aLas('10:01:00');
        $this->partialMock(ContingenciaService::class, function ($mock) {
            $mock->shouldReceive('activar')->once()->andReturnUsing(function () {
                // Entre la primera mirada y el bloqueo, otra terminada pasó a tener un fin posterior.
                $anterior = Contingencia::create(['tipo' => 1, 'motivo' => 'Anterior inventada', 'origen' => 'automatica',
                    'estado' => 'cerrada', 'inicio' => now()->subMinutes(30), 'cese' => now()->subSeconds(30)]);
                $this->documentoDe($anterior);

                return Contingencia::create(['tipo' => 1, 'motivo' => 'MH inventado', 'origen' => 'automatica',
                    'estado' => 'activa', 'activa_unica' => 1, 'inicio' => now()]);
            });
        });
        $this->artisan('dte:transmitir', ['dte' => $dte->id])->assertFailed();

        $this->assertSame('10:01:00', Contingencia::where('estado', 'activa')->first()->inicio->format('H:i:s'));
        $this->assertNull($dte->refresh()->contingencia_id);
    }

    /** Un documento de la contingencia, que así tiene un aviso pendiente para Hacienda. */
    private function documentoDe(Contingencia $contingencia): Dte
    {
        return Dte::create(['tipo_dte' => '01', 'ambiente' => '00', 'estado' => 'firmado',
            'fecha_emision' => $contingencia->inicio->toDateString(), 'hora_emision' => $contingencia->inicio->format('H:i:s'),
            'establecimiento_id' => $this->emisor['estab']->id, 'punto_venta_id' => $this->emisor['pv']->id,
            'contingencia_id' => $contingencia->id]);
    }

    /**
     * Una contingencia que terminó sin documentos nunca se avisa a Hacienda (preparar() no
     * arma nada): no hay período con el cual encimarse. Por ejemplo, una manual activada
     * por error y terminada enseguida no deja al documento siguiente sin contingencia.
     */
    public function test_dos_cortes_seguidos_una_anterior_sin_documentos_no_detiene_al_siguiente(): void
    {
        $this->aLas('09:59:50');
        $dte = $this->documento();
        $this->aLas('10:00:00');
        $vacia = app(ContingenciaService::class)->activar(1, 'Activada por error', 'manual', null);
        $this->aLas('10:01:00');
        app(ContingenciaService::class)->terminar($this->usuario);
        $this->assertSame(0, $vacia->dtes()->count());

        $this->aLas('10:02:00');
        $this->artisan('dte:transmitir', ['dte' => $dte->id])->assertSuccessful();

        $this->assertTrue($dte->refresh()->esTransitorio());
        $this->assertNotSame($vacia->id, $dte->contingencia_id);
        $this->assertSame('09:59:50', $dte->contingencia->inicio->format('H:i:s'));
    }

    public function test_conversion_rechaza_resultado_sin_confirmacion(): void
    {
        $dte = $this->documento();
        $this->assertFalse(app(ContingenciaAutomaticaService::class)->convertirTrasReintentos($dte,
            ['resultado' => 'reintentos_agotados', 'contingencia_requerida' => true]));
        $this->assertDatabaseCount('contingencias', 0);
    }

    public function test_reconexion_real_sin_cache_cese_unico_y_manuales_intactas(): void
    {
        $activa = app(ContingenciaService::class)->activar(1, 'MH inventado', 'automatica', null);
        Cache::put('dte.transmision.token.test', 'Bearer CACHE-INVENTADO', 3600);
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        $this->assertNull($activa->refresh()->cese);
        Carbon::setTestNow(now()->addMinutes(15));
        $this->simular(mh: true, recepcion: 400);
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        $this->assertSame('10:15:00', $activa->refresh()->cese->format('H:i:s'));
        $cese = $activa->cese->toDateTimeString();
        Carbon::setTestNow(now()->addMinutes(15));
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        $this->assertSame($cese, $activa->refresh()->cese->toDateTimeString());
        // Login y recepción, una sola vez.
        Http::assertSentCount(2);
        $manual = app(ContingenciaService::class)->activar(2, 'Sistema inventado', 'manual', null);
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        // A la manual también se le prueba la conexión (para avisar), pero no se cierra.
        $this->assertNull($manual->refresh()->cese);
        $this->assertSame('activa', $manual->estado);
        Http::assertSentCount(4);
    }

    public function test_reconexion_no_declara_el_cese_con_el_login_arriba_y_la_recepcion_caida(): void
    {
        // Simulacro del 17/11 (F3): el login contestaba y la recepción seguía cortada.
        $activa = app(ContingenciaService::class)->activar(1, 'MH inventado', 'automatica', null);
        Carbon::setTestNow(now()->addMinutes(15));
        $this->simular(mh: true);
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        $this->assertNull($activa->refresh()->cese, 'Con la recepción cortada no hay cese.');
        $this->assertSame('activa', $activa->estado);

        // Un error del servidor de recepción tampoco demuestra que esté arriba.
        $this->simular(mh: true, recepcion: 503);
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        $this->assertNull($activa->refresh()->cese, 'Un 5xx de la recepción no es reconexión.');

        // Cualquier otra respuesta de la recepción sí (a un pedido sin documento contesta 400).
        Carbon::setTestNow(now()->addMinutes(15));
        $this->simular(mh: true, recepcion: 400);
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        $this->assertSame('10:30:00', $activa->refresh()->cese?->format('H:i:s'));
        $this->assertSame('cerrada', $activa->estado);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'recepciondte'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'recepciondte') && isset($request['documento']));
    }

    public function test_manual_no_se_cierra_sola_pero_avisa_cuando_hacienda_ya_responde(): void
    {
        // Simulacro del 17/11 (F9): con Hacienda de vuelta la manual seguía activa sin aviso.
        $manual = app(ContingenciaService::class)->activar(3, 'Internet inventado', 'manual', null);
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        $this->assertStringNotContainsString('Hacienda ya responde', (string) $this->view('components.aviso-contingencia'));

        Carbon::setTestNow(now()->addMinutes(15));
        $this->simular(mh: true, recepcion: 400);
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        Carbon::setTestNow(now()->addMinutes(15));
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();

        $manual->refresh();
        $this->assertSame('activa', $manual->estado, 'Una manual no se cierra sola: pudo activarse por otro motivo.');
        $this->assertNull($manual->cese);
        // Con la fecha: la marca puede seguir de un día para otro.
        $this->assertStringContainsString('Hacienda ya responde desde las 10:15 del 13/10/2026.', (string) $this->view('components.aviso-contingencia'));
        $this->assertSame(1, DB::table('activity_log')->where('description', 'Reconexión: Hacienda ya responde y la contingencia manual sigue activa')->count(),
            'Se audita una vez, no en cada vuelta.');
        $detector = collect(app(Avisador::class)->detectores())->first(fn ($d) => $d instanceof ContingenciaManualSinTerminar);
        $this->assertNotNull($detector, 'El aviso por correo está registrado.');
        $hallazgo = $detector->revisar();
        $this->assertNotNull($hallazgo);
        $this->assertSame('10:15', $hallazgo->desde?->format('H:i'), 'Desde la primera vez que respondió.');

        // Si Hacienda se vuelve a caer, el aviso se va.
        $this->simular();
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        $this->assertStringNotContainsString('Hacienda ya responde', (string) $this->view('components.aviso-contingencia'));
        $this->assertNull($detector->revisar());
        $this->assertSame('activa', $manual->refresh()->estado);
    }

    /** Simulacro del 17/11 (F13): Melqui bajó el envío automático de 12 a 2 horas (26/11). */
    public function test_evento_automatico_desde_2_horas_y_una_sola_vez(): void
    {
        $this->assertSame(2, config('dte.contingencia.envio_automatico_horas'));
        $activa = app(ContingenciaService::class)->activar(3, 'Internet inventado', 'automatica', null);
        $this->documento();
        app(ContingenciaService::class)->terminar(null);
        $cese = $activa->refresh()->cese->copy();
        Carbon::setTestNow($cese->copy()->addHour()->addMinutes(59));
        $this->simular();
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        Http::assertNothingSent();
        Carbon::setTestNow($cese->copy()->addHours(2));
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        $this->assertSame('informada', $activa->refresh()->estado);
        $this->assertDatabaseCount('contingencia_eventos', 1);
        $this->assertDatabaseHas('activity_log', ['description' => 'Envío automático del evento tras 2 horas del cese']);
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        Http::assertSentCount(3);
    }

    /** Un error de configuración (0 o negativo) no lo manda al instante: el mínimo es 1 hora. */
    public function test_evento_automatico_nunca_antes_de_1_hora(): void
    {
        config(['dte.contingencia.envio_automatico_horas' => 0]);
        $activa = app(ContingenciaService::class)->activar(3, 'Internet inventado', 'automatica', null);
        $this->documento();
        app(ContingenciaService::class)->terminar(null);
        $cese = $activa->refresh()->cese->copy();
        Carbon::setTestNow($cese->copy()->addMinutes(59));
        $this->simular();
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame('cerrada', $activa->refresh()->estado);
        Carbon::setTestNow($cese->copy()->addHour());
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        $this->assertSame('informada', $activa->refresh()->estado);
        $this->assertDatabaseHas('activity_log', ['description' => 'Envío automático del evento tras 1 hora del cese']);
    }

    /** A las 2 horas sigue igual lo demás: una parte rechazada o en duda espera a una persona. */
    public function test_a_las_2_horas_no_sale_con_una_parte_rechazada_o_en_duda(): void
    {
        foreach (['rechazado', 'incierto'] as $i => $estado) {
            $contingencia = app(ContingenciaService::class)->activar(3, 'Internet inventado', 'automatica', null);
            $this->documento();
            app(ContingenciaService::class)->terminar(null);
            $contingencia->eventos()->create(['parte' => 1, 'codigo_generacion' => '00000000-0000-4000-8000-00000000000'.($i + 1),
                'estado' => $estado, 'fecha_transmision' => now()]);
            Carbon::setTestNow($contingencia->refresh()->cese->copy()->addHours(2));
            $this->simular();
            $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
            Http::assertNothingSent();
            $this->assertSame('cerrada', $contingencia->refresh()->estado, $estado);
            $this->assertSame(1, $contingencia->eventos()->count(), $estado);
            Carbon::setTestNow(now()->addMinutes(5));
        }
        $this->assertDatabaseMissing('activity_log', ['description' => 'Envío automático del evento tras 2 horas del cese']);
    }

    public function test_a_las_2_horas_la_manual_no_se_cierra_sola(): void
    {
        $manual = app(ContingenciaService::class)->activar(3, 'Internet inventado', 'manual', null);
        Carbon::setTestNow(now()->addHours(2));
        $this->simular(mh: true, recepcion: 400);
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        $this->assertSame('activa', $manual->refresh()->estado);
        $this->assertNull($manual->cese);
        $this->assertDatabaseCount('contingencia_eventos', 0);
    }

    /**
     * Simulacro del 17/11 (F12): «Volvió la conexión: enviá el aviso» seguía a la vista
     * después de enviado y recibido el aviso. Se ve solo mientras se puede enviar, igual
     * que el botón «Enviar aviso de contingencia».
     */
    public function test_la_franja_de_enviar_el_aviso_se_va_cuando_el_aviso_ya_se_envio(): void
    {
        $activa = app(ContingenciaService::class)->activar(3, 'Internet inventado', 'automatica', null);
        $this->documento();
        app(ContingenciaService::class)->terminar(null);
        $franja = fn () => (string) $this->view('components.plazos-contingencia', ['contingencia' => $activa->refresh()]);
        $this->assertStringContainsString('Volvió la conexión: enviá el aviso a Hacienda.', $franja());

        app(ContingenciaEventoService::class)->enviar($activa->refresh());

        $this->assertSame('informada', $activa->refresh()->estado);
        $this->assertStringNotContainsString('Volvió la conexión', $franja());
    }

    /**
     * Simulacro del 26/11 (F16): «Volvió la conexión» salía también cuando una persona
     * terminó la automática con el botón y Hacienda seguía caída. Lo dice solo si la
     * cerró la reconexión; si la terminó una persona, un texto que no promete conexión.
     */
    public function test_la_franja_dice_que_volvio_la_conexion_solo_si_la_cerro_la_reconexion(): void
    {
        $franja = fn (Contingencia $c) => (string) $this->view('components.plazos-contingencia', ['contingencia' => $c->refresh()]);

        $aMano = app(ContingenciaService::class)->activar(1, 'MH inventado', 'automatica', null);
        app(ContingenciaService::class)->terminar($this->usuario);
        $this->assertStringContainsString('Contingencia terminada: enviá el aviso a Hacienda cuando haya conexión.', $franja($aMano));
        $this->assertStringNotContainsString('Volvió la conexión', $franja($aMano));

        $sola = app(ContingenciaService::class)->activar(1, 'MH inventado', 'automatica', null);
        Carbon::setTestNow(now()->addMinutes(15));
        $this->simular(mh: true, recepcion: 400);
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        $this->assertSame('cerrada', $sola->refresh()->estado);
        $this->assertStringContainsString('Volvió la conexión: enviá el aviso a Hacienda.', $franja($sola));
        $this->assertStringNotContainsString('Contingencia terminada', $franja($sola));
    }

    public function test_correccion_cese_limites_y_bloqueo_tipo_firmado(): void
    {
        $activa = app(ContingenciaService::class)->activar(3, 'Internet inventado', 'manual', null);
        $this->documento();
        Carbon::setTestNow(now()->addMinutes(15));
        app(ContingenciaService::class)->terminar(null);
        $this->actingAs(User::factory()->create()->assignRole('administrador'));
        $url = route('facturacion.contingencia.actualizar', $activa);
        $this->patch($url, ['cese' => '2026-10-13T09:59:59'])->assertSessionHasErrors('cese');
        $this->patch($url, ['cese' => '2026-10-13T10:15:01'])->assertSessionHasErrors('cese');
        $this->patch($url, ['cese' => '2026-10-13T10:00:00'])->assertSessionHasNoErrors();
        $this->patch($url, ['tipo' => 1])->assertSessionHasErrors('contingencia');
        app(ContingenciaEventoService::class)->enviar($activa->refresh());
        $this->patch($url, ['cese' => '2026-10-13T10:10:00'])->assertSessionHasErrors('contingencia');
    }

    public function test_correccion_sin_firmas_y_permiso(): void
    {
        $activa = app(ContingenciaService::class)->activar(3, 'Internet inventado', 'manual', null);
        $url = route('facturacion.contingencia.actualizar', $activa);
        $this->patch($url, ['tipo' => 1])->assertForbidden();
        $this->actingAs(User::factory()->create()->assignRole('administrador'));
        $this->patch($url, ['tipo' => 5, 'motivo' => ''])->assertSessionHasErrors('motivo');
        $this->patch($url, ['tipo' => 5, 'motivo' => 'Motivo corregido inventado'])->assertSessionHasNoErrors();
        $this->assertSame(5, $activa->refresh()->tipo);
    }

    public function test_avisos_bordes_24_72_horas_y_tres_dias(): void
    {
        $activa = app(ContingenciaService::class)->activar(3, 'Internet inventado', 'manual', null);
        // Con un documento que informar: sin documentos no hay aviso ni plazo (14/12/2026).
        $this->documentoDe($activa);
        Carbon::setTestNow(now()->addDays(3)->subSecond());
        $this->assertFalse(app(ContingenciaEventoService::class)->requiereInformeTecnico($activa));
        Carbon::setTestNow(now()->addSecond());
        $this->assertTrue(app(ContingenciaEventoService::class)->requiereInformeTecnico($activa));
        app(ContingenciaService::class)->terminar(null);
        $activa->refresh();
        Carbon::setTestNow($activa->cese->copy()->addHours(24));
        $this->assertStringNotContainsString('Vencido:', (string) $this->view('components.plazos-contingencia', ['contingencia' => $activa]));
        Carbon::setTestNow(now()->addSecond());
        $this->assertStringContainsString('Vencido:', (string) $this->view('components.plazos-contingencia', ['contingencia' => $activa]));
        $evento = $activa->eventos()->create(['parte' => 1, 'codigo_generacion' => '00000000-0000-4000-8000-000000000001',
            'estado' => 'recibido', 'fecha_transmision' => now(), 'sello_recibido' => 'SELLO-INVENTADO']);
        Dte::create(['tipo_dte' => '01', 'ambiente' => '00', 'estado' => 'firmado', 'fecha_emision' => now()->toDateString(),
            'establecimiento_id' => $this->emisor['estab']->id, 'punto_venta_id' => $this->emisor['pv']->id,
            'hora_emision' => '10:00:00', 'contingencia_id' => $activa->id, 'contingencia_evento_id' => $evento->id]);
        Carbon::setTestNow($evento->fecha_transmision->copy()->addHours(72));
        $this->assertStringNotContainsString('Vencido:', (string) $this->view('components.plazos-contingencia', ['contingencia' => $activa]));
        Carbon::setTestNow(now()->addSecond());
        $render = (string) $this->view('components.plazos-contingencia', ['contingencia' => $activa]);
        $this->assertStringContainsString('72 h (lote)', $render);
        $this->assertStringContainsString('Vencido:', $render);
    }

    public function test_avisos_por_vencer_6_horas_antes_del_evento_y_del_lote(): void
    {
        // Simulacro del 17/11 (F7): antes de vencer no avisaba nada en pantalla.
        $activa = app(ContingenciaService::class)->activar(3, 'Internet inventado', 'manual', null);
        // Con un documento que informar: sin documentos no hay aviso ni plazo (14/12/2026).
        $this->documentoDe($activa);
        app(ContingenciaService::class)->terminar(null);
        $activa->refresh();
        $render = fn () => (string) $this->view('components.plazos-contingencia', ['contingencia' => $activa]);
        Carbon::setTestNow($activa->cese->copy()->addHours(18));
        $this->assertStringNotContainsString('Por vencer', $render());
        Carbon::setTestNow(now()->addSecond());
        $this->assertStringContainsString('Por vencer: quedan menos de 6 horas.', $render());
        $this->assertStringNotContainsString('Vencido:', $render());

        $evento = $activa->eventos()->create(['parte' => 1, 'codigo_generacion' => '00000000-0000-4000-8000-000000000001',
            'estado' => 'recibido', 'fecha_transmision' => now(), 'sello_recibido' => 'SELLO-INVENTADO']);
        Dte::create(['tipo_dte' => '01', 'ambiente' => '00', 'estado' => 'firmado', 'fecha_emision' => now()->toDateString(),
            'establecimiento_id' => $this->emisor['estab']->id, 'punto_venta_id' => $this->emisor['pv']->id,
            'hora_emision' => '10:00:00', 'contingencia_id' => $activa->id, 'contingencia_evento_id' => $evento->id]);
        $this->assertStringNotContainsString('Por vencer', $render(), 'El lote tiene 72 h desde el aviso recibido.');
        Carbon::setTestNow($evento->fecha_transmision->copy()->addHours(66)->addSecond());
        $this->assertStringContainsString('Por vencer: quedan menos de 6 horas.', $render());
        $this->assertStringContainsString('72 h (lote)', $render());
    }

    public function test_aviso_sin_tabla_no_falla(): void
    {
        Schema::partialMock()->shouldReceive('hasTable')->with('contingencias')->andReturn(false);
        $this->assertStringNotContainsString('Modo contingencia desde', (string) $this->view('components.aviso-contingencia'));
    }

    public function test_revision_manual_filtra_emision_estado_sello_contingencia_y_ambiente(): void
    {
        config(['dte.contingencia.retroceso_max_minutos' => 10]);
        $crear = fn (array $datos = []) => Dte::create(array_replace([
            'tipo_dte' => '01', 'ambiente' => '00', 'estado' => 'firmado',
            'fecha_emision' => '2026-10-13', 'hora_emision' => '09:30:00',
            'establecimiento_id' => $this->emisor['estab']->id,
            'punto_venta_id' => $this->emisor['pv']->id,
            'numero_control' => 'REVISION-'.fake()->unique()->numerify('########'),
            'total_pagar' => 12.50,
        ], $datos));
        $viejo = $crear();
        $excluidos = collect([
            $crear(['hora_emision' => '09:55:00']),
            $crear(['hora_emision' => '09:50:00']), // En el tope aún puede convertirse.
            $crear(['estado' => 'aceptado', 'sello_recepcion' => 'SELLO-INVENTADO']),
            $crear(['sello_recepcion' => 'SELLO-INVENTADO']),
            $crear(['ambiente' => '01']),
            $crear(['contingencia_id' => app(ContingenciaService::class)->activar(3, null, 'manual', null)->id]),
        ]);
        $this->assertSame([$viejo->id], app(ContingenciaService::class)->documentosParaRevision()->pluck('id')->all());
        $this->actingAs(User::factory()->create()->assignRole('administrador'));
        $respuesta = $this->get(route('facturacion.contingencia.pendientes'))->assertOk()
            ->assertSee('Para revisión manual')->assertSee($viejo->numero_control)
            ->assertSee('13/10/2026 09:30:00')->assertSee('30 minutos')
            ->assertSee(route('facturacion.show', $viejo), false)
            ->assertSee('consultá con la contadora');
        $this->assertSame([$viejo->id], $respuesta->viewData('paraRevision')->pluck('id')->all());
        foreach ($excluidos->whereNull('contingencia_id') as $excluido) {
            $respuesta->assertDontSee($excluido->numero_control);
        }
        $consultas = [];
        DB::listen(function ($consulta) use (&$consultas) {
            if (str_contains(strtolower($consulta->sql), 'count(') && str_contains($consulta->sql, 'dtes')) {
                $consultas[] = $consulta->sql;
            }
        });
        $this->view('components.aviso-contingencia')
            ->assertSee('Hay 1 documentos firmados sin enviar a Hacienda: revisalos');
        $this->assertCount(1, $consultas);
    }

    public function test_revision_manual_aviso_requiere_permiso_interruptor_y_tabla(): void
    {
        $this->documento();
        Carbon::setTestNow(now()->addMinutes(30));
        $this->assertSame(1, app(ContingenciaService::class)->documentosParaRevision()->count());
        $this->view('components.aviso-contingencia')->assertDontSee('firmados sin enviar a Hacienda');
        $this->actingAs(User::factory()->create()->assignRole('administrador'));
        $this->view('components.aviso-contingencia')->assertSee('Hay 1 documentos firmados sin enviar a Hacienda: revisalos');
        config(['dte.contingencia.enabled' => false]);
        $this->assertSame('', trim((string) $this->view('components.aviso-contingencia')));
        config(['dte.contingencia.enabled' => true]);
        Schema::partialMock()->shouldReceive('hasTable')->with('contingencias')->andReturn(false);
        $this->view('components.aviso-contingencia')->assertDontSee('firmados sin enviar a Hacienda');
    }

    public function test_cabecera_corregida_actualiza_json_generado_sin_firma(): void
    {
        $activa = app(ContingenciaService::class)->activar(3, 'Internet inventado', 'manual', null);
        $dte = $this->documento(false);
        $codigo = $dte->codigo_generacion;
        app(ContingenciaService::class)->corregir($activa, ['tipo' => 1, 'motivo' => 'MH inventado'], null);
        $dte->refresh();
        $json = json_decode(Storage::get($dte->json_generado_path), true);
        $this->assertSame(1, $json['identificacion']['tipoContingencia']);
        $this->assertSame('MH inventado', $json['identificacion']['motivoContin']);
        $this->assertSame($codigo, $json['identificacion']['codigoGeneracion']);
        $this->assertSame(EstadoDte::Generado, $dte->estado);
    }

    /**
     * Antes el regularizado no salía solo (había que apretar «Reenviar al cliente»). Desde
     * el 26/11 (simulacro, F8) el completo sale solo al sellarse, y el botón sigue andando.
     */
    public function test_sello_envia_el_completo_y_el_boton_reutiliza_pipeline(): void
    {
        app(ContingenciaService::class)->activar(3, 'Internet inventado', 'manual', null);
        $dte = $this->documento();
        Ajustes::guardarComoSistema('correo.auto_envio', true);
        $dte->update(['estado' => EstadoDte::Aceptado, 'sello_recepcion' => 'SELLO-INVENTADO']);
        Queue::assertPushed(EnviarDteCorreo::class, 1);
        $this->assertDatabaseHas('dte_envios', ['dte_id' => $dte->id, 'destinatario' => 'cliente@example.test',
            'estado' => 'pendiente', 'user_id' => null]);
        $this->actingAs(User::factory()->create()->assignRole('administrador'));
        $this->get(route('facturacion.contingencia.pendientes'))->assertOk()->assertSee('Reenviar al cliente');
        // Con el automático todavía en cola, el botón no lo duplica.
        $this->post(route('facturacion.correo.cliente', $dte))->assertRedirect()
            ->assertSessionHas('status', 'Ya hay un envío pendiente para cliente@example.test; no se duplicó.');
        Queue::assertPushed(EnviarDteCorreo::class, 1);
        // Ya salido, el botón lo vuelve a mandar a mano.
        $dte->envios()->update(['estado' => 'enviado', 'adjuntos' => 'PDF, JSON']);
        $this->post(route('facturacion.correo.cliente', $dte))->assertRedirect()->assertSessionHas('status');
        Queue::assertPushed(EnviarDteCorreo::class, 2);
        $this->assertSame(2, $dte->envios()->count());
    }

    public function test_planificador_cada_15_minutos_con_interruptor_y_solapamiento(): void
    {
        $evento = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command ?? '', 'dte:contingencia-reconexion'));
        $this->assertNotNull($evento);
        $this->assertSame('*/15 * * * *', $evento->expression);
        $this->assertTrue($evento->withoutOverlapping);
        $this->assertTrue($evento->filtersPass($this->app));
        config(['dte.contingencia.enabled' => false]);
        $this->assertFalse($evento->filtersPass($this->app));
    }

    public function test_carrera_de_activacion_usa_la_contingencia_que_quedo_activa(): void
    {
        $dte = $this->documento();
        $this->partialMock(ContingenciaService::class, function ($mock) {
            $mock->shouldReceive('activar')->once()->andReturnUsing(function () {
                // Simula la fila ya confirmada por el otro emisor al perder activa_unica.
                Contingencia::create(['tipo' => 3, 'motivo' => 'Otra conexión inventada', 'origen' => 'automatica',
                    'estado' => 'activa', 'activa_unica' => 1, 'inicio' => now()]);
                throw ValidationException::withMessages(['contingencia' => 'Ya hay una contingencia activa.']);
            });
        });
        $this->artisan('dte:transmitir', ['dte' => $dte->id])->assertSuccessful();
        $this->assertDatabaseCount('contingencias', 1);
        $this->assertSame(Contingencia::first()->id, $dte->refresh()->contingencia_id);
        $this->assertSame('3', $dte->tipo_contingencia);
    }

    public function test_firma_incorrecta_conserva_documento_y_evidencia_original(): void
    {
        $dte = $this->documento();
        $jsonPath = $dte->json_generado_path;
        $firmaPath = $dte->json_firmado_path;
        $firmaOriginal = Storage::get($firmaPath);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*generate_204' => Http::response('', 204), '*recepciondte*' => Http::failedConnection(),
            '*consultadte*' => Http::response([], 404),
            '*firmardocumento*' => Http::response(['status' => 'OK', 'body' => 'FIRMA.DE.OTRO'])]);
        $this->post(route('facturacion.firmar-transmitir', $dte))->assertSessionHas('error');
        $dte->refresh();
        $this->assertNull($dte->contingencia_id);
        $this->assertSame($jsonPath, $dte->json_generado_path);
        $this->assertSame($firmaPath, $dte->json_firmado_path);
        $this->assertSame($firmaOriginal, Storage::get($firmaPath));
        $this->assertSame(EstadoDte::Firmado, $dte->estado);
    }

    public function test_reconexion_apagada_no_cierra_ni_envia_pendientes(): void
    {
        $activa = app(ContingenciaService::class)->activar(3, 'Internet inventado', 'automatica', null);
        config(['dte.contingencia.enabled' => false]);
        Carbon::setTestNow(now()->addHours(12));
        $this->simular(mh: true);
        $this->artisan('dte:contingencia-reconexion')->assertSuccessful();
        $this->assertNull($activa->refresh()->cese);
        Http::assertNothingSent();
    }
}

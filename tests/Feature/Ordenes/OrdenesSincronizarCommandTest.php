<?php

namespace Tests\Feature\Ordenes;

use App\Enums\EstadoDte;
use App\Enums\TipoDte;
use App\Exceptions\Ppq\GmailDesconectadoException;
use App\Models\Cliente;
use App\Models\ClienteSucursal;
use App\Models\Dte;
use App\Models\OrdenCompraRecibida;
use App\Services\Ppq\GmailClient;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\PreparaEmisorDte;
use Tests\Feature\Cobros\GmailClientDeImportacion;
use Tests\TestCase;

/**
 * `ordenes:sincronizar` con un Gmail en memoria: guarda cada correo una sola vez, con
 * su PDF; lo ilegible queda «sin leer»; sin Gmail termina sin romper. Datos ficticios.
 */
class OrdenesSincronizarCommandTest extends TestCase
{
    use PreparaEmisorDte;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake((string) config('dte.storage.disk', 'local'));
    }

    /** @return array<int, array<string, string>> */
    private function adjunto(string $texto, string $nombre = 'orden.pdf'): array
    {
        return [['filename' => $nombre, 'mime' => 'application/pdf', 'data' => OrdenCompraParserTest::pdf($texto)]];
    }

    private function gmail(array $paginas, array $adjuntos): GmailClientDeImportacion
    {
        $gmail = new GmailClientDeImportacion($paginas, $adjuntos);
        $this->app->instance(GmailClient::class, $gmail);

        return $gmail;
    }

    public function test_guarda_las_ordenes_con_su_pdf_y_la_sala_resuelta(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create();
        config(['ppq.cliente_default_id' => $cliente->id]);
        $sala = ClienteSucursal::factory()->create(['cliente_id' => $cliente->id, 'codigo' => '0932']);
        // El mismo código en otro cliente no se cuela.
        ClienteSucursal::factory()->create(['cliente_id' => Cliente::factory()->contribuyente()->create()->id, 'codigo' => '0932']);

        $this->gmail([['m1', 'm2']], [
            'm1' => $this->adjunto(OrdenCompraParserTest::texto('261109320017265')),
            'm2' => $this->adjunto("nada legible\n"),
        ]);

        $this->artisan('ordenes:sincronizar')->assertSuccessful();

        $leida = OrdenCompraRecibida::where('gmail_message_id', 'm1')->firstOrFail();
        $this->assertSame('261109320017265', $leida->numero);
        $this->assertSame('0932', $leida->sala_codigo);
        $this->assertSame($sala->id, $leida->cliente_sucursal_id);
        $this->assertSame('2026-11-05', $leida->fecha_creacion->toDateString());
        $this->assertSame('22.90', $leida->total);
        $this->assertCount(2, $leida->lineas);
        $this->assertSame(OrdenCompraRecibida::LEIDA, $leida->estado);
        Storage::disk((string) config('dte.storage.disk', 'local'))->assertExists($leida->pdf_path);
        $this->assertStringStartsWith(OrdenCompraRecibida::CARPETA_PDF.'/', $leida->pdf_path);
        $this->assertSame(64, strlen($leida->pdf_hash));

        // Lo ilegible se guarda igual, para revisarlo a mano.
        $sinLeer = OrdenCompraRecibida::where('gmail_message_id', 'm2')->firstOrFail();
        $this->assertNull($sinLeer->numero);
        $this->assertSame(OrdenCompraRecibida::SIN_LEER, $sinLeer->estado);
        Storage::disk((string) config('dte.storage.disk', 'local'))->assertExists($sinLeer->pdf_path);
    }

    public function test_es_idempotente_y_no_vuelve_a_bajar_lo_guardado(): void
    {
        $gmail = new class([['m1']], ['m1' => $this->adjunto(OrdenCompraParserTest::texto('2611093200172'))]) extends GmailClientDeImportacion
        {
            public int $bajados = 0;

            public ?string $consulta = null;

            public function idsDeCobros(string $query, ?string $token = null, int $max = 100): array
            {
                $this->consulta = $query;

                return parent::idsDeCobros($query, $token, $max);
            }

            public function adjuntos(string $messageId): array
            {
                $this->bajados++;

                return parent::adjuntos($messageId);
            }
        };
        $this->app->instance(GmailClient::class, $gmail);

        $this->artisan('ordenes:sincronizar', ['--dias' => 30])->assertSuccessful();
        $this->artisan('ordenes:sincronizar', ['--dias' => 30])->assertSuccessful();

        $this->assertSame(1, OrdenCompraRecibida::count());
        $this->assertSame(1, $gmail->bajados);
        $this->assertStringStartsWith('label:Ordenes after:', $gmail->consulta);
        $this->assertStringContainsString(now()->subDays(29)->format('Y/m/d'), $gmail->consulta);
    }

    public function test_un_numero_que_ya_llego_en_otro_correo_queda_sin_leer(): void
    {
        $texto = OrdenCompraParserTest::texto('261109320017265');
        $this->gmail([['m1', 'm2']], ['m1' => $this->adjunto($texto), 'm2' => $this->adjunto($texto."\nReenvío")]);

        $this->artisan('ordenes:sincronizar')->assertSuccessful();

        $this->assertSame('261109320017265', OrdenCompraRecibida::where('gmail_message_id', 'm1')->value('numero'));
        $repetida = OrdenCompraRecibida::where('gmail_message_id', 'm2')->firstOrFail();
        $this->assertNull($repetida->numero);
        $this->assertSame(OrdenCompraRecibida::SIN_LEER, $repetida->estado);
    }

    /** La que ya llegó con ese número, descartada con «Esperar orden nueva». */
    private function descartada(string $pdf): OrdenCompraRecibida
    {
        return OrdenCompraRecibida::create([
            'numero' => '261209320017265', 'sala_codigo' => '0932', 'total' => '1.00',
            'pdf_path' => OrdenCompraRecibida::CARPETA_PDF.'/m0.pdf', 'pdf_hash' => hash('sha256', $pdf),
            'gmail_message_id' => 'm0', 'estado' => OrdenCompraRecibida::DESCARTADA,
        ]);
    }

    public function test_la_corregida_con_el_mismo_numero_reemplaza_a_la_descartada(): void
    {
        $vieja = $this->descartada('la mal hecha');
        $this->gmail([['m1']], ['m1' => $this->adjunto(OrdenCompraParserTest::texto('261209320017265'))]);

        $this->artisan('ordenes:sincronizar')->doesntExpectOutputToContain('sin leer» para revisarla')->assertSuccessful();

        $nueva = OrdenCompraRecibida::where('gmail_message_id', 'm1')->sole();
        $this->assertSame(['261209320017265', OrdenCompraRecibida::LEIDA], [$nueva->numero, $nueva->estado]);
        $this->assertCount(2, $nueva->lineas);
        $vieja->refresh();
        $this->assertSame([null, OrdenCompraRecibida::DESCARTADA], [$vieja->numero, $vieja->estado]);
        $log = Activity::where('log_name', 'orden_compra')->where('subject_id', $vieja->id)->sole();
        $this->assertSame('261209320017265', $log->properties['numero']);
    }

    public function test_la_descartada_no_suelta_su_numero_al_mismo_pdf_ni_si_ya_tiene_ccf(): void
    {
        // El correo reenviado tal cual no es una orden nueva: ni al caer ni al releer.
        $pdf = $this->adjunto(OrdenCompraParserTest::texto('261209320017265'));
        $vieja = $this->descartada($pdf[0]['data']);
        $this->gmail([['m1']], ['m1' => $pdf]);
        $this->artisan('ordenes:sincronizar')->assertSuccessful();
        $reenvio = OrdenCompraRecibida::where('gmail_message_id', 'm1')->sole();
        $this->assertSame([null, OrdenCompraRecibida::SIN_LEER], [$reenvio->numero, $reenvio->estado]);
        Cache::forget($reenvio->marcaRelectura());
        $this->artisan('ordenes:sincronizar')->assertSuccessful();
        $this->assertSame(OrdenCompraRecibida::SIN_LEER, $reenvio->refresh()->estado);
        $this->assertSame('261209320017265', $vieja->refresh()->numero);

        // Otra distinta, pero el número de la descartada ya está en un CCF: como siempre, a mano.
        Dte::create([
            'establecimiento_id' => $this->crearEmisorDte()['estab']->id, 'tipo_dte' => TipoDte::CreditoFiscal, 'estado' => EstadoDte::Aceptado,
            'ambiente' => '01', 'cliente_id' => Cliente::factory()->contribuyente()->create()->id, 'numero_orden_compra' => '261209320017265',
            'fecha_emision' => '2026-12-30', 'hora_emision' => '08:00:00', 'total_pagar' => 10,
        ]);
        $this->gmail([['m2']], ['m2' => $this->adjunto(OrdenCompraParserTest::texto('261209320017265')."\nCorregida")]);
        $this->artisan('ordenes:sincronizar')->assertSuccessful();
        $this->assertSame(OrdenCompraRecibida::SIN_LEER, OrdenCompraRecibida::where('gmail_message_id', 'm2')->sole()->estado);
        $this->assertSame('261209320017265', $vieja->refresh()->numero);
    }

    /** Dos órdenes malas seguidas con el mismo número: si reenvían la primera, tampoco es una orden nueva. */
    public function test_el_pdf_de_una_descartada_que_ya_solto_su_numero_tampoco_vuelve_como_nueva(): void
    {
        $primera = $this->adjunto(OrdenCompraParserTest::texto('261209320017265'));
        $vieja = $this->descartada($primera[0]['data']);
        $this->gmail([['m1']], ['m1' => $this->adjunto(OrdenCompraParserTest::texto('261209320017265')."\nSegunda, también mala")]);
        $this->artisan('ordenes:sincronizar')->assertSuccessful();
        $segunda = OrdenCompraRecibida::where('gmail_message_id', 'm1')->sole();
        $this->assertSame([null, '261209320017265'], [$vieja->refresh()->numero, $segunda->numero]);
        $segunda->update(['estado' => OrdenCompraRecibida::DESCARTADA]);

        $this->gmail([['m2']], ['m2' => $primera]);
        $this->artisan('ordenes:sincronizar')->assertSuccessful();

        $reenvio = OrdenCompraRecibida::where('gmail_message_id', 'm2')->sole();
        $this->assertSame([null, OrdenCompraRecibida::SIN_LEER], [$reenvio->numero, $reenvio->estado]);
        $this->assertSame('261209320017265', $segunda->refresh()->numero);
    }

    /** La sala corrigió dos veces antes de que descartaran la primera: vale la última que mandó. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_con_dos_corregidas_esperando_el_numero_es_de_la_ultima(bool $enLaMismaCorrida): void
    {
        $numero = OrdenCompraParserTest::texto('261209320017265');
        $correos = ['m1' => $this->adjunto($numero), 'a' => $this->adjunto($numero."\nCorrección A"), 'b' => $this->adjunto($numero."\nCorrección B")];
        // Gmail da primero el correo más nuevo.
        foreach ([['m1'], ...($enLaMismaCorrida ? [] : [['a', 'm1']]), ['b', 'a', 'm1']] as $ids) {
            $this->travel(10)->minutes();
            $this->gmail([$ids], $correos);
            $this->artisan('ordenes:sincronizar')->assertSuccessful();
        }
        $orden = fn (string $id) => OrdenCompraRecibida::where('gmail_message_id', $id)->sole();
        $this->assertSame([OrdenCompraRecibida::SIN_LEER, OrdenCompraRecibida::SIN_LEER], [$orden('a')->estado, $orden('b')->estado]);

        $orden('m1')->update(['estado' => OrdenCompraRecibida::DESCARTADA]);
        foreach (OrdenCompraRecibida::all() as $o) {
            Cache::forget($o->marcaRelectura());
        }
        $this->artisan('ordenes:sincronizar')->assertSuccessful();

        $this->assertSame(['261209320017265', OrdenCompraRecibida::LEIDA], [$orden('b')->numero, $orden('b')->estado]);
        $this->assertSame([null, OrdenCompraRecibida::SIN_LEER], [$orden('a')->numero, $orden('a')->estado]);
    }

    /** Solo se anota en la que se usa si la que llegó es posterior y trae otra cosa: ni un reenvío, ni una anterior, ni la descartada. */
    public function test_anota_que_llego_otra_distinta_con_el_mismo_numero(): void
    {
        $texto = OrdenCompraParserTest::texto('261209320017265');
        $otra = fn (int $cantidad) => $this->adjunto(str_replace('| 10 | 10 |', "| {$cantidad} | {$cantidad} |", $texto));
        $correos = ['vieja' => $otra(7), 'm1' => $this->adjunto($texto), 'igual' => $this->adjunto($texto."\nReenvío"), 'nueva' => $otra(3)];
        $llega = function (array $ids) use ($correos): void {
            $this->travel(10)->minutes();
            $this->gmail([$ids], $correos);
            $this->artisan('ordenes:sincronizar')->assertSuccessful();
        };

        // En la misma corrida vienen la más nueva y una anterior: la nueva se queda con el número y no hay nada que avisar.
        $llega(['m1', 'vieja']);
        $enUso = OrdenCompraRecibida::where('gmail_message_id', 'm1')->sole();
        $this->assertSame('261209320017265', $enUso->numero);
        $llega(['igual', 'm1', 'vieja']);
        $this->assertSame([], OrdenCompraRecibida::conOtraPosterior([$enUso]));

        $llega(['nueva', 'igual', 'm1', 'vieja']);
        $this->assertSame([$enUso->id], OrdenCompraRecibida::conOtraPosterior(OrdenCompraRecibida::all()));
        $this->assertSame([null, OrdenCompraRecibida::SIN_LEER], [($nueva = OrdenCompraRecibida::where('gmail_message_id', 'nueva')->sole())->numero, $nueva->estado]);
        $this->assertSame('261209320017265', $enUso->refresh()->numero);
    }

    public function test_un_correo_sin_pdf_se_avisa_y_no_se_guarda(): void
    {
        $this->gmail([['m1']], ['m1' => [['filename' => 'nota.txt', 'mime' => 'text/plain', 'data' => 'hola']]]);

        $this->artisan('ordenes:sincronizar')
            ->expectsOutputToContain('no trae PDF')
            ->assertSuccessful();

        $this->assertSame(0, OrdenCompraRecibida::count());
    }

    public function test_con_gmail_desconectado_termina_sin_romper(): void
    {
        // El cliente real, sin integración configurada: no está disponible.
        $this->artisan('ordenes:sincronizar')
            ->expectsOutputToContain('Gmail no está disponible')
            ->assertFailed();

        $this->assertSame(0, OrdenCompraRecibida::count());
    }

    public function test_si_gmail_se_desconecta_a_mitad_termina_sin_romper(): void
    {
        $this->app->instance(GmailClient::class, new class([['m1']], []) extends GmailClientDeImportacion
        {
            public function idsDeCobros(string $query, ?string $token = null, int $max = 100): array
            {
                throw new GmailDesconectadoException('La conexión con Gmail expiró.');
            }
        });

        $this->artisan('ordenes:sincronizar')
            ->expectsOutputToContain('Gmail se desconectó')
            ->assertFailed();
    }

    public function test_la_etiqueta_es_configurable(): void
    {
        config(['ppq.gmail.label_ordenes' => 'OC_Prueba']);
        $gmail = new class([[]], []) extends GmailClientDeImportacion
        {
            public ?string $consulta = null;

            public function idsDeCobros(string $query, ?string $token = null, int $max = 100): array
            {
                $this->consulta = $query;

                return parent::idsDeCobros($query, $token, $max);
            }
        };
        $this->app->instance(GmailClient::class, $gmail);

        $this->artisan('ordenes:sincronizar')->assertSuccessful();

        $this->assertStringStartsWith('label:OC_Prueba ', $gmail->consulta);
    }

    /** Una orden «sin leer» como las que dejó el lector anterior, con su PDF guardado (o no). */
    private function sinLeer(string $mensaje, ?string $pdf, array $datos = []): OrdenCompraRecibida
    {
        $ruta = OrdenCompraRecibida::CARPETA_PDF.'/'.$mensaje.'.pdf';
        if ($pdf !== null) {
            Storage::disk((string) config('dte.storage.disk', 'local'))->put($ruta, $pdf);
        }

        return OrdenCompraRecibida::create([
            'pdf_path' => $ruta,
            'pdf_hash' => hash('sha256', $mensaje),
            'gmail_message_id' => $mensaje,
            'estado' => OrdenCompraRecibida::SIN_LEER,
            ...$datos,
        ]);
    }

    public function test_relee_las_sin_leer_desde_su_pdf_sin_ir_a_gmail(): void
    {
        $cliente = Cliente::factory()->contribuyente()->create();
        config(['ppq.cliente_default_id' => $cliente->id]);
        $sala = ClienteSucursal::factory()->create(['cliente_id' => $cliente->id, 'codigo' => '0917']);
        // Lo que ya tenía dato no se pisa: la fecha de despacho leída antes queda.
        $orden = $this->sinLeer('m1', OrdenCompraParserTest::pdf(OrdenCompraParserTest::textoEdi()), ['fecha_despacho' => '2026-11-09']);
        $gmail = new class([[]], []) extends GmailClientDeImportacion
        {
            public int $bajados = 0;

            public function adjuntos(string $messageId): array
            {
                $this->bajados++;

                return parent::adjuntos($messageId);
            }
        };
        $this->app->instance(GmailClient::class, $gmail);

        $this->artisan('ordenes:sincronizar')
            ->expectsOutputToContain('1 orden(es) que estaban «sin leer» se leyeron de nuevo')
            ->assertSuccessful();

        $orden->refresh();
        $this->assertSame(OrdenCompraRecibida::LEIDA, $orden->estado);
        $this->assertSame('26110917008136', $orden->numero);
        $this->assertSame('0917', $orden->sala_codigo);
        $this->assertSame($sala->id, $orden->cliente_sucursal_id);
        $this->assertSame('2026-11-04', $orden->fecha_creacion->toDateString());
        $this->assertSame('2026-11-09', $orden->fecha_despacho->toDateString());
        $this->assertSame('77.94', $orden->total);
        $this->assertCount(10, $orden->lineas);
        $this->assertSame(0, $gmail->bajados);

        // Idempotente: la segunda corrida no la vuelve a tocar.
        $antes = $orden->updated_at;
        $this->travel(1)->minutes();
        $this->artisan('ordenes:sincronizar')
            ->doesntExpectOutputToContain('se leyeron de nuevo')
            ->assertSuccessful();
        $this->assertEquals($antes, $orden->fresh()->updated_at);
    }

    public function test_al_releer_un_numero_repetido_o_sin_pdf_sigue_sin_leer_y_la_leida_no_se_toca(): void
    {
        $this->gmail([[]], []);
        $pdf = OrdenCompraParserTest::pdf(OrdenCompraParserTest::textoEdi());
        $leida = OrdenCompraRecibida::create([
            'numero' => '26110917008136', 'sala_codigo' => '0917', 'total' => '1.00',
            'pdf_path' => OrdenCompraRecibida::CARPETA_PDF.'/m0.pdf', 'pdf_hash' => hash('sha256', 'm0'),
            'gmail_message_id' => 'm0', 'estado' => OrdenCompraRecibida::LEIDA,
        ]);
        $repetida = $this->sinLeer('m1', $pdf);
        $sinPdf = $this->sinLeer('m2', null);
        // El mismo PDF que la leída (el correo reenviado tal cual): ni se intenta.
        $reenvio = $this->sinLeer('m3', $pdf, ['pdf_hash' => $leida->pdf_hash]);

        $this->artisan('ordenes:sincronizar')
            ->expectsOutputToContain("Orden #{$repetida->id}: el número 26110917008136 ya es de la orden #{$leida->id}")
            ->expectsOutputToContain("Orden #{$sinPdf->id}: no está su PDF")
            ->doesntExpectOutputToContain("Orden #{$reenvio->id}:")
            ->assertSuccessful();

        // El aviso sale una sola vez: la corrida siguiente no repite nada.
        $this->artisan('ordenes:sincronizar')
            ->doesntExpectOutputToContain('sigue «sin leer»')
            ->assertSuccessful();
        $this->assertSame(OrdenCompraRecibida::SIN_LEER, $reenvio->fresh()->estado);

        $this->assertSame(OrdenCompraRecibida::SIN_LEER, $repetida->fresh()->estado);
        $this->assertNull($repetida->fresh()->numero);
        $this->assertNull($repetida->fresh()->lineas);
        $this->assertSame(OrdenCompraRecibida::SIN_LEER, $sinPdf->fresh()->estado);
        $this->assertSame('1.00', $leida->fresh()->total);
        $this->assertNull($leida->fresh()->lineas);
    }

    public function test_al_releer_la_sala_guardada_tiene_que_ser_la_del_numero(): void
    {
        $this->gmail([[]], []);
        $cliente = Cliente::factory()->contribuyente()->create();
        config(['ppq.cliente_default_id' => $cliente->id]);
        $otra = ClienteSucursal::factory()->create(['cliente_id' => $cliente->id, 'codigo' => '0950']);
        $buena = ClienteSucursal::factory()->create(['cliente_id' => $cliente->id, 'codigo' => '0917']);
        // El lector anterior le había puesto otra sala (de una descripción «0950 …»).
        $orden = $this->sinLeer('m1', OrdenCompraParserTest::pdf(OrdenCompraParserTest::textoEdi()), [
            'sala_codigo' => '0950', 'cliente_sucursal_id' => $otra->id,
        ]);

        $this->artisan('ordenes:sincronizar')->assertSuccessful();

        $orden->refresh();
        $this->assertSame(OrdenCompraRecibida::LEIDA, $orden->estado);
        $this->assertSame('26110917008136', $orden->numero);
        $this->assertSame('0917', $orden->sala_codigo);
        $this->assertSame($buena->id, $orden->cliente_sucursal_id);
    }

    public function test_una_orden_nueva_sin_leer_no_se_vuelve_a_intentar_ni_avisar(): void
    {
        $this->gmail([['m1']], ['m1' => $this->adjunto("nada legible\n")]);

        $this->artisan('ordenes:sincronizar')->assertSuccessful();
        $this->artisan('ordenes:sincronizar')
            ->doesntExpectOutputToContain('sigue «sin leer»')
            ->doesntExpectOutputToContain('se leyeron de nuevo')
            ->assertSuccessful();

        $this->assertSame(OrdenCompraRecibida::SIN_LEER, OrdenCompraRecibida::sole()->estado);
    }

    public function test_esta_programada_cada_diez_minutos_y_solo_con_gmail_habilitado(): void
    {
        $evento = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'ordenes:sincronizar'));

        $this->assertNotNull($evento);
        $this->assertSame('*/10 * * * *', $evento->expression);

        config(['ppq.gmail.enabled' => false]);
        $this->assertFalse($evento->filtersPass($this->app));
        config(['ppq.gmail.enabled' => true]);
        $this->assertTrue($evento->filtersPass($this->app));
    }
}

<?php

namespace Tests\Feature\Planilla;

use App\Ajustes\CatalogoAjustes;
use App\Ajustes\Correo\ConfiguracionCorreoRuntime;
use App\Enums\ModuloSistema;
use App\Enums\PermisoSistema;
use App\Mail\Planilla\RecordatorioPlanillaCorreo;
use App\Models\Planilla\Planilla;
use App\Models\Planilla\PlanillaEmpleado;
use App\Models\User;
use App\Services\Planilla\AltaEmpleado;
use App\Services\Planilla\AnularPlanilla;
use App\Services\Planilla\GenerarPlanilla;
use App\Services\Planilla\RecordatorioPlanilla;
use App\Services\Planilla\RegistrarAnticipo;
use App\Support\Correo\CandadoCorreoReal;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * El correo que recuerda la planilla (pedido del dueño, 26/12/2026): uno solo por quincena, dos
 * días de trabajo antes de pagar, a las 7 de la mañana. Datos y correos ficticios.
 */
class RecordatorioPlanillaTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (PermisoSistema::todos() as $permiso) {
            Permission::findOrCreate($permiso, 'web');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config([
            'planilla.enabled' => true, 'planilla.pagos_enabled' => false, 'gastos.enabled' => false,
            'alertas.correo' => 'dueno@example.test, oficina@example.test',
        ]);

        $this->actor = User::factory()->create(['activo' => true]);
        $this->actor->syncPermissions(PermisoSistema::todos());

        Mail::fake();
        // Se paga el jueves 31/12: dos días de trabajo antes es el martes 29.
        $this->travelTo('2026-12-29 07:00:00');
    }

    /** Se sustituye el candado, no el entorno: la suite no puede mandar correo real. */
    private function correoReal(): void
    {
        $this->app->instance(CandadoCorreoReal::class, new class extends CandadoCorreoReal
        {
            public function debeSimular(): bool
            {
                return false;
            }
        });
    }

    /** Sin descuentos de ley: 450.00 al mes son 225.00 por quincena. */
    private function persona(string $nombre = 'Ana', string $documento = 'FICTICIO-1'): PlanillaEmpleado
    {
        return app(AltaEmpleado::class)->registrar($this->actor, [
            'nombres' => $nombre, 'apellidos' => 'Ficticia', 'documento_tipo' => 'pasaporte', 'dui' => $documento,
            'con_descuentos_ley' => false, 'alta_el' => '2026-01-01', 'sueldo_mensual' => '450.00',
            'sueldo_desde' => '2026-01-01', 'confirmar_bajo_minimo' => true,
        ]);
    }

    /** Genera la quincena de esa fecha. Con un adelanto por descontar queda en borrador. */
    private function generar(string $fecha, array $extra = []): Planilla
    {
        return app(GenerarPlanilla::class)->generar($this->actor, $extra + [
            'tipo_periodo' => 'quincenal', 'fecha' => $fecha, 'clase' => 'regular', 'moneda' => 'USD', 'fecha_pago' => '',
        ]);
    }

    private function adelanto(PlanillaEmpleado $empleado): void
    {
        app(RegistrarAnticipo::class)->registrar($this->actor, $empleado, [
            'fecha' => '2026-12-10', 'importe' => '50.00', 'moneda' => 'USD', 'referencia' => 'recibo de prueba',
        ]);
    }

    /** El cuerpo del correo como lo lee la persona: sin etiquetas ni estilos, en una línea. */
    private function texto(RecordatorioPlanillaCorreo $correo): string
    {
        $cuerpo = (string) preg_replace('/^.*<body[^>]*>/s', '', $correo->render());

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($cuerpo))));
    }

    /** @return Builder<Activity> */
    private function marcas(): Builder
    {
        return Activity::query()->where('log_name', 'planilla')->where('description', RecordatorioPlanilla::AUDITORIA);
    }

    private function ultimo(): RecordatorioPlanillaCorreo
    {
        $correo = Mail::sent(RecordatorioPlanillaCorreo::class)->last();
        $this->assertNotNull($correo, 'No salió ningún recordatorio.');

        return $correo;
    }

    // ─────────────────────── Lo que dice ───────────────────────

    public function test_dos_dias_de_trabajo_antes_a_las_siete_recuerda_la_planilla(): void
    {
        $this->correoReal();
        $this->adelanto($this->persona());
        $this->adelanto($this->persona('Bea', 'FICTICIO-2'));
        $this->persona('Caro', 'FICTICIO-3');

        $this->artisan('planilla:recordatorio')->expectsOutput('Recordatorio enviado.')->assertSuccessful();

        Mail::assertSentCount(1);
        $correo = $this->ultimo();
        $correo->assertTo('dueno@example.test');
        $correo->assertTo('oficina@example.test');
        $correo->assertHasSubject('El jueves 31 toca pagar la planilla');
        $this->assertStringContainsString(
            'El jueves 31 toca pagar la planilla del 16 al 31 de diciembre. 2 personas tienen adelanto por descontar. Si diste otro, anotalo antes.',
            $this->texto($correo),
        );
        $this->assertMatchesRegularExpression('~<a href="'.preg_quote(route('planilla.index'), '~').'"[^>]*>\s*Hacer la planilla\s*</a>~', $correo->render());
    }

    public function test_con_una_sola_persona_con_adelanto_lo_dice_en_singular(): void
    {
        $this->correoReal();
        $this->adelanto($this->persona());
        $this->persona('Bea', 'FICTICIO-2');

        $this->artisan('planilla:recordatorio')->assertSuccessful();

        $this->assertStringContainsString('diciembre. 1 persona tiene adelanto por descontar. Si diste otro, anotalo antes.', $this->texto($this->ultimo()));
    }

    public function test_sin_adelantos_no_cuenta_cero_personas(): void
    {
        $this->correoReal();
        $this->persona();

        $this->artisan('planilla:recordatorio')->assertSuccessful();

        $texto = $this->texto($this->ultimo());
        $this->assertStringContainsString('El jueves 31 toca pagar la planilla del 16 al 31 de diciembre. Si diste un adelanto, anotalo antes.', $texto);
        $this->assertStringNotContainsString('por descontar', $texto);
    }

    public function test_si_quedo_a_medias_lo_dice(): void
    {
        $this->correoReal();
        $this->adelanto($this->persona());
        $this->assertSame('borrador', $this->generar('2026-12-16')->estado);

        $this->artisan('planilla:recordatorio')->assertSuccessful();

        $this->assertStringContainsString('del 16 al 31 de diciembre. Quedó a medias: falta terminarla. 1 persona tiene', $this->texto($this->ultimo()));
    }

    public function test_dice_la_fecha_de_pago_que_se_le_puso_y_el_mes_si_es_otro(): void
    {
        $this->correoReal();
        $this->adelanto($this->persona());
        $this->generar('2026-12-16', ['fecha_pago' => '2027-01-02']);

        $this->artisan('planilla:recordatorio')->assertSuccessful();

        $this->ultimo()->assertHasSubject('El sábado 2 de enero toca pagar la planilla');
    }

    public function test_si_el_pago_cae_domingo_dice_el_sabado(): void
    {
        $this->correoReal();
        $this->persona();
        // El 31/01/2027 es domingo: se paga el sábado 30 y se avisa el jueves 28.
        $this->travelTo('2027-01-28 07:00:00');

        $this->artisan('planilla:recordatorio')->assertSuccessful();

        $this->assertStringContainsString('El sábado 30 toca pagar la planilla del 16 al 31 de enero.', $this->texto($this->ultimo()));
    }

    /** El de la quincena de hoy sale igual: si no, un borrador viejo dejaría a enero sin correo. */
    public function test_con_la_anterior_sin_hacer_recuerda_la_de_ahora_y_nombra_la_que_falta(): void
    {
        $this->correoReal();
        $this->adelanto($this->persona());
        $this->assertSame('borrador', $this->generar('2026-12-16')->estado);
        // La de enero se paga el viernes 15 y se avisa el miércoles 13.
        $this->travelTo('2027-01-13 07:00:00');

        $this->artisan('planilla:recordatorio')->expectsOutput('Recordatorio enviado.')->assertSuccessful();

        $this->ultimo()->assertHasSubject('El viernes 15 toca pagar la planilla');
        $this->assertStringContainsString(
            'El viernes 15 toca pagar la planilla del 1 al 15 de enero. También falta la de la segunda quincena de diciembre: hacé esa primero.',
            $this->texto($this->ultimo()),
        );
    }

    public function test_no_lleva_nombres_ni_importes_ni_suena_a_falla(): void
    {
        $this->correoReal();
        $this->adelanto($this->persona());

        $this->artisan('planilla:recordatorio')->assertSuccessful();

        $correo = $this->ultimo();
        foreach (['Ana', 'Ficticia', 'FICTICIO-1', '50.00', '225', '450', '$', 'Alerta', 'Algo falló'] as $nada) {
            $correo->assertDontSeeInHtml($nada);
            $correo->assertDontSeeInText($nada);
        }
        // Quien lo lee sin formato también tiene el texto y la dirección.
        $correo->assertSeeInOrderInText(['El jueves 31 toca pagar la planilla del 16 al 31 de diciembre.', '1 persona tiene adelanto por descontar.', route('planilla.index')]);
    }

    /** El del dueño se lee en el celular: mismo aspecto fluido que el resumen de pedidos. */
    public function test_se_ve_bien_en_el_celular_y_el_boton_pasa_de_44(): void
    {
        $this->correoReal();
        $this->persona();
        $this->artisan('planilla:recordatorio')->assertSuccessful();

        $html = $this->ultimo()->render();
        $dom = new \DOMDocument;
        $dom->loadHTML('<?xml encoding="utf-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);

        // Nada fija un ancho mayor que un celular de 320 px.
        foreach ($xpath->query('//*[@style]') as $nodo) {
            preg_match_all('/(?<![\w-])(?:min-)?width:\s*(\d+)px/', $nodo->getAttribute('style'), $anchos);
            foreach ($anchos[1] as $px) {
                $this->assertLessThanOrEqual(320, (int) $px, "<{$nodo->nodeName}> fija {$px} px");
            }
        }
        $this->assertStringContainsString('max-width: 600px', $xpath->query('//table[contains(@class, "inner-body")]')->item(0)->getAttribute('style'));

        // El renglón de 16 px a 1.5 (24) y 11 px arriba y abajo: más de 44 en cualquier pantalla.
        $this->assertStringContainsString('font-size: 16px', $xpath->query('//body')->item(0)->getAttribute('style'));
        $boton = $xpath->query('//a[contains(@class, "button")]')->item(0)->getAttribute('style');
        $this->assertStringContainsString('border-top: 11px solid', $boton);
        $this->assertStringContainsString('border-bottom: 11px solid', $boton);
    }

    public function test_la_configuracion_dice_quien_lo_recibe_y_que_se_corta_al_apagar_planilla(): void
    {
        $this->assertStringContainsString('recordatorio de la planilla', app(CatalogoAjustes::class)->definicion('alertas.correo')->descripcion);
        $this->assertStringContainsString('deja de llegar el correo que la recuerda', ModuloSistema::Planilla->alApagar());

        $this->correoReal();
        $this->persona();
        $this->artisan('planilla:recordatorio')->assertSuccessful();
        $this->assertStringContainsString('Llega una vez por quincena. Los correos que lo reciben se cambian en Configuración › Módulos › Avisos de fallas.', $this->texto($this->ultimo()));
    }

    // ─────────────────────── Uno solo por quincena, y que no se pierda ───────────────────────

    public function test_antes_del_dia_y_antes_de_las_siete_no_sale(): void
    {
        $this->correoReal();
        $this->persona();

        $this->travelTo('2026-12-28 18:00:00');
        $this->artisan('planilla:recordatorio')->expectsOutput('Hoy no hay nada que recordar.')->assertSuccessful();

        $this->travelTo('2026-12-29 06:59:00');
        $this->artisan('planilla:recordatorio')->expectsOutput('Todavía no son las 7 de la mañana: el recordatorio sale a esa hora.')->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertSame(0, $this->marcas()->count());
    }

    public function test_sale_uno_solo_por_quincena_aunque_corra_muchas_veces_y_se_borre_la_cache(): void
    {
        $this->correoReal();
        $this->persona();

        $this->artisan('planilla:recordatorio')->expectsOutput('Recordatorio enviado.')->assertSuccessful();
        $this->artisan('planilla:recordatorio')->expectsOutput('El recordatorio de esta quincena ya se había mandado.')->assertSuccessful();
        Cache::flush(); // como el cache:clear de un despliegue
        foreach (['2026-12-29 18:00:00', '2026-12-30 07:00:00', '2026-12-31 07:00:00'] as $despues) {
            $this->travelTo($despues);
            $this->artisan('planilla:recordatorio')->expectsOutput('El recordatorio de esta quincena ya se había mandado.')->assertSuccessful();
        }
        Mail::assertSentCount(1);

        // La bitácora la lee más gente: lleva cuántos correos, no cuáles.
        // assertEquals: MySQL reordena las claves de la columna JSON.
        $this->assertEquals(['periodo' => '2026-12-Q2', 'estado' => 'enviado', 'destinatarios' => 2], $this->marcas()->sole()->properties->all());

        // La siguiente trae el suyo.
        $this->travelTo('2027-01-13 07:00:00');
        $this->artisan('planilla:recordatorio')->expectsOutput('Recordatorio enviado.')->assertSuccessful();
        Mail::assertSentCount(2);
    }

    #[TestWith(['2026-12-29 11:00:00', 'El jueves 31 toca pagar la planilla'])]
    #[TestWith(['2026-12-31 07:00:00', 'El jueves 31 toca pagar la planilla'])]
    #[TestWith(['2027-01-31 07:00:00', 'El sábado 30 tocaba pagar la planilla'])]
    public function test_si_el_servidor_estaba_apagado_sale_en_cuanto_vuelve(string $vuelve, string $asunto): void
    {
        $this->correoReal();
        $this->persona();
        $this->travelTo($vuelve);

        $this->artisan('planilla:recordatorio')->expectsOutput('Recordatorio enviado.')->assertSuccessful();

        Mail::assertSentCount(1);
        $this->ultimo()->assertHasSubject($asunto);
    }

    public function test_dos_corridas_a_la_vez_mandan_uno(): void
    {
        $this->correoReal();
        $this->persona();
        // Mientras sale el primero, todavía sin anotarse, arranca otra corrida.
        $otra = null;
        $this->mock(ConfiguracionCorreoRuntime::class)->shouldReceive('aplicar')
            ->andReturnUsing(function () use (&$otra) {
                if ($otra === null) {
                    $otra = 'corriendo';
                    $otra = app(RecordatorioPlanilla::class)->enviar();
                }
            });

        $this->assertSame('enviado', app(RecordatorioPlanilla::class)->enviar());
        $this->assertSame('ya_enviado', $otra);
        Mail::assertSentCount(1);
        $this->assertSame(1, $this->marcas()->count());
    }

    // ─────────────────────── Cuándo no sale ───────────────────────

    public function test_generada_ya_no_se_recuerda_y_si_se_anula_vuelve_a_faltar(): void
    {
        $this->correoReal();
        $this->persona();
        $planilla = $this->generar('2026-12-16');
        $this->assertSame('confirmada', $planilla->estado);

        $this->artisan('planilla:recordatorio')->expectsOutput('Hoy no hay nada que recordar.')->assertSuccessful();
        Mail::assertNothingSent();

        app(AnularPlanilla::class)->anular($this->actor, $planilla, 'Se generó con el sueldo equivocado');
        $this->artisan('planilla:recordatorio')->expectsOutput('Recordatorio enviado.')->assertSuccessful();
    }

    public function test_con_planilla_apagada_no_sale(): void
    {
        $this->correoReal();
        $this->persona();
        config(['planilla.enabled' => false]);

        $this->artisan('planilla:recordatorio')->expectsOutput('Planilla está apagada: no se recuerda nada.')->assertSuccessful();

        Mail::assertNothingSent();
    }

    public function test_sin_personas_activas_no_sale(): void
    {
        $this->correoReal();
        $this->persona()->update(['activo' => false, 'baja_el' => '2026-10-31']);

        $this->artisan('planilla:recordatorio')->expectsOutput('Hoy no hay nada que recordar.')->assertSuccessful();

        Mail::assertNothingSent();
    }

    public function test_sin_correo_cargado_no_sale_y_queda_en_el_log(): void
    {
        $this->correoReal();
        $this->persona();
        Log::spy();
        config(['alertas.correo' => '']);

        $this->artisan('planilla:recordatorio')
            ->expectsOutput('No se mandó: falta el correo en Configuración › Módulos › Avisos de fallas.')
            ->assertSuccessful();

        Mail::assertNothingSent();
        Log::shouldHaveReceived('info')->withArgs(fn ($mensaje) => str_contains($mensaje, 'recordatorio NO enviado'))->once();
        // Cargado el correo, sale en la corrida siguiente.
        config(['alertas.correo' => 'dueno@example.test']);
        $this->artisan('planilla:recordatorio')->expectsOutput('Recordatorio enviado.')->assertSuccessful();
    }

    public function test_fuera_de_produccion_no_sale_y_queda_como_simulado(): void
    {
        $this->persona();

        $this->artisan('planilla:recordatorio')->expectsOutput('Recordatorio SIMULADO: fuera de producción el correo no sale.')->assertSuccessful();
        $this->artisan('planilla:recordatorio')->expectsOutput('El recordatorio de esta quincena ya se había mandado.')->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertSame('simulado', $this->marcas()->sole()->properties['estado']);
    }

    // ─────────────────────── Si el envío falla ───────────────────────

    public function test_si_falla_queda_registrado_y_se_reintenta_en_la_corrida_siguiente(): void
    {
        $this->correoReal();
        $this->persona();
        Log::spy();
        $this->mock(ConfiguracionCorreoRuntime::class)->shouldReceive('aplicar')->once()
            ->andThrow(new \RuntimeException('El servidor de correo no responde'));

        // Termina en falla: así lo ve el aviso de tareas programadas, como el de pedidos.
        $this->artisan('planilla:recordatorio')->assertFailed();

        Mail::assertNothingSent();
        $this->assertSame(0, $this->marcas()->count());
        Log::shouldHaveReceived('warning')->withArgs(fn ($mensaje, $datos) => str_contains($mensaje, 'recordatorio FALLIDO')
            && $datos['periodo'] === '2026-12-Q2' && $datos['error'] === 'El servidor de correo no responde')->once();

        $this->app->forgetInstance(ConfiguracionCorreoRuntime::class);
        $this->travelTo('2026-12-29 08:00:00');
        $this->artisan('planilla:recordatorio')->expectsOutput('Recordatorio enviado.')->assertSuccessful();
        Mail::assertSentCount(1);
    }

    /** Un envío que «falla» puede haber salido igual: sin tope llegaría doce veces en el día. */
    public function test_tres_intentos_por_dia_y_al_otro_dia_vuelve_a_probar(): void
    {
        $this->correoReal();
        $this->persona();
        $this->mock(ConfiguracionCorreoRuntime::class)->shouldReceive('aplicar')->times(4)
            ->andThrow(new \RuntimeException('El servidor de correo no responde'));

        foreach (['07', '08', '09'] as $hora) {
            $this->travelTo("2026-12-29 {$hora}:00:00");
            $this->artisan('planilla:recordatorio')->assertFailed();
        }
        $this->travelTo('2026-12-29 10:00:00');
        $this->artisan('planilla:recordatorio')->expectsOutput('Hoy ya se intentó 3 veces y no salió. Se vuelve a probar mañana.')->assertSuccessful();

        $this->travelTo('2026-12-30 07:00:00');
        $this->artisan('planilla:recordatorio')->assertFailed();
    }

    // ─────────────────────── La tarea programada ───────────────────────

    public function test_se_programa_cada_hora_desde_las_siete_hora_de_el_salvador_y_solo_con_planilla(): void
    {
        ScheduleFacade::swap(new Schedule(config('app.timezone')));
        require base_path('routes/console.php');
        $tarea = collect(app(Schedule::class)->events())->sole(fn (Event $e) => str_contains((string) $e->command, 'planilla:recordatorio'));

        $this->assertSame('0 7-18 * * *', $tarea->expression);
        $this->assertSame('America/El_Salvador', (string) $tarea->timezone);
        $this->assertTrue($tarea->withoutOverlapping);

        $this->travelTo(Carbon::parse('2026-12-29 07:00:00', 'America/El_Salvador'));
        $this->assertTrue($tarea->isDue($this->app));
        $this->assertTrue($tarea->filtersPass($this->app));

        config(['planilla.enabled' => false]);
        $this->assertFalse($tarea->filtersPass($this->app));
    }
}

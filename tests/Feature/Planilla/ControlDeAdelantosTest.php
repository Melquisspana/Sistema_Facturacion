<?php

namespace Tests\Feature\Planilla;

use App\Enums\ModuloSistema;
use App\Enums\PermisoSistema;
use App\Models\Gastos\Gasto;
use App\Models\Gastos\Pago;
use App\Models\Planilla\Planilla;
use App\Models\Planilla\PlanillaAnticipo;
use App\Models\Planilla\PlanillaEmpleado;
use App\Models\User;
use App\Services\Gastos\RegistrarPago;
use App\Services\Planilla\AltaEmpleado;
use App\Services\Planilla\AnularPlanilla;
use App\Services\Planilla\ConfirmarPlanilla;
use App\Services\Planilla\PrepararPlanilla;
use App\Services\Planilla\RegistrarAnticipo;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\ConsultasConCandado;
use Tests\TestCase;

/**
 * Control de adelantos (Melqui, 26/12/2026): cuánto le deben, quién y en qué quincena se
 * descontó. Las cifras salen de {@see PlanillaAnticipo::pendiente()}, la misma cuenta que usa
 * la planilla al descontar. Datos ficticios.
 */
class ControlDeAdelantosTest extends TestCase
{
    use ConsultasConCandado;
    use RefreshDatabase;

    private User $actor;

    private PlanillaEmpleado $ana;

    private PlanillaEmpleado $bruno;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (PermisoSistema::todos() as $permiso) {
            Permission::findOrCreate($permiso, 'web');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['planilla.enabled' => true, 'planilla.pagos_enabled' => false, 'gastos.enabled' => false]);
        $this->travelTo('2026-12-20 10:00:00');

        $this->actor = User::factory()->create(['name' => 'Usuario de Prueba', 'activo' => true]);
        $this->actor->syncPermissions(PermisoSistema::todos());

        $this->ana = $this->persona('Ana', 'FICTICIO-1');
        $this->bruno = $this->persona('Bruno', 'FICTICIO-2');
    }

    /** Sin descuentos de ley: 450.00 al mes son 225.00 por quincena, sin más cuentas. */
    private function persona(string $nombre, string $documento): PlanillaEmpleado
    {
        return app(AltaEmpleado::class)->registrar($this->actor, [
            'nombres' => $nombre, 'apellidos' => 'Ficticio', 'documento_tipo' => 'pasaporte', 'dui' => $documento,
            'con_descuentos_ley' => false, 'alta_el' => '2026-01-01', 'sueldo_mensual' => '450.00',
            'sueldo_desde' => '2026-01-01', 'confirmar_bajo_minimo' => true,
        ]);
    }

    private function adelanto(PlanillaEmpleado $quien, string $importe, string $fecha = '2026-11-10', string $moneda = 'USD'): PlanillaAnticipo
    {
        return app(RegistrarAnticipo::class)->registrar($this->actor, $quien, [
            'fecha' => $fecha, 'importe' => $importe, 'moneda' => $moneda, 'referencia' => 'Recibo de prueba',
        ]);
    }

    /** Una quincena en borrador que descuenta ese importe de ese adelanto. */
    private function enBorrador(PlanillaAnticipo $anticipo, string $importe, string $fecha = '2026-11-16', string $clase = 'regular', string $tipo = 'quincenal'): Planilla
    {
        $planilla = app(PrepararPlanilla::class)->abrir($this->actor, [
            'tipo_periodo' => $tipo, 'fecha' => $fecha, 'clase' => $clase, 'moneda' => $anticipo->moneda, 'fecha_pago' => null,
        ]);

        return app(PrepararPlanilla::class)->guardarLineas($this->actor, $planilla, [[
            'planilla_empleado_id' => $anticipo->planilla_empleado_id, 'salario' => '225.00', 'conceptos' => [[
                'tipo' => 'descuento', 'concepto' => 'Adelanto', 'importe' => $importe,
                'destino' => 'anticipo', 'planilla_anticipo_id' => $anticipo->id,
            ]],
        ]]);
    }

    private function descontado(PlanillaAnticipo $anticipo, string $importe, string $fecha = '2026-11-16', string $clase = 'regular', string $tipo = 'quincenal'): Planilla
    {
        return app(ConfirmarPlanilla::class)->confirmar($this->actor, $this->enBorrador($anticipo, $importe, $fecha, $clase, $tipo)->fresh());
    }

    /** Lo que se lee en la página, sin etiquetas y con los espacios juntos. */
    private function pagina(?User $quien = null): string
    {
        $html = $this->actingAs($quien ?? $this->actor)->get(route('planilla.anticipos'))->assertOk()->getContent();
        $html = preg_replace('/<(script|style)\b.*?<\/\1>/s', '', preg_replace('/^.*<main/s', '<main', $html));

        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(preg_replace('/<[^>]+>/', ' $0', $html)))));
    }

    // ─────────────────────────── Cuánto le deben ───────────────────────────

    public function test_arriba_dice_cuanto_le_deben_en_total_y_cuantas_personas(): void
    {
        $this->adelanto($this->ana, '60.00');
        $this->adelanto($this->ana, '30.50');
        $this->adelanto($this->bruno, '1200.00');

        $this->assertStringContainsString('Te deben $1,290.50 2 personas', $this->pagina());
    }

    public function test_un_descuento_en_borrador_no_baja_la_deuda_al_generar_baja_y_al_anular_vuelve(): void
    {
        $anticipo = $this->adelanto($this->ana, '60.00');

        $planilla = $this->enBorrador($anticipo, '20.00');
        $this->assertStringContainsString('Te deben $60.00 1 persona', $this->pagina());

        app(ConfirmarPlanilla::class)->confirmar($this->actor, $planilla->fresh());
        $this->assertStringContainsString('Te deben $40.00 1 persona', $this->pagina());

        app(AnularPlanilla::class)->anular($this->actor, $planilla->fresh(), 'Se hizo con el período equivocado.');
        $this->assertStringContainsString('Te deben $60.00 1 persona', $this->pagina());
    }

    public function test_dos_monedas_no_se_suman_entre_si(): void
    {
        config(['gastos.monedas' => ['USD', 'EUR']]);
        $this->adelanto($this->ana, '60.00');
        $this->adelanto($this->ana, '40.00', moneda: 'EUR');

        $pagina = $this->pagina();

        // Las dos arriba, cada una con su cifra, y la persona contada una sola vez.
        $this->assertMatchesRegularExpression('/Te deben (\$60\.00 EUR 40\.00|EUR 40\.00 \$60\.00) 1 persona/', $pagina);
        $this->assertStringNotContainsString('100.00', $pagina);
    }

    public function test_si_nadie_debe_lo_dice(): void
    {
        $this->assertStringContainsString('Nadie te debe adelantos', $this->pagina());

        $this->descontado($this->adelanto($this->ana, '60.00'), '60.00');

        $this->assertStringContainsString('Nadie te debe adelantos', $this->pagina());
    }

    // ─────────────────────────── Quién debe y de qué ───────────────────────────

    public function test_cada_persona_dice_lo_que_debe_y_cada_adelanto_en_que_quincena_se_desconto(): void
    {
        $anticipo = $this->adelanto($this->ana, '60.00');
        $primera = $this->descontado($anticipo, '20.00', '2026-11-16');
        $segunda = $this->enBorrador($anticipo, '15.00', '2026-12-01');

        $pagina = $this->pagina();

        $this->assertStringContainsString('Ana Ficticio Debe $40.00 Ver adelantos', $pagina);
        // La cuenta en orden: lo entregado, lo descontado, lo que está en borrador y lo que queda.
        $this->assertStringContainsString(
            'Se le dio el 10/11/2026 $60.00'
            .' Se descontó: Segunda quincena de noviembre de 2026 − $20.00'
            .' En borrador: Primera quincena de diciembre de 2026 $15.00 Todavía no baja la deuda.'
            .' Queda por descontar $40.00'
            .' Recibo de prueba · Lo anotó Usuario de Prueba el 20/12/2026', $pagina);

        $this->actingAs($this->actor)->get(route('planilla.anticipos'))
            ->assertSee('href="'.route('planilla.show', $primera).'"', false)
            ->assertSee('href="'.route('planilla.show', $segunda).'"', false)
            ->assertSee('href="'.route('planilla.anticipos.comprobante', $anticipo).'"', false);
    }

    /** Con las mismas fechas que la quincena, sin esto se leería como el mismo descuento dos veces. */
    public function test_una_planilla_fuera_de_calendario_se_distingue_de_la_quincena_de_esas_fechas(): void
    {
        $anticipo = $this->adelanto($this->ana, '100.00');
        $this->descontado($anticipo, '60.00', '2026-12-16');
        $this->descontado($anticipo, '10.00', '2026-12-16', 'extraordinaria');

        $pagina = $this->pagina();
        $this->assertStringContainsString('Se descontó: Segunda quincena de diciembre de 2026 − $60.00', $pagina);
        $this->assertStringContainsString('Se descontó: Segunda quincena de diciembre de 2026 · Fuera de calendario − $10.00', $pagina);

        // Y si es un borrador el que no deja borrarlo, cuál de los dos es.
        $otro = $this->adelanto($this->bruno, '30.00');
        $this->enBorrador($otro, '30.00', '2026-12-01', 'extraordinaria');
        $this->borrar($otro)->assertSessionHasErrors(['borrar' => 'No se puede borrar: está puesto en el borrador de «Primera quincena de diciembre · Fuera de calendario». Sacalo de ahí primero.']);
    }

    /** La semana 53 de 2026 termina el 3 de enero de 2027. */
    public function test_la_semana_que_cruza_el_fin_de_anio_lleva_su_anio(): void
    {
        $this->travelTo('2027-01-05 10:00:00');
        $this->descontado($this->adelanto($this->ana, '60.00'), '20.00', '2026-12-28', tipo: 'semanal');

        $this->assertStringContainsString('Se descontó: Semana 53 de 2026 − $20.00', $this->pagina());
    }

    public function test_lo_que_estaba_en_una_planilla_anulada_se_dice_y_no_resta(): void
    {
        $anticipo = $this->adelanto($this->ana, '60.00');
        app(AnularPlanilla::class)->anular($this->actor, $this->descontado($anticipo, '20.00'), 'Se hizo con el período equivocado.');

        $this->assertStringContainsString(
            'Se anuló: Segunda quincena de noviembre de 2026 $20.00 Volvió a la deuda. Queda por descontar $60.00', $this->pagina());
    }

    public function test_quien_ya_no_trabaja_y_debe_tambien_sale_y_se_nota(): void
    {
        $this->adelanto($this->ana, '60.00');
        $this->ana->update(['activo' => false, 'baja_el' => '2026-12-05']);

        $pagina = $this->pagina();

        $this->assertStringContainsString('Te deben $60.00 1 persona', $pagina);
        $this->assertStringContainsString('Ana Ficticio Ya no trabaja desde el 05/12/2026 Debe $60.00', $pagina);
    }

    public function test_los_ya_descontados_van_plegados_al_final(): void
    {
        $saldado = $this->adelanto($this->ana, '20.00', '2026-10-05');
        $this->descontado($saldado, '20.00');
        $this->adelanto($this->ana, '60.00');
        $deBruno = $this->adelanto($this->bruno, '30.00', '2026-10-05');
        $this->descontado($deBruno, '30.00', '2026-12-01');

        $pagina = $this->pagina();

        // El de Ana, dentro de su fila, detrás del que debe; Bruno no debe nada: al final, plegado.
        // «Ver» es la única señal de que se abre: con la línea en flex no sale el triangulito.
        $this->assertStringContainsString('Te deben $60.00 1 persona', $pagina);
        $this->assertMatchesRegularExpression('/Ana Ficticio Debe \$60\.00 .*Queda por descontar \$60\.00 .*Los que ya no debe \(1\) Ver Se le dio el 05\/10\/2026 \$20\.00 .*Ya se descontó todo \$0\.00 .*Quienes ya no deben \(1\) Ver Bruno Ficticio No debe/', $pagina);
        $this->assertSame(2, substr_count((string) $this->get(route('planilla.anticipos'))->getContent(), '<details'));
    }

    public function test_la_pantalla_no_hace_una_consulta_por_fila(): void
    {
        $contar = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->actor)->get(route('planilla.anticipos'))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->descontado($this->adelanto($this->ana, '60.00'), '20.00', '2026-10-01');
        // La primera visita guarda en caché ajustes y permisos: se cuenta la segunda.
        $contar();
        $conUno = $contar();

        foreach (['Carla' => '2026-10-16', 'Diego' => '2026-11-01', 'Elena' => '2026-11-16', 'Fabio' => '2026-12-01'] as $nombre => $quincena) {
            $quien = $this->persona($nombre, 'FICTICIO-'.$nombre);
            $this->descontado($this->adelanto($quien, '60.00'), '20.00', $quincena);
            $this->adelanto($quien, '15.00');
        }

        $this->assertSame($conUno, $contar());
    }

    // ─────────────────────────── Dar un adelanto ───────────────────────────

    /** @return array<string, mixed> */
    private function formulario(array $cambios = []): array
    {
        return $cambios + [
            'clave' => (string) Str::uuid(), 'empleado' => (string) $this->ana->id, 'fecha' => '2026-12-20',
            'importe' => '50.00', 'moneda' => 'USD', 'referencia' => 'Recibo 148', 'descripcion' => 'Para la escuela',
        ];
    }

    private function dar(array $cambios = []): TestResponse
    {
        return $this->actingAs($this->actor)->from(route('planilla.anticipos'))
            ->post(route('planilla.anticipos.store', $this->ana), $this->formulario($cambios));
    }

    /** Con esto la pantalla dice «Ya debe $40.00; con este va a deber $90.00» y «Gana $225.00 por quincena». */
    public function test_el_formulario_sabe_lo_que_cada_quien_ya_debe_y_lo_que_gana_por_quincena(): void
    {
        config(['gastos.monedas' => ['USD', 'EUR']]);
        $this->descontado($this->adelanto($this->ana, '60.00'), '20.00');
        $this->adelanto($this->ana, '35.00', moneda: 'EUR');

        $this->actingAs($this->actor)->get(route('planilla.anticipos'))
            ->assertOk()
            ->assertSee('Dar un adelanto')
            // En la moneda del formulario: los euros no entran en la cuenta de dólares.
            ->assertViewHas('cuentaPorEmpleado', fn ($c) => collect($c)->all() === [
                $this->ana->id => ['debe' => 4000, 'gana' => 22500],
                $this->bruno->id => ['debe' => 0, 'gana' => 22500],
            ]);
    }

    public function test_quien_solo_mira_no_ve_el_formulario_y_sin_importes_no_entra(): void
    {
        $lector = User::factory()->create(['activo' => true]);
        $lector->syncPermissions([PermisoSistema::PlanillaVer->value, PermisoSistema::PlanillaSalarios->value]);
        $sinImportes = User::factory()->create(['activo' => true]);
        $sinImportes->syncPermissions([PermisoSistema::PlanillaVer->value, PermisoSistema::PlanillaGestionar->value]);

        $this->actingAs($lector)->get(route('planilla.anticipos'))->assertOk()
            ->assertDontSee('Dar un adelanto')->assertViewMissing('cuentaPorEmpleado');
        $this->actingAs($sinImportes)->get(route('planilla.anticipos'))->assertForbidden();
    }

    public function test_no_acepta_una_fecha_futura_y_el_dia_es_el_del_negocio(): void
    {
        // Las 9 de la noche del 20 en El Salvador ya son el 21 en la hora universal.
        config(['app.zona_negocio' => 'America/El_Salvador']);
        $this->travelTo(CarbonImmutable::parse('2026-12-21 03:00:00', 'UTC'));

        $this->actingAs($this->actor)->get(route('planilla.anticipos'))
            ->assertSee('type="date" value="2026-12-20" max="2026-12-20"', false);

        $this->dar(['fecha' => '2026-12-21'])
            ->assertSessionHasErrors(['fecha' => 'La fecha no puede ser futura: anotá el adelanto el día que lo entregás.']);
        $this->assertSame(0, PlanillaAnticipo::count());

        $this->dar(['fecha' => '2026-12-20'])->assertSessionHasNoErrors();
        $this->assertSame(1, PlanillaAnticipo::count());
    }

    public function test_si_hay_un_error_el_formulario_vuelve_abierto_con_lo_escrito(): void
    {
        $this->dar(['importe' => 'cincuenta', 'fecha' => '2026-12-18'])->assertRedirect(route('planilla.anticipos'));

        $this->actingAs($this->actor)->get(route('planilla.anticipos'))
            ->assertSee('Revisá estos datos. No se guardó nada.')
            ->assertSee('Escribí el adelanto con hasta dos decimales, sin comas.')
            ->assertSee('dando: true', false)
            ->assertSee("empleado: '".$this->ana->id."'", false)
            ->assertSee("importe: 'cincuenta'", false)
            ->assertSee('value="2026-12-18"', false)
            ->assertSee('value="Recibo 148"', false)
            ->assertSee('value="Para la escuela"', false);
    }

    public function test_con_gastos_apagado_no_se_habla_de_pagos_enlazados(): void
    {
        $this->adelanto($this->ana, '60.00');

        $this->actingAs($this->actor)->get(route('planilla.anticipos'))->assertOk()
            ->assertDontSee('¿Salió por un pago ya registrado?')
            ->assertDontSee('Sin pago enlazado')
            ->assertDontSee('Fuera del sistema');

        config(['gastos.enabled' => true]);

        $this->actingAs($this->actor)->get(route('planilla.anticipos'))->assertOk()
            ->assertSee('¿Salió por un pago ya registrado?')
            ->assertSee('Sin pago enlazado');
    }

    /**
     * Un doble toque con mala señal manda el mismo formulario dos veces a la vez: los dos miran
     * antes de que ninguno guarde y el índice único frena al segundo. Se imita con otro envío
     * que guarda justo antes de que este escriba.
     */
    private function otroEnvioGanaLaCarrera(array $fila): void
    {
        $guardar = fn () => DB::table('planilla_anticipos')->insert($fila + [
            'moneda' => 'USD', 'referencia' => 'Recibo 148', 'descripcion' => 'Para la escuela', 'registrado_por' => $this->actor->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $paso = 0;

        PlanillaAnticipo::creating(function () use (&$paso, $guardar) {
            $paso++ === 0 && $guardar();
        });
        // Lo de arriba quedó dentro de la transacción que choca y se deshace con ella: el del
        // otro envío ya está guardado de verdad.
        Event::listen(TransactionRolledBack::class, function () use (&$paso, $guardar) {
            $paso === 1 && $guardar();
            $paso++;
        });
    }

    public function test_dos_envios_a_la_vez_del_mismo_formulario_registran_uno_y_el_segundo_avisa_igual(): void
    {
        $clave = (string) Str::uuid();
        $this->otroEnvioGanaLaCarrera([
            'clave' => $clave, 'planilla_empleado_id' => $this->ana->id, 'fecha' => '2026-12-20', 'importe' => '50.00',
        ]);

        $this->dar(['clave' => $clave])
            ->assertRedirect(route('planilla.anticipos'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('planilla.aviso', 'Adelanto de $50.00 registrado para Ana Ficticio. Ahora debe $50.00.');

        $this->assertSame(1, PlanillaAnticipo::count());
    }

    public function test_si_el_que_gano_la_carrera_era_otro_adelanto_lo_dice_y_no_lo_da_por_registrado(): void
    {
        $clave = (string) Str::uuid();
        $this->otroEnvioGanaLaCarrera([
            'clave' => $clave, 'planilla_empleado_id' => $this->bruno->id, 'fecha' => '2026-12-20', 'importe' => '50.00',
        ]);

        $this->dar(['clave' => $clave])->assertSessionHasErrors('clave')->assertSessionMissing('planilla.aviso');

        $this->assertSame(1, PlanillaAnticipo::count());
    }

    // ─────────────────────────── El comprobante que se firma ───────────────────────────

    /**
     * La resta del papel: anterior + este = nuevo, y si ya se descontó algo, cuánto y cuánto
     * queda. En las dos copias, la que firma y la del archivo.
     */
    private function assertComprobante(PlanillaAnticipo $anticipo, string $anterior, string $este, string $nuevo, ?string $yaDescontado = null): void
    {
        $html = $this->actingAs($this->actor)->get(route('planilla.anticipos.comprobante', $anticipo))->assertOk()->getContent();
        $texto = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(preg_replace('/<[^>]+>/', ' $0', $html))));

        $this->assertSame(2, substr_count($texto,
            "Saldo pendiente anterior {$anterior} Este adelanto {$este} Nuevo saldo por descontar {$nuevo}"), $texto);
        $this->assertSame($yaDescontado === null ? 0 : 2, substr_count($texto, 'De ese saldo ya se descontaron'));

        if ($yaDescontado !== null) {
            $this->assertSame(2, substr_count($texto, 'De ese saldo ya se descontaron '.$yaDescontado));
        }
    }

    public function test_reimprimir_un_comprobante_no_cuenta_los_adelantos_que_se_dieron_despues(): void
    {
        $primero = $this->adelanto($this->ana, '60.00');
        $this->travel(5)->days();
        $segundo = $this->adelanto($this->ana, '40.00');

        $this->assertComprobante($primero, '0.00', '60.00', '60.00');
        $this->assertComprobante($segundo, '60.00', '40.00', '100.00');
    }

    public function test_si_despues_se_desconto_algo_el_comprobante_lo_dice_y_la_suma_cierra(): void
    {
        $primero = $this->adelanto($this->ana, '60.00');
        $this->travel(1)->hours();
        $this->descontado($primero, '20.00', '2026-11-16');
        $this->travel(1)->days();
        $segundo = $this->adelanto($this->ana, '40.00');

        // El día que se entregó: ya había devuelto 20 del primero.
        $this->assertComprobante($segundo, '40.00', '40.00', '80.00');

        $this->travelTo('2026-12-27 09:00:00');
        $this->descontado($segundo, '15.00', '2026-12-01');

        $this->assertComprobante($segundo, '40.00', '40.00', '80.00', 'USD 15.00. Al 27/12/2026 quedan USD 65.00 por descontar.');
        // El del primero tampoco cambia lo que decía: 0 + 60, y de eso ya van 20.
        $this->assertComprobante($primero, '0.00', '60.00', '60.00', 'USD 20.00. Al 27/12/2026 quedan USD 40.00 por descontar.');
    }

    public function test_el_comprobante_no_mezcla_monedas_ni_un_borrador(): void
    {
        config(['gastos.monedas' => ['USD', 'EUR']]);
        $this->adelanto($this->ana, '35.00', moneda: 'EUR');
        $this->adelanto($this->bruno, '10.00');
        $anticipo = $this->adelanto($this->ana, '60.00');
        $this->enBorrador($anticipo, '20.00');

        $this->assertComprobante($anticipo, '0.00', '60.00', '60.00');
    }

    // ─────────────────────────── Borrar uno mal anotado ───────────────────────────

    private const MOTIVO = 'Se anotó dos veces.';

    private function borrar(PlanillaAnticipo $anticipo, string $motivo = self::MOTIVO, ?User $quien = null): TestResponse
    {
        return $this->actingAs($quien ?? $this->actor)->from(route('planilla.anticipos'))
            ->delete(route('planilla.anticipos.destroy', $anticipo), ['borrar_adelanto' => $anticipo->id, 'motivo' => $motivo]);
    }

    public function test_uno_mal_anotado_se_borra_con_motivo_y_queda_constancia_de_lo_borrado(): void
    {
        $mal = $this->adelanto($this->ana, '60.00');
        $bien = $this->adelanto($this->ana, '40.00');

        $this->actingAs($this->actor)->get(route('planilla.anticipos'))
            ->assertSee('¿Borrar el adelanto de $60.00 de Ana Ficticio?')
            ->assertSee('Es el que se le dio el 10/11/2026.');

        $this->borrar($mal)->assertRedirect(route('planilla.anticipos'))->assertSessionHasNoErrors()
            ->assertSessionHas('planilla.aviso', 'Adelanto de $60.00 de Ana Ficticio borrado.');

        $this->assertSame([$bien->id], PlanillaAnticipo::pluck('id')->all());
        $this->assertStringContainsString('Te deben $40.00 1 persona', $this->pagina());

        // En Auditoría se lee de quién era, cuál y por qué: el adelanto ya no está para ir a verlo.
        // Sin el importe, que la ve quien no tiene permiso de sueldos: queda en los eventos, como
        // el de las planillas.
        $constancia = Activity::where('log_name', 'planilla')->where('description', 'like', 'borró un adelanto%')->sole();
        $this->assertSame('borró un adelanto de Ana Ficticio del 10/11/2026: Se anotó dos veces.', $constancia->description);
        $this->get(route('auditoria.index', ['log_name' => 'planilla']))->assertOk()->assertSee($constancia->description);
        $this->assertSame($this->actor->id, (int) $constancia->causer_id);
        $this->assertSame($mal->id, (int) $constancia->subject_id);
        $this->assertSame([
            'planilla_empleado_id' => $this->ana->id, 'persona' => 'Ana Ficticio', 'fecha' => '2026-11-10',
            'referencia' => 'Recibo de prueba', 'descripcion' => null, 'pago_id' => null,
            'registrado_por' => $this->actor->id, 'registrado_el' => '2026-12-20 10:00:00', 'motivo' => self::MOTIVO,
        ], $constancia->properties->all());
        $this->assertStringNotContainsString('60', (string) $constancia->properties->except('registrado_el'));

        $evento = DB::table('gastos_eventos')->where('accion', 'planilla_adelanto_borrado')->sole();
        $this->assertSame($this->actor->id, (int) $evento->usuario_id);
        $datos = json_decode($evento->datos, true);
        $this->assertSame([$mal->id, '60.00', 'USD', self::MOTIVO], [$datos['planilla_anticipo_id'], $datos['importe'], $datos['moneda'], $datos['motivo']]);
    }

    public function test_sin_motivo_no_se_borra_y_la_confirmacion_vuelve_abierta(): void
    {
        $anticipo = $this->adelanto($this->ana, '60.00');

        $this->borrar($anticipo, ' no ')->assertSessionHasErrors(['motivo' => 'Escribí por qué se borra, en una línea corta.']);

        $this->assertModelExists($anticipo);
        $this->actingAs($this->actor)->get(route('planilla.anticipos'))
            ->assertSee('show: true', false)
            ->assertSee('value="no"', false)
            // El otro formulario no se abre por este error.
            ->assertSee('dando: false', false);
    }

    public function test_borrar_pide_los_mismos_permisos_que_anotarlo(): void
    {
        $anticipo = $this->adelanto($this->ana, '60.00');

        foreach ([[PermisoSistema::PlanillaVer, PermisoSistema::PlanillaSalarios], [PermisoSistema::PlanillaVer, PermisoSistema::PlanillaGestionar]] as $permisos) {
            $quien = User::factory()->create(['activo' => true]);
            $quien->syncPermissions(array_column($permisos, 'value'));
            $this->borrar($anticipo, quien: $quien)->assertForbidden();
        }

        $this->assertModelExists($anticipo);

        $lector = User::factory()->create(['activo' => true]);
        $lector->syncPermissions([PermisoSistema::PlanillaVer->value, PermisoSistema::PlanillaSalarios->value]);
        $this->assertStringNotContainsString('orrar', $this->pagina($lector));
    }

    /** Ni en borrador, ni descontado, ni en una anulada: el descuento quedaría sin decir de qué era. */
    public function test_si_un_descuento_lo_menciona_no_se_borra_y_dice_por_que(): void
    {
        $casos = [
            'borrador' => fn (PlanillaAnticipo $a) => $this->enBorrador($a, '20.00', '2026-10-01'),
            'descontado' => fn (PlanillaAnticipo $a) => $this->descontado($a, '20.00', '2026-10-16'),
            'anulada' => fn (PlanillaAnticipo $a) => app(AnularPlanilla::class)->anular($this->actor, $this->descontado($a, '20.00', '2026-11-01'), 'Se hizo mal la quincena.'),
        ];
        $porQue = [
            'borrador' => 'No se puede borrar: está puesto en el borrador de «Primera quincena de octubre». Sacalo de ahí primero.',
            'descontado' => 'No se puede borrar: ya se descontó en una planilla.',
            'anulada' => 'No se puede borrar: lo menciona una planilla anulada.',
        ];

        foreach ($casos as $caso => $descontar) {
            $anticipo = $this->adelanto($this->ana, '60.00');
            $descontar($anticipo);

            $this->assertStringContainsString($porQue[$caso], $this->pagina(), $caso);
            $this->borrar($anticipo)->assertSessionHasErrors(['borrar' => $porQue[$caso]]);
            $this->assertModelExists($anticipo);
        }

        $this->assertStringNotContainsString('¿Borrar el adelanto', $this->pagina());
        $this->assertSame(0, Activity::where('description', 'like', 'borró un adelanto%')->count());
    }

    /** Se anotó mal, pero el pago está bien: revertirlo diría que ese dinero no se entregó. */
    public function test_enlazado_a_un_pago_bueno_se_borra_y_el_pago_queda_para_enlazarlo_bien(): void
    {
        config(['gastos.enabled' => true]);
        $pago = $this->pagoA('Ana Ficticio', '60.00');
        // Le faltó un cero al escribirlo.
        $mal = app(RegistrarAnticipo::class)->registrar($this->actor, $this->ana, [
            'fecha' => '2026-11-10', 'importe' => '6.00', 'moneda' => 'USD', 'pago_id' => $pago->id,
        ]);
        $ofrecidos = fn () => $this->actingAs($this->actor)->get(route('planilla.anticipos'))->assertOk()
            ->viewData('candidatosPorEmpleado')[$this->ana->id]->pluck('id')->all();
        $this->assertSame([], $ofrecidos());

        $this->borrar($mal)->assertSessionHasNoErrors();

        $this->assertModelMissing($mal);
        $this->assertNull($pago->fresh()->revertido_at);
        $this->assertSame([$pago->id], $ofrecidos());
        $this->dar(['fecha' => '2026-11-10', 'importe' => '60.00', 'pago_id' => (string) $pago->id])->assertSessionHasNoErrors();
        $this->assertSame([$pago->id, '60.00'], [PlanillaAnticipo::sole()->pago_id, (string) PlanillaAnticipo::sole()->importe]);
    }

    private function pagoA(string $beneficiario, string $importe): Pago
    {
        $gasto = Gasto::create([
            'clave' => (string) Str::uuid(), 'huella_peticion' => str_repeat('0', 64),
            'beneficiario' => $beneficiario, 'concepto' => 'Entrega de prueba', 'categoria' => 'Compras',
            'ambito' => 'empresarial', 'naturaleza' => 'operativo', 'moneda' => 'USD', 'importe' => $importe,
            'documentacion' => 'pendiente', 'responsable_id' => $this->actor->id, 'registrado_por' => $this->actor->id,
        ]);
        $cuota = $gasto->cuotas()->create(['numero' => 1, 'importe' => $importe, 'vence' => '2026-11-10']);

        return app(RegistrarPago::class)->registrar($this->actor, [
            'clave' => (string) Str::uuid(), 'importe' => $importe, 'fecha' => '2026-11-10', 'metodo' => 'efectivo',
            'pagado_por' => $this->actor->id, 'sin_comprobante' => 'Pago de prueba en caja.',
        ], [['cuota_id' => $cuota->id, 'importe' => $importe]]);
    }

    public function test_borrarlo_dos_veces_vuelve_a_la_lista_y_lo_dice(): void
    {
        $anticipo = $this->adelanto($this->ana, '60.00');

        $this->borrar($anticipo);
        $this->borrar($anticipo)->assertRedirect(route('planilla.anticipos'))->assertSessionHas('planilla.aviso', 'Ese adelanto ya estaba borrado.');

        $this->assertSame(1, Activity::where('description', 'like', 'borró un adelanto%')->count());
    }

    // ─────────────────────────── Borrarlo y descontarlo a la vez ───────────────────────────

    public function test_si_otra_pestania_lo_descuenta_justo_antes_no_se_borra(): void
    {
        $anticipo = $this->adelanto($this->ana, '60.00');

        // La página ofrecía borrarlo; mientras espera su turno, otra pestaña lo pone en un borrador.
        $this->alBloquear('planilla_anticipos', fn () => $this->enBorrador($anticipo, '20.00'));

        $this->borrar($anticipo)->assertSessionHasErrors(['borrar' => 'No se puede borrar: está puesto en el borrador de «Segunda quincena de noviembre». Sacalo de ahí primero.']);

        $this->assertModelExists($anticipo);
    }

    public function test_si_otra_pestania_lo_borra_justo_antes_no_se_descuenta(): void
    {
        $anticipo = $this->adelanto($this->ana, '60.00');
        $planilla = $this->enBorrador($anticipo, '15.00');
        $lineas = [['planilla_empleado_id' => $this->ana->id, 'salario' => '225.00', 'conceptos' => [[
            'tipo' => 'descuento', 'concepto' => 'Adelanto', 'importe' => '20.00', 'destino' => 'anticipo', 'planilla_anticipo_id' => $anticipo->id,
        ]]]];

        // Pasó la validación y, mientras tomaba la planilla, otra pestaña lo borró.
        $this->alBloquear('planillas', function () use ($anticipo) {
            DB::table('planilla_conceptos')->update(['planilla_anticipo_id' => null]);
            DB::table('planilla_anticipos')->where('id', $anticipo->id)->delete();
        });

        try {
            app(PrepararPlanilla::class)->guardarLineas($this->actor, $planilla, $lineas);
            $this->fail('No se puede descontar un adelanto que ya no existe.');
        } catch (ValidationException $e) {
            $this->assertSame(['Ana Ficticio: ese adelanto ya no está, lo borraron desde otra pantalla. Quitá ese descuento.'], $e->validator->errors()->all());
        }

        $this->assertSame(['15.00'], DB::table('planilla_conceptos')->pluck('importe')->map(fn ($i) => number_format((float) $i, 2, '.', ''))->all(), 'El borrador queda como estaba.');
    }

    /** Una pestaña abierta desde antes manda un adelanto que ya se borró: se dice en palabras. */
    public function test_descontar_uno_ya_borrado_lo_dice_en_palabras(): void
    {
        $anticipo = $this->adelanto($this->ana, '60.00');
        $this->borrar($anticipo);

        try {
            $this->enBorrador($anticipo, '20.00');
            $this->fail('No se puede descontar un adelanto que ya no existe.');
        } catch (ValidationException $e) {
            $this->assertSame(['Ese adelanto ya no está, lo borraron desde otra pantalla. Quitá ese descuento.'], $e->validator->errors()->all());
        }
    }

    /** En MySQL, lo que decide va con candado: sin él se lee la foto vieja y pasan los dos. */
    public function test_borrar_y_descontar_toman_el_mismo_adelanto_con_candado(): void
    {
        $anticipo = $this->adelanto($this->ana, '60.00');
        $sql = $this->consultasEnTransaccion();

        $this->enBorrador($anticipo, '20.00');
        $this->assertNotEmpty(array_filter($sql->getArrayCopy(), fn (array $q) => str_starts_with($q['sql'], 'select')
            && $this->nombra($q['sql'], 'planilla_anticipos') && $this->llevaCandado($q['sql'])), 'Descontar no toma el adelanto.');

        $sql->exchangeArray([]);
        $this->borrar($anticipo);

        $lecturas = array_values(array_filter(array_column($sql->getArrayCopy(), 'sql'), fn (string $q) => str_starts_with($q, 'select')));
        $this->assertTrue($this->nombra($lecturas[0], 'planilla_anticipos') && $this->llevaCandado($lecturas[0]), 'Lo primero es tomar el adelanto.');
        $this->assertTrue($this->nombra($lecturas[1], 'planilla_conceptos') && $this->llevaCandado($lecturas[1]), 'Los descuentos se leen con candado.');
    }

    /** Corre `$otra` una sola vez, justo cuando se toma con candado esa tabla. */
    private function alBloquear(string $tabla, \Closure $otra): void
    {
        $this->consultasConCandado();
        $hecho = false;

        DB::listen(function ($q) use (&$hecho, $tabla, $otra) {
            $sql = mb_strtolower($q->sql);

            if (! $hecho && str_starts_with($sql, 'select') && preg_match('/from [`"]'.$tabla.'[`"]/', $sql) === 1 && $this->llevaCandado($sql)) {
                $hecho = true;
                $otra();
            }
        });
    }

    // ─────────────────────────── La palabra es «adelanto» ───────────────────────────

    public function test_el_menu_y_la_pantalla_dicen_adelantos(): void
    {
        config(['gastos.enabled' => true]);
        $this->adelanto($this->ana, '60.00');

        $html = $this->actingAs($this->actor)->get(route('planilla.anticipos'))->assertOk()
            ->assertSee('>Adelantos</h1>', false)->getContent();
        $this->assertMatchesRegularExpression('#<a\s[^>]*href="[^"]*/planilla/anticipos"[^>]*>\s*(<[^>]*>\s*)*Adelantos#', $html);

        // Ni en el texto ni en lo que dice cada campo (los atributos y lo que escribe Alpine).
        // Afuera, solo el código y las direcciones /anticipos, que no se leen.
        $this->assertStringNotContainsStringIgnoringCase('anticipo', preg_replace(['#<script.*?</script>#s', '#/anticipos\b#'], '', $html));
    }

    /** Lo decía al revés: con los pagos apagados, Adelantos sigue funcionando. */
    public function test_apagar_los_pagos_de_planilla_no_apaga_adelantos_y_lo_dice(): void
    {
        $this->assertStringContainsString('Los adelantos se siguen anotando y descontando igual.', ModuloSistema::PlanillaPagos->alApagar());

        config(['planilla.pagos_enabled' => false]);
        $this->assertFalse(ModuloSistema::PlanillaPagos->activo());
        $this->dar()->assertSessionHasNoErrors();
        $this->assertStringContainsString('Te deben $50.00', $this->pagina());
    }
}

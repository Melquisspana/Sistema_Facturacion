<?php

namespace Tests\Feature\Planilla;

use App\Enums\PermisoSistema;
use App\Models\Planilla\Planilla;
use App\Models\Planilla\PlanillaConcepto;
use App\Models\Planilla\PlanillaEmpleado;
use App\Models\Planilla\PlanillaRentaAcumulado;
use App\Models\User;
use App\Services\Planilla\AltaEmpleado;
use App\Services\Planilla\BajaEmpleado;
use App\Services\Planilla\ConfirmarPlanilla;
use App\Services\Planilla\PrepararPlanilla;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * El recálculo de renta de junio y diciembre al generar la planilla, y la pantalla de
 * la renta antes del sistema que lo alimenta.
 *
 * Ana gana 1,000.00 al mes: 500.00 por quincena, ISSS 15.00, AFP 36.25, gravada
 * 448.75 y renta quincenal 30.23 (20 % de 1.13 = 0.23, más 30.00).
 */
class RentaRecalculoPlanillaTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private PlanillaEmpleado $ana;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-03 10:00:00');

        foreach (PermisoSistema::todos() as $permiso) {
            Permission::findOrCreate($permiso, 'web');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['planilla.enabled' => true, 'planilla.pagos_enabled' => true, 'gastos.enabled' => false]);

        $this->actor = User::factory()->create(['activo' => true]);
        $this->actor->syncPermissions(PermisoSistema::todos());

        $this->ana = $this->persona('Ana', true, 'FICTICIO-1');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function persona(string $nombre, bool $conDescuentos, string $dui): PlanillaEmpleado
    {
        return app(AltaEmpleado::class)->registrar($this->actor, [
            'nombres' => $nombre, 'apellidos' => 'Ficticia', 'documento_tipo' => 'pasaporte', 'dui' => $dui,
            'con_descuentos_ley' => $conDescuentos, 'alta_el' => '2026-01-01', 'sueldo_mensual' => '1000.00',
        ]);
    }

    /** @return array<string, string> */
    private function periodo(string $fecha): array
    {
        return ['tipo_periodo' => 'quincenal', 'fecha' => $fecha, 'clase' => 'regular', 'moneda' => 'USD', 'fecha_pago' => ''];
    }

    private function generar(string $fecha): Planilla
    {
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->periodo($fecha))->assertSessionHasNoErrors();

        return Planilla::latest('id')->firstOrFail();
    }

    private function renta(Planilla $planilla, PlanillaEmpleado $empleado): ?string
    {
        $concepto = PlanillaConcepto::where('ley', 'renta')
            ->whereHas('detalle', fn ($q) => $q->where('planilla_id', $planilla->id)->where('planilla_empleado_id', $empleado->id))
            ->first();

        return $concepto === null ? null : (string) $concepto->importe;
    }

    /** @param  array<string, string>  $cambios */
    private function confirmarAcumulado(array $cambios = []): TestResponse
    {
        return $this->actingAs($this->actor)->post(route('planilla.renta.store'), $cambios + [
            'planilla_empleado_id' => (string) $this->ana->id, 'anio' => '2026',
            'hasta' => '2026-10-31', 'gravado' => '8975.00', 'renta_retenida' => '604.60',
        ]);
    }

    // ─────────────────────── Al generar ───────────────────────

    public function test_sin_acumulado_confirmado_diciembre_no_se_genera_y_dice_quien_falta(): void
    {
        $this->actingAs($this->actor)->get(route('planilla.revisar', $this->periodo('2026-12-16')))
            ->assertOk()
            ->assertSee('Ana Ficticia')
            ->assertSee('falta confirmar lo gravado y la renta de 2026 antes del sistema')
            ->assertDontSee('Sí, generar la planilla');

        $this->actingAs($this->actor)->post(route('planilla.store'), $this->periodo('2026-12-16'))
            ->assertSessionHasErrors('reparos');

        $this->assertSame(0, Planilla::count());
    }

    public function test_las_demas_quincenas_no_cambian_ni_piden_acumulado(): void
    {
        foreach (['2026-11-16', '2026-12-01'] as $fecha) {
            $this->assertSame('30.23', $this->renta($this->generar($fecha), $this->ana));
        }
    }

    public function test_diciembre_recalcula_con_lo_confirmado_y_lo_del_sistema(): void
    {
        foreach (['2026-11-01', '2026-11-16', '2026-12-01'] as $fecha) {
            $this->generar($fecha);
        }

        // Enero a octubre: 20 quincenas de 448.75 y 30.23.
        $this->confirmarAcumulado()->assertSessionHasNoErrors();

        $this->actingAs($this->actor)->get(route('planilla.revisar', $this->periodo('2026-12-16')))
            ->assertOk()
            ->assertSee('recálculo de diciembre')
            ->assertSee('Sí, generar la planilla');

        // 24 × 448.75 = 10,770.00 del año: 20 % de 27.14 = 5.43, más 720.00 = 725.43;
        // menos 23 × 30.23 = 695.29 retenidos.
        $this->assertSame('30.14', $this->renta($this->generar('2026-12-16'), $this->ana));
    }

    public function test_el_recalculo_usa_el_isss_corregido_a_mano(): void
    {
        foreach (['2026-11-01', '2026-11-16', '2026-12-01'] as $fecha) {
            $this->generar($fecha);
        }
        $this->confirmarAcumulado()->assertSessionHasNoErrors();

        $diciembre = app(PrepararPlanilla::class)->abrir($this->actor, $this->periodo('2026-12-16'));
        $detalle = $diciembre->detalles()->sole();
        app(PrepararPlanilla::class)->guardarLineas($this->actor, $diciembre, [[
            'planilla_empleado_id' => $this->ana->id, 'salario' => (string) $detalle->salario,
            'conceptos' => $detalle->conceptos()->get()->map(fn ($c) => [
                'tipo' => $c->tipo, 'ley' => $c->ley, 'concepto' => $c->concepto, 'destino' => $c->destino, 'tercero' => $c->tercero,
                'importe' => $c->ley === 'isss' ? '10.00' : (string) $c->importe,
            ])->all(),
        ]]);

        // Esta quincena grava 500 − 10.00 − 36.25 = 453.75. Del año: 23 × 448.75 + 453.75 =
        // 10,775.00: 20 % de 32.14 = 6.43, más 720.00 = 726.43; menos 695.29 retenidos.
        $this->assertSame('31.14', $this->renta($diciembre, $this->ana));

        app(ConfirmarPlanilla::class)->confirmar($this->actor, $diciembre->fresh());
        $this->assertSame('31.14', $this->renta($diciembre, $this->ana));
    }

    public function test_junio_con_todo_el_semestre_en_el_sistema_no_pide_acumulado(): void
    {
        foreach (range(1, 6) as $mes) {
            $this->generar(sprintf('2026-%02d-01', $mes));

            if ($mes < 6) {
                $this->generar(sprintf('2026-%02d-16', $mes));
            }
        }

        // 12 × 448.75 = 5,385.00: 20 % de 13.56 = 2.71, más 360.00 = 362.71; menos
        // 11 × 30.23 = 332.53 retenidos.
        $this->assertSame('30.18', $this->renta($this->generar('2026-06-16'), $this->ana));
        $this->assertSame(0, PlanillaRentaAcumulado::count());
    }

    public function test_quien_va_sin_descuentos_no_frena_ni_lleva_renta(): void
    {
        $beto = $this->persona('Beto', false, 'FICTICIO-2');

        // Ana sin ninguna quincena en el sistema: 23 quincenas antes de la última.
        $this->confirmarAcumulado(['hasta' => '2026-12-15', 'gravado' => '10321.25', 'renta_retenida' => '695.29'])
            ->assertSessionHasNoErrors();

        $planilla = $this->generar('2026-12-16');

        $this->assertSame('30.14', $this->renta($planilla, $this->ana));
        $this->assertSame(0, PlanillaConcepto::whereNotNull('ley')
            ->whereHas('detalle', fn ($q) => $q->where('planilla_id', $planilla->id)->where('planilla_empleado_id', $beto->id))
            ->count());
    }

    public function test_lo_confirmado_con_un_hueco_antes_de_esta_quincena_frena(): void
    {
        // Confirmado hasta octubre, pero noviembre y la primera de diciembre no están.
        $this->confirmarAcumulado()->assertSessionHasNoErrors();

        $this->actingAs($this->actor)->get(route('planilla.revisar', $this->periodo('2026-12-16')))
            ->assertSee('después faltan quincenas en el sistema')
            ->assertDontSee('Sí, generar la planilla');

        $this->actingAs($this->actor)->post(route('planilla.store'), $this->periodo('2026-12-16'))
            ->assertSessionHasErrors('reparos');

        $this->assertSame(0, Planilla::count());
    }

    public function test_lo_confirmado_que_llega_hasta_esta_quincena_frena(): void
    {
        $this->confirmarAcumulado(['hasta' => '2026-12-20'])->assertSessionHasNoErrors();

        $this->actingAs($this->actor)->post(route('planilla.store'), $this->periodo('2026-12-16'))
            ->assertSessionHasErrors('reparos');

        $this->assertSame(0, Planilla::count());
    }

    // ─────────────────────── La pantalla ───────────────────────

    public function test_propone_el_sueldo_habitual_de_las_quincenas_que_faltan(): void
    {
        $this->persona('Beto', false, 'FICTICIO-2');

        // Sin quincenas en el sistema: 23 hasta el recálculo de diciembre.
        $this->actingAs($this->actor)->get(route('planilla.renta.index', ['anio' => 2026]))
            ->assertOk()
            ->assertSee('Ana Ficticia')
            ->assertSee('Falta confirmar')
            ->assertSee('value="2026-12-15"', false)
            ->assertSee('value="10321.25"', false)
            ->assertSee('value="695.29"', false)
            ->assertDontSee('Beto Ficticia');

        // Con noviembre en el sistema: 20, de enero a octubre.
        $this->generar('2026-11-01');

        $this->actingAs($this->actor)->get(route('planilla.renta.index', ['anio' => 2026]))
            ->assertSee('value="2026-10-31"', false)
            ->assertSee('value="8975.00"', false)
            ->assertSee('value="604.60"', false);
    }

    public function test_quien_se_dio_de_baja_en_el_ano_se_confirma_y_la_ultima_quincena_sale(): void
    {
        $vieja = $this->persona('Vieja', true, 'FICTICIO-3');
        $vieja->update(['alta_el' => '2025-01-01', 'activo' => false, 'baja_el' => '2025-12-31']);
        Carbon::setTestNow('2026-12-23 10:00:00');
        app(BajaEmpleado::class)->dar($this->actor, $this->ana, '2026-12-23', 'otro');

        // Sin su cifra la quincena no sale, y la pantalla que la pide la muestra.
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->periodo('2026-12-16'))->assertSessionHasErrors('reparos');
        $this->get(route('planilla.renta.index', ['anio' => 2026]))->assertOk()
            ->assertSee('Ana Ficticia')
            ->assertSee('Falta confirmar')
            ->assertDontSee('Vieja Ficticia');
        $this->confirmarAcumulado(['hasta' => '2026-12-15', 'gravado' => '10321.25', 'renta_retenida' => '695.29'])->assertSessionHasNoErrors();

        $this->assertNotNull($this->renta($this->generar('2026-12-16'), $this->ana));

        // La baja de 2025 se ve en su año.
        $this->get(route('planilla.renta.index', ['anio' => 2025]))->assertSee('Vieja Ficticia');
    }

    public function test_de_quien_se_fue_solo_aparece_quien_puede_estar_en_un_recalculo(): void
    {
        foreach (['Marzo' => '2026-03-31', 'Junio' => '2026-06-30', 'Julio' => '2026-07-02', 'Noviembre' => '2026-11-30', 'Diciembre' => '2026-12-01', 'Enero' => '2027-01-04'] as $nombre => $baja) {
            $this->persona($nombre, true, 'FICTICIO-'.$nombre)->update(['activo' => false, 'baja_el' => $baja]);
        }
        Carbon::setTestNow('2026-12-29 10:00:00');

        $personas = $this->actingAs($this->actor)->get(route('planilla.renta.index', ['anio' => 2026]))->assertOk()->viewData('personas');

        $this->assertSame(['Ana Ficticia', 'Diciembre Ficticia', 'Enero Ficticia', 'Junio Ficticia'], $personas->pluck('empleado.nombre')->all());
        // A quien se fue en junio se le propone hasta su recálculo, no el año entero.
        $this->assertSame(['2026-12-15', '2026-12-15', '2026-12-15', '2026-06-15'], $personas->pluck('propuesta.hasta')->all());
    }

    public function test_en_julio_aparece_quien_se_fue_antes_de_hacer_la_ultima_quincena_de_junio(): void
    {
        Carbon::setTestNow('2026-07-03 10:00:00');
        app(BajaEmpleado::class)->dar($this->actor, $this->ana, '2026-07-02', 'otro');

        // La quincena la pide, así que la pantalla la tiene que mostrar.
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->periodo('2026-06-16'))->assertSessionHasErrors('reparos');
        $persona = $this->get(route('planilla.renta.index'))->assertOk()->viewData('personas')->sole();
        $this->assertSame('2026-06-15', $persona['propuesta']['hasta']);

        // 11 quincenas de 448.75 y 30.23: lo que se propone, confirmado, la destraba.
        $this->confirmarAcumulado(['hasta' => '2026-06-15', 'gravado' => '4936.25', 'renta_retenida' => '332.53'])->assertSessionHasNoErrors();
        $this->assertSame('30.18', $this->renta($this->generar('2026-06-16'), $this->ana));
    }

    public function test_lo_confirmado_de_un_ano_se_sigue_viendo_aunque_cambie_la_fecha_de_ingreso(): void
    {
        $this->confirmarAcumulado(['hasta' => '2026-12-15'])->assertSessionHasNoErrors();
        Carbon::setTestNow('2027-01-05 10:00:00');
        // Se fue el 31/12, volvió el 5 y su ficha lleva el ingreso nuevo.
        $this->ana->update(['alta_el' => '2027-01-05']);

        $persona = $this->actingAs($this->actor)->get(route('planilla.renta.index', ['anio' => 2026]))->assertOk()
            ->assertSee('Guardar cambios')->viewData('personas')->sole();

        $this->assertSame($this->ana->id, $persona['empleado']->id);
        $this->assertSame('8975.00', (string) $persona['confirmada']->gravado);
    }

    public function test_en_enero_abre_en_el_ano_que_se_cierra_y_desde_febrero_en_el_nuevo(): void
    {
        Carbon::setTestNow('2027-01-01 00:01:00');
        $nueva = $this->persona('Nueva', true, 'FICTICIO-4');
        $nueva->update(['alta_el' => '2027-01-01']);

        $this->actingAs($this->actor)->get(route('planilla.renta.index'))->assertOk()
            ->assertViewHas('anio', 2026)
            ->assertViewHas('anios', [2025, 2026, 2027])
            ->assertSee('Ana Ficticia')
            // Quien entró en 2027 no tiene nada que confirmar de 2026.
            ->assertDontSee('Nueva Ficticia');
        $this->get(route('planilla.renta.index', ['anio' => 2027]))->assertViewHas('anio', 2027)->assertSee('Nueva Ficticia');

        Carbon::setTestNow('2027-02-01 00:01:00');
        $this->get(route('planilla.renta.index'))->assertViewHas('anio', 2027);
    }

    public function test_confirmar_guarda_una_por_ano_y_la_bitacora_no_lleva_importes(): void
    {
        $this->confirmarAcumulado()->assertRedirect(route('planilla.renta.index', ['anio' => 2026]));
        $this->confirmarAcumulado(['gravado' => '9000.00'])->assertSessionHasNoErrors();

        $fila = PlanillaRentaAcumulado::sole();
        $this->assertSame('9000.00', (string) $fila->gravado);
        $this->assertSame('604.60', (string) $fila->renta_retenida);
        $this->assertSame($this->actor->id, $fila->registrado_por);

        $actividades = Activity::where('log_name', 'planilla')->orderBy('id')->get();
        $this->assertSame(['confirmó la renta antes del sistema', 'corrigió la renta antes del sistema'], $actividades->pluck('description')->all());

        foreach ($actividades as $actividad) {
            // MySQL guarda el JSON con las claves en otro orden: se compara sin orden.
            $this->assertEquals(['planilla_empleado_id' => $this->ana->id, 'anio' => 2026], $actividad->properties->all());
        }

        $this->actingAs($this->actor)->get(route('planilla.renta.index', ['anio' => 2026]))
            ->assertSee('Confirmada')
            ->assertSee('Guardar cambios');
    }

    public function test_valida_lo_que_se_confirma(): void
    {
        $beto = $this->persona('Beto', false, 'FICTICIO-2');

        $this->confirmarAcumulado(['planilla_empleado_id' => (string) $beto->id])->assertSessionHasErrors('planilla_empleado_id');
        $this->confirmarAcumulado(['hasta' => '2025-12-31'])->assertSessionHasErrors('hasta');
        $this->confirmarAcumulado(['renta_retenida' => '9000.00'])->assertSessionHasErrors('renta_retenida');
        $this->confirmarAcumulado(['gravado' => '1,000'])->assertSessionHasErrors('gravado');
        $this->confirmarAcumulado(['anio' => '2027', 'hasta' => '2027-01-31'])->assertSessionHasErrors('anio');

        $this->assertSame(0, PlanillaRentaAcumulado::count());
    }

    public function test_sin_permiso_de_salarios_o_de_gestionar_no_entra(): void
    {
        foreach (['planilla.salarios', 'planilla.gestionar'] as $falta) {
            $usuario = User::factory()->create(['activo' => true]);
            $usuario->syncPermissions(array_values(array_diff(PermisoSistema::todos(), [$falta])));

            $this->actingAs($usuario)->get(route('planilla.renta.index'))->assertForbidden();
            $this->actingAs($usuario)->post(route('planilla.renta.store'), [
                'planilla_empleado_id' => (string) $this->ana->id, 'anio' => '2026',
                'hasta' => '2026-10-31', 'gravado' => '8975.00', 'renta_retenida' => '604.60',
            ])->assertForbidden();
        }

        $this->assertSame(0, PlanillaRentaAcumulado::count());
    }
}

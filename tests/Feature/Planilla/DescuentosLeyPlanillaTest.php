<?php

namespace Tests\Feature\Planilla;

use App\Enums\PermisoSistema;
use App\Models\Gastos\Gasto;
use App\Models\Planilla\Planilla;
use App\Models\Planilla\PlanillaDetalle;
use App\Models\Planilla\PlanillaEmpleado;
use App\Models\Planilla\PlanillaObligacionTercero;
use App\Models\User;
use App\Services\Planilla\AltaEmpleado;
use App\Services\Planilla\ConfirmarPlanilla;
use App\Services\Planilla\GenerarPlanilla;
use App\Services\Planilla\PrepararPlanilla;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DescuentosLeyPlanillaTest extends TestCase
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
        config(['planilla.enabled' => true]);

        $this->actor = User::factory()->create(['activo' => true]);
        $this->actor->syncPermissions(PermisoSistema::todos());
    }

    private function persona(string $nombre, bool $conDescuentos, string $dui, string $sueldo = '408.80'): PlanillaEmpleado
    {
        return app(AltaEmpleado::class)->registrar($this->actor, [
            'nombres' => $nombre, 'apellidos' => 'Ficticia', 'documento_tipo' => 'pasaporte', 'dui' => $dui,
            'con_descuentos_ley' => $conDescuentos, 'alta_el' => '2026-01-01', 'sueldo_mensual' => $sueldo,
        ]);
    }

    private function abrir(string $tipo = 'quincenal', string $clase = 'regular', string $fecha = '2026-11-02'): Planilla
    {
        return app(PrepararPlanilla::class)->abrir($this->actor, [
            'tipo_periodo' => $tipo, 'fecha' => $fecha, 'clase' => $clase, 'moneda' => 'USD', 'fecha_pago' => '2026-11-16',
        ]);
    }

    private function detalleDe(Planilla $planilla, PlanillaEmpleado $e): PlanillaDetalle
    {
        return PlanillaDetalle::where('planilla_id', $planilla->id)->where('planilla_empleado_id', $e->id)->firstOrFail();
    }

    /** Lo que mandaría el formulario, tal como está guardado. */
    private function linea(PlanillaDetalle $detalle, array $cambios = []): array
    {
        return array_replace([
            'planilla_empleado_id' => $detalle->planilla_empleado_id,
            'salario' => (string) $detalle->salario,
            'conceptos' => $detalle->conceptos()->get()->map(fn ($c) => [
                'tipo' => $c->tipo, 'ley' => $c->ley, 'concepto' => $c->concepto, 'importe' => (string) $c->importe,
                'destino' => $c->destino, 'tercero' => $c->tercero,
            ])->all(),
        ], $cambios);
    }

    private function importes(PlanillaDetalle $detalle): array
    {
        return $detalle->conceptos()->whereNotNull('ley')->pluck('importe', 'ley')->map(fn ($v) => (string) $v)->all();
    }

    public function test_al_abrir_solo_quien_va_con_descuentos_los_lleva(): void
    {
        $con = $this->persona('Ana', true, 'FICTICIO-1');
        $sin = $this->persona('Bea', false, 'FICTICIO-2');

        $planilla = $this->abrir();

        $this->assertSame(['isss' => '6.13', 'afp' => '14.82', 'renta' => '0.00'], $this->importes($this->detalleDe($planilla, $con)));
        $this->assertSame([], $this->importes($this->detalleDe($planilla, $sin)));
        $this->assertSame('183.45', (string) $this->detalleDe($planilla, $con)->a_pagar);
        $this->assertSame('204.40', (string) $this->detalleDe($planilla, $sin)->a_pagar);
    }

    public function test_el_formulario_no_le_puede_meter_descuentos_a_quien_va_sin_ellos(): void
    {
        $sin = $this->persona('Bea', false, 'FICTICIO-2');
        $planilla = $this->abrir();

        app(PrepararPlanilla::class)->guardarLineas($this->actor, $planilla, [[
            'planilla_empleado_id' => $sin->id, 'salario' => '204.40', 'conceptos' => [
                ['tipo' => 'descuento', 'ley' => 'isss', 'concepto' => 'ISSS', 'importe' => '6.13'],
            ],
        ]]);

        $this->assertSame([], $this->importes($this->detalleDe($planilla, $sin)));
    }

    public function test_cambiar_el_salario_recalcula_lo_que_nadie_toco(): void
    {
        $con = $this->persona('Ana', true, 'FICTICIO-1');
        $planilla = $this->abrir();

        app(PrepararPlanilla::class)->guardarLineas($this->actor, $planilla, [
            $this->linea($this->detalleDe($planilla, $con), ['salario' => '300.00']),
        ]);

        // 3 % de 300 = 9.00; 7.25 % = 21.75.
        $this->assertSame(['isss' => '9.00', 'afp' => '21.75', 'renta' => '0.00'], $this->importes($this->detalleDe($planilla, $con)));
    }

    public function test_una_correccion_a_mano_se_respeta_y_queda_constancia_sin_importes(): void
    {
        $con = $this->persona('Ana', true, 'FICTICIO-1');
        $planilla = $this->abrir();
        $detalle = $this->detalleDe($planilla, $con);
        $linea = $this->linea($detalle);
        $linea['conceptos'][0]['importe'] = '7.77';

        app(PrepararPlanilla::class)->guardarLineas($this->actor, $planilla, [$linea]);

        $isss = $this->detalleDe($planilla, $con)->conceptos()->where('ley', 'isss')->first();
        $this->assertSame('7.77', (string) $isss->importe);
        $this->assertSame('6.13', (string) $isss->importe_calculado);
        $this->assertTrue($isss->corregidoAMano());

        $actividad = Activity::where('description', 'corrigió a mano un descuento de ley')->sole();
        $this->assertStringNotContainsString('7.77', json_encode($actividad->properties));

        // Guardar otra vez sin tocar nada no vuelve a registrarlo, y un salario nuevo no la pisa.
        app(PrepararPlanilla::class)->guardarLineas($this->actor, $planilla, [$this->linea($this->detalleDe($planilla, $con), ['salario' => '300.00'])]);

        $isss = $this->detalleDe($planilla, $con)->conceptos()->where('ley', 'isss')->first();
        $this->assertSame('7.77', (string) $isss->importe);
        $this->assertSame('9.00', (string) $isss->importe_calculado);
        $this->assertSame(1, Activity::where('description', 'corrigió a mano un descuento de ley')->count());
    }

    /** La línea guardada con el ISSS corregido a mano y lo demás como lo propuso el sistema. */
    private function conIsssCorregido(Planilla $planilla, PlanillaEmpleado $e, string $isss): void
    {
        $linea = $this->linea($this->detalleDe($planilla, $e));
        $i = array_search('isss', array_column($linea['conceptos'], 'ley'), true);
        $linea['conceptos'][$i]['importe'] = $isss;

        app(PrepararPlanilla::class)->guardarLineas($this->actor, $planilla, [$linea]);
    }

    public function test_la_renta_de_la_quincena_sale_del_isss_corregido_a_mano(): void
    {
        $ana = $this->persona('Ana', true, 'FICTICIO-1', '800.00');
        $planilla = $this->abrir();

        // Quincena de 400.00: ISSS 12.00, AFP 29.00; gravado 359.00 → 8.83 + 10 % × 84.00 = 17.23.
        $this->assertSame(['isss' => '12.00', 'afp' => '29.00', 'renta' => '17.23'], $this->importes($this->detalleDe($planilla, $ana)));

        $this->conIsssCorregido($planilla, $ana, '6.00');

        // Se descuentan 6.00 de ISSS: gravado 400 − 6 − 29 = 365.00 → 8.83 + 10 % × 90.00 = 17.83.
        $this->assertSame(['isss' => '6.00', 'afp' => '29.00', 'renta' => '17.83'], $this->importes($this->detalleDe($planilla, $ana)));
        $this->assertSame([], app(PrepararPlanilla::class)->reparosParaConfirmar($planilla->fresh()));

        // Confirmar no la vuelve a la cuenta con el ISSS propuesto.
        app(ConfirmarPlanilla::class)->confirmar($this->actor, $planilla->fresh());

        $this->assertSame(['isss' => '6.00', 'afp' => '29.00', 'renta' => '17.83'], $this->importes($this->detalleDe($planilla, $ana)));
        $this->assertSame('347.17', (string) $this->detalleDe($planilla, $ana)->a_pagar);
        $this->assertDatabaseHas('planilla_obligaciones_terceros', ['planilla_id' => $planilla->id, 'tercero' => 'Ministerio de Hacienda', 'importe' => '17.83']);
    }

    public function test_la_renta_de_la_mensual_sale_del_isss_corregido_a_mano(): void
    {
        $ana = $this->persona('Ana', true, 'FICTICIO-1', '800.00');
        $mes = $this->abrir('mensual');

        // Mensual de 800.00: ISSS 24.00, AFP 58.00; gravado 718.00 → tabla mensual 17.67 + 10 % × 168.00 = 34.47.
        $this->assertSame(['isss' => '24.00', 'afp' => '58.00', 'renta' => '34.47'], $this->importes($this->detalleDe($mes, $ana)));

        $this->conIsssCorregido($mes, $ana, '12.00');

        // Gravado 800 − 12 − 58 = 730.00 → 17.67 + 10 % × 180.00 = 35.67.
        $this->assertSame(['isss' => '12.00', 'afp' => '58.00', 'renta' => '35.67'], $this->importes($this->detalleDe($mes, $ana)));

        app(ConfirmarPlanilla::class)->confirmar($this->actor, $mes->fresh());

        $this->assertSame(['isss' => '12.00', 'afp' => '58.00', 'renta' => '35.67'], $this->importes($this->detalleDe($mes, $ana)));
    }

    /**
     * Lo confirmado antes de estos arreglos queda como se firmó: ni la renta nueva, ni la
     * confirmación con huella, ni la quincena que sigue lo recalculan.
     */
    public function test_una_planilla_ya_confirmada_no_se_recalcula_ni_se_toca(): void
    {
        $ana = $this->persona('Ana', true, 'FICTICIO-1', '800.00');
        $primera = $this->abrir();
        $this->conIsssCorregido($primera, $ana, '6.00');
        app(ConfirmarPlanilla::class)->confirmar($this->actor, $primera->fresh());

        // Como quedó confirmada con la regla de antes: la renta con el ISSS propuesto, 17.23.
        $detalle = $this->detalleDe($primera, $ana);
        $detalle->conceptos()->where('ley', 'renta')->update(['importe' => '17.23', 'importe_calculado' => '17.23']);
        $detalle->update(['descuentos' => '52.23', 'a_pagar' => '347.77']);

        $foto = function () use ($primera, $ana) {
            $d = $this->detalleDe($primera, $ana);
            $gastos = PlanillaDetalle::where('planilla_id', $primera->id)->pluck('gasto_id')
                ->merge(PlanillaObligacionTercero::where('planilla_id', $primera->id)->pluck('gasto_id'));

            return [$this->importes($d), (string) $d->a_pagar, (string) $d->descuentos, $primera->fresh()->estado,
                Gasto::whereIn('id', $gastos)->orderBy('id')->pluck('importe')->map(fn ($v) => (string) $v)->all()];
        };
        $antes = $foto();
        $this->assertSame(['isss' => '6.00', 'afp' => '29.00', 'renta' => '17.23'], $antes[0]);

        // Verla, imprimirla, un «Sí, generar» repetido con una huella vieja, guardar encima y
        // generar la quincena siguiente del mismo mes.
        $this->actingAs($this->actor)->get(route('planilla.show', $primera))->assertOk();
        $this->actingAs($this->actor)->get(route('planilla.impresos', $primera))->assertOk();
        $this->actingAs($this->actor)->get(route('planilla.confirmar.revisar', $primera))->assertRedirect(route('planilla.show', $primera));
        $this->actingAs($this->actor)->post(route('planilla.confirmar', $primera), ['huella' => str_repeat('0', 64)])->assertSessionHasNoErrors();
        $this->actingAs($this->actor)->put(route('planilla.guardar', $primera), ['lineas' => [$this->linea($this->detalleDe($primera, $ana))]])
            ->assertSessionHasErrors('estado');
        app(ConfirmarPlanilla::class)->confirmar($this->actor, $this->abrir('quincenal', 'regular', '2026-11-16')->fresh());

        $this->assertSame($antes, $foto());
    }

    public function test_viaticos_no_suman_a_la_base_y_comision_si(): void
    {
        $con = $this->persona('Ana', true, 'FICTICIO-1');
        $planilla = $this->abrir();
        $detalle = $this->detalleDe($planilla, $con);
        $linea = $this->linea($detalle, ['salario' => '200.00']);
        $linea['conceptos'][] = ['tipo' => 'ingreso', 'concepto' => 'Viáticos', 'importe' => '50.00'];
        $linea['conceptos'][] = ['tipo' => 'ingreso', 'concepto' => 'Comisión', 'importe' => '100.00'];

        app(PrepararPlanilla::class)->guardarLineas($this->actor, $planilla, [$linea]);

        // Base 300.00: 3 % = 9.00.
        $this->assertSame('9.00', $this->importes($this->detalleDe($planilla, $con))['isss']);
    }

    public function test_confirmar_crea_las_obligaciones_de_ley_sin_renta_en_cero(): void
    {
        $this->persona('Ana', true, 'FICTICIO-1');
        $this->persona('Cruz', true, 'FICTICIO-3');
        $planilla = $this->abrir();

        app(ConfirmarPlanilla::class)->confirmar($this->actor, $planilla->fresh());

        $terceros = PlanillaObligacionTercero::where('planilla_id', $planilla->id)->pluck('importe', 'tercero')->map(fn ($v) => (string) $v)->all();
        $this->assertSame(['AFP' => '29.64', 'ISSS' => '12.26'], collect($terceros)->sortKeys()->all());
    }

    public function test_sueldo_alto_confirma_la_renta_al_ministerio(): void
    {
        $this->persona('Ana', true, 'FICTICIO-1', '2000.00');
        $planilla = $this->abrir();

        app(ConfirmarPlanilla::class)->confirmar($this->actor, $planilla->fresh());

        // Quincena 1000.00: renta 122.98 (ver DescuentosLeyTest).
        $this->assertDatabaseHas('planilla_obligaciones_terceros', ['tercero' => 'Ministerio de Hacienda', 'importe' => '122.98']);
    }

    public function test_isss_en_cero_no_deja_confirmar(): void
    {
        $con = $this->persona('Ana', true, 'FICTICIO-1');
        $planilla = $this->abrir();
        $linea = $this->linea($this->detalleDe($planilla, $con));
        $linea['conceptos'][0]['importe'] = '0.00';

        app(PrepararPlanilla::class)->guardarLineas($this->actor, $planilla, [$linea]);

        $reparos = app(PrepararPlanilla::class)->reparosParaConfirmar($planilla->fresh());
        $this->assertStringContainsString('falta el importe de ISSS', implode(' ', $reparos));
    }

    public function test_sin_tasas_vigentes_frena_y_no_calcula_con_cero(): void
    {
        config(['planilla_descuentos.versiones' => []]);
        $con = $this->persona('Ana', true, 'FICTICIO-1');
        $planilla = $this->abrir();

        $this->assertSame([], $this->importes($this->detalleDe($planilla, $con)));
        $this->assertStringContainsString('No hay tasas', implode(' ', app(PrepararPlanilla::class)->reparosParaConfirmar($planilla->fresh())));

        $this->expectException(ValidationException::class);
        app(ConfirmarPlanilla::class)->confirmar($this->actor, $planilla->fresh());
    }

    public function test_planilla_semanal_y_extraordinaria_no_calculan(): void
    {
        $con = $this->persona('Ana', true, 'FICTICIO-1');

        $this->assertSame([], $this->importes($this->detalleDe($this->abrir('semanal'), $con)));
        $this->assertSame([], $this->importes($this->detalleDe($this->abrir('quincenal', 'extraordinaria'), $con)));
    }

    public function test_la_planilla_mensual_paga_el_sueldo_completo_con_sus_descuentos(): void
    {
        $con = $this->persona('Ana', true, 'FICTICIO-1', '1200.00');
        $sin = $this->persona('Bea', false, 'FICTICIO-2', '450.00');

        $mes = $this->abrir('mensual');

        // El sueldo del mes entero, no la mitad.
        $this->assertSame('1200.00', (string) $this->detalleDe($mes, $con)->salario);
        // ISSS: 3 % del tope mensual entero, 1,000.00 = 30.00. AFP: 7.25 % de 1,200.00 = 87.00.
        // Renta, tabla mensual: 1,200 − 30 − 87 = 1,083.00 en el tramo III:
        // 60.00 + 20 % × (1,083.00 − 895.24) = 60.00 + 37.552 = 97.55.
        $this->assertSame(['isss' => '30.00', 'afp' => '87.00', 'renta' => '97.55'], $this->importes($this->detalleDe($mes, $con)));
        $this->assertSame('985.45', (string) $this->detalleDe($mes, $con)->a_pagar);
        // Sin descuentos: el mes entero en bruto.
        $this->assertSame([], $this->importes($this->detalleDe($mes, $sin)));
        $this->assertSame('450.00', (string) $this->detalleDe($mes, $sin)->a_pagar);
    }

    public function test_la_mensual_de_junio_recalcula_la_renta_con_las_mensuales_del_ano(): void
    {
        $con = app(AltaEmpleado::class)->registrar($this->actor, [
            'nombres' => 'Ana', 'apellidos' => 'Ficticia', 'documento_tipo' => 'pasaporte', 'dui' => 'FICTICIO-1',
            'con_descuentos_ley' => true, 'alta_el' => '2026-01-01', 'sueldo_mensual' => '1200.00', 'sueldo_desde' => '2026-01-01',
        ]);

        foreach (['01', '02', '03', '04', '05'] as $mes) {
            app(GenerarPlanilla::class)->generar($this->actor, ['tipo_periodo' => 'mensual', 'fecha' => '2026-'.$mes.'-01', 'clase' => 'regular', 'moneda' => 'USD']);
        }

        $junio = app(GenerarPlanilla::class)->generar($this->actor, ['tipo_periodo' => 'mensual', 'fecha' => '2026-06-01', 'clase' => 'regular', 'moneda' => 'USD']);

        // Gravado de cada mes 1,083.00; en seis meses 6,498.00. Tabla semestral, tramo III:
        // 360.00 + 20 % × (6,498.00 − 5,371.44) = 585.31. Ya retenido: 5 × 97.55 = 487.75.
        // En junio: 585.31 − 487.75 = 97.56.
        $this->assertSame('confirmada', $junio->fresh()->estado);
        $this->assertSame('97.56', $this->importes($this->detalleDe($junio, $con))['renta']);
    }

    public function test_la_misma_persona_no_cobra_dos_veces_en_planillas_regulares(): void
    {
        $this->persona('Ana', true, 'FICTICIO-1');
        $quincena = $this->abrir();
        $mes = $this->abrir('mensual');

        $this->assertStringContainsString('fechas que se cruzan', implode(' ', app(PrepararPlanilla::class)->reparosParaConfirmar($quincena->fresh())));
        $this->assertStringContainsString('fechas que se cruzan', implode(' ', app(PrepararPlanilla::class)->reparosParaConfirmar($mes->fresh())));
    }

    public function test_una_extraordinaria_con_las_mismas_fechas_solo_avisa(): void
    {
        $this->persona('Bea', false, 'FICTICIO-2');
        $quincena = $this->abrir();
        $extra = $this->abrir('quincenal', 'extraordinaria');

        $this->assertStringNotContainsString('fechas que se cruzan', implode(' ', app(PrepararPlanilla::class)->reparosParaConfirmar($extra->fresh())));
        // La otra, en palabras como el título de la revisión, y de cuál de las dos se habla.
        $avisos = fn (Planilla $p) => app(PrepararPlanilla::class)->avisosParaConfirmar($p->fresh(), true);
        $this->assertContains('Bea Ficticia ya está en la planilla «Primera quincena de noviembre» de esas mismas fechas.', $avisos($extra));
        $this->assertContains('Bea Ficticia ya está en la planilla «Primera quincena de noviembre · Fuera de calendario» de esas mismas fechas.', $avisos($quincena));
    }

    public function test_una_planilla_anulada_no_cuenta_como_cruce(): void
    {
        $this->persona('Bea', false, 'FICTICIO-2');
        $this->abrir()->update(['estado' => 'anulada']);
        $mes = $this->abrir('mensual');

        $this->assertStringNotContainsString('fechas que se cruzan', implode(' ', app(PrepararPlanilla::class)->reparosParaConfirmar($mes->fresh())));
    }

    public function test_avisos_de_correccion_recortan_importes_sin_permiso(): void
    {
        $con = $this->persona('Ana', true, 'FICTICIO-1');
        $planilla = $this->abrir();
        $linea = $this->linea($this->detalleDe($planilla, $con));
        $linea['conceptos'][0]['importe'] = '7.77';
        app(PrepararPlanilla::class)->guardarLineas($this->actor, $planilla, [$linea]);

        $preparar = app(PrepararPlanilla::class);
        $this->assertStringContainsString('7.77', implode(' ', $preparar->avisosParaConfirmar($planilla->fresh(), true)));

        $sinImportes = implode(' ', $preparar->avisosParaConfirmar($planilla->fresh(), false));
        $this->assertStringContainsString('ISSS corregido a mano', $sinImportes);
        $this->assertStringNotContainsString('7.77', $sinImportes);
    }

    public function test_el_recibo_no_imprime_una_renta_en_cero(): void
    {
        $this->persona('Ana', true, 'FICTICIO-1');
        $planilla = $this->abrir();

        $respuesta = $this->actingAs($this->actor)->get(route('planilla.impresos', ['planilla' => $planilla, 'formato' => 'recibo']));

        $respuesta->assertOk()->assertSee('ISSS')->assertDontSee('Renta');
    }

    public function test_la_pantalla_de_preparar_muestra_la_propuesta(): void
    {
        $this->persona('Ana', true, 'FICTICIO-1');
        $planilla = $this->abrir();

        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()->assertSee('Propuesta del sistema')->assertSee('ISSS');
    }
}

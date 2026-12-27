<?php

namespace Tests\Feature\Planilla;

use App\Enums\PermisoSistema;
use App\Models\Planilla\Planilla;
use App\Models\Planilla\PlanillaAnticipo;
use App\Models\Planilla\PlanillaEmpleado;
use App\Models\User;
use App\Services\Planilla\AltaEmpleado;
use App\Services\Planilla\AnularPlanilla;
use App\Services\Planilla\GenerarPlanilla;
use App\Services\Planilla\PrepararPlanilla;
use App\Services\Planilla\QuincenaQueToca;
use App\Services\Planilla\RegistrarAnticipo;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Qué quincena toca hacer, cuándo se paga y desde cuándo se avisa (regla del dueño, 26/12/2026): se
 * paga el 15 y el último día del mes; si cae domingo, el sábado; se avisa dos días de
 * trabajo antes, y el sábado se trabaja. Las fechas esperadas salen del calendario.
 * Datos ficticios.
 */
class QuincenaQueTocaTest extends TestCase
{
    use GeneraDesdePreparar;
    use RefreshDatabase;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (PermisoSistema::todos() as $permiso) {
            Permission::findOrCreate($permiso, 'web');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['planilla.enabled' => true, 'planilla.pagos_enabled' => false, 'gastos.enabled' => false]);

        $this->actor = User::factory()->create(['activo' => true]);
        $this->actor->syncPermissions(PermisoSistema::todos());
    }

    /** Sin descuentos de ley: 450.00 al mes son 225.00 por quincena. */
    private function persona(string $nombre = 'Ana', string $documento = 'FICTICIO-1', string $alta = '2026-01-01'): PlanillaEmpleado
    {
        return app(AltaEmpleado::class)->registrar($this->actor, [
            'nombres' => $nombre, 'apellidos' => 'Ficticia', 'documento_tipo' => 'pasaporte', 'dui' => $documento,
            'con_descuentos_ley' => false, 'alta_el' => $alta, 'sueldo_mensual' => '450.00',
            'sueldo_desde' => $alta, 'confirmar_bajo_minimo' => true,
        ]);
    }

    /** Genera la quincena de esa fecha. Con un adelanto por descontar queda en borrador. */
    private function generar(string $fecha, array $extra = []): Planilla
    {
        return app(GenerarPlanilla::class)->generar($this->actor, $extra + [
            'tipo_periodo' => 'quincenal', 'fecha' => $fecha, 'clase' => 'regular', 'moneda' => 'USD', 'fecha_pago' => '',
        ]);
    }

    private function adelanto(PlanillaEmpleado $empleado, string $importe = '50.00', string $fecha = '2026-11-20'): void
    {
        app(RegistrarAnticipo::class)->registrar($this->actor, $empleado, [
            'fecha' => $fecha, 'importe' => $importe, 'moneda' => 'USD', 'referencia' => 'recibo de prueba',
        ]);
    }

    private function toca(): ?array
    {
        return app(QuincenaQueToca::class)->buscar();
    }

    // ─────────────────────── Cuándo se paga y cuándo se avisa ───────────────────────

    /** @return array<string, array{string, string, string, string, string, string}> */
    public static function calendario(): array
    {
        return [
            // hoy, período, desde, hasta, se paga, se avisa desde
            'el 15 en viernes' => ['2027-01-02', '2027-01-Q1', '2027-01-01', '2027-01-15', '2027-01-15', '2027-01-13'],
            'el 15 en domingo: el sábado' => ['2026-11-03', '2026-11-Q1', '2026-11-01', '2026-11-15', '2026-11-14', '2026-11-12'],
            'el 15 en lunes: el aviso salta el domingo' => ['2027-11-03', '2027-11-Q1', '2027-11-01', '2027-11-15', '2027-11-15', '2027-11-12'],
            'mes de 31, en jueves' => ['2026-12-20', '2026-12-Q2', '2026-12-16', '2026-12-31', '2026-12-31', '2026-12-29'],
            'mes de 31, en domingo: el sábado' => ['2027-01-16', '2027-01-Q2', '2027-01-16', '2027-01-31', '2027-01-30', '2027-01-28'],
            'mes de 31, en martes: el aviso es el sábado' => ['2027-08-20', '2027-08-Q2', '2027-08-16', '2027-08-31', '2027-08-31', '2027-08-28'],
            'mes de 30, en viernes' => ['2027-04-20', '2027-04-Q2', '2027-04-16', '2027-04-30', '2027-04-30', '2027-04-28'],
            'febrero de 28, en domingo: el sábado' => ['2027-02-20', '2027-02-Q2', '2027-02-16', '2027-02-28', '2027-02-27', '2027-02-25'],
            'febrero de 29, en martes' => ['2028-02-20', '2028-02-Q2', '2028-02-16', '2028-02-29', '2028-02-29', '2028-02-26'],
        ];
    }

    #[DataProvider('calendario')]
    public function test_dice_la_quincena_cuando_se_paga_y_desde_cuando_avisar(string $hoy, string $periodo, string $desde, string $hasta, string $pago, string $aviso): void
    {
        $this->persona();
        $this->travelTo($hoy.' 10:00:00');

        $toca = $this->toca();

        $this->assertSame([$periodo, $desde, $hasta], [$toca['periodo'], $toca['desde'], $toca['hasta']]);
        $this->assertSame($pago, $toca['fecha_pago']->toDateString());
        $this->assertSame($aviso, $toca['avisar_desde']->toDateString());
        $this->assertSame('falta', $toca['estado']);
        $this->assertNull($toca['planilla']);
        $this->assertFalse($toca['avisar']);
        $this->assertFalse($toca['atrasada']);
    }

    public function test_la_nombra_en_palabras(): void
    {
        $this->persona();

        $this->travelTo('2026-12-20 10:00:00');
        $this->assertSame('Segunda quincena de diciembre', $this->toca()['nombre']);

        $this->travelTo('2027-01-02 10:00:00');
        $this->assertSame('Primera quincena de enero', $this->toca()['nombre']);
    }

    // ─────────────────────── Desde cuándo se avisa ───────────────────────

    public function test_avisa_desde_dos_dias_de_trabajo_antes_y_dice_cuando_ya_se_paso(): void
    {
        $this->persona();
        // Una planilla de antes: la de diciembre sigue saliendo en enero si nadie la hace.
        $this->travelTo('2026-12-15 10:00:00');
        $this->generar('2026-12-01');

        foreach ([
            // día => [avisar, atrasada]
            '2026-12-28' => [false, false],
            '2026-12-29' => [true, false],
            '2026-12-31' => [true, false],
            '2027-01-01' => [true, true],
        ] as $dia => $esperado) {
            $this->travelTo($dia.' 10:00:00');
            $toca = $this->toca();

            $this->assertSame('2026-12-Q2', $toca['periodo'], $dia);
            $this->assertSame($esperado, [$toca['avisar'], $toca['atrasada']], $dia);
        }
    }

    public function test_el_dia_es_el_de_el_salvador_aunque_el_servidor_este_en_otra_hora(): void
    {
        $this->persona();

        // El miércoles 13/01 se empieza a avisar. En El Salvador son seis horas menos que en UTC.
        $this->travelTo(CarbonImmutable::parse('2027-01-13 05:59:00', 'UTC'));
        $this->assertFalse($this->toca()['avisar'], 'Todavía es martes 12, 23:59.');

        $this->travelTo(CarbonImmutable::parse('2027-01-13 06:00:00', 'UTC'));
        $this->assertTrue($this->toca()['avisar'], 'Ya es miércoles 13, 00:00.');
    }

    public function test_el_cambio_de_anio_es_a_la_medianoche_de_el_salvador(): void
    {
        $this->persona();

        $this->travelTo(CarbonImmutable::parse('2027-01-01 05:59:00', 'UTC'));
        $this->assertSame('2026-12-Q2', $this->toca()['periodo']);

        $this->travelTo(CarbonImmutable::parse('2027-01-01 06:00:00', 'UTC'));
        $this->assertSame('2027-01-Q1', $this->toca()['periodo']);
    }

    // ─────────────────────── Falta, a medias o lista ───────────────────────

    public function test_confirmada_esta_lista_y_ya_no_avisa(): void
    {
        $this->persona();
        $this->travelTo('2026-12-30 10:00:00');
        $planilla = $this->generar('2026-12-16');

        $toca = $this->toca();

        $this->assertSame(['2026-12-Q2', 'lista', false], [$toca['periodo'], $toca['estado'], $toca['avisar']]);
        $this->assertTrue($planilla->is($toca['planilla']));
    }

    public function test_lista_no_queda_atrasada_aunque_pase_el_dia_de_pago(): void
    {
        $this->persona();
        // El domingo 31/01, con la planilla hecha y pagada el sábado 30.
        $this->travelTo('2027-01-31 10:00:00');
        $this->generar('2027-01-16');

        $this->assertSame(['lista', false, false], [$this->toca()['estado'], $this->toca()['avisar'], $this->toca()['atrasada']]);
    }

    public function test_un_borrador_esta_a_medias_y_sigue_avisando(): void
    {
        $this->adelanto($this->persona());
        $this->travelTo('2026-12-30 10:00:00');
        $borrador = $this->generar('2026-12-16');
        $this->assertSame('borrador', $borrador->estado);

        $toca = $this->toca();

        $this->assertSame(['a_medias', true], [$toca['estado'], $toca['avisar']]);
        $this->assertTrue($borrador->is($toca['planilla']));
    }

    public function test_anulada_vuelve_a_faltar_y_rehecha_esta_lista(): void
    {
        $this->persona();
        $this->travelTo('2026-12-30 10:00:00');
        $anulada = $this->generar('2026-12-16');
        app(AnularPlanilla::class)->anular($this->actor, $anulada, 'Se generó con el sueldo equivocado');

        $toca = $this->toca();
        $this->assertSame(['2026-12-Q2', 'falta', true, null], [$toca['periodo'], $toca['estado'], $toca['avisar'], $toca['planilla']]);

        $nueva = $this->generar('2026-12-16');
        $this->assertSame('lista', $this->toca()['estado']);
        $this->assertTrue($nueva->is($this->toca()['planilla']));
    }

    public function test_solo_cuenta_la_quincena_normal_de_todos(): void
    {
        $this->persona();
        $this->travelTo('2026-12-30 10:00:00');
        $this->generar('2026-12-16', ['clase' => 'extraordinaria']);
        $this->generar('2026-12-16', ['tipo_periodo' => 'mensual']);

        $this->assertSame(['2026-12-Q2', 'falta'], [$this->toca()['periodo'], $this->toca()['estado']]);
    }

    public function test_muestra_la_fecha_de_pago_que_se_le_puso_a_la_planilla(): void
    {
        $this->persona();
        $this->travelTo('2026-12-29 10:00:00');
        $this->generar('2026-12-16', ['fecha_pago' => '2026-12-30']);

        $this->assertSame('2026-12-30', $this->toca()['fecha_pago']->toDateString());
    }

    // ─────────────────────── La quincena anterior ───────────────────────

    public function test_la_anterior_sin_hacer_sale_primero_si_ya_habia_planillas(): void
    {
        $this->persona();
        $this->travelTo('2026-12-15 10:00:00');
        $this->generar('2026-12-01');

        // Primer día del año: falta la segunda de diciembre.
        $this->travelTo('2027-01-01 10:00:00');
        $toca = $this->toca();
        $this->assertSame(['2026-12-Q2', 'falta', true, true], [$toca['periodo'], $toca['estado'], $toca['avisar'], $toca['atrasada']]);
        $this->assertSame('2026-12-31', $toca['fecha_pago']->toDateString());

        // Hecha, toca la de enero.
        $this->generar('2026-12-16');
        $this->assertSame(['2027-01-Q1', 'falta', false], [$this->toca()['periodo'], $this->toca()['estado'], $this->toca()['avisar']]);
    }

    public function test_sin_planillas_de_antes_la_anterior_no_se_reclama(): void
    {
        $this->persona();
        $this->travelTo('2027-01-02 10:00:00');

        $this->assertSame('2027-01-Q1', $this->toca()['periodo']);

        // Tampoco si la primera de todas es la de ahora.
        $this->generar('2027-01-01');
        $this->assertSame(['2027-01-Q1', 'lista'], [$this->toca()['periodo'], $this->toca()['estado']]);
    }

    public function test_la_anterior_a_medias_sale_primero_aunque_sea_la_primera_de_todas(): void
    {
        $this->adelanto($this->persona());
        $this->travelTo('2026-12-30 10:00:00');
        $borrador = $this->generar('2026-12-16');

        $this->travelTo('2027-01-04 10:00:00');

        $this->assertSame(['2026-12-Q2', 'a_medias'], [$this->toca()['periodo'], $this->toca()['estado']]);
        $this->assertTrue($borrador->is($this->toca()['planilla']));
    }

    public function test_solo_se_mira_una_quincena_para_atras(): void
    {
        $this->persona();
        $this->travelTo('2026-11-15 10:00:00');
        $this->generar('2026-11-01');

        // Faltan la segunda de noviembre y la primera de diciembre: sale la de diciembre.
        $this->travelTo('2026-12-18 10:00:00');
        $this->assertSame('2026-12-Q1', $this->toca()['periodo']);
    }

    // ─────────────────────── Las personas ───────────────────────

    public function test_sin_personas_activas_no_toca_nada(): void
    {
        $this->travelTo('2026-12-30 10:00:00');
        $this->assertNull($this->toca());

        $this->persona()->update(['activo' => false, 'baja_el' => '2026-10-31']);
        $this->assertNull($this->toca());
    }

    public function test_no_reclama_la_anterior_si_nadie_habia_entrado_todavia(): void
    {
        $vieja = $this->persona();
        $this->travelTo('2026-12-15 10:00:00');
        $this->generar('2026-12-01');
        $vieja->update(['activo' => false, 'baja_el' => '2026-12-15']);

        $this->travelTo('2027-01-05 10:00:00');
        $this->persona('Bea', 'FICTICIO-2', '2027-01-04');

        $this->assertSame('2027-01-Q1', $this->toca()['periodo']);
    }

    public function test_cuenta_las_personas_con_adelanto_por_descontar(): void
    {
        $ana = $this->persona();
        $bea = $this->persona('Bea', 'FICTICIO-2');
        $this->persona('Caro', 'FICTICIO-3');
        $this->travelTo('2026-12-20 10:00:00');
        $this->assertSame(0, $this->toca()['con_adelanto']);

        // Dos adelantos de la misma persona son una persona.
        $this->adelanto($ana);
        $this->adelanto($ana, '20.00', '2026-12-10');
        $this->adelanto($bea);

        $this->assertSame(2, $this->toca()['con_adelanto']);
    }

    /** Con el borrador a medias: el adelanto que ya está puesto en su línea no queda por descontar. */
    public function test_no_cuenta_el_adelanto_que_el_borrador_ya_descuenta(): void
    {
        $ana = $this->persona();
        $bea = $this->persona('Bea', 'FICTICIO-2');
        $this->adelanto($ana);
        $this->adelanto($bea);
        $this->travelTo('2026-12-30 10:00:00');
        $borrador = $this->generar('2026-12-16');
        $this->assertSame(2, $this->toca()['con_adelanto']);

        // Una parte del de Ana: ya se decidió cuánto esta vez.
        $linea = fn (PlanillaEmpleado $quien, array $adelantos) => [
            'planilla_empleado_id' => $quien->id, 'salario' => '225.00', 'conceptos' => array_map(fn (int $id) => [
                'tipo' => 'descuento', 'concepto' => 'Adelanto', 'importe' => '10.00', 'destino' => 'anticipo', 'planilla_anticipo_id' => $id,
            ], $adelantos),
        ];
        $primero = PlanillaAnticipo::where('planilla_empleado_id', $ana->id)->sole()->id;
        app(PrepararPlanilla::class)->guardarLineas($this->actor, $borrador, [$linea($ana, [$primero]), $linea($bea, [])]);
        $this->assertSame(1, $this->toca()['con_adelanto']);

        // Le dieron otro después: ese sí falta.
        $this->adelanto($ana, '20.00', '2026-12-29');
        $this->assertSame(2, $this->toca()['con_adelanto']);

        // En la quincena que sigue vuelve a contar: el borrador no devolvió nada.
        $this->travelTo('2027-01-13 10:00:00');
        $this->assertSame(['2027-01-Q1', 2], [app(QuincenaQueToca::class)->deHoy()['periodo'], app(QuincenaQueToca::class)->deHoy()['con_adelanto']]);
    }

    public function test_no_cuenta_el_adelanto_ya_devuelto_ni_el_de_quien_no_entra(): void
    {
        $ana = $this->persona();
        $this->persona('Bea', 'FICTICIO-2');
        $seFue = $this->persona('Caro', 'FICTICIO-3');
        $this->adelanto($seFue);
        $seFue->update(['activo' => false, 'baja_el' => '2026-11-30']);

        $this->travelTo('2026-12-14 10:00:00');
        $this->adelanto($ana);
        $planilla = $this->generar('2026-12-01');
        $anticipo = PlanillaAnticipo::where('planilla_empleado_id', $ana->id)->sole();
        $this->generarDesdePreparar($this->actor, $planilla, [[
            'planilla_empleado_id' => $ana->id, 'salario' => '225.00', 'conceptos' => [[
                'tipo' => 'descuento', 'concepto' => 'Anticipo', 'importe' => '50.00',
                'destino' => 'anticipo', 'planilla_anticipo_id' => $anticipo->id,
            ]],
        ]])->assertSessionHasNoErrors();
        $this->assertSame('confirmada', $planilla->fresh()->estado);

        $this->travelTo('2026-12-20 10:00:00');
        $this->assertSame(['2026-12-Q2', 0], [$this->toca()['periodo'], $this->toca()['con_adelanto']]);
    }
}

<?php

namespace Tests\Feature\Planilla;

use App\Enums\PermisoSistema;
use App\Models\Planilla\Planilla;
use App\Models\Planilla\PlanillaAnticipo;
use App\Models\Planilla\PlanillaEmpleado;
use App\Models\User;
use App\Services\Planilla\AltaEmpleado;
use App\Services\Planilla\AnularPlanilla;
use App\Services\Planilla\ConfirmarPlanilla;
use App\Services\Planilla\GenerarPlanilla;
use App\Services\Planilla\PrepararPlanilla;
use App\Services\Planilla\RegistrarAnticipo;
use App\Services\Planilla\TotalesPlanilla;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Lo que comprobó el probador de «Descontar todo» y «Adelantos» (27/12/2026): quién puede qué,
 * que el total cierre al centavo y que descontar no mueva ISSS, AFP ni renta. Datos ficticios.
 */
class AdelantosProbadorTest extends TestCase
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
        config(['planilla.enabled' => true, 'planilla.pagos_enabled' => false, 'gastos.enabled' => false]);
        $this->travelTo('2027-01-13 10:00:00');

        $this->actor = User::factory()->create(['activo' => true]);
        $this->actor->syncPermissions(PermisoSistema::todos());
    }

    private function persona(string $nombre, bool $conLey = true): PlanillaEmpleado
    {
        return app(AltaEmpleado::class)->registrar($this->actor, [
            'nombres' => $nombre, 'apellidos' => 'Ficticio', 'documento_tipo' => 'pasaporte', 'dui' => 'FICTICIO-'.$nombre,
            'con_descuentos_ley' => $conLey, 'alta_el' => '2026-01-01', 'sueldo_mensual' => '1450.00',
            'sueldo_desde' => '2026-01-01', 'confirmar_bajo_minimo' => true,
        ]);
    }

    private function adelanto(PlanillaEmpleado $quien, string $importe): PlanillaAnticipo
    {
        return app(RegistrarAnticipo::class)->registrar($this->actor, $quien, ['fecha' => '2026-12-12', 'importe' => $importe, 'moneda' => 'USD']);
    }

    /** @return array<string, string> */
    private function quincena(string $fecha = '2027-01-01'): array
    {
        return ['tipo_periodo' => 'quincenal', 'fecha' => $fecha, 'clase' => 'regular', 'moneda' => 'USD', 'fecha_pago' => '2027-01-15'];
    }

    /**
     * La quincena en borrador, con sus líneas tal como las manda «Preparar» y esos descuentos
     * agregados al final, como hace «Descontar todo».
     *
     * @param  array<int, string>  $descuentos  importe por id de adelanto
     */
    private function descontando(array $descuentos, string $fecha = '2027-01-01'): Planilla
    {
        $planilla = app(GenerarPlanilla::class)->generar($this->actor, $this->quincena($fecha), true)->load('detalles.conceptos');
        $lineas = $planilla->detalles->map(fn ($d) => [
            'planilla_empleado_id' => $d->planilla_empleado_id, 'salario' => (string) $d->salario,
            'conceptos' => [
                ...$d->conceptos->map(fn ($c) => $c->only(['tipo', 'concepto', 'importe', 'ley', 'destino', 'tercero']))->all(),
                ...PlanillaAnticipo::where('planilla_empleado_id', $d->planilla_empleado_id)->findMany(array_keys($descuentos))->map(fn ($a) => [
                    'tipo' => 'descuento', 'concepto' => 'Adelanto', 'importe' => $descuentos[$a->id], 'destino' => 'anticipo', 'planilla_anticipo_id' => $a->id,
                ])->all(),
            ],
        ])->all();

        return app(PrepararPlanilla::class)->guardarLineas($this->actor, $planilla, $lineas)->fresh(['detalles.conceptos']);
    }

    /** @return array<string, TestResponse> */
    private function intentarTodo(User $quien, PlanillaEmpleado $persona, PlanillaAnticipo $anticipo): array
    {
        $this->actingAs($quien);

        return [
            'ver' => $this->get(route('planilla.anticipos')),
            'comprobante' => $this->get(route('planilla.anticipos.comprobante', $anticipo)),
            'dar' => $this->post(route('planilla.anticipos.store', $persona), ['clave' => (string) Str::uuid(), 'fecha' => '2027-01-13', 'importe' => '5.00', 'moneda' => 'USD']),
            'cambiar_antes' => $this->post(route('planilla.store'), $this->quincena() + ['accion' => 'preparar']),
            'borrar' => $this->delete(route('planilla.anticipos.destroy', $anticipo), ['motivo' => 'Se anotó mal.']),
        ];
    }

    /** @return array<string, array{list<PermisoSistema>, list<string>}> */
    public static function permisos(): array
    {
        [$ver, $gestionar, $salarios] = [PermisoSistema::PlanillaVer, PermisoSistema::PlanillaGestionar, PermisoSistema::PlanillaSalarios];

        return [
            'sin nada de planilla' => [[], []],
            'solo entrar' => [[$ver], []],
            'hacer planillas sin ver importes' => [[$ver, $gestionar], []],
            'ver importes sin hacer planillas' => [[$ver, $salarios], ['ver', 'comprobante']],
            'los dos, sin entrar al módulo' => [[$gestionar, $salarios], []],
            'todo' => [[$ver, $gestionar, $salarios], ['ver', 'comprobante', 'dar', 'cambiar_antes', 'borrar']],
        ];
    }

    /**
     * @param  list<PermisoSistema>  $permisos
     * @param  list<string>  $puede
     */
    #[DataProvider('permisos')]
    public function test_cada_accion_pide_su_permiso_en_el_servidor(array $permisos, array $puede): void
    {
        $ana = $this->persona('Ana');
        $anticipo = $this->adelanto($ana, '40.35');
        $quien = User::factory()->create(['activo' => true]);
        $quien->syncPermissions(array_column($permisos, 'value'));

        foreach ($this->intentarTodo($quien, $ana, $anticipo) as $accion => $respuesta) {
            in_array($accion, $puede, true)
                ? $this->assertLessThan(400, $respuesta->status(), $accion)
                : $this->assertSame(403, $respuesta->status(), $accion);
        }

        $this->assertSame(in_array('borrar', $puede, true) ? 0 : 1, PlanillaAnticipo::whereKey($anticipo->id)->count());
        $this->assertSame(in_array('dar', $puede, true) ? 1 : 0, PlanillaAnticipo::where('importe', '5.00')->count());
        $this->assertSame(in_array('cambiar_antes', $puede, true) ? 1 : 0, Planilla::count());
    }

    public function test_con_planilla_apagada_no_existe_nada_de_adelantos(): void
    {
        $ana = $this->persona('Ana');
        $anticipo = $this->adelanto($ana, '40.35');
        config(['planilla.enabled' => false]);

        foreach ($this->intentarTodo($this->actor, $ana, $anticipo) as $accion => $respuesta) {
            $this->assertSame(404, $respuesta->status(), $accion);
        }

        $this->assertSame([$anticipo->id], PlanillaAnticipo::pluck('id')->all());
    }

    /** Con todo mezclado: sin tocar, una parte, en borrador, anulado, saldado y quien ya se fue. */
    public function test_el_total_es_la_suma_de_lo_pendiente_al_centavo(): void
    {
        [$ana, $bruno, $carla, $diego] = array_map($this->persona(...), ['Ana', 'Bruno', 'Carla', 'Diego']);
        $parte = $this->adelanto($ana, '40.35');
        $sinTocar = $this->adelanto($ana, '0.01');
        $saldado = $this->adelanto($bruno, '25.10');
        $anulado = $this->adelanto($carla, '333.33');
        $deBaja = $this->adelanto($diego, '1250.99');

        $anulada = app(ConfirmarPlanilla::class)->confirmar($this->actor, $this->descontando([$anulado->id => '333.33']));
        app(AnularPlanilla::class)->anular($this->actor, $anulada->fresh(), 'Se hizo con los días mal.');
        app(ConfirmarPlanilla::class)->confirmar($this->actor, $this->descontando([$parte->id => '13.37', $saldado->id => '25.10']));
        $this->travelTo('2027-01-28 10:00:00');
        $this->descontando([$parte->id => '26.98', $deBaja->id => '100.00'], '2027-01-16');
        $diego->update(['activo' => false, 'baja_el' => '2027-01-20']);

        // 40.35 − 13.37 = 26.98 · 0.01 · 333.33 · 1,250.99. El borrador no baja nada.
        $pendientes = fn () => PlanillaAnticipo::orderBy('id')->get()->map(fn (PlanillaAnticipo $a) => $a->pendiente())->all();
        $this->assertSame([2698, 1, 0, 33333, 125099], $pendientes());

        $this->actingAs($this->actor)->get(route('planilla.anticipos'))->assertOk()
            ->assertViewHas('total', ['USD' => array_sum($pendientes())])
            ->assertSeeInOrder(['Te deben', '$1,611.31', '3 personas', 'Ana Ficticio', 'Debe $26.99', 'Carla Ficticio', 'Debe $333.33', 'Diego Ficticio', 'Debe $1,250.99', 'Quienes ya no deben (1)', 'Bruno Ficticio']);
    }

    /** Descontar un adelanto baja lo que se le entrega, y nada más. */
    public function test_descontar_no_mueve_isss_afp_ni_renta(): void
    {
        $ana = $this->persona('Ana');
        $anticipo = $this->adelanto($ana, '40.35');
        $cuentas = function (Planilla $planilla): array {
            $detalle = $planilla->load('detalles.conceptos')->detalles->sole();

            return [
                'ley' => $detalle->conceptos->whereNotNull('ley')->pluck('importe', 'ley')->map(fn ($i) => (string) $i)->all(),
                'totales' => app(TotalesPlanilla::class)->deDetalle($detalle),
            ];
        };

        $sin = $cuentas($this->descontando([]));
        Planilla::sole()->detalles->each->delete();
        Planilla::query()->delete();
        $con = $cuentas($this->descontando([$anticipo->id => '40.35']));

        // 725.00 por quincena: ISSS 3 % con tope de 15.00, AFP 7.25 % y renta del tramo II.
        $this->assertSame(['isss' => '15.00', 'afp' => '52.56'], array_intersect_key($sin['ley'], ['isss' => 1, 'afp' => 1]));
        $this->assertGreaterThan(0, (float) $sin['ley']['renta']);
        $this->assertSame($sin['ley'], $con['ley']);
        $this->assertSame(72500, $con['totales']['total_ingresos']);
        $this->assertSame($sin['totales']['a_terceros'], $con['totales']['a_terceros']);
        $this->assertSame(4035, $con['totales']['anticipos']);
        $this->assertSame($sin['totales']['a_pagar'] - 4035, $con['totales']['a_pagar']);
    }
}

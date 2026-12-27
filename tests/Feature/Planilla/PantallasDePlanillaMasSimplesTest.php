<?php

namespace Tests\Feature\Planilla;

use App\Enums\PermisoSistema;
use App\Models\Planilla\Planilla;
use App\Models\User;
use App\Services\Planilla\AltaEmpleado;
use App\Services\Planilla\GenerarPlanilla;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * La lista de Planillas dice cada quincena en palabras, y las pantallas de generar no llevan lo
 * que nadie usa (26/12/2026). Datos ficticios.
 */
class PantallasDePlanillaMasSimplesTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (PermisoSistema::todos() as $permiso) {
            Permission::findOrCreate($permiso, 'web');
        }

        config(['planilla.enabled' => true, 'planilla.pagos_enabled' => false, 'gastos.enabled' => false]);

        $this->actor = $this->usuario(PermisoSistema::todos());

        app(AltaEmpleado::class)->registrar($this->actor, [
            'nombres' => 'Ana', 'apellidos' => 'Ficticia', 'documento_tipo' => 'pasaporte', 'dui' => 'FICTICIO-1',
            'con_descuentos_ley' => false, 'alta_el' => '2026-01-01', 'sueldo_mensual' => '450.00',
            'sueldo_desde' => '2026-01-01', 'confirmar_bajo_minimo' => true,
        ]);

        $this->travelTo('2026-12-10 10:00:00');
    }

    /** @param  array<int, string>  $permisos */
    private function usuario(array $permisos): User
    {
        $usuario = User::factory()->create(['activo' => true]);
        $usuario->syncPermissions($permisos);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $usuario->fresh();
    }

    private function generar(string $tipo, string $fecha, string $clase = 'regular', string $pago = ''): Planilla
    {
        return app(GenerarPlanilla::class)->generar($this->actor, [
            'tipo_periodo' => $tipo, 'fecha' => $fecha, 'clase' => $clase, 'moneda' => 'USD', 'fecha_pago' => $pago,
        ]);
    }

    public function test_la_lista_nombra_cada_planilla_en_palabras_con_sus_fechas_debajo(): void
    {
        $this->generar('quincenal', '2026-11-16');
        $this->generar('quincenal', '2026-12-01');
        $this->generar('mensual', '2026-10-01');
        $this->generar('semanal', '2026-09-07');
        $this->generar('mensual', '2026-12-12', 'aguinaldo', '2026-12-12');

        $respuesta = $this->actingAs($this->actor)->get(route('planilla.index'))->assertOk()
            ->assertSeeInOrder(['Segunda quincena de noviembre</a>', '16/11/2026 al 30/11/2026'], false)
            ->assertSee('Primera quincena de diciembre</a>', false)
            ->assertSee('Mes de octubre</a>', false)
            ->assertSee('Semana 37</a>', false)
            ->assertSee('Aguinaldo 2026</a>', false);

        foreach (['2026-11-Q2', '2026-12-Q1', '2026-W37'] as $codigo) {
            $respuesta->assertDontSee($codigo);
        }
    }

    public function test_el_codigo_sigue_en_la_ficha_y_en_el_papel(): void
    {
        $planilla = $this->generar('quincenal', '2026-11-16');

        $this->actingAs($this->actor)->get(route('planilla.show', $planilla))->assertOk()->assertSee('2026-11-Q2');
        $this->actingAs($this->actor)->get(route('planilla.impresos', ['planilla' => $planilla, 'formato' => 'recibo']))
            ->assertOk()->assertSee('2026-11-Q2-001');
    }

    public function test_la_lista_no_lleva_el_texto_largo_y_deja_la_renta_al_pie(): void
    {
        $this->generar('quincenal', '2026-11-16');

        $this->actingAs($this->actor)->get(route('planilla.index'))->assertOk()
            ->assertDontSee('una propuesta que se puede corregir')
            ->assertDontSee('aporte patronal')
            ->assertSeeInOrder(['Segunda quincena de noviembre', route('planilla.renta.index')], false);

        foreach ([[PermisoSistema::PlanillaVer, PermisoSistema::PlanillaSalarios], [PermisoSistema::PlanillaVer, PermisoSistema::PlanillaGestionar]] as $permisos) {
            $quien = $this->usuario(array_map(fn ($p) => $p->value, $permisos));
            $this->actingAs($quien)->get(route('planilla.index'))->assertOk()->assertDontSee(route('planilla.renta.index'), false);
        }
    }

    public function test_el_formulario_no_pide_observaciones(): void
    {
        $this->actingAs($this->actor)->get(route('planilla.create'))->assertOk()
            ->assertDontSee('Observaciones')->assertDontSee('name="observaciones"', false);
    }

    public function test_cancelar_en_la_revision_vuelve_a_planillas(): void
    {
        foreach ([['quincenal', 'regular', ''], ['mensual', 'aguinaldo', '2026-12-12']] as [$tipo, $clase, $pago]) {
            $html = $this->actingAs($this->actor)->get(route('planilla.revisar', [
                'tipo_periodo' => $tipo, 'fecha' => '2026-12-01', 'clase' => $clase, 'moneda' => 'USD', 'fecha_pago' => $pago,
            ]))->assertOk()->getContent();

            $this->assertMatchesRegularExpression('#<a href="'.preg_quote(route('planilla.index'), '#').'"[^>]*>Cancelar</a>#', $html);
        }
    }
}

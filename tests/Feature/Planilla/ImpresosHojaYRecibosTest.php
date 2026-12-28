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
 * La hoja y los recibos se pueden imprimir de una sola vez, y el recibo dice la fecha de pago
 * de la planilla aunque «Pagos de planilla» esté apagado (26/12/2026). Datos ficticios.
 */
class ImpresosHojaYRecibosTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Planilla $planilla;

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

        foreach (['Ana' => 'FICTICIO-1', 'Bea' => 'FICTICIO-2'] as $nombre => $documento) {
            app(AltaEmpleado::class)->registrar($this->actor, [
                'nombres' => $nombre, 'apellidos' => 'Ficticia', 'documento_tipo' => 'pasaporte', 'dui' => $documento,
                'con_descuentos_ley' => false, 'alta_el' => '2026-01-01', 'sueldo_mensual' => '450.00',
                'sueldo_desde' => '2026-01-01', 'confirmar_bajo_minimo' => true,
            ]);
        }

        $this->planilla = app(GenerarPlanilla::class)->generar($this->actor, [
            'tipo_periodo' => 'quincenal', 'fecha' => '2026-12-16', 'clase' => 'regular', 'moneda' => 'USD', 'fecha_pago' => '2026-12-30',
        ]);
    }

    private function imprimir(?string $formato = null): string
    {
        return $this->actingAs($this->actor)
            ->get(route('planilla.impresos', array_filter(['planilla' => $this->planilla, 'formato' => $formato])))
            ->assertOk()->getContent();
    }

    /** Cuántas hojas de papel lleva: [hojas de firmas, recibos]. */
    private function hojas(string $html): array
    {
        return [substr_count($html, '<table class="hi-grupal">'), substr_count($html, '<table class="hi-desglose">')];
    }

    public function test_hoja_y_recibos_salen_juntos_primero_la_hoja(): void
    {
        $html = $this->imprimir('todo');

        $this->assertSame([1, 2], $this->hojas($html));
        $this->assertLessThan(strpos($html, '<table class="hi-desglose">'), strpos($html, '<table class="hi-grupal">'));
        // Cada una en su papel: son hojas hermanas, que el estilo separa al imprimir.
        $this->assertSame(3, substr_count($html, '<div class="hoja-impresa">'));
    }

    public function test_sin_elegir_sale_la_hoja_sola_y_cada_formato_sigue_igual(): void
    {
        $this->assertSame([1, 0], $this->hojas($this->imprimir()));
        $this->assertSame([1, 0], $this->hojas($this->imprimir('hoja')));
        $this->assertSame([0, 2], $this->hojas($this->imprimir('recibo')));
        $this->assertSame([1, 0], $this->hojas($this->imprimir('otra-cosa')));
    }

    /** La hoja mide más que un teléfono: se desliza en su cuadro, no la página. En el papel, igual. */
    public function test_en_el_celular_la_hoja_se_desliza_dentro_de_su_cuadro(): void
    {
        [$pantalla, $papel] = explode('@media print', $this->imprimir(), 2);

        $this->assertMatchesRegularExpression('/@media screen \{\s*\.hoja-impresa \{ overflow-x: auto; \}\s*\}/', $pantalla);
        $this->assertStringNotContainsString('overflow', str($papel)->before('</style>')->toString());
    }

    public function test_las_tres_opciones_estan_a_la_vista(): void
    {
        $respuesta = $this->actingAs($this->actor)->get(route('planilla.impresos', $this->planilla))->assertOk();

        foreach (['hoja', 'recibo', 'todo'] as $formato) {
            $respuesta->assertSee(route('planilla.impresos', ['planilla' => $this->planilla, 'formato' => $formato]), false);
        }

        $respuesta->assertSeeInOrder(['Hoja para firmas', 'Recibos', 'Hoja y recibos']);
    }

    public function test_el_recibo_dice_la_fecha_de_pago_de_la_planilla_con_los_pagos_apagados(): void
    {
        $html = $this->imprimir('recibo');

        $this->assertSame(2, substr_count($html, '<span class="val mono">30/12/2026</span>'));
        // La hoja no repite en cada renglón la fecha que ya va arriba.
        $this->assertStringNotContainsString('pagado el 30/12/2026', $this->imprimir('hoja'));
    }

    public function test_sin_fecha_de_pago_el_recibo_deja_la_raya(): void
    {
        $this->planilla->update(['fecha_pago' => null]);

        $this->assertStringContainsString('<span class="val mono">—</span>', $this->imprimir('recibo'));
    }

    public function test_el_recibo_dice_pago_completo_sin_hablar_de_saldos(): void
    {
        // Quien debe un adelanto recibe su quincena completa y sigue debiendo: el papel no
        // puede decir que no queda nada pendiente.
        $html = $this->imprimir('recibo');

        $this->assertStringContainsString('Pago completo', $html);
        $this->assertStringNotContainsString('saldo pendiente', $html);
    }
}

<?php

namespace Tests\Feature\Planilla;

use App\Enums\PermisoSistema;
use App\Models\Gastos\Gasto;
use App\Models\Planilla\Planilla;
use App\Models\Planilla\PlanillaEmpleado;
use App\Models\User;
use App\Services\Planilla\AltaEmpleado;
use App\Services\Planilla\AnularPlanilla;
use App\Services\Planilla\GenerarPlanilla;
use App\Services\Planilla\QuincenaQueToca;
use App\Services\Planilla\RegistrarAnticipo;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * La planilla que toca, a la vista: la tarjeta de arriba de Planillas y la del Inicio, que
 * entran directo a la revisión (regla del dueño, 26/12/2026). Solo cantidades: ni nombres ni importes.
 * Datos ficticios.
 */
class PlanillaQueTocaEnPantallaTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private PlanillaEmpleado $ana;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (PermisoSistema::todos() as $permiso) {
            Permission::findOrCreate($permiso, 'web');
        }

        config(['planilla.enabled' => true, 'planilla.pagos_enabled' => false, 'gastos.enabled' => false]);

        $this->actor = $this->usuario(PermisoSistema::todos());

        // Sin descuentos de ley: 450.00 al mes son 225.00 por quincena.
        $this->ana = app(AltaEmpleado::class)->registrar($this->actor, [
            'nombres' => 'Ana', 'apellidos' => 'Ficticia', 'documento_tipo' => 'pasaporte', 'dui' => 'FICTICIO-1',
            'con_descuentos_ley' => false, 'alta_el' => '2026-01-01', 'sueldo_mensual' => '450.00',
            'sueldo_desde' => '2026-01-01', 'confirmar_bajo_minimo' => true,
        ]);

        // El martes 29/12, el día en que se empieza a avisar la que se paga el jueves 31.
        $this->travelTo('2026-12-29 10:00:00');
    }

    /** @param  array<int, string>  $permisos */
    private function usuario(array $permisos): User
    {
        $usuario = User::factory()->create(['activo' => true]);
        $usuario->syncPermissions($permisos);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $usuario->fresh();
    }

    private function generar(string $fecha = '2026-12-16'): Planilla
    {
        return app(GenerarPlanilla::class)->generar($this->actor, [
            'tipo_periodo' => 'quincenal', 'fecha' => $fecha, 'clase' => 'regular', 'moneda' => 'USD', 'fecha_pago' => '',
        ]);
    }

    private function adelanto(string $importe = '37.00'): void
    {
        app(RegistrarAnticipo::class)->registrar($this->actor, $this->ana, [
            'fecha' => '2026-12-10', 'importe' => $importe, 'moneda' => 'USD', 'referencia' => 'recibo de prueba',
        ]);
    }

    private function tarjeta(TestResponse $respuesta): ?DOMElement
    {
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8">'.$respuesta->getContent());
        $titulo = (new DOMXPath($doc))->query('//section[@aria-labelledby="planilla-que-toca"]');

        return $titulo->length === 0 ? null : $titulo->item(0);
    }

    private function texto(?DOMElement $tarjeta): string
    {
        $this->assertNotNull($tarjeta, 'La tarjeta tiene que estar.');

        return trim((string) preg_replace('/\s+/u', ' ', $tarjeta->textContent));
    }

    /** El único enlace de la tarjeta: [texto sin lo del lector de pantalla, dirección]. */
    private function enlace(?DOMElement $tarjeta): array
    {
        $enlaces = $tarjeta->getElementsByTagName('a');
        $this->assertSame(1, $enlaces->length, 'Una sola acción en la tarjeta.');
        $a = $enlaces->item(0);

        return [trim($a->firstChild->textContent), $a->getAttribute('href')];
    }

    // ─────────────────────── En Planillas ───────────────────────

    public function test_planillas_muestra_arriba_la_que_toca_y_entra_directo_a_la_revision_sin_guardar_nada(): void
    {
        $respuesta = $this->actingAs($this->actor)->get(route('planilla.index'))->assertOk();

        $tarjeta = $this->tarjeta($respuesta);
        $this->assertStringContainsString('Toca la planilla de la segunda quincena de diciembre', $this->texto($tarjeta));
        $this->assertStringContainsString('Se paga el jueves 31/12/2026', $this->texto($tarjeta));

        [$accion, $direccion] = $this->enlace($tarjeta);
        $this->assertSame('Hacer la planilla', $accion);

        // Un toque y se ve la revisión, con el período y la fecha de pago puestos.
        $this->get($direccion)->assertOk()
            ->assertSee('Sí, generar la planilla')
            ->assertSee('16/12/2026 al 31/12/2026')
            ->assertSee('pago el 31/12/2026');
        $this->assertSame(0, Planilla::count());
        $this->assertSame(0, Gasto::count());

        // Generar sigue siendo lo de siempre: confirma y deja la fecha de pago propuesta.
        $this->post(route('planilla.store'), $this->parametros($direccion))->assertSessionHasNoErrors();
        $planilla = Planilla::sole();
        $this->assertSame(['confirmada', '2026-12-Q2', '2026-12-31'], [$planilla->estado, $planilla->periodo, $planilla->fecha_pago->toDateString()]);
    }

    /** @return array<string, string> */
    private function parametros(string $direccion): array
    {
        parse_str((string) parse_url($direccion, PHP_URL_QUERY), $parametros);

        return $parametros;
    }

    public function test_un_borrador_ofrece_seguir_y_una_hecha_ofrece_imprimir(): void
    {
        $this->adelanto();
        $borrador = $this->generar();
        $tarjeta = $this->tarjeta($this->actingAs($this->actor)->get(route('planilla.index')));
        $this->assertStringContainsString('Quedó a medias la planilla de la segunda quincena de diciembre', $this->texto($tarjeta));
        $this->assertSame(['Seguir', route('planilla.preparar', $borrador)], $this->enlace($tarjeta));

        // Confirmada desde «Preparar» sin descontar nada: lista.
        $borrador->forceFill(['estado' => 'confirmada'])->save();
        $tarjeta = $this->tarjeta($this->actingAs($this->actor)->get(route('planilla.index')));
        $this->assertStringContainsString('Ya está hecha', $this->texto($tarjeta));
        $this->assertStringNotContainsString('adelanto', $this->texto($tarjeta));
        $this->assertSame(['Imprimir', route('planilla.impresos', $borrador)], $this->enlace($tarjeta));
    }

    public function test_hecha_sin_fecha_de_pago_no_dice_una_que_la_planilla_no_tiene(): void
    {
        // Por «Otra planilla» se puede generar con la fecha vacía: el papel sale con la raya.
        $planilla = $this->generar();
        $this->assertSame(['confirmada', null], [$planilla->estado, $planilla->fecha_pago]);

        $ver = fn () => $this->texto($this->tarjeta($this->actingAs($this->actor)->get(route('planilla.index'))->assertOk()));
        $this->assertStringContainsString('Ya está hecha.', $ver());
        $this->assertStringNotContainsString('Fecha de pago', $ver());
        $this->assertStringNotContainsString('31/12/2026', $ver());

        // Con la suya puesta sí la dice, aunque no sea la del calendario.
        $planilla->update(['fecha_pago' => '2026-12-30']);
        $this->assertStringContainsString('Ya está hecha. Fecha de pago: miércoles 30/12/2026.', $ver());
    }

    public function test_la_que_se_paso_dice_que_falta_y_cuando_tocaba(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->generar('2026-12-01');
        $this->travelTo('2027-01-02 10:00:00');

        $texto = $this->texto($this->tarjeta($this->actingAs($this->actor)->get(route('planilla.index'))));

        $this->assertStringContainsString('Falta la planilla de la segunda quincena de diciembre', $texto);
        $this->assertStringContainsString('Tocaba pagarla el jueves 31/12/2026', $texto);
    }

    public function test_dice_cuantas_personas_tienen_adelanto_sin_nombres_ni_importes(): void
    {
        $ver = fn () => $this->texto($this->tarjeta($this->actingAs($this->actor)->get(route('planilla.index'))));
        $this->assertStringContainsString('Si diste un adelanto, anotalo antes.', $ver());

        $this->adelanto('37.00');
        $texto = $ver();

        $this->assertStringContainsString('1 persona tiene adelanto por descontar. Si diste otro, anotalo antes.', $texto);
        $this->assertStringNotContainsString('Ana', $texto);
        $this->assertStringNotContainsString('37.00', $texto);
        $this->assertStringNotContainsString('225.00', $texto);
    }

    public function test_con_la_tarjeta_el_boton_de_arriba_es_otra_planilla(): void
    {
        $this->actingAs($this->actor)->get(route('planilla.index'))->assertOk()
            ->assertSee('Otra planilla')
            ->assertDontSee('Generar una planilla')
            // Una sola acción principal: la lista vacía no repite el botón.
            ->assertDontSee('Generar la primera');

        // Sin nadie en planilla no hay nada que tocar: queda como siempre.
        $this->ana->update(['activo' => false, 'baja_el' => '2026-10-31']);
        $respuesta = $this->actingAs($this->actor)->get(route('planilla.index'))->assertOk()
            ->assertSee('Generar una planilla')->assertSee('Generar la primera')->assertDontSee('Otra planilla');
        $this->assertNull($this->tarjeta($respuesta));
    }

    public function test_en_planillas_la_tarjeta_pide_hacer_la_planilla_y_ver_los_importes(): void
    {
        foreach ([
            [PermisoSistema::PlanillaVer],
            [PermisoSistema::PlanillaVer, PermisoSistema::PlanillaSalarios],
            [PermisoSistema::PlanillaVer, PermisoSistema::PlanillaGestionar],
        ] as $permisos) {
            $quien = $this->usuario(array_map(fn ($p) => $p->value, $permisos));

            $this->assertNull($this->tarjeta($this->actingAs($quien)->get(route('planilla.index'))->assertOk()));
        }
    }

    public function test_si_no_se_puede_hacer_el_motivo_se_lee_y_no_se_vuelve_callado(): void
    {
        // Anulada, y alguien revirtió en Gastos el ajuste que la había dejado en cero.
        $anulada = $this->generar();
        app(AnularPlanilla::class)->anular($this->actor, $anulada, 'Se generó con el sueldo equivocado');
        DB::table('gastos_ajustes')->delete();

        [, $direccion] = $this->enlace($this->tarjeta($this->actingAs($this->actor)->get(route('planilla.index'))));

        $this->from(route('dashboard'))->get($direccion)
            ->assertSessionHasErrors('periodo')
            ->assertRedirect(route('planilla.create'));
        $this->followingRedirects()->from(route('dashboard'))->get($direccion)->assertOk()
            ->assertSee('No se puede volver a hacer');
    }

    public function test_si_no_se_puede_hacer_la_anterior_el_formulario_vuelve_con_esa_quincena_marcada(): void
    {
        $this->travelTo('2026-12-14 10:00:00');
        $this->generar('2026-12-01');
        $this->travelTo('2026-12-31 10:00:00');
        app(AnularPlanilla::class)->anular($this->actor, $this->generar(), 'Se generó con el sueldo equivocado');
        DB::table('gastos_ajustes')->delete();

        // Ya es enero: «Hacer la planilla» es la de diciembre, y la de hoy es otra.
        $this->travelTo('2027-01-05 10:00:00');
        [, $direccion] = $this->enlace($this->tarjeta($this->actingAs($this->actor)->get(route('planilla.index'))));
        $vuelta = $this->followingRedirects()->from(route('dashboard'))->get($direccion);

        $vuelta->assertOk()->assertSee('No se puede volver a hacer')->assertSee('value="2027-01-05"', false);
        $this->assertSame(['2026-12-16'], $this->marcada($vuelta));

        // Sin haber pedido ninguna, o con una que no está en la lista, la de ahora como siempre.
        $this->assertSame(['2027-01-01'], $this->marcada($this->get(route('planilla.create'))));
        $this->assertSame(['2027-01-01'], $this->marcada($this->withSession(['_old_input' => ['fecha' => '2020-01-01']])->get(route('planilla.create'))));
    }

    /** @return array<int, string> qué períodos quedan marcados en «Generar una planilla» */
    private function marcada(TestResponse $formulario): array
    {
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8">'.$formulario->getContent());

        return array_map(fn (DOMElement $r) => $r->getAttribute('value'),
            iterator_to_array((new DOMXPath($doc))->query('//input[@type="radio" and @name="fecha" and @checked]'), false));
    }

    // ─────────────────────── En el Inicio ───────────────────────

    public function test_en_el_inicio_sale_desde_dos_dias_de_trabajo_antes_y_hasta_que_se_genera(): void
    {
        $this->adelanto();

        $this->travelTo('2026-12-28 10:00:00');
        $this->assertNull($this->tarjeta($this->actingAs($this->actor)->get(route('dashboard'))->assertOk()), 'Un día antes de avisar, nada.');

        $this->travelTo('2026-12-29 10:00:00');
        $tarjeta = $this->tarjeta($this->actingAs($this->actor)->get(route('dashboard'))->assertOk());
        $texto = $this->texto($tarjeta);
        $this->assertStringContainsString('Toca la planilla de la segunda quincena de diciembre', $texto);
        $this->assertStringContainsString('Se paga el jueves 31/12/2026', $texto);
        $this->assertStringContainsString('1 persona tiene adelanto por descontar', $texto);
        $this->assertStringNotContainsString('Ana', $texto);
        $this->assertStringNotContainsString('37.00', $texto);
        // Con el dedo: 44 px de alto, y directo a la revisión.
        $this->assertStringContainsString('min-h-11', $tarjeta->getElementsByTagName('a')->item(0)->getAttribute('class'));
        [$accion, $direccion] = $this->enlace($tarjeta);
        $this->assertSame('Hacer la planilla', $accion);
        $this->get($direccion)->assertOk()->assertSee('Se va a generar');
        $this->assertSame(0, Planilla::count());

        // A medias sigue a la vista, y lleva a terminarla.
        $borrador = $this->generar();
        $this->assertSame(['Seguir', route('planilla.preparar', $borrador)],
            $this->enlace($this->tarjeta($this->actingAs($this->actor)->get(route('dashboard')))));

        // Generada, se quita en el acto.
        $borrador->forceFill(['estado' => 'confirmada'])->save();
        $this->assertNull($this->tarjeta($this->actingAs($this->actor)->get(route('dashboard'))->assertOk()));
    }

    public function test_en_el_inicio_sigue_si_se_pasa_el_dia_de_pago(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->generar('2026-12-01');
        $this->travelTo('2027-01-02 10:00:00');

        $this->assertStringContainsString('Falta la planilla de la segunda quincena de diciembre',
            $this->texto($this->tarjeta($this->actingAs($this->actor)->get(route('dashboard'))->assertOk())));
    }

    public function test_en_el_inicio_solo_la_ve_quien_puede_hacerla_y_ver_los_importes(): void
    {
        $consultas = 0;
        $this->app->resolving(QuincenaQueToca::class, function () use (&$consultas) {
            $consultas++;
        });

        foreach ([
            'sin sueldos' => [PermisoSistema::PlanillaVer, PermisoSistema::PlanillaGestionar],
            'sin hacer planillas' => [PermisoSistema::PlanillaVer, PermisoSistema::PlanillaSalarios],
            'sin planilla' => [],
        ] as $caso => $permisos) {
            $quien = $this->usuario(array_map(fn ($p) => $p->value, [PermisoSistema::DashboardVer, PermisoSistema::DteVer, ...$permisos]));

            $this->assertNull($this->tarjeta($this->actingAs($quien)->get(route('dashboard'))->assertOk()), $caso);
        }

        $this->assertSame(0, $consultas, 'A quien no la ve, ni se le calcula.');
    }

    public function test_con_planilla_apagada_no_sale_en_el_inicio(): void
    {
        config(['planilla.enabled' => false]);

        $this->assertNull($this->tarjeta($this->actingAs($this->actor)->get(route('dashboard'))->assertOk()));
    }

    public function test_si_falla_al_calcularla_el_inicio_carga_igual(): void
    {
        $this->app->bind(QuincenaQueToca::class, fn () => throw new RuntimeException('Falla de prueba'));
        Log::spy();

        $respuesta = $this->actingAs($this->actor)->get(route('dashboard'))->assertOk()->assertSee('Accesos rápidos');

        $this->assertNull($this->tarjeta($respuesta));
        Log::shouldHaveReceived('warning')->withArgs(fn ($mensaje) => str_contains($mensaje, 'planilla que toca'))->once();
    }

    public function test_con_las_tablas_de_planilla_sin_instalar_el_inicio_carga_igual(): void
    {
        Schema::withoutForeignKeyConstraints(fn () => Schema::drop('planillas'));

        $this->assertNull($this->tarjeta($this->actingAs($this->actor)->get(route('dashboard'))->assertOk()));
    }
}

<?php

namespace Tests\Feature\Planilla;

use App\Enums\PermisoSistema;
use App\Models\Gastos\Gasto;
use App\Models\Planilla\Planilla;
use App\Models\Planilla\PlanillaDetalle;
use App\Models\Planilla\PlanillaEmpleado;
use App\Models\User;
use App\Services\Planilla\AltaEmpleado;
use App\Services\Planilla\AnularPlanilla;
use App\Services\Planilla\GenerarPlanilla;
use App\Services\Planilla\PrepararPlanilla;
use App\Services\Planilla\RegistrarAnticipo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * El aguinaldo se arma primero en borrador.
 *
 * «Generar» lo confirmaba en un paso, con lo de ley: no había cómo imprimirlo para revisarlo,
 * darle más a alguien (la empresa puede dar más que lo de ley) y recién ahí generarlo. Ahora
 * queda en borrador, sin deber nada; se guarda sin generar las veces que haga falta y al
 * generar queda fijo. El servidor guarda el salario en cero, un solo monto por persona y el
 * nombre del concepto. Las quincenas siguen igual. Datos ficticios.
 */
class AguinaldoEnBorradorTest extends TestCase
{
    use GeneraDesdePreparar;
    use RefreshDatabase;

    private const PAGO = '2026-12-18';

    private User $actor;

    private PlanillaEmpleado $ana;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (PermisoSistema::todos() as $permiso) {
            Permission::findOrCreate($permiso, 'web');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['planilla.enabled' => true, 'planilla.pagos_enabled' => true, 'gastos.enabled' => false]);

        $this->actor = User::factory()->create(['activo' => true]);
        $this->actor->syncPermissions(PermisoSistema::todos());

        $this->ana = $this->persona('Ana', 'FICTICIO-1');
    }

    /** 408.80 al mes desde 2020: lo de ley son 408.80 × 19 ÷ 30 = 258.91. */
    private function persona(string $nombre, string $dui, ?string $ingreso = '2020-01-01'): PlanillaEmpleado
    {
        return app(AltaEmpleado::class)->registrar($this->actor, [
            'nombres' => $nombre, 'apellidos' => 'Ficticia', 'documento_tipo' => 'pasaporte', 'dui' => $dui,
            'con_descuentos_ley' => false, 'alta_el' => $ingreso, 'sueldo_mensual' => '408.80',
            'sueldo_desde' => '2026-01-01', 'confirmar_bajo_minimo' => true,
        ]);
    }

    /** @return array<string, string> */
    private function aguinaldo(): array
    {
        return ['tipo_periodo' => 'mensual', 'fecha' => self::PAGO, 'clase' => 'aguinaldo', 'moneda' => 'USD', 'fecha_pago' => self::PAGO];
    }

    /** «Generar» desde la pantalla, como lo hace Melqui. */
    private function armar(): Planilla
    {
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->aguinaldo())->assertSessionHasNoErrors();

        return Planilla::sole();
    }

    /** El borrador abierto directo, sin pasar por «Generar»: sirve igual antes y después del cambio. */
    private function abrir(): Planilla
    {
        return app(PrepararPlanilla::class)->abrir($this->actor, $this->aguinaldo());
    }

    /**
     * La línea de Ana como la manda «Preparar»: el salario escondido en cero y un solo monto.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function lineaDeAna(string $importe, array $extra = []): array
    {
        return array_merge([
            'planilla_empleado_id' => $this->ana->id, 'salario' => '0.00', 'conceptos' => [
                ['tipo' => 'ingreso', 'concepto' => 'Aguinaldo 2026', 'importe' => $importe],
            ],
        ], $extra);
    }

    private function aPagarDe(Planilla $planilla, PlanillaEmpleado $quien): string
    {
        return (string) PlanillaDetalle::where('planilla_id', $planilla->id)->where('planilla_empleado_id', $quien->id)->sole()->a_pagar;
    }

    private function avisos(Planilla $planilla, bool $verImportes = true): string
    {
        return implode(' ', app(PrepararPlanilla::class)->avisosParaConfirmar($planilla->fresh()->load('detalles.conceptos', 'detalles.empleado'), $verImportes));
    }

    /** @return array<int, string> */
    private function reparos(Planilla $planilla): array
    {
        return app(PrepararPlanilla::class)->reparosParaConfirmar($planilla->fresh()->load('detalles.conceptos', 'detalles.empleado'));
    }

    public function test_generar_el_aguinaldo_lo_deja_armado_en_borrador_y_sin_deber_nada(): void
    {
        $respuesta = $this->actingAs($this->actor)->post(route('planilla.store'), $this->aguinaldo());

        $planilla = Planilla::sole();
        $respuesta->assertSessionHasNoErrors()
            ->assertRedirect(route('planilla.show', $planilla))
            ->assertSessionHas('planilla.aviso', fn ($aviso) => str_contains($aviso, 'quedó armado en borrador'));
        $this->assertSame('borrador', $planilla->estado);
        $this->assertSame('258.91', $this->aPagarDe($planilla, $this->ana));
        $this->assertSame(0, Gasto::count(), 'Un borrador no debe nada todavía.');
    }

    public function test_guardar_sin_generar_vuelve_a_la_ficha_y_sigue_en_borrador(): void
    {
        $planilla = $this->armar();

        $this->actingAs($this->actor)->put(route('planilla.guardar', $planilla), ['accion' => 'guardar', 'lineas' => [$this->lineaDeAna('400.00')]])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('planilla.show', $planilla))
            ->assertSessionHas('planilla.aviso', fn ($aviso) => str_contains($aviso, 'Cambios guardados'));

        $this->assertSame('borrador', $planilla->fresh()->estado);
        $this->assertSame('400.00', $this->aPagarDe($planilla, $this->ana));
        $this->assertSame(0, Gasto::count());

        // La hoja que se imprime para revisarlo ya trae el monto nuevo.
        $this->actingAs($this->actor)->get(route('planilla.impresos', $planilla))
            ->assertOk()->assertSee('Aguinaldo 2026 para firma', false)->assertSee('400.00')->assertDontSee('258.91');
    }

    public function test_la_revision_dice_que_se_arma_en_borrador_y_no_ofrece_generar(): void
    {
        $this->actingAs($this->actor)->get(route('planilla.revisar', $this->aguinaldo()))
            ->assertOk()
            ->assertSee('Se va a armar en borrador')
            ->assertSee('El aguinaldo queda en borrador.')
            ->assertSee('Mientras tanto no se debe nada.')
            ->assertSee('Armar el aguinaldo en borrador')
            ->assertSee('258.91')
            ->assertDontSee('Sí, generar la planilla')
            ->assertDontSee('Seguir a revisar la planilla')
            ->assertDontSee('Queda lo que se le debe');

        $this->assertSame(0, Planilla::count());
    }

    public function test_la_ficha_del_borrador_ofrece_imprimirlo_y_cambiar_montos_o_generar(): void
    {
        $planilla = $this->armar();

        $this->actingAs($this->actor)->get(route('planilla.show', $planilla))
            ->assertOk()
            ->assertSee('Todavía no se debe nada.')
            ->assertSeeInOrder(['Imprimir el borrador', 'href="'.route('planilla.preparar', $planilla).'"', 'Cambiar montos o generar'], false)
            ->assertDontSee('Terminar y generar');
    }

    public function test_los_impresos_del_borrador_dicen_aguinaldo_y_no_quincena(): void
    {
        $planilla = $this->armar();

        $this->actingAs($this->actor)->get(route('planilla.impresos', $planilla))
            ->assertOk()
            ->assertSee('Aguinaldo 2026 para firma', false)
            ->assertSee('Borrador')->assertSee('A pagar')->assertSee('258.91')
            // El folio no dice un período: el aguinaldo no paga tiempo.
            ->assertSee('Sin pagar · impresa el', false)->assertDontSee('31/12/2026<br>', false)
            ->assertSee('En el aguinaldo el sistema no descuenta ISSS, AFP ni renta.')
            ->assertDontSee('Planilla para firma', false)
            ->assertDontSee('Entregó el pago')
            ->assertDontSee('01–31');

        $this->actingAs($this->actor)->get(route('planilla.impresos', ['planilla' => $planilla, 'formato' => 'recibo']))
            ->assertOk()
            ->assertSee('Detalle del aguinaldo', false)
            ->assertSee('del año 2026')
            ->assertSeeInOrder(['Aguinaldo 2026', '258.91'])
            ->assertSee('En el aguinaldo el sistema no descuenta ISSS, AFP ni renta.')
            ->assertDontSee('Detalle de la quincena', false)
            ->assertDontSee('Período pagado');
    }

    public function test_preparar_un_aguinaldo_tiene_un_solo_monto_con_lo_de_ley_y_guardar_sin_generar(): void
    {
        $planilla = $this->armar();

        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()
            ->assertSee('Esto es un borrador y no debe nada', false)
            ->assertSee('al generar queda fijo')
            // «Guardar sin generar» envía el formulario: lo que después se imprime ya está guardado.
            ->assertSeeInOrder(['type="submit" name="accion" value="guardar"', 'Guardar sin generar', 'Generar el aguinaldo'], false)
            ->assertSee('de ley')
            ->assertDontSee('Pago del período')
            ->assertDontSee('Período trabajado')
            ->assertDontSee('Agregar extra')
            ->assertDontSee('Generar la planilla')
            ->assertDontSee('de esta quincena');
    }

    public function test_recorrido_completo_armar_cambiar_el_monto_y_generar(): void
    {
        $planilla = $this->armar();

        // «Guardar sin generar» con 400.00: sigue en borrador y se puede imprimir.
        $this->actingAs($this->actor)->put(route('planilla.guardar', $planilla), ['accion' => 'guardar', 'lineas' => [$this->lineaDeAna('400.00')]])
            ->assertSessionHasNoErrors()->assertRedirect(route('planilla.show', $planilla));

        // «Generar el aguinaldo»: guarda y lleva a la confirmación, que dice a quién se le cambió.
        $this->actingAs($this->actor)->put(route('planilla.guardar', $planilla), ['lineas' => [$this->lineaDeAna('400.00')]])
            ->assertSessionHasNoErrors()->assertRedirect(route('planilla.confirmar.revisar', $planilla));

        $confirmacion = $this->actingAs($this->actor)->get(route('planilla.confirmar.revisar', $planilla))
            ->assertOk()
            ->assertSee('400.00')
            ->assertSee('lo de ley son 258.91')
            ->assertSee('Al generar, los importes ya no se cambian.')
            ->assertSee('Sí, generar la planilla');

        $this->actingAs($this->actor)->post(route('planilla.confirmar', $planilla), ['huella' => $confirmacion->viewData('huella')])
            ->assertSessionHasNoErrors()->assertRedirect(route('planilla.impresos', $planilla));

        $this->assertSame('confirmada', $planilla->fresh()->estado);
        $this->assertSame('400.00', $this->aPagarDe($planilla, $this->ana));
        $detalle = PlanillaDetalle::where('planilla_id', $planilla->id)->sole();
        $this->assertSame('400.00', (string) $detalle->gasto->importe, 'Se le debe lo que se le cambió, no lo de ley.');
        $this->assertSame(1, Gasto::count());

        $this->actingAs($this->actor)->get(route('planilla.impresos', ['planilla' => $planilla, 'formato' => 'recibo']))
            ->assertOk()
            ->assertSee('Recibo de pago')
            ->assertSeeInOrder(['del año 2026', 'Aguinaldo 2026', '400.00'])
            ->assertDontSee('Período pagado');
        $this->actingAs($this->actor)->get(route('planilla.impresos', $planilla))
            ->assertOk()->assertSee('Aguinaldo 2026 para firma', false)->assertSee('Pagada el 18/12/2026', false);
    }

    public function test_una_linea_sin_monto_se_guarda_y_la_ficha_lo_dice_pero_no_se_genera(): void
    {
        $planilla = $this->armar();

        $this->actingAs($this->actor)->put(route('planilla.guardar', $planilla), ['accion' => 'guardar', 'lineas' => [$this->lineaDeAna('')]])
            ->assertSessionHasNoErrors()->assertRedirect(route('planilla.show', $planilla));
        $this->assertSame('0.00', $this->aPagarDe($planilla, $this->ana));

        $this->actingAs($this->actor)->get(route('planilla.show', $planilla))
            ->assertOk()->assertSee('el total de ingresos es cero');

        // Sin «Guardar sin generar», el reparo frena y no se llega a la confirmación.
        $respuesta = $this->actingAs($this->actor)->put(route('planilla.guardar', $planilla), ['lineas' => [$this->lineaDeAna('')]])
            ->assertSessionHasErrors('reparos');
        $this->assertNotSame(route('planilla.confirmar.revisar', $planilla), $respuesta->headers->get('Location'));
        $this->assertStringContainsString('el total de ingresos es cero', implode(' ', session('errors')->get('reparos')));
        $this->assertSame('borrador', $planilla->fresh()->estado);
        $this->assertSame(0, Gasto::count());
    }

    public function test_en_un_aguinaldo_el_servidor_guarda_el_salario_en_cero_y_sin_periodo(): void
    {
        $planilla = $this->armar();

        app(PrepararPlanilla::class)->guardarLineas($this->actor, $planilla, [$this->lineaDeAna('300.00', [
            'salario' => '200.00', 'periodo_desde' => '2026-12-01', 'periodo_hasta' => '2026-12-15',
        ])]);

        $detalle = PlanillaDetalle::where('planilla_id', $planilla->id)->sole();
        $this->assertSame('0.00', (string) $detalle->salario);
        $this->assertNull($detalle->periodo_desde);
        $this->assertNull($detalle->periodo_hasta);
        // Solo el aguinaldo: con el salario serían 500.00, sueldo más aguinaldo.
        $this->assertSame('300.00', (string) $detalle->a_pagar);
    }

    public function test_en_un_aguinaldo_va_un_solo_monto_por_persona(): void
    {
        $planilla = $this->armar();
        $linea = $this->lineaDeAna('258.91');
        $linea['conceptos'][] = ['tipo' => 'ingreso', 'concepto' => 'Bono', 'importe' => '141.09'];

        try {
            app(PrepararPlanilla::class)->guardarLineas($this->actor, $planilla, [$linea]);
            $this->fail('Dos montos para la misma persona no se guardan.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('En un aguinaldo va un solo monto por persona.', implode(' ', $e->errors()['lineas'] ?? []));
        }

        $this->assertSame('258.91', $this->aPagarDe($planilla, $this->ana));
    }

    public function test_el_nombre_del_concepto_lo_pone_el_servidor(): void
    {
        $planilla = $this->armar();
        $linea = $this->lineaDeAna('400.00');
        $linea['conceptos'][0]['concepto'] = 'Bono';

        app(PrepararPlanilla::class)->guardarLineas($this->actor, $planilla, [$linea]);

        $concepto = PlanillaDetalle::where('planilla_id', $planilla->id)->sole()->conceptos()->sole();
        $this->assertSame('Aguinaldo 2026', $concepto->concepto);
        $this->assertSame('400.00', (string) $concepto->importe);
    }

    public function test_avisa_a_quien_se_le_da_mas_o_menos_que_lo_de_ley_sin_frenar(): void
    {
        $planilla = $this->armar();
        $preparar = app(PrepararPlanilla::class);

        // Con lo de ley no hay nada que avisar.
        $this->assertStringNotContainsString('lo de ley', $this->avisos($planilla));
        $this->assertStringNotContainsString('lo de ley', $this->avisos($planilla, false));

        $preparar->guardarLineas($this->actor, $planilla, [$this->lineaDeAna('400.00')]);
        $this->assertStringContainsString('Ana Ficticia: se le dan 400.00 y lo de ley son 258.91 (141.09 más).', $this->avisos($planilla));
        $sinImportes = $this->avisos($planilla, false);
        $this->assertStringContainsString('Ana Ficticia: su aguinaldo no es el de ley.', $sinImportes);
        $this->assertStringNotContainsString('400.00', $sinImportes);
        $this->assertStringNotContainsString('258.91', $sinImportes);
        $this->assertSame([], $this->reparos($planilla));

        $preparar->guardarLineas($this->actor, $planilla, [$this->lineaDeAna('200.00')]);
        $this->assertStringContainsString('Ana Ficticia: se le dan 200.00, MENOS que lo de ley (258.91). Revisalo antes de generar.', $this->avisos($planilla));
        $sinImportes = $this->avisos($planilla, false);
        $this->assertStringContainsString('Ana Ficticia: se le da MENOS que lo de ley. Revisalo antes de generar.', $sinImportes);
        $this->assertStringNotContainsString('200.00', $sinImportes);
        $this->assertStringNotContainsString('258.91', $sinImportes);
        $this->assertSame([], $this->reparos($planilla));
    }

    public function test_avisa_si_alguien_activo_no_esta_en_el_aguinaldo(): void
    {
        $bea = $this->persona('Bea', 'FICTICIO-2');
        $planilla = $this->armar();

        // Recién armado están todos.
        $this->assertStringNotContainsString('no está en este aguinaldo', $this->avisos($planilla));

        app(PrepararPlanilla::class)->guardarLineas($this->actor, $planilla, [$this->lineaDeAna('258.91')]);

        $this->assertStringContainsString('Bea Ficticia: está activa y no está en este aguinaldo. Si le toca, agregala.', $this->avisos($planilla));
        $this->assertStringContainsString('Bea Ficticia: está activa y no está en este aguinaldo.', $this->avisos($planilla, false));
        $this->assertSame([], $this->reparos($planilla));

        // «Preparar» recibe lo de ley de quien está y de quien se puede agregar, y el nombre del concepto.
        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()
            ->assertViewHas('deLey', [$this->ana->id => '258.91', $bea->id => '258.91'])
            ->assertViewHas('conceptoAguinaldo', 'Aguinaldo 2026');
    }

    public function test_con_un_anticipo_con_saldo_tambien_va_a_la_ficha_y_preparar_lo_avisa(): void
    {
        app(RegistrarAnticipo::class)->registrar($this->actor, $this->ana, [
            'fecha' => '2026-12-01', 'importe' => '50.00', 'moneda' => 'USD', 'referencia' => 'recibo de prueba',
        ]);

        $respuesta = $this->actingAs($this->actor)->post(route('planilla.store'), $this->aguinaldo());

        $planilla = Planilla::sole();
        $respuesta->assertSessionHasNoErrors()->assertRedirect(route('planilla.show', $planilla));
        $this->assertSame('borrador', $planilla->estado);

        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()->assertSee('tiene un adelanto por descontar');
    }

    public function test_armarlo_dos_veces_deja_uno_solo_y_la_revision_lleva_a_la_ficha(): void
    {
        $planilla = $this->armar();

        $this->actingAs($this->actor)->post(route('planilla.store'), $this->aguinaldo())
            ->assertSessionHasErrors(['periodo' => 'Ya hay un borrador de «Aguinaldo 2026» que quedó de antes. Terminalo o borralo.']);
        $this->assertSame(1, Planilla::count());

        $this->actingAs($this->actor)->get(route('planilla.revisar', $this->aguinaldo()))
            ->assertRedirect(route('planilla.show', $planilla))
            ->assertSessionHas('planilla.aviso', fn ($aviso) => str_contains($aviso, 'Ya hay un borrador de «Aguinaldo 2026»'));
    }

    public function test_anulado_se_vuelve_a_armar_en_borrador_con_lo_de_ley_y_dice_su_version(): void
    {
        $bea = $this->persona('Bea', 'FICTICIO-2');
        $primero = $this->armar();
        $this->confirmarLoRevisado($this->actor, $primero)->assertSessionHasNoErrors();
        app(AnularPlanilla::class)->anular($this->actor, $primero->fresh(), 'Se generó sin revisar los montos.');

        $this->actingAs($this->actor)->post(route('planilla.store'), $this->aguinaldo())->assertSessionHasNoErrors();

        $segundo = Planilla::latest('id')->firstOrFail();
        $this->assertNotSame($primero->id, $segundo->id);
        $this->assertSame('borrador', $segundo->estado);
        $this->assertSame('258.91', $this->aPagarDe($segundo, $this->ana));
        $this->assertSame('258.91', $this->aPagarDe($segundo, $bea));
        $this->assertSame(2, $segundo->vez());
        $this->actingAs($this->actor)->get(route('planilla.impresos', $segundo))->assertOk()->assertSee('versión 2');
    }

    public function test_con_un_reparo_no_queda_ni_el_borrador(): void
    {
        $this->persona('Bea', 'FICTICIO-2', null);

        $this->actingAs($this->actor)->post(route('planilla.store'), $this->aguinaldo())
            ->assertSessionHasErrors('reparos');

        $this->assertStringContainsString('falta la fecha de ingreso', implode(' ', session('errors')->get('reparos')));
        $this->assertSame(0, Planilla::count());
    }

    public function test_generado_queda_fijo(): void
    {
        $planilla = $this->abrir();
        $this->generarDesdePreparar($this->actor, $planilla, [$this->lineaDeAna('400.00')])->assertSessionHasNoErrors();
        $this->assertSame('confirmada', $planilla->fresh()->estado);
        $this->assertSame('400.00', (string) Gasto::sole()->importe);

        foreach ([['accion' => 'guardar'], []] as $extra) {
            $this->actingAs($this->actor)->put(route('planilla.guardar', $planilla), $extra + ['lineas' => [$this->lineaDeAna('500.00')]])
                ->assertSessionHasErrors('estado');
        }

        $this->assertSame('400.00', $this->aPagarDe($planilla, $this->ana));
        $this->assertSame('400.00', (string) Gasto::sole()->importe);
    }

    public function test_si_algo_cambio_despues_de_ver_la_confirmacion_no_genera(): void
    {
        $planilla = $this->abrir();
        $huella = $this->actingAs($this->actor)->get(route('planilla.confirmar.revisar', $planilla))->assertOk()->viewData('huella');

        $this->actingAs($this->actor)->put(route('planilla.guardar', $planilla), ['accion' => 'guardar', 'lineas' => [$this->lineaDeAna('400.00')]])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->actor)->post(route('planilla.confirmar', $planilla), ['huella' => $huella])
            ->assertSessionHasErrors('huella');

        $this->assertSame('borrador', $planilla->fresh()->estado);
        $this->assertSame(0, Gasto::count());
    }

    public function test_sin_permisos_guardar_sin_generar_da_403_y_no_cambia_nada(): void
    {
        $planilla = $this->abrir();

        foreach ([PermisoSistema::PlanillaSalarios, PermisoSistema::PlanillaGestionar] as $falta) {
            $quien = User::factory()->create(['activo' => true]);
            $quien->syncPermissions(array_values(array_diff(PermisoSistema::todos(), [$falta->value])));

            $this->actingAs($quien)->put(route('planilla.guardar', $planilla), ['accion' => 'guardar', 'lineas' => [$this->lineaDeAna('400.00')]])
                ->assertForbidden();
        }

        $this->assertSame('258.91', $this->aPagarDe($planilla, $this->ana));
        $this->assertSame('borrador', $planilla->fresh()->estado);
    }

    public function test_sin_permiso_de_importes_no_se_arma_ni_el_borrador(): void
    {
        $sinImportes = User::factory()->create(['activo' => true]);
        $sinImportes->syncPermissions(array_values(array_diff(PermisoSistema::todos(), [PermisoSistema::PlanillaSalarios->value])));

        $this->actingAs($sinImportes)->post(route('planilla.store'), $this->aguinaldo())->assertForbidden();

        $this->assertSame(0, Planilla::count());
    }

    public function test_quincena_25_tambien_queda_en_borrador_y_las_quincenas_siguen_igual(): void
    {
        // La Quincena 25 se arma en borrador, igual que el aguinaldo.
        $q25 = app(GenerarPlanilla::class)->generar($this->actor, [
            'tipo_periodo' => 'mensual', 'fecha' => '2027-01-20', 'clase' => 'quincena25', 'moneda' => 'USD', 'fecha_pago' => '2027-01-20',
        ]);
        $this->assertSame('borrador', $q25->estado);
        $this->assertSame(0, Gasto::count());

        // Una quincena sigue pagando su período: el salario se guarda tal cual.
        $quincena = app(PrepararPlanilla::class)->abrir($this->actor, [
            'tipo_periodo' => 'quincenal', 'fecha' => '2026-10-01', 'clase' => 'regular', 'moneda' => 'USD', 'fecha_pago' => '',
        ]);

        $this->actingAs($this->actor)->get(route('planilla.preparar', $quincena))
            ->assertOk()->assertSee('Pago del período')->assertDontSee('Guardar sin generar');

        app(PrepararPlanilla::class)->guardarLineas($this->actor, $quincena, [['planilla_empleado_id' => $this->ana->id, 'salario' => '200.00']]);

        $this->assertSame('200.00', $this->aPagarDe($quincena, $this->ana));
    }
}

<?php

namespace Tests\Feature\Planilla;

use App\Enums\PermisoSistema;
use App\Models\Gastos\Gasto;
use App\Models\Planilla\Planilla;
use App\Models\Planilla\PlanillaAnticipo;
use App\Models\Planilla\PlanillaDetalle;
use App\Models\Planilla\PlanillaEmpleado;
use App\Models\User;
use App\Services\Planilla\AltaEmpleado;
use App\Services\Planilla\RegistrarAnticipo;
use App\Services\Planilla\SueldoHabitual;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * El aguinaldo en borrador, usado como lo usa la oficina, de punta a punta y por pantalla:
 * armarlo, imprimirlo, cambiar montos, guardar sin generar, imprimir otra vez y generar. Y
 * los botones de al lado que tocan lo mismo: borrar, anular y rehacer, quitar y volver a
 * agregar, agregar a alguien nuevo, doble clic, coma en el importe, anticipos, permisos y
 * una quincena de diciembre generada con el borrador abierto. Datos ficticios.
 */
class AguinaldoEnBorradorProbadorTest extends TestCase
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
    private function persona(string $nombre, string $dui, ?string $ingreso = '2020-01-01', ?string $sueldo = '408.80'): PlanillaEmpleado
    {
        return app(AltaEmpleado::class)->registrar($this->actor, [
            'nombres' => $nombre, 'apellidos' => 'Ficticia', 'documento_tipo' => 'pasaporte', 'dui' => $dui,
            'con_descuentos_ley' => false, 'alta_el' => $ingreso, 'sueldo_mensual' => $sueldo,
            'sueldo_desde' => '2026-01-01', 'confirmar_bajo_minimo' => true,
        ]);
    }

    /** @return array<string, string> */
    private function aguinaldo(): array
    {
        return ['tipo_periodo' => 'mensual', 'fecha' => self::PAGO, 'clase' => 'aguinaldo', 'moneda' => 'USD', 'fecha_pago' => self::PAGO];
    }

    /** @return array<string, string> */
    private function quincenaDeDiciembre(): array
    {
        return ['tipo_periodo' => 'quincenal', 'fecha' => '2026-12-01', 'clase' => 'regular', 'moneda' => 'USD', 'fecha_pago' => ''];
    }

    private function armar(): Planilla
    {
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->aguinaldo())->assertSessionHasNoErrors();

        return Planilla::where('clase', 'aguinaldo')->where('estado', 'borrador')->sole();
    }

    /**
     * Una línea como la manda «Preparar» en el aguinaldo: salario escondido en cero y el
     * ingreso «Aguinaldo 2026» con el monto del campo de la fila.
     *
     * @param  array<int, array<string, mixed>>  $descuentos
     * @return array<string, mixed>
     */
    private function linea(PlanillaEmpleado $quien, string $importe, array $descuentos = [], string $salario = '0.00'): array
    {
        return [
            'planilla_empleado_id' => $quien->id, 'salario' => $salario,
            'conceptos' => array_merge([['tipo' => 'ingreso', 'ley' => '', 'concepto' => 'Aguinaldo 2026', 'importe' => $importe]], $descuentos),
        ];
    }

    /** @param  array<int, array<string, mixed>>  $lineas */
    private function guardarSinGenerar(Planilla $planilla, array $lineas, ?User $quien = null)
    {
        return $this->actingAs($quien ?? $this->actor)->put(route('planilla.guardar', $planilla), ['accion' => 'guardar', 'lineas' => $lineas]);
    }

    private function aPagarDe(Planilla $planilla, PlanillaEmpleado $quien): string
    {
        return (string) PlanillaDetalle::where('planilla_id', $planilla->id)->where('planilla_empleado_id', $quien->id)->sole()->a_pagar;
    }

    private function deudaDe(Planilla $planilla, PlanillaEmpleado $quien): string
    {
        return (string) PlanillaDetalle::where('planilla_id', $planilla->id)->where('planilla_empleado_id', $quien->id)->sole()->gasto->importe;
    }

    private function quincenaGenerada(): Planilla
    {
        return Planilla::where('clase', 'regular')->sole();
    }

    // ── El recorrido de la oficina ────────────────────────────────────────

    public function test_recorrido_de_la_oficina_armar_imprimir_cambiar_imprimir_otra_vez_y_generar(): void
    {
        $bea = $this->persona('Bea', 'FICTICIO-2');

        // «Generar una planilla» → Aguinaldo → la lista con lo de ley y «Armar el aguinaldo en borrador».
        $this->actingAs($this->actor)->get(route('planilla.revisar', $this->aguinaldo()))
            ->assertOk()->assertSee('Armar el aguinaldo en borrador')->assertSee('517.82');
        $planilla = $this->armar();
        $this->assertSame(0, Gasto::count());

        // La ficha: imprimir el borrador y cambiar montos o generar.
        $this->actingAs($this->actor)->get(route('planilla.show', $planilla))
            ->assertOk()->assertSee('Imprimir el borrador')->assertSee('Cambiar montos o generar')->assertSee('Borrar la planilla');

        // Primera impresión para revisarlo: lo de ley de cada una, con el sello de borrador.
        $this->actingAs($this->actor)->get(route('planilla.impresos', $planilla))
            ->assertOk()->assertSee('Aguinaldo 2026 para firma', false)->assertSee('Borrador')
            ->assertSeeInOrder(['Ana Ficticia', '258.91', 'Bea Ficticia', '258.91'])->assertSee('517.82');

        // «Cambiar montos o generar»: cada una con lo de ley debajo.
        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()->assertViewHas('deLey', [$this->ana->id => '258.91', $bea->id => '258.91']);

        // A Ana la empresa le da 400. «Guardar sin generar».
        $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '400.00'), $this->linea($bea, '258.91')])
            ->assertSessionHasNoErrors()->assertRedirect(route('planilla.show', $planilla));
        $this->assertSame('borrador', $planilla->fresh()->estado);
        $this->assertSame(0, Gasto::count(), 'Guardar sin generar no debe nada.');

        // Imprimir otra vez: la hoja y los recibos ya traen los 400.
        $this->actingAs($this->actor)->get(route('planilla.impresos', $planilla))
            ->assertOk()->assertSeeInOrder(['Ana Ficticia', '400.00', 'Bea Ficticia', '258.91'])->assertSee('658.91');
        $this->actingAs($this->actor)->get(route('planilla.impresos', ['planilla' => $planilla, 'formato' => 'recibo']))
            ->assertOk()->assertSee('Detalle del aguinaldo', false)->assertSeeInOrder(['Ana Ficticia', 'Aguinaldo 2026', '400.00']);

        // «Generar el aguinaldo»: la confirmación dice a quién se le cambió y el total.
        $this->actingAs($this->actor)->put(route('planilla.guardar', $planilla), ['lineas' => [$this->linea($this->ana, '400.00'), $this->linea($bea, '258.91')]])
            ->assertSessionHasNoErrors()->assertRedirect(route('planilla.confirmar.revisar', $planilla));
        $this->confirmarLoRevisado($this->actor, $planilla)->assertSessionHasNoErrors()->assertRedirect(route('planilla.impresos', $planilla));

        $this->assertSame('confirmada', $planilla->fresh()->estado);
        $this->assertSame('400.00', $this->deudaDe($planilla, $this->ana));
        $this->assertSame('258.91', $this->deudaDe($planilla, $bea));
        $this->assertSame(2, Gasto::count());

        // Ya no se puede cambiar: ni guardando sin generar, ni generando otra vez.
        $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '999.00'), $this->linea($bea, '258.91')])->assertSessionHasErrors('estado');
        $this->actingAs($this->actor)->put(route('planilla.guardar', $planilla), ['lineas' => [$this->linea($this->ana, '999.00')]])->assertSessionHasErrors('estado');
        $this->assertSame('400.00', $this->aPagarDe($planilla, $this->ana));
        $this->assertSame('400.00', $this->deudaDe($planilla, $this->ana));
        $this->assertSame(2, Gasto::count());

        // La ficha del generado ya no ofrece cambiar montos, y la confirmación vuelve a la ficha.
        $this->actingAs($this->actor)->get(route('planilla.show', $planilla))
            ->assertOk()->assertDontSee('Cambiar montos o generar')->assertDontSee('Imprimir el borrador');
        $this->actingAs($this->actor)->get(route('planilla.confirmar.revisar', $planilla))->assertRedirect(route('planilla.show', $planilla));
        $this->actingAs($this->actor)->get(route('planilla.impresos', $planilla))
            ->assertOk()->assertSee('Aguinaldo 2026 para firma', false)->assertSee('Pagada el 18/12/2026', false)->assertDontSee('Sin pagar');
    }

    // ── Doble clic ────────────────────────────────────────────────────────

    public function test_doble_clic_en_si_generar_no_crea_dos_deudas(): void
    {
        $planilla = $this->armar();
        $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '400.00')])->assertSessionHasNoErrors();
        $this->actingAs($this->actor)->put(route('planilla.guardar', $planilla), ['lineas' => [$this->linea($this->ana, '400.00')]])->assertSessionHasNoErrors();
        $huella = $this->actingAs($this->actor)->get(route('planilla.confirmar.revisar', $planilla))->assertOk()->viewData('huella');

        $this->actingAs($this->actor)->post(route('planilla.confirmar', $planilla), ['huella' => $huella])->assertSessionHasNoErrors();
        $this->actingAs($this->actor)->post(route('planilla.confirmar', $planilla), ['huella' => $huella])->assertSessionHasNoErrors();

        $this->assertSame('confirmada', $planilla->fresh()->estado);
        $this->assertSame(1, Gasto::count());
        $this->assertSame('400.00', (string) Gasto::sole()->importe);
        $this->assertSame(1, DB::table('gastos_eventos')->where('accion', 'planilla_confirmada')->count());
    }

    public function test_doble_clic_en_guardar_sin_generar_deja_lo_mismo(): void
    {
        $planilla = $this->armar();

        foreach ([1, 2] as $vez) {
            $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '400.00')])
                ->assertSessionHasNoErrors()->assertRedirect(route('planilla.show', $planilla));
        }

        $this->assertSame(1, PlanillaDetalle::where('planilla_id', $planilla->id)->count());
        $this->assertSame('400.00', $this->aPagarDe($planilla, $this->ana));
        $this->assertSame(1, DB::table('planilla_conceptos')->count());
        $this->assertSame(0, Gasto::count());
    }

    public function test_doble_clic_en_armar_deja_un_solo_borrador_con_lo_que_ya_se_cambio(): void
    {
        $planilla = $this->armar();
        $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '400.00')])->assertSessionHasNoErrors();

        // Otra vez «Armar» (o «Generar una planilla» de nuevo): no pisa lo escrito.
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->aguinaldo())->assertSessionHasErrors('periodo');

        $this->assertSame(1, Planilla::count());
        $this->assertSame('400.00', $this->aPagarDe($planilla, $this->ana));
        $this->assertSame(0, Gasto::count());
    }

    // ── Borrar, anular y rehacer ──────────────────────────────────────────

    public function test_borrar_el_borrador_no_deja_nada_y_se_vuelve_a_armar_con_lo_de_ley(): void
    {
        $planilla = $this->armar();
        $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '400.00')])->assertSessionHasNoErrors();

        $this->actingAs($this->actor)->delete(route('planilla.destroy', $planilla))
            ->assertSessionHasNoErrors()->assertRedirect(route('planilla.index'));

        $this->assertSame(0, Planilla::count());
        $this->assertSame(0, PlanillaDetalle::count());
        $this->assertSame(0, Gasto::count());

        $otra = $this->armar();
        $this->assertSame('258.91', $this->aPagarDe($otra, $this->ana));
        $this->assertSame(1, $otra->vez());
    }

    public function test_borrar_el_generado_y_rehacerlo_vuelve_a_quedar_en_borrador(): void
    {
        $planilla = $this->armar();
        $this->generarDesdePreparar($this->actor, $planilla, [$this->linea($this->ana, '400.00')])->assertSessionHasNoErrors();
        $this->assertSame(1, Gasto::count());

        $this->actingAs($this->actor)->delete(route('planilla.destroy', $planilla))->assertSessionHasNoErrors();
        $this->assertSame(0, Gasto::count(), 'Borrar el generado se lleva la deuda.');

        $otra = $this->armar();
        $this->assertSame('borrador', $otra->estado);
        $this->assertSame('258.91', $this->aPagarDe($otra, $this->ana));
        $this->assertSame(0, Gasto::count());
    }

    public function test_anular_el_generado_por_pantalla_y_rehacerlo_queda_en_borrador_y_la_deuda_vieja_se_extingue(): void
    {
        $primero = $this->armar();
        $this->generarDesdePreparar($this->actor, $primero, [$this->linea($this->ana, '400.00')])->assertSessionHasNoErrors();

        $this->actingAs($this->actor)->post(route('planilla.anular', $primero), ['motivo' => 'Se generó con el monto equivocado.'])
            ->assertSessionHasNoErrors()->assertRedirect(route('planilla.show', $primero));
        $this->assertSame('anulada', $primero->fresh()->estado);

        $this->actingAs($this->actor)->post(route('planilla.store'), $this->aguinaldo())
            ->assertSessionHasNoErrors()->assertRedirect();
        $segundo = Planilla::where('estado', 'borrador')->sole();
        $this->assertSame('258.91', $this->aPagarDe($segundo, $this->ana));
        $this->assertSame(1, Gasto::count(), 'El rehecho todavía no debe nada.');

        $this->guardarSinGenerar($segundo, [$this->linea($this->ana, '350.00')])->assertSessionHasNoErrors();
        $this->actingAs($this->actor)->get(route('planilla.impresos', $segundo))
            ->assertOk()->assertSee('versión 2')->assertSee('350.00')->assertSee('Sin pagar · impresa el', false);

        $this->generarDesdePreparar($this->actor, $segundo, [$this->linea($this->ana, '350.00')])->assertSessionHasNoErrors();
        $this->assertSame('350.00', $this->deudaDe($segundo, $this->ana));
        $this->assertSame(2, Gasto::count());

        // La anulada se sigue pudiendo ver e imprimir, y la lista muestra las dos.
        $this->actingAs($this->actor)->get(route('planilla.impresos', $primero))->assertOk()->assertSee('Aguinaldo 2026 para firma', false);
        $this->actingAs($this->actor)->get(route('planilla.index'))->assertOk();
    }

    // ── Personas: quitar, volver a agregar y agregar a alguien nuevo ─────

    public function test_quitar_y_volver_a_agregar_a_una_persona_no_le_suma_el_sueldo(): void
    {
        $bea = $this->persona('Bea', 'FICTICIO-2');
        $planilla = $this->armar();

        // Se quita a Ana por error: queda solo Bea, y el aviso lo dice.
        $this->guardarSinGenerar($planilla, [$this->linea($bea, '258.91')])->assertSessionHasNoErrors();
        $this->assertSame(1, PlanillaDetalle::where('planilla_id', $planilla->id)->count());
        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()->assertSeeText('Ana Ficticia: está activa y no está en este aguinaldo. Si le toca, agregala.')
            ->assertViewHas('deLey', fn ($deLey) => ($deLey[$this->ana->id] ?? null) === '258.91');

        // Se la vuelve a agregar. La pantalla vieja mandaba su sueldo de siempre en el campo escondido.
        $this->guardarSinGenerar($planilla, [$this->linea($bea, '258.91'), $this->linea($this->ana, '258.91', [], '408.80')])
            ->assertSessionHasNoErrors();

        $detalle = PlanillaDetalle::where('planilla_id', $planilla->id)->where('planilla_empleado_id', $this->ana->id)->sole();
        $this->assertSame('0.00', (string) $detalle->salario);
        $this->assertSame('258.91', (string) $detalle->a_pagar, 'Solo el aguinaldo, sin el sueldo encima.');
        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()->assertDontSee('no está en este aguinaldo');
    }

    public function test_agregar_a_alguien_que_entro_despues_de_armarlo(): void
    {
        $planilla = $this->armar();

        // Entró el 01/06/2026: proporcional, 408.80 × 15 × 195 ÷ (30 × 365) = 109.20.
        $cata = $this->persona('Cata', 'FICTICIO-3', '2026-06-01');
        // Y alguien registrado sin sueldo todavía: no se le puede proponer nada.
        $dora = $this->persona('Dora', 'FICTICIO-4', '2025-01-01', null);

        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()
            ->assertSeeText('Cata Ficticia: está activa y no está en este aguinaldo.')
            ->assertViewHas('deLey', fn ($deLey) => ($deLey[$cata->id] ?? 'x') === '109.20' && array_key_exists($dora->id, $deLey) && $deLey[$dora->id] === null);

        $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '258.91'), $this->linea($cata, '109.20')])
            ->assertSessionHasNoErrors()->assertRedirect(route('planilla.show', $planilla));
        $this->assertSame('109.20', $this->aPagarDe($planilla, $cata));

        $this->generarDesdePreparar($this->actor, $planilla, [$this->linea($this->ana, '258.91'), $this->linea($cata, '109.20')])
            ->assertSessionHasNoErrors();
        $this->assertSame('109.20', $this->deudaDe($planilla, $cata));
        $this->assertSame('258.91', $this->deudaDe($planilla, $this->ana));
    }

    public function test_agregar_a_alguien_sin_sueldo_no_genera_y_dice_que_falta(): void
    {
        $planilla = $this->armar();
        $dora = $this->persona('Dora', 'FICTICIO-4', '2025-01-01', null);

        // Se guarda (sin monto: no hay lo de ley que proponer), y la ficha lo dice.
        $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '258.91'), $this->linea($dora, '')])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->actor)->get(route('planilla.show', $planilla))
            ->assertOk()->assertSeeText('Dora Ficticia: falta el sueldo para calcularlo');

        $this->actingAs($this->actor)->put(route('planilla.guardar', $planilla), ['lineas' => [$this->linea($this->ana, '258.91'), $this->linea($dora, '')]])
            ->assertSessionHasErrors('reparos');
        $this->assertSame('borrador', $planilla->fresh()->estado);
        $this->assertSame(0, Gasto::count());
    }

    public function test_quitar_a_todos_deja_un_borrador_vacio_que_se_imprime_pero_no_se_genera(): void
    {
        $planilla = $this->armar();

        // En la pantalla, quitar a todos manda el formulario sin ninguna línea.
        $this->actingAs($this->actor)->put(route('planilla.guardar', $planilla), ['accion' => 'guardar'])
            ->assertSessionHasNoErrors()->assertRedirect(route('planilla.show', $planilla));
        $this->assertSame(0, PlanillaDetalle::where('planilla_id', $planilla->id)->count());

        $this->actingAs($this->actor)->get(route('planilla.show', $planilla))
            ->assertOk()->assertSee('La planilla no tiene ni una persona.')->assertSee('Cambiar montos o generar');
        $this->actingAs($this->actor)->get(route('planilla.impresos', $planilla))->assertOk()->assertSee('Aguinaldo 2026 para firma', false);
        $this->actingAs($this->actor)->get(route('planilla.impresos', ['planilla' => $planilla, 'formato' => 'recibo']))->assertOk();
        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()->assertSeeText('Ana Ficticia: está activa y no está en este aguinaldo.');
        $this->actingAs($this->actor)->get(route('planilla.index'))->assertOk();

        $this->actingAs($this->actor)->put(route('planilla.guardar', $planilla), [])->assertSessionHasErrors('reparos');
        $this->assertSame('borrador', $planilla->fresh()->estado);
        $this->assertSame(0, Gasto::count());
    }

    // ── Lo que se escribe mal ─────────────────────────────────────────────

    public function test_importe_con_coma_o_dos_montos_no_guarda_nada_y_se_ve_el_motivo(): void
    {
        $planilla = $this->armar();

        // «400,50» llega así si se aprieta Enter sin salir del campo.
        $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '400,50')])->assertSessionHasErrors();
        $this->assertSame('258.91', $this->aPagarDe($planilla, $this->ana));

        $dos = $this->linea($this->ana, '258.91');
        $dos['conceptos'][] = ['tipo' => 'ingreso', 'ley' => '', 'concepto' => 'Bono', 'importe' => '141.09'];
        $this->actingAs($this->actor)->from(route('planilla.preparar', $planilla))
            ->put(route('planilla.guardar', $planilla), ['accion' => 'guardar', 'lineas' => [$dos]])
            ->assertSessionHasErrors('lineas')->assertRedirect(route('planilla.preparar', $planilla));
        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()->assertSee('En un aguinaldo va un solo monto por persona.');

        $this->assertSame('258.91', $this->aPagarDe($planilla, $this->ana));
        $this->assertSame('borrador', $planilla->fresh()->estado);
        $this->assertSame(0, Gasto::count());
    }

    public function test_dar_mas_y_dar_menos_que_lo_de_ley_avisa_en_la_confirmacion_y_no_frena(): void
    {
        $bea = $this->persona('Bea', 'FICTICIO-2');
        $planilla = $this->armar();
        $lineas = [$this->linea($this->ana, '400.00'), $this->linea($bea, '200.00')];

        $this->guardarSinGenerar($planilla, $lineas)->assertSessionHasNoErrors();
        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()
            ->assertSeeText('Ana Ficticia: se le dan 400.00 y lo de ley son 258.91 (141.09 más).')
            ->assertSeeText('Bea Ficticia: se le dan 200.00, MENOS que lo de ley (258.91). Revisalo antes de generar.');

        $this->actingAs($this->actor)->put(route('planilla.guardar', $planilla), ['lineas' => $lineas])
            ->assertSessionHasNoErrors()->assertRedirect(route('planilla.confirmar.revisar', $planilla));
        $this->actingAs($this->actor)->get(route('planilla.confirmar.revisar', $planilla))
            ->assertOk()
            ->assertSeeInOrder(['MENOS que lo de ley', 'Sí, generar la planilla'])
            ->assertSee('600.00');
        $this->confirmarLoRevisado($this->actor, $planilla)->assertSessionHasNoErrors();

        $this->assertSame('400.00', $this->deudaDe($planilla, $this->ana));
        $this->assertSame('200.00', $this->deudaDe($planilla, $bea));
    }

    public function test_si_cambia_el_sueldo_despues_de_armarlo_avisa_que_se_le_da_menos(): void
    {
        $planilla = $this->armar();

        // Aumento con el borrador ya armado: el monto no se mueve solo. 500.00 × 19 ÷ 30 = 316.67.
        app(SueldoHabitual::class)->registrarMensual($this->actor, $this->ana, [
            'sueldo_mensual' => '500.00', 'vigente_desde' => '2026-12-01', 'motivo' => 'Aumento de prueba', 'confirmar_bajo_minimo' => true,
        ]);

        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()
            ->assertViewHas('deLey', fn ($deLey) => ($deLey[$this->ana->id] ?? null) === '316.67')
            ->assertSeeText('Ana Ficticia: se le dan 258.91, MENOS que lo de ley (316.67). Revisalo antes de generar.');
        $this->assertSame('258.91', $this->aPagarDe($planilla, $this->ana));
    }

    // ── Anticipos ─────────────────────────────────────────────────────────

    public function test_el_anticipo_se_descuenta_en_el_borrador_y_se_aplica_recien_al_generar(): void
    {
        $anticipo = app(RegistrarAnticipo::class)->registrar($this->actor, $this->ana, [
            'fecha' => '2026-12-01', 'importe' => '50.00', 'moneda' => 'USD', 'referencia' => 'recibo de prueba',
        ]);
        $planilla = $this->armar();
        $descuento = [['tipo' => 'descuento', 'ley' => '', 'concepto' => 'Anticipo', 'importe' => '50.00', 'destino' => 'anticipo', 'planilla_anticipo_id' => $anticipo->id]];

        $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '258.91', $descuento)])
            ->assertSessionHasNoErrors()->assertRedirect(route('planilla.show', $planilla));
        $this->assertSame('208.91', $this->aPagarDe($planilla, $this->ana));
        $this->assertSame(0, DB::table('planilla_anticipo_aplicaciones')->count(), 'Un borrador no recupera nada todavía.');
        $this->assertSame(5000, PlanillaAnticipo::findOrFail($anticipo->id)->pendiente());

        // La hoja del borrador muestra el descuento; el aguinaldo sigue siendo el de ley: no hay aviso de «menos».
        $this->actingAs($this->actor)->get(route('planilla.impresos', $planilla))
            ->assertOk()->assertSeeInOrder(['Ana Ficticia', '258.91', '50.00', '208.91']);
        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()->assertDontSee('MENOS que lo de ley')->assertDontSee('tiene un anticipo por descontar');

        $this->generarDesdePreparar($this->actor, $planilla, [$this->linea($this->ana, '258.91', $descuento)])->assertSessionHasNoErrors();
        $this->assertSame('208.91', $this->deudaDe($planilla, $this->ana));
        $this->assertSame(1, DB::table('planilla_anticipo_aplicaciones')->count());
        $this->assertSame(0, PlanillaAnticipo::findOrFail($anticipo->id)->pendiente());
    }

    public function test_el_mismo_anticipo_no_se_recupera_en_la_quincena_y_en_el_aguinaldo_abierto(): void
    {
        $anticipo = app(RegistrarAnticipo::class)->registrar($this->actor, $this->ana, [
            'fecha' => '2026-12-01', 'importe' => '50.00', 'moneda' => 'USD', 'referencia' => 'recibo de prueba',
        ]);
        $descuento = [['tipo' => 'descuento', 'ley' => '', 'concepto' => 'Anticipo', 'importe' => '50.00', 'destino' => 'anticipo', 'planilla_anticipo_id' => $anticipo->id]];

        $aguinaldo = $this->armar();
        $this->guardarSinGenerar($aguinaldo, [$this->linea($this->ana, '258.91', $descuento)])->assertSessionHasNoErrors();

        // Con el aguinaldo abierto se genera la quincena, y ahí también se descuenta el anticipo.
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->quincenaDeDiciembre())->assertSessionHasNoErrors();
        $quincena = $this->quincenaGenerada();
        $this->assertSame('borrador', $quincena->estado, 'Con un anticipo por descontar, la quincena pasa por «Preparar».');
        $this->generarDesdePreparar($this->actor, $quincena, [[
            'planilla_empleado_id' => $this->ana->id, 'salario' => '204.40', 'conceptos' => $descuento,
        ]])->assertSessionHasNoErrors();
        $this->assertSame('confirmada', $quincena->fresh()->estado);
        $this->assertSame(0, PlanillaAnticipo::findOrFail($anticipo->id)->pendiente());

        // El aguinaldo ya no puede recuperar los mismos 50: no se genera.
        $this->actingAs($this->actor)->put(route('planilla.guardar', $aguinaldo), ['lineas' => [$this->linea($this->ana, '258.91', $descuento)]])
            ->assertSessionHasErrors('reparos');
        $this->assertStringContainsString('quedan 0.00 por recuperar', implode(' ', session('errors')->get('reparos')));
        $this->assertSame('borrador', $aguinaldo->fresh()->estado);
        $this->assertSame(1, DB::table('planilla_anticipo_aplicaciones')->count());
    }

    // ── Una quincena de diciembre con el borrador abierto ────────────────

    public function test_una_quincena_de_diciembre_se_genera_en_un_paso_con_el_aguinaldo_abierto(): void
    {
        $aguinaldo = $this->armar();
        $this->guardarSinGenerar($aguinaldo, [$this->linea($this->ana, '400.00')])->assertSessionHasNoErrors();

        $this->actingAs($this->actor)->get(route('planilla.revisar', $this->quincenaDeDiciembre()))
            ->assertOk()->assertSee('Sí, generar la planilla')->assertDontSee('Antes de generar hay que resolver')->assertDontSee('aguinaldo');
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->quincenaDeDiciembre())
            ->assertSessionHasNoErrors();

        $quincena = $this->quincenaGenerada();
        $this->assertSame('confirmada', $quincena->estado);
        $this->assertSame('204.40', $this->deudaDe($quincena, $this->ana));

        // El aguinaldo sigue armado con lo que se le cambió, y se genera después sin problema.
        $this->assertSame('borrador', $aguinaldo->fresh()->estado);
        $this->assertSame('400.00', $this->aPagarDe($aguinaldo, $this->ana));
        $this->generarDesdePreparar($this->actor, $aguinaldo, [$this->linea($this->ana, '400.00')])->assertSessionHasNoErrors();
        $this->assertSame('400.00', $this->deudaDe($aguinaldo, $this->ana));
        $this->assertSame('204.40', $this->deudaDe($quincena, $this->ana));
        $this->assertSame(2, Gasto::count());
    }

    public function test_con_el_aguinaldo_armado_despues_de_la_quincena_se_borra_primero_el_borrador(): void
    {
        // Riesgo 8 del diseño: la quincena de diciembre ya generada, y después se arma el aguinaldo.
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->quincenaDeDiciembre())->assertSessionHasNoErrors();
        $quincena = $this->quincenaGenerada();
        $aguinaldo = $this->armar();

        // Mientras el borrador existe, la quincena no se borra (cuenta como «la que va después»).
        $this->actingAs($this->actor)->delete(route('planilla.destroy', $quincena))->assertSessionHasErrors('borrar');
        $this->assertNotNull($quincena->fresh());

        // La salida: borrar el borrador (no debe nada) y después la quincena.
        $this->actingAs($this->actor)->delete(route('planilla.destroy', $aguinaldo))->assertSessionHasNoErrors();
        $this->actingAs($this->actor)->delete(route('planilla.destroy', $quincena))->assertSessionHasNoErrors();
        $this->assertSame(0, Planilla::count());
        $this->assertSame(0, Gasto::count());
    }

    public function test_quincena_25_tambien_se_arma_en_borrador_por_pantalla(): void
    {
        $datos = ['tipo_periodo' => 'mensual', 'fecha' => '2027-01-20', 'clase' => 'quincena25', 'moneda' => 'USD', 'fecha_pago' => '2027-01-20'];

        $this->actingAs($this->actor)->get(route('planilla.revisar', $datos))
            ->assertOk()->assertSee('Armar la Quincena 25 en borrador')
            ->assertDontSee('Sí, generar la planilla')->assertDontSee('Armar el aguinaldo en borrador');
        $this->actingAs($this->actor)->post(route('planilla.store'), $datos)->assertSessionHasNoErrors();

        $q25 = Planilla::where('clase', 'quincena25')->sole();
        $this->assertSame('borrador', $q25->estado);
        $this->assertSame(0, Gasto::count());
        $this->actingAs($this->actor)->get(route('planilla.impresos', $q25))
            ->assertOk()->assertSee('Quincena 25 2027 para firma', false)
            ->assertDontSee('Planilla para firma', false)->assertDontSee('Aguinaldo 2027 para firma', false);
    }

    // ── Permisos ──────────────────────────────────────────────────────────

    public function test_sin_planilla_gestionar_ve_e_imprime_el_borrador_pero_no_lo_cambia_ni_lo_genera(): void
    {
        $planilla = $this->armar();
        $soloVer = User::factory()->create(['activo' => true]);
        $soloVer->syncPermissions(array_values(array_diff(PermisoSistema::todos(), [PermisoSistema::PlanillaGestionar->value])));

        // Sin los botones de cambiar ni de borrar (el aviso de «Armar» que quedó en la sesión no cuenta).
        $this->actingAs($soloVer)->get(route('planilla.show', $planilla))
            ->assertOk()->assertDontSee('href="'.route('planilla.preparar', $planilla).'"', false)->assertDontSee('Borrar la planilla');
        $this->actingAs($soloVer)->get(route('planilla.impresos', $planilla))->assertOk()->assertSee('258.91');

        $this->actingAs($soloVer)->get(route('planilla.preparar', $planilla))->assertForbidden();
        $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '400.00')], $soloVer)->assertForbidden();
        $this->actingAs($soloVer)->get(route('planilla.confirmar.revisar', $planilla))->assertForbidden();
        $this->actingAs($soloVer)->post(route('planilla.confirmar', $planilla), ['huella' => str_repeat('a', 64)])->assertForbidden();
        $this->actingAs($soloVer)->delete(route('planilla.destroy', $planilla))->assertForbidden();
        $this->actingAs($soloVer)->post(route('planilla.store'), $this->aguinaldo())->assertForbidden();

        $this->assertSame('borrador', $planilla->fresh()->estado);
        $this->assertSame('258.91', $this->aPagarDe($planilla, $this->ana));
        $this->assertSame(0, Gasto::count());
    }

    public function test_sin_planilla_salarios_no_ve_ni_imprime_ni_toca_el_borrador(): void
    {
        $planilla = $this->armar();
        $sinImportes = User::factory()->create(['activo' => true]);
        $sinImportes->syncPermissions(array_values(array_diff(PermisoSistema::todos(), [PermisoSistema::PlanillaSalarios->value])));

        $this->actingAs($sinImportes)->get(route('planilla.show', $planilla))->assertForbidden();
        $this->actingAs($sinImportes)->get(route('planilla.impresos', $planilla))->assertForbidden();
        $this->actingAs($sinImportes)->get(route('planilla.impresos', ['planilla' => $planilla, 'formato' => 'recibo']))->assertForbidden();
        $this->actingAs($sinImportes)->get(route('planilla.preparar', $planilla))->assertForbidden();
        $this->actingAs($sinImportes)->get(route('planilla.confirmar.revisar', $planilla))->assertForbidden();
        $this->actingAs($sinImportes)->post(route('planilla.confirmar', $planilla), ['huella' => str_repeat('a', 64)])->assertForbidden();
        $this->actingAs($sinImportes)->delete(route('planilla.destroy', $planilla))->assertForbidden();
        $this->actingAs($sinImportes)->get(route('planilla.revisar', $this->aguinaldo()))->assertForbidden();

        $this->assertNotNull($planilla->fresh());
        $this->assertSame('borrador', $planilla->fresh()->estado);
        $this->assertSame(0, Gasto::count());
    }
}

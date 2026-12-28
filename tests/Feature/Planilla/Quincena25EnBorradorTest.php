<?php

namespace Tests\Feature\Planilla;

use App\Enums\PermisoSistema;
use App\Models\Gastos\Gasto;
use App\Models\Planilla\Planilla;
use App\Models\Planilla\PlanillaAnticipo;
use App\Models\Planilla\PlanillaConcepto;
use App\Models\Planilla\PlanillaDetalle;
use App\Models\Planilla\PlanillaEmpleado;
use App\Models\User;
use App\Services\Planilla\AltaEmpleado;
use App\Services\Planilla\BajaEmpleado;
use App\Services\Planilla\PrepararPlanilla;
use App\Services\Planilla\RegistrarAnticipo;
use App\Services\Planilla\SueldoHabitual;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * La Quincena 25 se arma en borrador, igual que el aguinaldo: se imprime para revisarla, se
 * le cambia el monto a quien la empresa le da más y recién ahí se genera.
 *
 * Antes se generaba en un paso, y solo quedaba en borrador si alguien tenía un anticipo: ahí
 * «Preparar» la trataba como una quincena, y el sueldo escrito en «Pago del período» se
 * sumaba a la Quincena 25. Ahora va un solo monto por persona, sin salario y sin ningún
 * descuento: la ley la manda pagar entera (DL 499 Art. 1; Instructivo 01/2026, 4.1). A quien
 * la ley deja afuera no se le puede poner un monto. Datos ficticios.
 */
class Quincena25EnBorradorTest extends TestCase
{
    use GeneraDesdePreparar;
    use RefreshDatabase;

    private const PAGO = '2027-01-20';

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

    /** 408.80 al mes desde 2020: con un año o más al 14/01, lo de ley es la mitad, 204.40. */
    private function persona(string $nombre, string $dui, ?string $ingreso = '2020-01-01', ?string $sueldo = '408.80'): PlanillaEmpleado
    {
        return app(AltaEmpleado::class)->registrar($this->actor, [
            'nombres' => $nombre, 'apellidos' => 'Ejemplo', 'documento_tipo' => 'pasaporte', 'dui' => $dui,
            'con_descuentos_ley' => false, 'alta_el' => $ingreso, 'sueldo_mensual' => $sueldo,
            'sueldo_desde' => '2026-01-01', 'confirmar_bajo_minimo' => true, 'confirmar_alta_futura' => true,
        ]);
    }

    /** @return array<string, string> */
    private function q25(): array
    {
        return ['tipo_periodo' => 'mensual', 'fecha' => self::PAGO, 'clase' => 'quincena25', 'moneda' => 'USD', 'fecha_pago' => self::PAGO];
    }

    /** @return array<string, string> */
    private function quincena(string $fecha): array
    {
        return ['tipo_periodo' => 'quincenal', 'fecha' => $fecha, 'clase' => 'regular', 'moneda' => 'USD', 'fecha_pago' => ''];
    }

    /** «Generar una planilla» → Quincena 25 → «Armar la Quincena 25 en borrador». */
    private function armar(): Planilla
    {
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->q25())->assertSessionHasNoErrors();

        return Planilla::where('clase', 'quincena25')->where('estado', 'borrador')->sole();
    }

    /**
     * Una línea como la manda «Preparar»: el salario escondido en cero y el ingreso
     * «Quincena 25 2027» con el monto del campo de la fila.
     *
     * @param  array<int, array<string, mixed>>  $extra
     * @return array<string, mixed>
     */
    private function linea(PlanillaEmpleado $quien, string $importe, array $extra = [], string $salario = '0.00'): array
    {
        return [
            'planilla_empleado_id' => $quien->id, 'salario' => $salario,
            'conceptos' => array_merge([['tipo' => 'ingreso', 'ley' => '', 'concepto' => 'Quincena 25 2027', 'importe' => $importe]], $extra),
        ];
    }

    /** @param  array<int, array<string, mixed>>  $lineas */
    private function guardarSinGenerar(Planilla $planilla, array $lineas, ?User $quien = null)
    {
        return $this->actingAs($quien ?? $this->actor)->put(route('planilla.guardar', $planilla), ['accion' => 'guardar', 'lineas' => $lineas]);
    }

    private function detalleDe(Planilla $planilla, PlanillaEmpleado $quien): PlanillaDetalle
    {
        return PlanillaDetalle::where('planilla_id', $planilla->id)->where('planilla_empleado_id', $quien->id)->sole();
    }

    private function aPagarDe(Planilla $planilla, PlanillaEmpleado $quien): string
    {
        return (string) $this->detalleDe($planilla, $quien)->a_pagar;
    }

    private function avisos(Planilla $planilla, bool $verImportes = true): string
    {
        return implode(' ', app(PrepararPlanilla::class)->avisosParaConfirmar($planilla->fresh()->load('detalles.conceptos', 'detalles.empleado'), $verImportes));
    }

    private function reparos(Planilla $planilla): string
    {
        return implode(' ', app(PrepararPlanilla::class)->reparosParaConfirmar($planilla->fresh()->load('detalles.conceptos', 'detalles.empleado')));
    }

    private function errores(string $campo): string
    {
        return implode(' ', session('errors')->get($campo));
    }

    // ── Armar, imprimir y la pantalla ──────────────────────────────────────

    public function test_generar_la_quincena_25_la_deja_armada_en_borrador_y_sin_deber_nada(): void
    {
        $respuesta = $this->actingAs($this->actor)->post(route('planilla.store'), $this->q25());

        $planilla = Planilla::sole();
        $respuesta->assertSessionHasNoErrors()
            ->assertRedirect(route('planilla.show', $planilla))
            ->assertSessionHas('planilla.aviso', fn ($aviso) => str_contains($aviso, 'La Quincena 25 quedó armada en borrador')
                && ! str_contains($aviso, 'adelanto'));
        $this->assertSame('borrador', $planilla->estado);

        $detalle = $this->detalleDe($planilla, $this->ana);
        $this->assertSame('0.00', (string) $detalle->salario);
        $this->assertSame('204.40', (string) $detalle->a_pagar);
        $ingreso = $detalle->conceptos()->sole();
        $this->assertSame(['ingreso', 'Quincena 25 2027', '204.40'], [$ingreso->tipo, $ingreso->concepto, (string) $ingreso->importe]);
        $this->assertSame(0, Gasto::count(), 'Un borrador no debe nada todavía.');
    }

    public function test_la_revision_dice_que_se_arma_en_borrador_y_no_ofrece_generar(): void
    {
        $this->actingAs($this->actor)->get(route('planilla.revisar', $this->q25()))
            ->assertOk()
            ->assertSee('Se va a armar en borrador')
            ->assertSee('La Quincena 25 queda en borrador.')
            ->assertSee('La imprimís para revisarla, cambiás los montos que haga falta y recién ahí la generás.')
            ->assertSee('Mientras tanto no se debe nada.')
            ->assertSee('Armar la Quincena 25 en borrador')
            ->assertSee('204.40')
            ->assertDontSee('Sí, generar la planilla')
            ->assertDontSee('Seguir a revisar la planilla')
            ->assertDontSee('Queda lo que se le debe');

        $this->assertSame(0, Planilla::count());
    }

    public function test_la_ficha_del_borrador_ofrece_imprimirla_y_cambiar_montos_o_generar(): void
    {
        $planilla = $this->armar();

        $this->actingAs($this->actor)->get(route('planilla.show', $planilla))
            ->assertOk()
            ->assertSee('Todavía no se debe nada. Imprimila para revisarla')
            ->assertSee('Al generar queda fija.')
            ->assertSeeInOrder(['Imprimir el borrador', 'href="'.route('planilla.preparar', $planilla).'"', 'Cambiar montos o generar'], false)
            ->assertDontSee('Terminar y generar');
    }

    public function test_los_impresos_del_borrador_dicen_quincena_25_y_que_se_paga_entera(): void
    {
        $planilla = $this->armar();

        $this->actingAs($this->actor)->get(route('planilla.impresos', $planilla))
            ->assertOk()
            ->assertSee('Quincena 25 2027 para firma', false)
            ->assertSee('Borrador')->assertSee('A pagar')->assertSee('204.40')
            // Como el aguinaldo: no paga tiempo, el folio no dice un período.
            ->assertSee('Sin pagar · impresa el', false)
            ->assertSee('La Quincena 25 se paga entera: el sistema no descuenta ISSS, AFP, renta ni ningún otro concepto.')
            ->assertDontSee('Planilla para firma', false)
            ->assertDontSee('propuesta del sistema')
            ->assertDontSee('firma-celda', false)
            ->assertDontSee('Entregó el pago')
            ->assertDontSee('01–31');

        $this->actingAs($this->actor)->get(route('planilla.impresos', ['planilla' => $planilla, 'formato' => 'recibo']))
            ->assertOk()
            ->assertSee('Detalle de la Quincena 25', false)
            ->assertSee('del año 2027')
            ->assertSeeInOrder(['Quincena 25 2027', '204.40'])
            ->assertSee('La Quincena 25 se paga entera')
            ->assertDontSee('Detalle de la quincena', false)
            ->assertDontSee('Período pagado')
            ->assertDontSee('Importe del período');
    }

    public function test_preparar_tiene_un_solo_campo_quincena_25_con_lo_de_ley_y_guardar_sin_generar(): void
    {
        $planilla = $this->armar();

        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()
            ->assertSee('Esto es un borrador y no debe nada', false)
            ->assertSee('al generar queda fija')
            ->assertSee('>Quincena 25</label>', false)
            ->assertSeeInOrder(['type="submit" name="accion" value="guardar"', 'Guardar sin generar', 'Generar la Quincena 25'], false)
            ->assertSee('La Quincena 25 se paga entera: sin ISSS, AFP, renta ni ningún otro descuento.')
            ->assertViewHas('deLey', [$this->ana->id => '204.40'])
            ->assertViewHas('conceptoAguinaldo', 'Quincena 25 2027')
            ->assertDontSee('Pago del período')
            ->assertDontSeeText('habitual')
            ->assertDontSee('Período trabajado')
            ->assertDontSee('Agregar extra')
            ->assertDontSee('Agregar descuento')
            ->assertDontSee('Generar la planilla')
            ->assertDontSee('de esta quincena');
    }

    public function test_en_el_celular_la_nota_del_detalle_ocupa_su_renglon_y_mide_44_px(): void
    {
        $planilla = $this->armar();
        $html = $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))->assertOk()->getContent();

        // Es lo único que queda en el detalle de la Quincena 25: medía 74 × 34 px en 375 px.
        $this->assertMatchesRegularExpression('/<div class="[^"]*\bw-full sm:w-auto sm:flex-1\b[^"]*">\s*<label :for="\'nota-\'\+i"/', $html);
        $this->assertMatchesRegularExpression('/<input :id="\'nota-\'\+i"[^>]*class="[^"]*\bmin-h-11\b/', $html);
    }

    public function test_ninguna_pantalla_ni_impreso_de_la_quincena_25_dice_aguinaldo(): void
    {
        $paginas = ['revisión' => $this->actingAs($this->actor)->get(route('planilla.revisar', $this->q25()))];
        $planilla = $this->armar();
        $paginas['ficha'] = $this->actingAs($this->actor)->get(route('planilla.show', $planilla));
        $paginas['hoja'] = $this->actingAs($this->actor)->get(route('planilla.impresos', $planilla));
        $paginas['recibo'] = $this->actingAs($this->actor)->get(route('planilla.impresos', ['planilla' => $planilla, 'formato' => 'recibo']));
        $paginas['confirmación'] = $this->actingAs($this->actor)->get(route('planilla.confirmar.revisar', $planilla));

        foreach ($paginas as $cual => $pagina) {
            $this->assertStringNotContainsStringIgnoringCase('aguinaldo', $pagina->assertOk()->getContent(), 'La '.$cual.' habla del aguinaldo.');
        }

        // «Preparar» comparte el código de la pantalla con el aguinaldo: lo que se lee, no.
        $preparar = $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))->assertOk()->getContent();
        $this->assertStringNotContainsStringIgnoringCase('aguinaldo', strip_tags($preparar));
    }

    // ── El monto: uno solo, sin el sueldo encima ──────────────────────────

    public function test_el_salario_que_llegue_no_se_suma_a_la_quincena_25(): void
    {
        $planilla = $this->armar();

        // La cifra de la pista «habitual» y el sueldo del mes: antes se sumaban.
        foreach (['204.40', '408.80'] as $salario) {
            $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '204.40', [], $salario)
                + ['periodo_desde' => '2027-01-01', 'periodo_hasta' => '2027-01-15']])
                ->assertSessionHasNoErrors()->assertRedirect(route('planilla.show', $planilla));

            $detalle = $this->detalleDe($planilla, $this->ana);
            $this->assertSame('0.00', (string) $detalle->salario);
            $this->assertNull($detalle->periodo_desde);
            $this->assertSame('204.40', (string) $detalle->a_pagar, 'Con '.$salario.' de salario se pagaría sueldo más Quincena 25.');
        }
    }

    public function test_quitar_y_volver_a_agregar_a_una_persona_no_le_suma_el_sueldo(): void
    {
        $bea = $this->persona('Bea', 'FICTICIO-2');
        $planilla = $this->armar();

        $this->guardarSinGenerar($planilla, [$this->linea($bea, '204.40')])->assertSessionHasNoErrors();
        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()
            ->assertSeeText('Ana Ejemplo: está activa y no está en esta Quincena 25. Si le toca, agregala.')
            ->assertViewHas('deLey', fn ($deLey) => ($deLey[$this->ana->id] ?? null) === '204.40');

        // La pantalla vieja la volvía a poner con su quincena de siempre en «Pago del período».
        $this->guardarSinGenerar($planilla, [$this->linea($bea, '204.40'), $this->linea($this->ana, '204.40', [], '204.40')])
            ->assertSessionHasNoErrors();

        $detalle = $this->detalleDe($planilla, $this->ana);
        $this->assertSame('0.00', (string) $detalle->salario);
        $this->assertSame('204.40', (string) $detalle->a_pagar);
        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()->assertDontSee('no está en esta Quincena 25');
    }

    public function test_quien_entro_en_el_anio_cobra_la_parte_proporcional(): void
    {
        // Del 14/07/2026 al 14/01/2027, los dos incluidos: 185 días. 204.40 × 185 ÷ 365 = 103.60.
        $cata = $this->persona('Cata', 'FICTICIO-3', '2026-07-14');
        $planilla = $this->armar();

        $this->assertSame('103.60', $this->aPagarDe($planilla, $cata));
        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()->assertViewHas('deLey', fn ($deLey) => ($deLey[$cata->id] ?? null) === '103.60');
    }

    public function test_va_un_solo_monto_por_persona(): void
    {
        $planilla = $this->armar();
        $linea = $this->linea($this->ana, '204.40');
        $linea['conceptos'][] = ['tipo' => 'ingreso', 'ley' => '', 'concepto' => 'Bono', 'importe' => '45.60'];

        try {
            app(PrepararPlanilla::class)->guardarLineas($this->actor, $planilla, [$linea]);
            $this->fail('Dos montos para la misma persona no se guardan.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('En la Quincena 25 va un solo monto por persona. Si la empresa le da más, subí ese monto.', implode(' ', $e->errors()['lineas'] ?? []));
        }

        $this->assertSame('204.40', $this->aPagarDe($planilla, $this->ana));
    }

    public function test_el_nombre_del_concepto_lo_pone_el_servidor(): void
    {
        $planilla = $this->armar();
        $linea = $this->linea($this->ana, '250.00');
        $linea['conceptos'][0]['concepto'] = 'Bono';

        app(PrepararPlanilla::class)->guardarLineas($this->actor, $planilla, [$linea]);

        $this->assertSame('Quincena 25 2027', $this->detalleDe($planilla, $this->ana)->conceptos()->sole()->concepto);
    }

    // ── Sin descuentos: se paga entera ─────────────────────────────────────

    public function test_no_se_le_descuenta_nada_ni_un_anticipo_ni_a_un_tercero(): void
    {
        $anticipo = app(RegistrarAnticipo::class)->registrar($this->actor, $this->ana, [
            'fecha' => '2026-12-01', 'importe' => '50.00', 'moneda' => 'USD', 'referencia' => 'recibo de prueba',
        ]);
        $planilla = $this->armar();

        $descuentos = [
            ['tipo' => 'descuento', 'ley' => '', 'concepto' => 'Anticipo', 'importe' => '50.00', 'destino' => 'anticipo', 'planilla_anticipo_id' => $anticipo->id],
            ['tipo' => 'descuento', 'ley' => '', 'concepto' => 'Cuota de préstamo', 'importe' => '20.00', 'destino' => 'tercero', 'tercero' => 'Cooperativa de prueba'],
            ['tipo' => 'descuento', 'ley' => '', 'concepto' => 'Faltante de caja', 'importe' => '10.00', 'destino' => 'otro'],
        ];

        foreach ($descuentos as $descuento) {
            // Ni guardando sin generar ni generando.
            foreach ([['accion' => 'guardar'], []] as $extra) {
                $this->actingAs($this->actor)->put(route('planilla.guardar', $planilla), $extra + ['lineas' => [$this->linea($this->ana, '204.40', [$descuento])]])
                    ->assertSessionHasErrors('lineas');
                $this->assertStringContainsString('La Quincena 25 se paga entera: la ley no deja descontarle nada, ni adelantos ni préstamos.', $this->errores('lineas'));
            }
        }

        $this->assertSame('204.40', $this->aPagarDe($planilla, $this->ana));
        $this->assertSame(1, $this->detalleDe($planilla, $this->ana)->conceptos()->count());
        $this->assertSame('borrador', $planilla->fresh()->estado);
        $this->assertSame(5000, PlanillaAnticipo::findOrFail($anticipo->id)->pendiente());
    }

    public function test_no_muestra_renglones_de_descuentos_anticipos_ni_terceros(): void
    {
        $planilla = $this->armar();

        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()
            ->assertDontSee('Se entregan a terceros')
            ->assertDontSee('Adelantos ya pagados')
            ->assertDontSee('Otros descuentos')
            ->assertDontSee('lo que se entrega a terceros')
            // El total de descuentos, el suyo y el de cada persona, solo si quedó uno de un
            // borrador de antes, que el reparo manda quitar.
            ->assertSee('x-show="suma(\'descuentos\') > 0"', false)
            ->assertSee('x-show="descuentos(l) > 0"', false);

        $this->actingAs($this->actor)->get(route('planilla.confirmar.revisar', $planilla))
            ->assertOk()->assertSee('Queda lo que se le debe a cada persona')->assertDontSee('a los terceros');

        $this->generarDesdePreparar($this->actor, $planilla, [$this->linea($this->ana, '204.40')])->assertSessionHasNoErrors();
        $this->actingAs($this->actor)->get(route('planilla.show', $planilla))
            ->assertOk()->assertSee('Dinero desembolsado')->assertDontSee('Incluye los adelantos que se descontaron');
    }

    public function test_un_borrador_de_antes_con_un_descuento_no_se_genera(): void
    {
        $planilla = $this->armar();
        // Antes de este cambio, un anticipo dejaba la Quincena 25 en borrador para descontarlo.
        PlanillaConcepto::create([
            'planilla_detalle_id' => $this->detalleDe($planilla, $this->ana)->id, 'tipo' => 'descuento',
            'concepto' => 'Anticipo', 'importe' => '50.00', 'destino' => 'otro', 'orden' => 1,
        ]);

        $this->assertStringContainsString('Ana Ejemplo: lleva el descuento «Anticipo», y la Quincena 25 se paga entera.', $this->reparos($planilla));
        $this->confirmarLoRevisado($this->actor, $planilla)->assertSessionHasErrors('reparos');
        $this->assertSame('borrador', $planilla->fresh()->estado);
        $this->assertSame(0, Gasto::count());
    }

    public function test_con_un_anticipo_con_saldo_se_arma_igual_y_el_anticipo_queda_para_la_quincena_siguiente(): void
    {
        $anticipo = app(RegistrarAnticipo::class)->registrar($this->actor, $this->ana, [
            'fecha' => '2026-12-01', 'importe' => '50.00', 'moneda' => 'USD', 'referencia' => 'recibo de prueba',
        ]);

        $this->actingAs($this->actor)->get(route('planilla.revisar', $this->q25()))
            ->assertOk()->assertSee('Armar la Quincena 25 en borrador')->assertDontSee('adelanto por descontar');
        $planilla = $this->armar();

        // No invita a descontarlo: la ley no lo deja.
        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()->assertDontSee('tiene un adelanto por descontar')->assertDontSee('Descontar todo');

        $this->generarDesdePreparar($this->actor, $planilla, [$this->linea($this->ana, '204.40')])->assertSessionHasNoErrors();
        $this->assertSame('confirmada', $planilla->fresh()->estado);
        $this->assertSame('204.40', (string) $this->detalleDe($planilla, $this->ana)->gasto->importe);
        $this->assertSame(0, DB::table('planilla_anticipo_aplicaciones')->count());
        $this->assertSame(5000, PlanillaAnticipo::findOrFail($anticipo->id)->pendiente());

        // La primera quincena de febrero sí lo ofrece.
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->quincena('2027-02-01'))->assertSessionHasNoErrors();
        $quincena = Planilla::where('clase', 'regular')->sole();
        $this->assertSame('borrador', $quincena->estado);
        $this->actingAs($this->actor)->get(route('planilla.preparar', $quincena))
            ->assertOk()->assertSee('tiene un adelanto por descontar')->assertSee('Descontar todo');
    }

    // ── Avisos y frenos ────────────────────────────────────────────────────

    public function test_avisa_a_quien_se_le_da_mas_o_menos_que_lo_de_ley_sin_frenar(): void
    {
        $planilla = $this->armar();
        $preparar = app(PrepararPlanilla::class);

        $this->assertStringNotContainsString('lo de ley', $this->avisos($planilla));

        $preparar->guardarLineas($this->actor, $planilla, [$this->linea($this->ana, '250.00')]);
        $this->assertStringContainsString('Ana Ejemplo: se le dan 250.00 y lo de ley son 204.40 (45.60 más).', $this->avisos($planilla));
        $sinImportes = $this->avisos($planilla, false);
        $this->assertStringContainsString('Ana Ejemplo: su Quincena 25 no es la de ley.', $sinImportes);
        $this->assertStringNotContainsString('250.00', $sinImportes);
        $this->assertSame('', $this->reparos($planilla));

        $preparar->guardarLineas($this->actor, $planilla, [$this->linea($this->ana, '150.00')]);
        $this->assertStringContainsString('Ana Ejemplo: se le dan 150.00, MENOS que lo de ley (204.40). Revisalo antes de generar.', $this->avisos($planilla));
        $this->assertSame('', $this->reparos($planilla));
    }

    public function test_a_quien_gana_mas_de_1500_al_mes_no_se_le_pone_monto_y_con_1500_justos_si_entra(): void
    {
        $dora = $this->persona('Dora', 'FICTICIO-4', '2020-01-01', '2000.00');
        $eva = $this->persona('Eva', 'FICTICIO-5', '2020-01-01', '1500.00');
        $planilla = $this->armar();

        $this->assertSame('750.00', $this->aPagarDe($planilla, $eva));
        $this->assertSame(0, PlanillaDetalle::where('planilla_id', $planilla->id)->where('planilla_empleado_id', $dora->id)->count());
        $this->assertStringContainsString('Dora Ejemplo queda fuera: gana más de $1,500.00 al mes.', $this->avisos($planilla));
        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()->assertViewHas('deLey', fn ($deLey) => ($deLey[$dora->id] ?? null) === '0.00');

        // Agregada a mano con un monto: ni se guarda ni se genera.
        $lineas = [$this->linea($this->ana, '204.40'), $this->linea($eva, '750.00'), $this->linea($dora, '1000.00')];
        foreach ([['accion' => 'guardar'], []] as $extra) {
            $this->actingAs($this->actor)->put(route('planilla.guardar', $planilla), $extra + ['lineas' => $lineas])
                ->assertSessionHasErrors('lineas');
            $this->assertStringContainsString('Dora Ejemplo: no le toca la Quincena 25 (gana más de $1,500.00 al mes). Quitala; si le querés dar algo, va como extra en una quincena normal.', $this->errores('lineas'));
        }
        $this->assertSame(0, PlanillaDetalle::where('planilla_id', $planilla->id)->where('planilla_empleado_id', $dora->id)->count());

        // Sin monto se guarda, pero el reparo dice por qué no se genera.
        $lineas[2] = $this->linea($dora, '0.00');
        $this->guardarSinGenerar($planilla, $lineas)->assertSessionHasNoErrors();
        $this->actingAs($this->actor)->get(route('planilla.show', $planilla))
            ->assertOk()->assertSeeText('Dora Ejemplo: no le toca la Quincena 25 (gana más de $1,500.00 al mes)');
        $this->actingAs($this->actor)->put(route('planilla.guardar', $planilla), ['lineas' => $lineas])->assertSessionHasErrors('reparos');

        $this->assertSame('borrador', $planilla->fresh()->estado);
        $this->assertSame(0, Gasto::count());
    }

    public function test_el_reparo_que_la_frena_se_lee_en_modo_oscuro(): void
    {
        $dora = $this->persona('Dora', 'FICTICIO-4', '2020-01-01', '2000.00');
        $planilla = $this->armar();
        $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '204.40'), $this->linea($dora, '0.00')])->assertSessionHasNoErrors();

        // text-amber-900 no tiene tono oscuro en el CSS de producción: sobre el fondo oscuro
        // quedaba con un contraste de 2 a 1. text-amber-800 sí lo tiene.
        foreach (['planilla.show' => 'Antes de generarla hay que resolver', 'planilla.preparar' => 'Antes de confirmar hay que resolver'] as $ruta => $titulo) {
            $html = $this->actingAs($this->actor)->get(route($ruta, $planilla))->assertOk()->assertSeeText('Dora Ejemplo: no le toca la Quincena 25')->getContent();
            $this->assertMatchesRegularExpression('/class="[^"]*\btext-amber-800\b[^"]*"[^>]*>\s*<p class="font-medium">'.$titulo.'/u', $html, 'La caja de '.$ruta.' no se lee en modo oscuro.');
        }
    }

    public function test_a_quien_entro_despues_del_14_de_enero_no_se_le_pone_monto(): void
    {
        $fina = $this->persona('Fina', 'FICTICIO-6', '2027-01-16');
        $planilla = $this->armar();

        $this->assertSame(0, PlanillaDetalle::where('planilla_id', $planilla->id)->where('planilla_empleado_id', $fina->id)->count());
        $this->assertStringContainsString('Fina Ejemplo queda fuera: entró después del 14/01/2027.', $this->avisos($planilla));

        $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '204.40'), $this->linea($fina, '204.40')])
            ->assertSessionHasErrors('lineas');
        $this->assertStringContainsString('Fina Ejemplo: no le toca la Quincena 25 (entró después del 14/01/2027).', $this->errores('lineas'));
        $this->assertSame(0, PlanillaDetalle::where('planilla_id', $planilla->id)->where('planilla_empleado_id', $fina->id)->count());
    }

    public function test_a_quien_entro_despues_del_14_de_enero_no_se_le_pone_monto_aunque_le_falte_el_sueldo(): void
    {
        $planilla = $this->armar();
        // Entra a Personal con la Quincena 25 ya armada y sin sueldo cargado todavía. Antes,
        // «falta el sueldo» tapaba que entró después del corte: Preparar invitaba a agregarla
        // y «Guardar sin generar» le dejaba el monto, que salía en el borrador impreso.
        $gabi = $this->persona('Gabi', 'FICTICIO-7', '2027-01-16', null);

        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()
            ->assertSeeText('Gabi Ejemplo queda fuera: entró después del 14/01/2027.')
            ->assertDontSeeText('Gabi Ejemplo: está activa y no está en esta Quincena 25');

        $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '204.40'), $this->linea($gabi, '204.40')])
            ->assertSessionHasErrors('lineas');
        $this->assertStringContainsString('Gabi Ejemplo: no le toca la Quincena 25 (entró después del 14/01/2027).', $this->errores('lineas'));
        $this->assertSame(0, PlanillaDetalle::where('planilla_id', $planilla->id)->where('planilla_empleado_id', $gabi->id)->count());
    }

    public function test_si_deja_de_tocarle_despues_de_armarla_no_se_genera(): void
    {
        $planilla = $this->armar();

        // Aumento a más de $1,500 con el borrador ya armado: el día del pago gana más del tope.
        app(SueldoHabitual::class)->registrarMensual($this->actor, $this->ana, [
            'sueldo_mensual' => '2000.00', 'vigente_desde' => '2027-01-01', 'motivo' => 'Aumento de prueba',
        ]);

        $this->assertStringContainsString('Ana Ejemplo: no le toca la Quincena 25 (gana más de $1,500.00 al mes).', $this->reparos($planilla));
        // El aviso no la presenta como «la empresa le da más»: el reparo ya dice que no le toca.
        $this->assertStringNotContainsString('lo de ley son 0.00', $this->avisos($planilla));
        $this->assertStringNotContainsString('no es la de ley', $this->avisos($planilla, false));
        $this->confirmarLoRevisado($this->actor, $planilla)->assertSessionHasErrors('reparos');
        $this->assertSame('borrador', $planilla->fresh()->estado);
        $this->assertSame(0, Gasto::count());
    }

    public function test_si_el_freno_corta_el_guardado_no_se_pierde_lo_escrito_y_la_fila_dice_por_que(): void
    {
        $bea = $this->persona('Bea', 'FICTICIO-2');
        $dora = $this->persona('Dora', 'FICTICIO-4', '2020-01-01', '2000.00');
        $planilla = $this->armar();
        app(SueldoHabitual::class)->registrarMensual($this->actor, $this->ana, [
            'sueldo_mensual' => '2000.00', 'vigente_desde' => '2027-01-01', 'motivo' => 'Aumento de prueba',
        ]);

        // El motivo va en la fila de cada una: la de Ana y la de Dora, si la agregan a mano.
        $motivo = 'no le toca la Quincena 25 (gana más de $1,500.00 al mes). Quitala; si le querés dar algo, va como extra en una quincena normal.';
        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()
            ->assertViewHas('sinQuincena25', fn ($sin) => ($sin[$this->ana->id] ?? null) === $motivo
                && ($sin[$dora->id] ?? null) === $motivo && ! isset($sin[$bea->id]));

        // Se cambia a Bea a 250.00 y el freno de Ana corta el guardado: no se guardó nada, pero
        // lo escrito sigue en la pantalla. Antes volvía con 204.40 y sin decir nada.
        $respuesta = $this->from(route('planilla.preparar', $planilla))->followingRedirects()
            ->put(route('planilla.guardar', $planilla), ['accion' => 'guardar', 'lineas' => [$this->linea($this->ana, '204.40'), $this->linea($bea, '250.00')]])
            ->assertOk()
            ->assertSeeText('Revisá estos datos. No se guardó nada. Lo que escribiste sigue abajo.')
            ->assertSeeText('Ana Ejemplo: no le toca la Quincena 25 (gana más de $1,500.00 al mes)');

        $this->assertSame('204.40', $this->aPagarDe($planilla, $bea));
        $this->assertStringContainsString('250.00', $respuesta->getContent());
    }

    public function test_quien_queda_de_baja_con_el_borrador_armado_no_la_cobra_entera_ni_se_agrega_por_un_put(): void
    {
        $bea = $this->persona('Bea', 'FICTICIO-2');
        $planilla = $this->armar();
        $this->assertSame('204.40', $this->aPagarDe($planilla, $bea));

        // Renuncia entre que se arma y que se genera: su Quincena 25 va en su liquidación
        // (Instructivo 01/2026, 4.12 b), no entera en la planilla de enero.
        app(BajaEmpleado::class)->dar($this->actor, $bea, '2027-01-05', 'renuncia');

        $this->assertStringContainsString('Bea Ejemplo: tiene baja el 05/01/2027: lo que le toque de la Quincena 25 va en su liquidación. Quitala.', $this->reparos($planilla));
        $this->confirmarLoRevisado($this->actor, $planilla)->assertSessionHasErrors('reparos');
        $this->assertSame('borrador', $planilla->fresh()->estado);
        $this->assertSame(0, Gasto::count());

        // La pantalla solo ofrece a quien está activo; un PUT armado a mano tampoco la agrega.
        $caro = $this->persona('Caro', 'FICTICIO-8');
        app(BajaEmpleado::class)->dar($this->actor, $caro, '2026-10-15', 'renuncia');

        $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '204.40'), $this->linea($caro, '204.40')])
            ->assertSessionHasErrors('lineas');
        $this->assertStringContainsString('Caro Ejemplo: tiene baja el 15/10/2026: lo que le toque de la Quincena 25 va en su liquidación. Quitala.', $this->errores('lineas'));
        $this->assertSame(0, PlanillaDetalle::where('planilla_id', $planilla->id)->where('planilla_empleado_id', $caro->id)->count());

        // Sin ella, se genera con las demás.
        $this->generarDesdePreparar($this->actor, $planilla, [$this->linea($this->ana, '204.40')])->assertSessionHasNoErrors();
        $this->assertSame('confirmada', $planilla->fresh()->estado);
        $this->assertSame('204.40', (string) Gasto::sole()->importe);
    }

    public function test_con_un_reparo_no_queda_ni_el_borrador(): void
    {
        $this->persona('Bea', 'FICTICIO-2', '2020-01-01', null);

        $this->actingAs($this->actor)->get(route('planilla.revisar', $this->q25()))
            ->assertOk()
            ->assertSeeText('Bea Ejemplo: falta el sueldo para calcularlo')
            ->assertDontSee('Armar la Quincena 25 en borrador')
            ->assertDontSee('Sí, generar la planilla');

        $this->actingAs($this->actor)->post(route('planilla.store'), $this->q25())->assertSessionHasErrors('reparos');
        $this->assertStringContainsString('falta el sueldo', $this->errores('reparos'));
        $this->assertSame(0, Planilla::count());
    }

    // ── El recorrido de la oficina ─────────────────────────────────────────

    public function test_recorrido_completo_armar_imprimir_cambiar_el_monto_y_generar(): void
    {
        $planilla = $this->armar();
        $this->actingAs($this->actor)->get(route('planilla.impresos', $planilla))->assertOk()->assertSee('204.40');

        // «Guardar sin generar» con 250.00 e imprimir otra vez.
        $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '250.00')])
            ->assertSessionHasNoErrors()->assertRedirect(route('planilla.show', $planilla))
            ->assertSessionHas('planilla.aviso', fn ($aviso) => str_contains($aviso, 'Cambios guardados'));
        $this->assertSame(0, Gasto::count());
        $this->actingAs($this->actor)->get(route('planilla.impresos', $planilla))
            ->assertOk()->assertSee('250.00')->assertDontSee('204.40');

        // «Generar la Quincena 25»: la confirmación dice a quién se le cambió y que queda fija.
        $this->actingAs($this->actor)->put(route('planilla.guardar', $planilla), ['lineas' => [$this->linea($this->ana, '250.00')]])
            ->assertSessionHasNoErrors()->assertRedirect(route('planilla.confirmar.revisar', $planilla));
        $confirmacion = $this->actingAs($this->actor)->get(route('planilla.confirmar.revisar', $planilla))
            ->assertOk()
            ->assertSee('250.00')
            ->assertSee('lo de ley son 204.40')
            ->assertSee('Al generar, los importes ya no se cambian.')
            ->assertSee('Sí, generar la planilla');

        $this->actingAs($this->actor)->post(route('planilla.confirmar', $planilla), ['huella' => $confirmacion->viewData('huella')])
            ->assertSessionHasNoErrors()->assertRedirect(route('planilla.impresos', $planilla));

        $this->assertSame('confirmada', $planilla->fresh()->estado);
        $this->assertSame(1, Gasto::count());
        $this->assertSame('250.00', (string) $this->detalleDe($planilla, $this->ana)->gasto->importe, 'Se le debe lo que se le cambió.');

        $this->actingAs($this->actor)->get(route('planilla.impresos', $planilla))
            ->assertOk()->assertSee('Quincena 25 2027 para firma', false)->assertSee('Pagada el 20/01/2027', false)
            ->assertDontSee('propuesta del sistema');
        $this->actingAs($this->actor)->get(route('planilla.impresos', ['planilla' => $planilla, 'formato' => 'recibo']))
            ->assertOk()->assertSee('Recibo de pago')
            ->assertSeeInOrder(['del año 2027', 'Quincena 25 2027', '250.00'])
            ->assertDontSee('Período pagado');
    }

    public function test_generada_queda_fija(): void
    {
        $planilla = $this->armar();
        $this->generarDesdePreparar($this->actor, $planilla, [$this->linea($this->ana, '250.00')])->assertSessionHasNoErrors();

        foreach ([['accion' => 'guardar'], []] as $extra) {
            $this->actingAs($this->actor)->put(route('planilla.guardar', $planilla), $extra + ['lineas' => [$this->linea($this->ana, '300.00')]])
                ->assertSessionHasErrors('estado');
        }

        $this->assertSame('250.00', $this->aPagarDe($planilla, $this->ana));
        $this->assertSame('250.00', (string) Gasto::sole()->importe);
        $this->actingAs($this->actor)->get(route('planilla.confirmar.revisar', $planilla))->assertRedirect(route('planilla.show', $planilla));
        $this->actingAs($this->actor)->get(route('planilla.show', $planilla))
            ->assertOk()->assertDontSee('Cambiar montos o generar')->assertDontSee('Imprimir el borrador');
    }

    public function test_doble_clic_borrar_anular_y_rehacer(): void
    {
        $planilla = $this->armar();
        $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '250.00')])->assertSessionHasNoErrors();

        // Otra vez «Armar»: no pisa lo escrito.
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->q25())
            ->assertSessionHasErrors(['periodo' => 'Ya hay un borrador de «Quincena 25 2027» que quedó de antes. Terminalo o borralo.']);
        $this->assertSame(1, Planilla::count());
        $this->assertSame('250.00', $this->aPagarDe($planilla, $this->ana));

        // Borrado el borrador, se vuelve a armar con lo de ley.
        $this->actingAs($this->actor)->delete(route('planilla.destroy', $planilla))->assertSessionHasNoErrors();
        $this->assertSame(0, Planilla::count());
        $otra = $this->armar();
        $this->assertSame('204.40', $this->aPagarDe($otra, $this->ana));
        $this->assertSame(1, $otra->vez());

        // Generada y anulada, se vuelve a armar en borrador y dice su versión.
        $this->generarDesdePreparar($this->actor, $otra, [$this->linea($this->ana, '204.40')])->assertSessionHasNoErrors();
        $this->actingAs($this->actor)->post(route('planilla.anular', $otra), ['motivo' => 'Se generó con el monto equivocado.'])
            ->assertSessionHasNoErrors();
        $tercera = $this->armar();
        $this->assertSame('204.40', $this->aPagarDe($tercera, $this->ana));
        $this->assertSame(2, $tercera->vez());
        $this->actingAs($this->actor)->get(route('planilla.impresos', $tercera))->assertOk()->assertSee('versión 2');
    }

    public function test_si_algo_cambio_despues_de_ver_la_confirmacion_no_genera(): void
    {
        $planilla = $this->armar();
        $huella = $this->actingAs($this->actor)->get(route('planilla.confirmar.revisar', $planilla))->assertOk()->viewData('huella');

        $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '250.00')])->assertSessionHasNoErrors();

        $this->actingAs($this->actor)->post(route('planilla.confirmar', $planilla), ['huella' => $huella])
            ->assertSessionHasErrors('huella');
        $this->assertSame('borrador', $planilla->fresh()->estado);
        $this->assertSame(0, Gasto::count());
    }

    public function test_la_primera_quincena_de_enero_se_genera_en_un_paso_con_la_quincena_25_abierta(): void
    {
        $q25 = $this->armar();

        $this->actingAs($this->actor)->get(route('planilla.revisar', $this->quincena('2027-01-01')))
            ->assertOk()->assertSee('Sí, generar la planilla')->assertDontSee('Antes de generar hay que resolver')->assertDontSee('Quincena 25');
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->quincena('2027-01-01'))->assertSessionHasNoErrors();

        $quincena = Planilla::where('clase', 'regular')->sole();
        $this->assertSame('confirmada', $quincena->estado);
        $this->assertSame('204.40', (string) $this->detalleDe($quincena, $this->ana)->gasto->importe);
        $this->assertSame('borrador', $q25->fresh()->estado);
        $this->assertSame('204.40', $this->aPagarDe($q25, $this->ana));

        // Una quincena sigue pagando su período, con «Pago del período».
        $segunda = app(PrepararPlanilla::class)->abrir($this->actor, $this->quincena('2027-01-16'));
        $this->actingAs($this->actor)->get(route('planilla.preparar', $segunda))
            ->assertOk()->assertSee('Pago del período')->assertDontSee('Guardar sin generar');
    }

    // ── Permisos ───────────────────────────────────────────────────────────

    public function test_sin_permiso_de_importes_no_se_arma_ni_se_cambia_ni_se_imprime(): void
    {
        $sinImportes = User::factory()->create(['activo' => true]);
        $sinImportes->syncPermissions(array_values(array_diff(PermisoSistema::todos(), [PermisoSistema::PlanillaSalarios->value])));

        $this->actingAs($sinImportes)->post(route('planilla.store'), $this->q25())->assertForbidden();
        $this->assertSame(0, Planilla::count());

        $planilla = $this->armar();
        $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '250.00')], $sinImportes)->assertForbidden();
        $this->actingAs($sinImportes)->get(route('planilla.impresos', $planilla))->assertForbidden();
        $this->actingAs($sinImportes)->get(route('planilla.preparar', $planilla))->assertForbidden();
        $this->assertSame('204.40', $this->aPagarDe($planilla, $this->ana));
    }

    public function test_sin_planilla_gestionar_ve_e_imprime_pero_no_cambia_ni_genera(): void
    {
        $planilla = $this->armar();
        $soloVer = User::factory()->create(['activo' => true]);
        $soloVer->syncPermissions(array_values(array_diff(PermisoSistema::todos(), [PermisoSistema::PlanillaGestionar->value])));

        $this->actingAs($soloVer)->get(route('planilla.show', $planilla))
            ->assertOk()->assertDontSee('href="'.route('planilla.preparar', $planilla).'"', false);
        $this->actingAs($soloVer)->get(route('planilla.impresos', $planilla))->assertOk()->assertSee('204.40');

        $this->actingAs($soloVer)->get(route('planilla.preparar', $planilla))->assertForbidden();
        $this->guardarSinGenerar($planilla, [$this->linea($this->ana, '250.00')], $soloVer)->assertForbidden();
        $this->actingAs($soloVer)->get(route('planilla.confirmar.revisar', $planilla))->assertForbidden();
        $this->actingAs($soloVer)->post(route('planilla.confirmar', $planilla), ['huella' => str_repeat('a', 64)])->assertForbidden();
        $this->actingAs($soloVer)->post(route('planilla.store'), $this->q25())->assertForbidden();

        $this->assertSame('borrador', $planilla->fresh()->estado);
        $this->assertSame('204.40', $this->aPagarDe($planilla, $this->ana));
        $this->assertSame(0, Gasto::count());
    }
}

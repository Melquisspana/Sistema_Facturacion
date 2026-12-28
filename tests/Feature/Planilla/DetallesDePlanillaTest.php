<?php

namespace Tests\Feature\Planilla;

use App\Enums\PermisoSistema;
use App\Models\Planilla\Planilla;
use App\Models\Planilla\PlanillaAnticipo;
use App\Models\Planilla\PlanillaDetalle;
use App\Models\Planilla\PlanillaEmpleado;
use App\Models\User;
use App\Services\Planilla\AltaEmpleado;
use App\Services\Planilla\PrepararPlanilla;
use App\Services\Planilla\RegistrarAnticipo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Lo que el dueño ve mal al hacer la quincena: avisos que no se entienden, lo escrito que se
 * pierde, adelantos mal contados, códigos a la vista y fechas de pago viejas. Datos ficticios.
 */
class DetallesDePlanillaTest extends TestCase
{
    use GeneraDesdePreparar;
    use RefreshDatabase;

    private User $actor;

    private PlanillaEmpleado $juana;

    private PlanillaEmpleado $luis;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (PermisoSistema::todos() as $permiso) {
            Permission::findOrCreate($permiso, 'web');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['planilla.enabled' => true, 'planilla.pagos_enabled' => true, 'gastos.enabled' => false]);

        $this->travelTo('2027-01-12 09:00:00');
        $this->actor = User::factory()->create(['activo' => true]);
        $this->actor->syncPermissions(PermisoSistema::todos());

        $this->juana = $this->persona('Juana', 'Prueba', 'FICTICIO-1', false);
        $this->luis = $this->persona('Luis', 'Ejemplo', '00000000-0', true);
    }

    private function persona(string $nombres, string $apellidos, string $documento, bool $conLey): PlanillaEmpleado
    {
        return app(AltaEmpleado::class)->registrar($this->actor, [
            'nombres' => $nombres, 'apellidos' => $apellidos, 'documento_tipo' => $conLey ? 'dui' : 'pasaporte', 'dui' => $documento,
            'con_descuentos_ley' => $conLey, 'alta_el' => '2026-01-01', 'sueldo_mensual' => '450.00',
            'sueldo_desde' => '2026-01-01', 'confirmar_bajo_minimo' => true,
        ]);
    }

    private function adelanto(PlanillaEmpleado $a, string $importe, string $fecha = '2027-01-04'): PlanillaAnticipo
    {
        return app(RegistrarAnticipo::class)->registrar($this->actor, $a, ['fecha' => $fecha, 'importe' => $importe, 'moneda' => 'USD']);
    }

    /** @return array<string, string> */
    private function periodo(array $cambios = []): array
    {
        return $cambios + ['tipo_periodo' => 'quincenal', 'fecha' => '2027-01-01', 'clase' => 'regular', 'moneda' => 'USD', 'fecha_pago' => ''];
    }

    private function borrador(array $cambios = []): Planilla
    {
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->periodo($cambios) + ['accion' => 'preparar'])->assertSessionHasNoErrors();

        return Planilla::latest('id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function descuento(PlanillaAnticipo $a, string $importe): array
    {
        return ['tipo' => 'descuento', 'concepto' => 'Adelanto', 'importe' => $importe, 'destino' => 'anticipo', 'tercero' => '', 'referencia' => '', 'planilla_anticipo_id' => $a->id];
    }

    /** Aprieta el botón de Preparar y abre la pantalla a la que lo manda. */
    private function guardar(Planilla $planilla, array $lineas): TestResponse
    {
        return $this->actingAs($this->actor)->from(route('planilla.preparar', $planilla))->followingRedirects()
            ->put(route('planilla.guardar', $planilla), ['lineas' => $lineas])->assertOk();
    }

    /** Las filas con las que abre Preparar, por persona. */
    private function filas(TestResponse $pantalla): array
    {
        $this->assertSame(1, preg_match("/lineas: JSON\.parse\('(.*?)'\),/", (string) $pantalla->getContent(), $partes));

        return array_column(json_decode(json_decode('"'.$partes[1].'"'), true), null, 'planilla_empleado_id');
    }

    // ── 1. Un monto negativo o mal escrito ────────────────────────────────

    public function test_un_monto_negativo_dice_de_quien_y_que_y_vuelve_con_todo_lo_escrito(): void
    {
        $de50 = $this->adelanto($this->juana, '50.00');
        $de20 = $this->adelanto($this->juana, '20.25');
        $deLuis = $this->adelanto($this->luis, '30.00');
        $planilla = $this->borrador();
        $isss = PlanillaDetalle::where('planilla_empleado_id', $this->luis->id)->sole()->conceptos->firstWhere('ley', 'isss');

        $pantalla = $this->guardar($planilla, [
            ['planilla_empleado_id' => $this->luis->id, 'salario' => '210.00', 'periodo_desde' => '', 'periodo_hasta' => '', 'observaciones' => '', 'conceptos' => [
                ['tipo' => 'descuento', 'ley' => 'isss', 'concepto' => $isss->concepto, 'importe' => (string) $isss->importe],
                $this->descuento($deLuis, '12.50'),
            ]],
            ['planilla_empleado_id' => $this->juana->id, 'salario' => '199.99', 'periodo_desde' => '2027-01-03', 'periodo_hasta' => '2027-01-15', 'observaciones' => 'Entró después', 'conceptos' => [
                ['tipo' => 'ingreso', 'ley' => '', 'concepto' => 'Bono de prueba', 'importe' => '15.00'],
                ['tipo' => 'descuento', 'ley' => '', 'concepto' => 'Uniforme', 'importe' => '-5.00', 'destino' => 'tercero', 'tercero' => 'Taller de prueba'],
                $this->descuento($de50, '50.00'),
                $this->descuento($de20, '7.25'),
            ]],
        ])
            ->assertSee('Revisá estos datos. No se guardó nada. Lo que escribiste sigue abajo.')
            ->assertSee('Juana Prueba: el descuento «Uniforme» no puede ser menor que cero.')
            ->assertDontSee('lineas.1')->assertDontSee('El formato de');

        $this->assertSame('225.00', (string) PlanillaDetalle::where('planilla_empleado_id', $this->juana->id)->sole()->salario, 'No se guardó nada.');

        $filas = $this->filas($pantalla);
        $juana = $filas[$this->juana->id];
        $this->assertSame(['199.99', '2027-01-03', '2027-01-15', 'Entró después'],
            [$juana['salario'], $juana['periodo_desde'], $juana['periodo_hasta'], $juana['observaciones']]);
        $this->assertSame([['Bono de prueba', '15.00', ''], ['Uniforme', '-5.00', ''], ['Adelanto', '50.00', (string) $de50->id], ['Adelanto', '7.25', (string) $de20->id]],
            array_map(fn (array $c) => [$c['concepto'], $c['importe'], $c['planilla_anticipo_id']], $juana['conceptos']));
        $this->assertSame(['tercero', 'Taller de prueba'], [$juana['conceptos'][1]['destino'], $juana['conceptos'][1]['tercero']]);

        // Lo de la otra persona también, y su ISSS sigue diciendo a quién va y qué propuso el sistema.
        $luis = $filas[$this->luis->id];
        $this->assertSame('210.00', $luis['salario']);
        $this->assertSame([(string) $isss->importe, (string) $isss->importe_calculado, $isss->tercero],
            [$luis['conceptos'][0]['importe'], $luis['conceptos'][0]['calculado'], $luis['conceptos'][0]['tercero']]);
        $this->assertSame(['12.50', (string) $deLuis->id], [$luis['conceptos'][1]['importe'], $luis['conceptos'][1]['planilla_anticipo_id']]);
    }

    public function test_un_monto_mal_escrito_o_vacio_tambien_se_dice_en_palabras(): void
    {
        $planilla = $this->borrador();
        $linea = fn (PlanillaEmpleado $e, ?string $salario, array $conceptos = []) => ['planilla_empleado_id' => $e->id, 'salario' => $salario, 'conceptos' => $conceptos];

        $this->guardar($planilla, [
            $linea($this->juana, '-225.00', [['tipo' => 'ingreso', 'concepto' => 'Bono de prueba', 'importe' => 'quince'], ['tipo' => 'descuento', 'concepto' => '', 'importe' => '-1']]),
            $linea($this->luis, ''),
        ])
            ->assertSee('Juana Prueba: el pago del período no puede ser menor que cero.')
            ->assertSee('Juana Prueba: el monto de «Bono de prueba» no se entiende. Escribilo solo con números y hasta dos decimales, como 12.50.')
            ->assertSee('Juana Prueba: un descuento sin nombre no puede ser menor que cero.')
            ->assertSee('Luis Ejemplo: el pago del período está vacío. Escribí cuánto se le paga.')
            ->assertDontSee('lineas.0')->assertDontSee('El formato de');
    }

    /** Lo mismo en las otras pantallas donde se escribe un monto. */
    public function test_un_monto_negativo_en_un_adelanto_o_en_la_renta_dice_que_esta_mal(): void
    {
        $this->actingAs($this->actor)->from(route('planilla.anticipos'))->followingRedirects()
            ->post(route('planilla.anticipos.store', $this->juana), ['empleado' => $this->juana->id, 'clave' => (string) Str::uuid(), 'fecha' => '2027-01-05', 'importe' => '-5.00', 'moneda' => 'USD', 'descripcion' => 'Para la escuela'])
            ->assertOk()->assertSee('El adelanto tiene que ser mayor que cero.')->assertSee("importe: '-5.00'", false)->assertSee('value="Para la escuela"', false);
        $this->assertSame(0, PlanillaAnticipo::count());

        $this->from(route('planilla.renta.index', ['anio' => 2027]))->followingRedirects()
            ->post(route('planilla.renta.store'), ['planilla_empleado_id' => $this->luis->id, 'anio' => 2027, 'hasta' => '2027-01-10', 'gravado' => '-100.00', 'renta_retenida' => '-1.00', 'observaciones' => 'Constancia'])
            ->assertOk()->assertSee('Lo gravado no puede ser menor que cero.')->assertSee('La renta no puede ser menor que cero.')
            ->assertSee('value="-100.00"', false)->assertSee('value="Constancia"', false);
    }

    public function test_un_pago_negativo_dice_de_quien_es_y_vuelve_con_lo_escrito(): void
    {
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->periodo())->assertSessionHasNoErrors();
        $planilla = Planilla::sole();
        $detalle = PlanillaDetalle::where('planilla_empleado_id', $this->juana->id)->sole();
        $datos = ['clave' => (string) Str::uuid(), 'fecha' => '2027-01-08', 'importe' => '-50.00', 'metodo' => 'transferencia', 'pagado_por' => $this->actor->id];

        $this->from(route('planilla.pagos', $planilla))->followingRedirects()
            ->post(route('planilla.pagar.persona', $detalle), $datos + ['fila' => 'persona-'.$detalle->id])
            ->assertOk()->assertSee('Juana Prueba: el importe tiene que ser mayor que cero, solo con números y hasta dos decimales.')->assertDontSee('El formato de')
            ->assertSee('value="-50.00"', false)->assertSee('value="2027-01-08"', false);
    }

    // ── 2. Dos adelantos de la misma persona ──────────────────────────────

    public function test_el_aviso_dice_cuantos_adelantos_tiene_y_su_total(): void
    {
        $this->adelanto($this->juana, '50.00');
        $this->adelanto($this->juana, '20.25');
        $this->adelanto($this->luis, '30.00');

        // La revisión de antes de generar, y «Preparar».
        $this->actingAs($this->actor)->get(route('planilla.revisar', $this->periodo()))->assertOk()
            ->assertSeeText('Juana Prueba: tiene 2 adelantos por descontar de USD 70.25.')
            ->assertSeeText('Luis Ejemplo: tiene un adelanto por descontar de USD 30.00.');
        $planilla = $this->borrador();
        $this->get(route('planilla.preparar', $planilla))->assertOk()
            ->assertSeeText('Juana Prueba: tiene 2 adelantos por descontar de USD 70.25.');

        // Quien no ve importes lee cuántos son, sin el monto.
        $this->assertContains('Juana Prueba: tiene 2 adelantos por descontar.', app(PrepararPlanilla::class)->pendientesDeRevisar($planilla->load('detalles.conceptos', 'detalles.empleado'), false));

        // La tarjeta «La que toca» cuenta personas, no adelantos: son dos.
        $this->get(route('planilla.index'))->assertOk()->assertSeeText('2 personas tienen adelanto por descontar.');
    }

    // ── 3. La quincena en palabras, no con su código ──────────────────────

    public function test_ninguna_pantalla_ni_aviso_muestra_el_codigo_de_la_quincena(): void
    {
        $this->actingAs($this->actor);
        $sinCodigo = function (TestResponse $r): TestResponse {
            // Lo que se lee: sin el código de la página ni los atributos.
            $texto = strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#s', '', (string) $r->assertOk()->getContent()));
            $this->assertDoesNotMatchRegularExpression('/20\d\d-\d\d-Q[12]/', $texto);

            return $r;
        };
        $borrar = fn (Planilla $p) => $this->delete(route('planilla.destroy', $p))->assertSessionHasNoErrors()->getSession()->get('planilla.aviso');

        $sinCodigo($this->get(route('planilla.create')))->assertSee('Primera quincena de enero de 2027 (01 al 15)');
        $planilla = $this->borrador();
        $sinCodigo($this->get(route('planilla.show', $planilla)))
            ->assertSeeInOrder(['<h1', 'Primera quincena de enero', '</h1>', '01/01/2027 al 15/01/2027', 'Borrador'], false)
            // La pregunta de antes de borrar va en un atributo.
            ->assertSee('la planilla \u00abPrimera quincena de enero de 2027\u00bb?', false);
        $this->get(route('planilla.revisar', $this->periodo()));
        $this->assertSame('Ya hay un borrador de «Primera quincena de enero de 2027» que quedó de antes. Terminalo o borralo.', session('planilla.aviso'));
        $this->confirmarLoRevisado($this->actor, $planilla)->assertSessionHasNoErrors();
        $this->get(route('planilla.revisar', $this->periodo()));
        $this->assertSame('La planilla «Primera quincena de enero de 2027» ya existe (confirmada). Para hacerla de nuevo, primero hay que anularla o borrarla.', session('planilla.aviso'));

        $sinCodigo($this->get(route('planilla.pagos', $planilla)))->assertSeeInOrder(['Pagos · Primera quincena de enero</h1>', '01/01/2027 al 15/01/2027'], false);
        $sinCodigo($this->get(route('planilla.show', $planilla)));
        $sinCodigo($this->get(route('planilla.impresos', $planilla)));
        $sinCodigo($this->get(route('personal.empleados.show', 'p'.$this->juana->id)))->assertSee('Primera quincena de enero de 2027</a>', false);

        // Con otra después no se borra, y dice cuál es.
        $this->travelTo('2027-01-28 09:00:00');
        $this->post(route('planilla.store'), $this->periodo(['fecha' => '2027-01-16']))->assertSessionHasNoErrors();
        $this->delete(route('planilla.destroy', $planilla))->assertSessionHasErrors();
        $this->assertStringContainsString('después de esta está «Segunda quincena de enero de 2027».', implode(' ', session('errors')->all()));

        $this->assertSame('Segunda quincena de enero de 2027: planilla borrada con todo lo que había creado. Los adelantos que descontaba volvieron a tener su saldo.',
            $borrar(Planilla::latest('id')->firstOrFail()));
    }

    // ── 4. El mismo adelanto en dos renglones ─────────────────────────────

    public function test_el_mismo_adelanto_en_dos_renglones_que_se_pasan_se_avisa_al_guardar(): void
    {
        $de50 = $this->adelanto($this->juana, '50.00');
        $de20 = $this->adelanto($this->juana, '20.00');
        $planilla = $this->borrador();
        $linea = fn (string $segundo) => [
            ['planilla_empleado_id' => $this->juana->id, 'salario' => '225.00', 'conceptos' => [
                ['tipo' => 'ingreso', 'concepto' => 'Bono de prueba', 'importe' => '15.00'],
                $this->descuento($de50, '30.00'), $this->descuento($de50, $segundo), $this->descuento($de20, '20.00'),
            ]],
        ];
        $aviso = 'del adelanto del 04/01/2027 quedan 50.00 por descontar, y está en 2 renglones que suman 60.00. Quitá uno o bajá el monto.';

        // Cada renglón entra solo en lo que queda; juntos, no. Vuelve a «Preparar» con lo escrito.
        $pantalla = $this->guardar($planilla, $linea('30.00'))->assertViewIs('planilla.preparar')->assertSee('Juana Prueba: '.$aviso);
        $this->assertSame(['Juana Prueba: '.$aviso], $pantalla->viewData('errors')->all(), 'Se dice una sola vez.');
        $this->assertSame([['Bono de prueba', '15.00'], ['Adelanto', '30.00'], ['Adelanto', '30.00'], ['Adelanto', '20.00']],
            array_map(fn (array $c) => [$c['concepto'], $c['importe']], $this->filas($pantalla)[$this->juana->id]['conceptos']));

        // Los que juntos entran no molestan: sigue a la confirmación.
        $this->guardar($planilla, $linea('20.00'))->assertViewIs('planilla.generar')->assertDontSee('renglones que suman');
    }

    // ── 5. La fecha de pago que ya pasó ───────────────────────────────────

    public function test_un_borrador_terminado_tarde_avisa_que_su_fecha_de_pago_ya_paso(): void
    {
        $planilla = $this->borrador(['fecha_pago' => '2027-01-15']);
        $aviso = 'La fecha de pago es el 15/01/2027, que ya pasó.';

        // A tiempo, y el mismo día del pago, no dice nada.
        foreach (['2027-01-12', '2027-01-15'] as $dia) {
            $this->travelTo($dia.' 09:00:00');
            $this->get(route('planilla.confirmar.revisar', $planilla))->assertOk()->assertDontSee('que ya pasó');
        }

        $this->travelTo('2027-01-28 09:00:00');
        $this->get(route('planilla.confirmar.revisar', $planilla))->assertOk()
            ->assertSee($aviso)->assertSee('Si se pagó ese día, dejala así.')->assertSee('Poner la de hoy (28/01/2027)');
        // Mirar no la cambia: puede ser que de verdad se haya pagado ese día.
        $this->assertSame('2027-01-15', $planilla->fresh()->fecha_pago->toDateString());

        // Se deja así y se genera: el papel lleva esa.
        $this->confirmarLoRevisado($this->actor, $planilla)->assertSessionHasNoErrors();
        $this->get(route('planilla.impresos', $planilla))->assertOk()->assertSee('Pagada el 15/01/2027');
    }

    public function test_la_fecha_de_pago_que_ya_paso_se_cambia_por_la_de_hoy_y_nada_mas(): void
    {
        $planilla = $this->borrador(['fecha_pago' => '2027-01-15']);
        $antes = $planilla->detalles()->with('conceptos')->get()->toArray();
        $this->travelTo('2027-01-28 09:00:00');

        $this->followingRedirects()->put(route('planilla.fecha-pago', $planilla))
            ->assertOk()->assertViewIs('planilla.generar')->assertSee('La fecha de pago quedó en 28/01/2027.')
            ->assertSee('pago el 28/01/2027')->assertDontSee('que ya pasó');
        $this->assertSame($antes, $planilla->detalles()->with('conceptos')->get()->toArray(), 'Ningún importe cambia.');
        $this->assertDatabaseHas('activity_log', ['log_name' => 'planilla', 'subject_id' => $planilla->id, 'causer_id' => $this->actor->id,
            'description' => 'cambió la fecha de pago del 15/01/2027 al 28/01/2027']);

        $this->confirmarLoRevisado($this->actor, $planilla)->assertSessionHasNoErrors();
        $this->get(route('planilla.impresos', $planilla))->assertOk()->assertSee('Pagada el 28/01/2027');

        // Ya generada no se toca más, y sin poder hacer planillas tampoco.
        $this->travelTo('2027-01-30 09:00:00');
        $this->put(route('planilla.fecha-pago', $planilla))->assertSessionHasErrors('estado');
        $this->assertSame('2027-01-28', $planilla->fresh()->fecha_pago->toDateString());
        $this->actor->revokePermissionTo('planilla.gestionar');
        $this->put(route('planilla.fecha-pago', $planilla))->assertForbidden();
    }

    /** Todavía no se guardó nada: se vuelve a la misma revisión con la fecha de hoy. */
    public function test_la_revision_de_una_nueva_tambien_avisa_y_ofrece_la_de_hoy(): void
    {
        $this->travelTo('2027-01-28 09:00:00');
        $this->actingAs($this->actor)->get(route('planilla.revisar', $this->periodo(['fecha_pago' => '2027-01-28'])))->assertOk()->assertDontSee('que ya pasó');
        $this->get(route('planilla.revisar', $this->periodo()))->assertOk()->assertDontSee('que ya pasó');

        $this->get(route('planilla.revisar', $this->periodo(['fecha_pago' => '2027-01-15'])))->assertOk()
            ->assertSee('La fecha de pago es el 15/01/2027, que ya pasó.')
            ->assertSee('href="'.e(route('planilla.revisar', $this->periodo(['fecha_pago' => '2027-01-28']))).'"', false);
        $this->assertSame(0, Planilla::count());
    }

    /** El aguinaldo es del mes en que se paga: dentro de ese mes se mueve; en otro, se hace de nuevo. */
    public function test_un_aguinaldo_solo_pasa_a_hoy_dentro_de_su_mes(): void
    {
        $this->travelTo('2026-12-10 09:00:00');
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->periodo(['clase' => 'aguinaldo', 'fecha' => '2026-12-12', 'fecha_pago' => '2026-12-12']))->assertSessionHasNoErrors();
        $aguinaldo = Planilla::sole();

        $this->travelTo('2026-12-18 09:00:00');
        $this->get(route('planilla.confirmar.revisar', $aguinaldo))->assertOk()->assertSee('La fecha de pago es el 12/12/2026, que ya pasó.')->assertSee('Poner la de hoy (18/12/2026)');
        $this->put(route('planilla.fecha-pago', $aguinaldo))->assertSessionHasNoErrors();
        $this->assertSame('2026-12-18', $aguinaldo->fresh()->fecha_pago->toDateString());

        // Pasado el último día para pagarlo, dice hasta cuándo se podía y no ofrece el botón. Tampoco
        // aconseja borrarlo para hacerlo de nuevo, ni al cambiar el año: hoy no dejaría.
        $motivo = 'Aguinaldo se paga del 01/10/2026 al 20/12/2026.';
        foreach (['2026-12-22', '2027-01-04'] as $dia) {
            $this->travelTo($dia.' 09:00:00');
            $this->get(route('planilla.confirmar.revisar', $aguinaldo))->assertOk()
                ->assertSee('La fecha de pago es el 18/12/2026, que ya pasó.')->assertSee($motivo)->assertDontSee('Poner la de hoy')->assertDontSee('borralo');
            $this->put(route('planilla.fecha-pago', $aguinaldo))->assertSessionHasErrors(['fecha_pago' => $motivo]);
        }

        $this->assertSame('2026-12-18', $aguinaldo->fresh()->fecha_pago->toDateString());
    }

    /** Todavía a tiempo de pagarlo, pero en otro mes: ahí sí se puede hacer de nuevo. */
    public function test_un_aguinaldo_de_otro_mes_se_hace_de_nuevo_si_todavia_se_puede_pagar(): void
    {
        $this->travelTo('2026-11-10 09:00:00');
        $aguinaldo = $this->borrador(['clase' => 'aguinaldo', 'fecha' => '2026-11-12', 'fecha_pago' => '2026-11-12']);

        $this->travelTo('2026-12-05 09:00:00');
        $this->get(route('planilla.confirmar.revisar', $aguinaldo))->assertOk()
            ->assertSee('Este borrador es de un pago de otro mes: para pagarlo hoy, borralo y hacelo de nuevo.')->assertDontSee('Poner la de hoy');
    }

    /** Borrar no se deshace, y el 3 de febrero no deja hacer otra: no se aconseja. */
    public function test_una_quincena_25_pasada_no_aconseja_borrarla_para_pagarla_hoy(): void
    {
        $this->travelTo('2027-01-18 09:00:00');
        $q25 = $this->borrador(['clase' => 'quincena25', 'fecha' => '2027-01-20', 'fecha_pago' => '2027-01-20']);

        $this->travelTo('2027-02-03 09:00:00');
        $this->get(route('planilla.confirmar.revisar', $q25))->assertOk()
            ->assertSee('Quincena 25 se paga del 15/01/2027 al 25/01/2027.')->assertDontSee('borralo')->assertDontSee('Poner la de hoy');
    }

    // ── Lo que encontró el probador (27/12/2026) ──────────────────────────

    /** Con todos ya en la planilla no queda nadie «para agregar»: es la quincena de siempre. */
    public function test_quitar_a_alguien_y_un_monto_negativo_vuelve_con_lo_escrito(): void
    {
        $regular = $this->borrador();
        $pantalla = $this->guardar($regular, [
            ['planilla_empleado_id' => $this->juana->id, 'salario' => '-225.00', 'conceptos' => [['tipo' => 'ingreso', 'concepto' => 'Bono de prueba', 'importe' => '15.00']]],
        ])->assertSee('Juana Prueba: el pago del período no puede ser menor que cero.');
        $this->assertSame([$this->juana->id], array_keys($this->filas($pantalla)), 'Luis se había quitado: no vuelve solo.');
        $this->assertSame('15.00', $this->filas($pantalla)[$this->juana->id]['conceptos'][0]['importe']);

        // El aguinaldo pasa por lo mismo.
        $this->travelTo('2026-12-10 09:00:00');
        $aguinaldo = $this->borrador(['clase' => 'aguinaldo', 'fecha' => '2026-12-12', 'fecha_pago' => '2026-12-12']);
        $this->guardar($aguinaldo, [
            ['planilla_empleado_id' => $this->juana->id, 'salario' => '0.00', 'conceptos' => [['tipo' => 'ingreso', 'concepto' => 'Aguinaldo 2026', 'importe' => '-1.00']]],
        ])->assertSee('Juana Prueba: el monto de «Aguinaldo 2026» no puede ser menor que cero.');
    }

    /** Pasado el último día para pagarlos, «la de hoy» lleva a un error y a empezar de nuevo. */
    public function test_la_revision_de_una_nueva_no_ofrece_la_de_hoy_si_ese_dia_no_se_puede_pagar(): void
    {
        $casos = [
            ['aguinaldo', '2026-12-20', '2026-12-27', 'Aguinaldo se paga del 01/10/2026 al 20/12/2026.'],
            ['aguinaldo', '2026-12-20', '2027-01-04', 'Aguinaldo se paga del 01/10/2026 al 20/12/2026.'],
            ['quincena25', '2027-01-20', '2027-02-03', 'Quincena 25 se paga del 15/01/2027 al 25/01/2027.'],
        ];

        foreach ($casos as [$clase, $pago, $dia, $motivo]) {
            $this->travelTo($dia.' 09:00:00');
            $this->actingAs($this->actor)->get(route('planilla.revisar', $this->periodo(['clase' => $clase, 'fecha' => $pago, 'fecha_pago' => $pago])))->assertOk()
                ->assertSee('que ya pasó.')->assertSee($motivo)->assertDontSee('Poner la de hoy');
        }

        // En otro mes, pero todavía a tiempo, sí: se arma de nuevo con esa fecha.
        $this->travelTo('2026-12-05 09:00:00');
        $this->get(route('planilla.revisar', $this->periodo(['clase' => 'aguinaldo', 'fecha' => '2026-11-12', 'fecha_pago' => '2026-11-12'])))->assertOk()
            ->assertSee('que ya pasó.')->assertSee('Poner la de hoy (05/12/2026)');
    }

    /**
     * Las vacaciones se pagan con el sueldo vigente a la fecha de pago: con 450.00 son 292.50 y
     * con 600.00, 390.00 (× 19.5 ÷ 30). Mover la fecha después de un aumento dejaría el monto viejo.
     */
    public function test_unas_vacaciones_no_pasan_a_hoy_si_en_el_medio_cambio_el_sueldo(): void
    {
        $vacaciones = ['tipo_periodo' => 'mensual', 'clase' => 'vacaciones', 'fecha' => '2027-01-12', 'fecha_pago' => '2027-01-12', 'empleado' => $this->juana->id];
        $pago = $this->borrador($vacaciones);
        $this->assertSame('292.50', (string) $pago->detalles()->sole()->a_pagar);

        // Con el mismo sueldo se puede.
        $this->travelTo('2027-01-14 09:00:00');
        $this->get(route('planilla.confirmar.revisar', $pago))->assertOk()->assertSee('Poner la de hoy (14/01/2027)');

        $this->post(route('planilla.empleados.sueldo', $this->juana), ['sueldo_mensual' => '600.00', 'vigente_desde' => '2027-01-16', 'motivo' => 'Aumento'])->assertSessionHasNoErrors();
        $this->travelTo('2027-01-20 09:00:00');
        $motivo = 'Las vacaciones se pagan con el sueldo del día de pago, y cambió después del 12/01/2027: para pagarlas hoy, borralas y hacelas de nuevo.';
        $this->get(route('planilla.confirmar.revisar', $pago))->assertOk()->assertSee($motivo)->assertDontSee('Poner la de hoy');
        $this->put(route('planilla.fecha-pago', $pago))->assertSessionHasErrors(['fecha_pago' => $motivo]);
        $this->assertSame('2027-01-12', $pago->fresh()->fecha_pago->toDateString());

        // Hechas de nuevo salen con el sueldo de hoy, y la revisión de una nueva sí ofrece la fecha.
        $this->delete(route('planilla.destroy', $pago))->assertSessionHasNoErrors();
        $this->get(route('planilla.revisar', $this->periodo($vacaciones)))->assertOk()->assertSee('Poner la de hoy (20/01/2027)');
        $this->get(route('planilla.revisar', $this->periodo(['fecha_pago' => '2027-01-20'] + $vacaciones)))->assertOk()->assertSeeText('USD 390.00');
    }

    /** Un doble toque en el celular manda el pedido dos veces. */
    public function test_tocar_dos_veces_la_de_hoy_deja_un_solo_renglon_en_la_bitacora(): void
    {
        $planilla = $this->borrador(['fecha_pago' => '2027-01-15']);
        $this->travelTo('2027-01-28 09:00:00');
        $this->put(route('planilla.fecha-pago', $planilla))->assertSessionHasNoErrors();
        $this->put(route('planilla.fecha-pago', $planilla))->assertSessionHasNoErrors();

        $this->assertSame(['cambió la fecha de pago del 15/01/2027 al 28/01/2027'],
            DB::table('activity_log')->where('log_name', 'planilla')->where('description', 'like', 'cambió la fecha de pago%')->pluck('description')->all());
    }

    /** La confirmación quedó abierta y la planilla se generó en otra pestaña. */
    public function test_la_de_hoy_sobre_una_ya_generada_dice_por_que_no_se_cambio(): void
    {
        $planilla = $this->borrador(['fecha_pago' => '2027-01-15']);
        $this->travelTo('2027-01-28 09:00:00');
        $this->confirmarLoRevisado($this->actor, $planilla)->assertSessionHasNoErrors();

        $this->from(route('planilla.confirmar.revisar', $planilla))->followingRedirects()->put(route('planilla.fecha-pago', $planilla))
            ->assertOk()->assertSee('Esta planilla ya está confirmada y no se edita.');
    }

    /** No sale del navegador: es un pedido armado a mano. Antes volvía con su aviso, sin caerse. */
    public function test_un_pedido_armado_a_mano_vuelve_con_un_aviso_y_no_con_un_error_500(): void
    {
        $planilla = $this->borrador();
        $this->guardar($planilla, [['planilla_empleado_id' => $this->juana->id, 'salario' => ['225.00']]])->assertSee('No se guardó nada');
        $this->guardar($planilla, [['planilla_empleado_id' => $this->juana->id, 'salario' => '225.00', 'periodo_desde' => ['x'], 'observaciones' => ['x'],
            'conceptos' => [array_fill_keys(['tipo', 'ley', 'concepto', 'importe', 'destino', 'tercero', 'referencia', 'planilla_anticipo_id'], ['x'])]]])->assertSee('No se guardó nada');
    }

    // ── Lo que encontraron las dos revisiones (27/12/2026) ────────────────

    /** El detalle arranca cerrado: con el renglón mal adentro, parecía que se había perdido. */
    public function test_la_persona_con_un_renglon_mal_vuelve_con_su_detalle_abierto(): void
    {
        $planilla = $this->borrador();
        $abiertas = function (array $lineas) use ($planilla): string {
            $this->assertSame(1, preg_match("/abiertos: JSON\.parse\('(.*?)'\),|abiertos: (\[.*?\]),/", (string) $this->guardar($planilla, $lineas)->getContent(), $partes));

            return end($partes);
        };
        $bien = ['planilla_empleado_id' => $this->luis->id, 'salario' => '225.00'];
        $mal = ['planilla_empleado_id' => $this->juana->id, 'salario' => '225.00', 'conceptos' => [['tipo' => 'ingreso', 'concepto' => 'Bono de prueba', 'importe' => '-15.00']]];

        $this->assertSame('[1]', $abiertas([$bien, $mal]));
        $this->assertSame('[0]', $abiertas([$mal, $bien]));
        // La primera no existe y no vuelve: la fila de Juana queda en su lugar.
        $this->assertSame('[0]', $abiertas([['planilla_empleado_id' => 999999, 'salario' => '1.00'], $mal, $bien]));
        $this->assertSame('[1]', $abiertas([$bien, ['planilla_empleado_id' => $this->juana->id, 'salario' => '225.00', 'periodo_desde' => '2027-01-10', 'periodo_hasta' => '2027-01-05']]));
        // El pago del período está a la vista: no hace falta abrir nada.
        $this->assertSame('[]', $abiertas([$bien, ['planilla_empleado_id' => $this->juana->id, 'salario' => '-225.00']]));
    }

    /**
     * Al salir del campo la pantalla ordena el monto. «5O.00», con la letra O, quedaba en 5.00 y
     * «quince» en 0.00: el servidor recibía otro monto y se pagaba de más sin decir nada.
     */
    public function test_la_pantalla_no_convierte_en_otro_numero_un_monto_que_no_se_entiende(): void
    {
        $pantalla = (string) $this->guardar($this->borrador(), [['planilla_empleado_id' => $this->juana->id, 'salario' => '-1.00']])->getContent();
        $this->assertSame(1, preg_match('#fmt\(v\) \{[^}]*?(/\^\S+\$/)\.test\(this\.sinMiles\(v\)\)#', $pantalla, $partes), 'Ordena solo lo que se entiende.');

        // Los montos ya sin comas, como los deja sinMiles(): «1.250,00» queda «1.25000».
        foreach (['12', '12.5', '12.50', '12.', '.5', '-5', '0', '1250.00'] as $entiende) {
            $this->assertSame(1, preg_match($partes[1], $entiende), $entiende);
        }
        foreach (['', '.', '-', '5O.00', 'quince', '1.25000', '15.00.3', '12.345', '1e3', '$12.50', '1 250.00', '12.50 x'] as $no) {
            $this->assertSame(0, preg_match($partes[1], $no), $no);
        }
    }
}

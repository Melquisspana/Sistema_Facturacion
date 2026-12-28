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
}

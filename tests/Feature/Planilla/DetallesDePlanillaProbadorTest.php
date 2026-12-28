<?php

namespace Tests\Feature\Planilla;

use App\Enums\PermisoSistema;
use App\Models\Planilla\Planilla;
use App\Models\Planilla\PlanillaAnticipo;
use App\Models\Planilla\PlanillaEmpleado;
use App\Models\User;
use App\Services\Planilla\AltaEmpleado;
use App\Services\Planilla\RegistrarAnticipo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * La quincena de punta a punta como la hace la oficina, con un error en el medio (27/12/2026):
 * lo escrito vuelve, se corrige, se genera, se imprime, se anula y se rehace, y las cuentas son
 * siempre las mismas. Datos ficticios; los importes, escritos a mano con su cuenta al lado.
 */
class DetallesDePlanillaProbadorTest extends TestCase
{
    use GeneraDesdePreparar;
    use RefreshDatabase;

    private User $actor;

    private PlanillaEmpleado $juana;

    private PlanillaEmpleado $luis;

    private PlanillaEmpleado $rosa;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (PermisoSistema::todos() as $permiso) {
            Permission::findOrCreate($permiso, 'web');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['planilla.enabled' => true, 'planilla.pagos_enabled' => false, 'gastos.enabled' => false]);

        $this->travelTo('2027-01-14 09:00:00');
        $this->actor = User::factory()->create(['activo' => true]);
        $this->actor->syncPermissions(PermisoSistema::todos());

        $this->juana = $this->persona('Juana', '900.00', true);
        $this->luis = $this->persona('Luis', '1450.00', true);
        $this->rosa = $this->persona('Rosa', '450.00', false);
    }

    private function persona(string $nombre, string $sueldo, bool $conLey): PlanillaEmpleado
    {
        return app(AltaEmpleado::class)->registrar($this->actor, [
            'nombres' => $nombre, 'apellidos' => 'Prueba', 'documento_tipo' => 'pasaporte', 'dui' => 'FICTICIO-'.$nombre,
            'con_descuentos_ley' => $conLey, 'alta_el' => '2024-01-05', 'sueldo_mensual' => $sueldo,
            'sueldo_desde' => '2024-01-05', 'confirmar_bajo_minimo' => true,
        ]);
    }

    private function adelanto(PlanillaEmpleado $quien, string $importe): PlanillaAnticipo
    {
        return app(RegistrarAnticipo::class)->registrar($this->actor, $quien, ['fecha' => '2027-01-04', 'importe' => $importe, 'moneda' => 'USD']);
    }

    /** @return array<string, string> */
    private function quincena(string $pago = '2027-01-15'): array
    {
        return ['tipo_periodo' => 'quincenal', 'fecha' => '2027-01-01', 'clase' => 'regular', 'moneda' => 'USD', 'fecha_pago' => $pago];
    }

    private function borrador(string $pago = '2027-01-15'): Planilla
    {
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->quincena($pago) + ['accion' => 'preparar'])->assertSessionHasNoErrors();

        return Planilla::latest('id')->firstOrFail();
    }

    /**
     * Lo que manda el navegador con lo que muestra «Preparar»: de ISSS, AFP y renta solo viaja el
     * importe; de un extra, no viaja el destino.
     *
     * @return array<int, array<string, mixed>> por persona
     */
    private function enPantalla(TestResponse $pantalla): array
    {
        $this->assertSame(1, preg_match("/lineas: JSON\.parse\('(.*?)'\),/", (string) $pantalla->assertOk()->getContent(), $partes));
        $filas = array_column(json_decode(json_decode('"'.$partes[1].'"'), true), null, 'planilla_empleado_id');

        return array_map(function (array $fila): array {
            $fila['conceptos'] = array_map(fn (array $c) => array_intersect_key($c, array_flip($c['tipo'] === 'descuento' && blank($c['ley'])
                ? ['tipo', 'ley', 'concepto', 'importe', 'destino', 'tercero', 'referencia', 'planilla_anticipo_id']
                : ['tipo', 'ley', 'concepto', 'importe'])), $fila['conceptos']);

            return array_intersect_key($fila, array_flip(['planilla_empleado_id', 'salario', 'periodo_desde', 'periodo_hasta', 'observaciones', 'conceptos']));
        }, $filas);
    }

    /** @return array<string, mixed> */
    private function descontar(PlanillaAnticipo $a, string $importe): array
    {
        return ['tipo' => 'descuento', 'ley' => '', 'concepto' => 'Adelanto', 'importe' => $importe, 'destino' => 'anticipo', 'tercero' => '', 'referencia' => '', 'planilla_anticipo_id' => (string) $a->id];
    }

    private function generar(Planilla $planilla, array $lineas): TestResponse
    {
        return $this->from(route('planilla.preparar', $planilla))->followingRedirects()->put(route('planilla.guardar', $planilla), ['lineas' => $lineas])->assertOk();
    }

    /** @return array<string, list<string>> nombre => ISSS, AFP, renta y neto */
    private function cuentas(Planilla $planilla): array
    {
        return $planilla->detalles()->with('conceptos')->get()->mapWithKeys(fn ($d) => [$d->nombre_snapshot => [
            ...array_map(fn (string $ley) => (string) $d->conceptos->firstWhere('ley', $ley)?->importe, ['isss', 'afp', 'renta']), (string) $d->a_pagar,
        ]])->all();
    }

    public function test_la_quincena_entera_con_un_error_en_el_medio(): void
    {
        [$de50, $de20, $de30] = [$this->adelanto($this->juana, '50.00'), $this->adelanto($this->juana, '20.25'), $this->adelanto($this->rosa, '30.00')];

        $this->actingAs($this->actor)->get(route('planilla.index'))->assertOk()->assertSeeText('2 personas tienen adelanto por descontar.');
        $planilla = $this->borrador();
        $lineas = $this->enPantalla($this->get(route('planilla.preparar', $planilla)));

        // Dos adelantos de Juana (uno entero y uno en parte), uno de Rosa y un extra mal escrito.
        array_push($lineas[$this->juana->id]['conceptos'], $this->descontar($de50, '50.00'), $this->descontar($de20, '7.25'));
        $lineas[$this->rosa->id]['conceptos'][] = $this->descontar($de30, '30.00');
        $lineas[$this->rosa->id]['conceptos'][] = ['tipo' => 'ingreso', 'ley' => '', 'concepto' => 'Bono', 'importe' => ''];

        // Cada intento vuelve con lo que mandó, y se corrige sobre eso, sin escribir nada de nuevo.
        foreach (['-15.00' => 'no puede ser menor que cero', 'quince' => 'no se entiende', '1,250.00' => 'no se entiende', '12,50' => 'no se entiende'] as $escrito => $motivo) {
            $lineas[$this->rosa->id]['conceptos'][1]['importe'] = (string) $escrito;
            $pantalla = $this->generar($planilla, $lineas)->assertViewIs('planilla.preparar')->assertSee('Rosa Prueba: el monto de «Bono» '.$motivo);
            $this->assertEquals($lineas, $this->enPantalla($pantalla));
        }

        $lineas = $this->enPantalla($pantalla);
        $lineas[$this->rosa->id]['conceptos'][1]['importe'] = '15.00';
        $this->generar($planilla, $lineas)->assertViewIs('planilla.generar')->assertSeeText('1120.38');

        // 450.00: ISSS 3 % = 13.50, AFP 7.25 % = 32.63, renta 8.83 + 10 % de (403.87 − 275.00) = 21.72.
        // 725.00: ISSS con tope 15.00, AFP 52.56, renta 30.00 + 20 % de (657.44 − 447.62) = 71.96.
        $deLey = ['Juana Prueba' => ['13.50', '32.63', '21.72'], 'Luis Prueba' => ['15.00', '52.56', '71.96'], 'Rosa Prueba' => ['', '', '']];
        $con = fn (string $juana, string $rosa): array => ['Juana Prueba' => [...$deLey['Juana Prueba'], $juana], 'Luis Prueba' => [...$deLey['Luis Prueba'], '585.48'], 'Rosa Prueba' => [...$deLey['Rosa Prueba'], $rosa]];
        // Juana: 382.15 − 50.00 − 7.25. Rosa: 225.00 + 15.00 − 30.00.
        $this->assertSame($con('324.90', '210.00'), $this->cuentas($planilla));

        // «Sí, generar» dos veces no hace dos: queda una, con cada adelanto descontado una vez.
        $huella = $this->get(route('planilla.confirmar.revisar', $planilla))->viewData('huella');
        foreach ([1, 2] as $_) {
            $this->post(route('planilla.confirmar', $planilla), ['huella' => $huella])->assertSessionHasNoErrors()->assertRedirect(route('planilla.impresos', $planilla));
        }
        $this->assertSame([0, 1300, 0], [$de50->pendiente(), $de20->pendiente(), $de30->pendiente()]);

        $this->get(route('planilla.impresos', ['planilla' => $planilla, 'formato' => 'todo']))->assertOk()->assertSeeText('Pagada el 15/01/2027')
            ->assertSeeInOrder(['Juana Prueba', '450.00', '125.10', '324.90', 'Luis Prueba', '725.00', '139.52', '585.48', 'Rosa Prueba', '240.00', '30.00', '210.00', '1,415.00', '294.62', '1,120.38', '2027-01-Q1-001']);

        // Se anula y se rehace: los adelantos vuelven enteros, y lo de ley es lo mismo.
        $this->post(route('planilla.anular', $planilla), ['motivo' => 'Se hizo mal la cuenta'])->assertSessionHasNoErrors();
        $this->assertSame([5000, 2025, 3000], [$de50->pendiente(), $de20->pendiente(), $de30->pendiente()]);
        $this->get(route('planilla.revisar', $this->quincena()))->assertOk()->assertSeeText('Juana Prueba: tiene 2 adelantos por descontar de USD 70.25.');
        $otra = $this->borrador();
        $this->confirmarLoRevisado($this->actor, $otra)->assertSessionHasNoErrors();
        $this->assertSame($con('382.15', '225.00'), $this->cuentas($otra));
        $this->assertSame($con('324.90', '210.00'), $this->cuentas($planilla), 'La anulada queda como fue.');
    }

    public function test_el_mismo_adelanto_en_dos_renglones_se_genera_si_es_justo_lo_que_queda(): void
    {
        $adelanto = $this->adelanto($this->rosa, '50.00');
        $planilla = $this->borrador();
        $lineas = $this->enPantalla($this->get(route('planilla.preparar', $planilla)));
        $con = function (string ...$importes) use ($lineas, $adelanto): array {
            foreach ($importes as $importe) {
                $lineas[$this->rosa->id]['conceptos'][] = $this->descontar($adelanto, $importe);
            }

            return $lineas;
        };

        // Un centavo de más se frena; el que se dejó en cero no cuenta como renglón.
        $this->generar($planilla, $con('25.00', '25.01'))->assertViewIs('planilla.preparar')->assertSee('está en 2 renglones que suman 50.01.');
        $this->generar($planilla, $con('50.00', '0'))->assertViewIs('planilla.generar');
        $this->generar($planilla, $con('20.00', '20.00', '10.00'))->assertViewIs('planilla.generar');

        $this->confirmarLoRevisado($this->actor, $planilla)->assertSessionHasNoErrors();
        $this->assertSame(0, $adelanto->pendiente());
        $this->assertSame('175.00', $this->cuentas($planilla)['Rosa Prueba'][3]);
    }

    public function test_una_fecha_de_pago_futura_o_vacia_no_avisa_y_solo_la_cambia_quien_puede(): void
    {
        foreach (['2027-01-14', '2027-01-30', ''] as $pago) {
            $this->actingAs($this->actor)->get(route('planilla.revisar', $this->quincena($pago)))->assertOk()->assertDontSee('que ya pasó');
        }

        $planilla = $this->borrador();
        $this->travelTo('2027-01-28 09:00:00');

        foreach ([['planilla.ver'], ['planilla.ver', 'planilla.gestionar'], ['planilla.ver', 'planilla.salarios'], ['planilla.gestionar', 'planilla.salarios']] as $permisos) {
            $quien = User::factory()->create(['activo' => true]);
            $quien->syncPermissions($permisos);
            $this->actingAs($quien)->put(route('planilla.fecha-pago', $planilla))->assertForbidden();
        }

        config(['planilla.enabled' => false]);
        $this->actingAs($this->actor)->put(route('planilla.fecha-pago', $planilla))->assertNotFound();
        $this->assertSame('2027-01-15', $planilla->fresh()->fecha_pago->toDateString());
    }
}

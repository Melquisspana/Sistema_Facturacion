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
use App\Services\Planilla\RegistrarAnticipo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Un anticipo registrado tiene que poder descontarse.
 *
 * La planilla se genera y se confirma en un paso, sin descuentos: quien tenía un anticipo
 * cobraba la quincena entera y el anticipo quedaba «por recuperar» para siempre. Ahora, si
 * alguien de la planilla tiene un anticipo con saldo, la revisión dice quién y cuánto, y la
 * planilla queda en borrador para pasar por «Preparar», que es donde se elige el descuento.
 * Sin anticipos pendientes, todo sigue igual. Datos ficticios.
 */
class AnticipoPorDescontarAlGenerarTest extends TestCase
{
    use GeneraDesdePreparar;
    use RefreshDatabase;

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

        // Sin descuentos de ley: 450.00 al mes son 225.00 por quincena, sin más cuentas.
        $this->ana = app(AltaEmpleado::class)->registrar($this->actor, [
            'nombres' => 'Ana', 'apellidos' => 'Ficticia', 'documento_tipo' => 'pasaporte', 'dui' => 'FICTICIO-1',
            'con_descuentos_ley' => false, 'alta_el' => '2026-01-01', 'sueldo_mensual' => '450.00',
            'sueldo_desde' => '2026-01-01', 'confirmar_bajo_minimo' => true,
        ]);
    }

    /** @return array<string, string> */
    private function periodo(string $fecha): array
    {
        return ['tipo_periodo' => 'quincenal', 'fecha' => $fecha, 'clase' => 'regular', 'moneda' => 'USD', 'fecha_pago' => ''];
    }

    private function anticipo(string $importe = '50.00'): PlanillaAnticipo
    {
        return app(RegistrarAnticipo::class)->registrar($this->actor, $this->ana, [
            'fecha' => '2026-09-28', 'importe' => $importe, 'moneda' => 'USD', 'referencia' => 'recibo de prueba',
        ]);
    }

    public function test_la_revision_dice_quien_tiene_anticipo_y_cuanto_y_no_ofrece_generar_en_un_paso(): void
    {
        $this->anticipo();

        $this->actingAs($this->actor)->get(route('planilla.revisar', $this->periodo('2026-10-01')))
            ->assertOk()
            ->assertSee('Ana Ficticia')
            ->assertSee('tiene un adelanto por descontar de USD 50.00')
            ->assertSee('Queda en borrador')
            ->assertSee('Seguir a revisar la planilla')
            ->assertDontSee('Sí, generar la planilla');

        $this->assertSame(0, Planilla::count());
    }

    public function test_generar_con_un_anticipo_con_saldo_deja_el_borrador_y_lleva_a_prepararlo(): void
    {
        $this->anticipo();

        $respuesta = $this->actingAs($this->actor)->post(route('planilla.store'), $this->periodo('2026-10-01'));

        $planilla = Planilla::sole();
        $respuesta->assertRedirect(route('planilla.preparar', $planilla))
            ->assertSessionHas('planilla.aviso', fn ($aviso) => str_contains($aviso, 'quedó en borrador'));
        $this->assertSame('borrador', $planilla->estado);
        $this->assertSame(0, Gasto::count(), 'Un borrador no debe nada todavía.');
    }

    public function test_en_preparar_el_anticipo_se_descuenta_y_baja_su_saldo(): void
    {
        $anticipo = $this->anticipo();
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->periodo('2026-10-01'));
        $planilla = Planilla::sole();

        // La pantalla de preparar abre, avisa y ofrece ese anticipo.
        $this->actingAs($this->actor)->get(route('planilla.preparar', $planilla))
            ->assertOk()
            ->assertSee('tiene un adelanto por descontar de USD 50.00')
            ->assertSee('quedan 50.00');

        $this->generarDesdePreparar($this->actor, $planilla, [[
            'planilla_empleado_id' => $this->ana->id, 'salario' => '225.00', 'conceptos' => [[
                'tipo' => 'descuento', 'concepto' => 'Anticipo', 'importe' => '50.00',
                'destino' => 'anticipo', 'planilla_anticipo_id' => $anticipo->id,
            ]],
        ]])->assertSessionHasNoErrors()->assertRedirect(route('planilla.impresos', $planilla));

        $this->assertSame('confirmada', $planilla->fresh()->estado);
        // 225.00 de la quincena menos los 50.00 que ya se le habían entregado.
        $this->assertSame('175.00', (string) PlanillaDetalle::where('planilla_id', $planilla->id)->sole()->a_pagar);
        $this->assertSame(0, $anticipo->fresh()->pendiente());
    }

    /** En pantalla se dice siempre «adelanto»: «anticipo» queda solo en los nombres de adentro. */
    public function test_de_la_revision_a_la_ficha_se_dice_adelanto_y_nunca_anticipo(): void
    {
        $this->anticipo();
        $sinAnticipo = function (string $html): void {
            // Lo que se lee: sin el menú, el código de la página, las direcciones ni los atributos.
            $texto = strip_tags((string) preg_replace('#<(script|style|aside|nav)\b.*?</\1>#s', '', $html));
            $this->assertDoesNotMatchRegularExpression('/anticipo/iu', $texto);
            $this->assertMatchesRegularExpression('/adelanto/iu', $texto);
        };
        $this->actingAs($this->actor);

        $sinAnticipo($this->get(route('planilla.revisar', $this->periodo('2026-10-01')))->assertOk()->getContent());
        $this->post(route('planilla.store'), $this->periodo('2026-10-01'));
        $planilla = Planilla::sole();
        $sinAnticipo($this->get(route('planilla.preparar', $planilla))->assertOk()->getContent());
        $sinAnticipo($this->get(route('planilla.show', $planilla))->assertOk()->getContent());

        // Lo que frena, también.
        $this->put(route('planilla.guardar', $planilla), ['lineas' => [['planilla_empleado_id' => $this->ana->id, 'salario' => '225.00', 'conceptos' => [
            ['tipo' => 'descuento', 'concepto' => 'Recibo', 'importe' => '10.00', 'destino' => 'anticipo'],
            ['tipo' => 'descuento', 'concepto' => 'Otro', 'importe' => '10.00'],
        ]]]])->assertSessionHasErrors('reparos');
        foreach (session('errors')->get('reparos') as $reparo) {
            $this->assertDoesNotMatchRegularExpression('/anticipo/iu', $reparo);
        }
    }

    /** Con dos, descontar uno no apaga el aviso del otro. */
    public function test_con_dos_adelantos_sigue_avisando_del_que_falta_poner(): void
    {
        $primero = $this->anticipo();
        $segundo = $this->anticipo('20.25');
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->periodo('2026-10-01'));
        $planilla = Planilla::sole();
        $descuento = fn (PlanillaAnticipo $a, string $importe) => ['tipo' => 'descuento', 'concepto' => 'Adelanto', 'importe' => $importe, 'destino' => 'anticipo', 'planilla_anticipo_id' => $a->id];
        $avisos = function (array $conceptos) use ($planilla): string {
            $this->put(route('planilla.guardar', $planilla), ['lineas' => [['planilla_empleado_id' => $this->ana->id, 'salario' => '225.00', 'conceptos' => $conceptos]]])
                ->assertSessionHasNoErrors();

            return implode(' ', $this->get(route('planilla.preparar', $planilla))->assertOk()->viewData('avisos'));
        };

        $this->assertStringContainsString('por descontar de USD 70.25.', $avisos([]));
        $this->assertStringContainsString('por descontar de USD 20.25.', $avisos([$descuento($primero, '50.00')]));
        // Una parte también es una decisión: no se insiste por lo que queda de ese.
        $this->assertStringContainsString('por descontar de USD 50.00.', $avisos([$descuento($segundo, '5.00')]));
        $this->assertStringNotContainsString('por descontar', $avisos([$descuento($primero, '50.00'), $descuento($segundo, '20.25')]));
    }

    /** Poner 0 es decir «esta vez no»: ni se descuenta, ni se apaga el aviso, ni impide borrarlo. */
    public function test_un_adelanto_en_cero_no_se_guarda_como_descontado(): void
    {
        $anticipo = $this->anticipo();
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->periodo('2026-10-01'));
        $planilla = Planilla::sole();

        foreach (['0', '0.00'] as $cero) {
            $this->put(route('planilla.guardar', $planilla), ['lineas' => [['planilla_empleado_id' => $this->ana->id, 'salario' => '225.00', 'conceptos' => [
                ['tipo' => 'descuento', 'concepto' => 'Adelanto', 'importe' => $cero, 'destino' => 'anticipo', 'planilla_anticipo_id' => $anticipo->id],
            ]]]])->assertSessionHasNoErrors();

            $this->assertSame(0, PlanillaConcepto::count());
            $this->get(route('planilla.preparar', $planilla))->assertOk()
                ->assertSee('tiene un adelanto por descontar de USD 50.00')->assertSee('Descontar todo');
        }

        $this->delete(route('planilla.anticipos.destroy', $anticipo), ['motivo' => 'Se anotó dos veces.'])->assertSessionHasNoErrors();
        $this->assertModelMissing($anticipo);
    }

    /**
     * «Descontar todo» arma el renglón con estos datos, sin escribir nada (el botón se prueba
     * en un navegador): por eso lo que se manda a la pantalla tiene que ser exacto.
     */
    public function test_descontar_todo_ofrece_cada_adelanto_por_lo_que_queda_al_centavo(): void
    {
        $primero = $this->anticipo('70.35');
        $segundo = $this->anticipo('20.25');
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->periodo('2026-10-01'));
        $planilla = Planilla::where('periodo', '2026-10-Q1')->sole();
        $descontar = fn (array $a) => ['tipo' => 'descuento', 'concepto' => 'Adelanto', 'importe' => $a['pendiente'], 'destino' => 'anticipo', 'tercero' => '', 'referencia' => '', 'planilla_anticipo_id' => $a['id']];
        $linea = fn (array $conceptos) => [['planilla_empleado_id' => $this->ana->id, 'salario' => '225.00', 'conceptos' => $conceptos]];

        // De uno ya se descontó una parte en la primera quincena.
        $this->generarDesdePreparar($this->actor, $planilla, $linea([['importe' => '30.10'] + $descontar(['id' => $primero->id, 'pendiente' => ''])]))
            ->assertSessionHasNoErrors();

        $this->post(route('planilla.store'), $this->periodo('2026-10-16'));
        $siguiente = Planilla::where('periodo', '2026-10-Q2')->sole();
        $pantalla = $this->get(route('planilla.preparar', $siguiente))->assertOk()->assertSee('Descontar todo');
        $adelantos = collect($pantalla->viewData('anticipos')[$this->ana->id])->keyBy('id');
        $this->assertSame([$primero->id => ['28/09', '40.25'], $segundo->id => ['28/09', '20.25']],
            $adelantos->sortKeys()->map(fn (array $a) => [$a['fecha'], $a['pendiente']])->all());

        // El mismo dos veces no pasa, aunque cada renglón solo alcance: el servidor los suma, al
        // guardar y otra vez al generar.
        $repetido = $descontar($adelantos[$segundo->id]);
        $this->put(route('planilla.guardar', $siguiente), ['lineas' => $linea([$repetido, $repetido])])->assertSessionHasErrors('reparos');
        $this->confirmarLoRevisado($this->actor, $siguiente)->assertSessionHasErrors();
        $this->assertSame('borrador', $siguiente->fresh()->estado);
        $this->assertSame(2025, $segundo->fresh()->pendiente());

        $this->generarDesdePreparar($this->actor, $siguiente, $linea([$descontar($adelantos[$primero->id]), $repetido]))->assertSessionHasNoErrors();
        $this->assertSame('confirmada', $siguiente->fresh()->estado);
        $this->assertSame([0, 0], [$primero->fresh()->pendiente(), $segundo->fresh()->pendiente()]);
        // 225.00 − 40.25 − 20.25
        $this->assertSame('164.50', (string) PlanillaDetalle::where('planilla_id', $siguiente->id)->sole()->gasto->importe);
    }

    /**
     * El mismo adelanto puesto en dos borradores: al generarse uno, el otro lo sigue teniendo
     * elegido, con 0.00 por descontar. Si «Preparar» no lo mandara, el enlace se perdía al guardar
     * y el aviso pedía anotar de nuevo un adelanto que ya se descontó.
     */
    public function test_el_adelanto_que_otra_planilla_ya_desconto_sigue_elegido_en_el_borrador(): void
    {
        $anticipo = $this->anticipo();
        $linea = [['planilla_empleado_id' => $this->ana->id, 'salario' => '225.00', 'conceptos' => [
            ['tipo' => 'descuento', 'concepto' => 'Adelanto', 'importe' => '50.00', 'destino' => 'anticipo', 'planilla_anticipo_id' => $anticipo->id],
        ]]];
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->periodo('2026-10-01'));
        $primera = Planilla::where('periodo', '2026-10-Q1')->sole();
        $this->post(route('planilla.store'), $this->periodo('2026-10-16'));
        $segunda = Planilla::where('periodo', '2026-10-Q2')->sole();
        $this->put(route('planilla.guardar', $segunda), ['lineas' => $linea])->assertSessionHasNoErrors();

        $this->generarDesdePreparar($this->actor, $primera, $linea)->assertSessionHasNoErrors();
        $this->assertSame(0, $anticipo->fresh()->pendiente());

        $pantalla = $this->get(route('planilla.preparar', $segunda))->assertOk()
            ->assertSee('del adelanto del 28/09/2026 quedan 0.00 por recuperar');
        $this->assertSame([[$anticipo->id, '0.00']],
            array_map(fn (array $a) => [$a['id'], $a['pendiente']], $pantalla->viewData('anticipos')[$this->ana->id]));
    }

    /**
     * Con «atrás» o desde una pestaña vieja, «Preparar» de una planilla ya generada abre igual.
     * El saldo ya tiene restado ese descuento: restarlo otra vez decía «Es más de lo que queda».
     */
    public function test_en_una_planilla_ya_generada_no_se_ofrece_cambiar_el_descuento_del_adelanto(): void
    {
        $anticipo = $this->anticipo();
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->periodo('2026-10-01'));
        $planilla = Planilla::sole();
        $this->get(route('planilla.preparar', $planilla))->assertOk()->assertSee('No descontar')->assertSee('Es más de lo que queda.');

        $this->generarDesdePreparar($this->actor, $planilla, [['planilla_empleado_id' => $this->ana->id, 'salario' => '225.00', 'conceptos' => [
            ['tipo' => 'descuento', 'concepto' => 'Adelanto', 'importe' => '50.00', 'destino' => 'anticipo', 'planilla_anticipo_id' => $anticipo->id],
        ]]])->assertSessionHasNoErrors();

        $this->get(route('planilla.preparar', $planilla))->assertOk()->assertDontSee('No descontar')->assertDontSee('Es más de lo que queda.');
    }

    public function test_con_el_anticipo_ya_recuperado_la_quincena_siguiente_se_genera_en_un_paso(): void
    {
        $anticipo = $this->anticipo();
        $this->actingAs($this->actor)->post(route('planilla.store'), $this->periodo('2026-10-01'));
        $primera = Planilla::sole();
        $this->generarDesdePreparar($this->actor, $primera, [[
            'planilla_empleado_id' => $this->ana->id, 'salario' => '225.00', 'conceptos' => [[
                'tipo' => 'descuento', 'concepto' => 'Anticipo', 'importe' => '50.00',
                'destino' => 'anticipo', 'planilla_anticipo_id' => $anticipo->id,
            ]],
        ]])->assertSessionHasNoErrors();

        $this->actingAs($this->actor)->get(route('planilla.revisar', $this->periodo('2026-10-16')))
            ->assertOk()->assertSee('Sí, generar la planilla')->assertDontSee('adelanto por descontar');

        $respuesta = $this->actingAs($this->actor)->post(route('planilla.store'), $this->periodo('2026-10-16'));

        $segunda = Planilla::latest('id')->firstOrFail();
        $respuesta->assertRedirect(route('planilla.impresos', $segunda));
        $this->assertSame('confirmada', $segunda->estado);
        $this->assertSame('225.00', (string) PlanillaDetalle::where('planilla_id', $segunda->id)->sole()->a_pagar);
    }

    public function test_un_anticipo_en_otra_moneda_no_frena_porque_ahi_no_se_puede_descontar(): void
    {
        config(['gastos.monedas' => ['USD', 'EUR']]);
        app(RegistrarAnticipo::class)->registrar($this->actor, $this->ana, [
            'fecha' => '2026-09-28', 'importe' => '50.00', 'moneda' => 'EUR',
        ]);

        $respuesta = $this->actingAs($this->actor)->post(route('planilla.store'), $this->periodo('2026-10-01'));

        $planilla = Planilla::sole();
        $respuesta->assertRedirect(route('planilla.impresos', $planilla));
        $this->assertSame('confirmada', $planilla->estado);
    }

    public function test_sin_permiso_de_importes_no_queda_ni_el_borrador(): void
    {
        $this->anticipo();
        $sinImportes = User::factory()->create(['activo' => true]);
        $sinImportes->syncPermissions(array_values(array_diff(PermisoSistema::todos(), [PermisoSistema::PlanillaSalarios->value])));

        $this->actingAs($sinImportes)->post(route('planilla.store'), $this->periodo('2026-10-01'))->assertForbidden();

        $this->assertSame(0, Planilla::count());
    }
}

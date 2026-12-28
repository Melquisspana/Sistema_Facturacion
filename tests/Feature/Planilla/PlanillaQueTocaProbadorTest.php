<?php

namespace Tests\Feature\Planilla;

use App\Enums\PermisoSistema;
use App\Mail\Planilla\RecordatorioPlanillaCorreo;
use App\Models\Gastos\Gasto;
use App\Models\Planilla\Planilla;
use App\Models\Planilla\PlanillaAnticipo;
use App\Models\Planilla\PlanillaEmpleado;
use App\Models\User;
use App\Services\Planilla\AltaEmpleado;
use App\Services\Planilla\GenerarPlanilla;
use App\Services\Planilla\RegistrarAnticipo;
use App\Support\Correo\CandadoCorreoReal;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * La planilla que toca y su correo, usados de punta a punta como los usa el dueño (26/12/2026):
 * se toca lo que está en la pantalla, no la dirección. Datos y correos ficticios.
 */
class PlanillaQueTocaProbadorTest extends TestCase
{
    use GeneraDesdePreparar;
    use RefreshDatabase;

    private User $dueno;

    private PlanillaEmpleado $ana;

    private TestResponse $pantalla;

    /** @var array<int, string> lo que se fue tocando */
    private array $toques = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (PermisoSistema::todos() as $permiso) {
            Permission::findOrCreate($permiso, 'web');
        }

        config([
            'planilla.enabled' => true, 'planilla.pagos_enabled' => false, 'gastos.enabled' => false,
            'alertas.correo' => 'dueno@example.test',
        ]);

        $this->dueno = $this->usuario(PermisoSistema::todos());
        $this->travelTo('2026-06-01 09:00:00');
        // Con un año cumplido en diciembre: también tiene vacaciones por pagar.
        $this->ana = $this->persona('Ana', '450.00', ['alta_el' => '2025-12-10']);
        $this->persona('Bruno', '600.00');

        // La suite no puede mandar correo real: se sustituye el candado y se atrapa el envío.
        Mail::fake();
        $this->app->instance(CandadoCorreoReal::class, new class extends CandadoCorreoReal
        {
            public function debeSimular(): bool
            {
                return false;
            }
        });
        $this->actingAs($this->dueno);
    }

    /** @param  array<int, string>  $permisos */
    private function usuario(array $permisos, bool $activo = true): User
    {
        $usuario = User::factory()->create(['activo' => $activo]);
        $usuario->syncPermissions($permisos);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $usuario->fresh();
    }

    /** Sin descuentos de ley, para que la cuenta se siga a ojo. */
    private function persona(string $nombre, string $sueldo, array $extra = []): PlanillaEmpleado
    {
        return app(AltaEmpleado::class)->registrar($this->dueno, $extra + [
            'nombres' => $nombre, 'apellidos' => 'Ficticia', 'documento_tipo' => 'pasaporte', 'dui' => 'FICTICIO-'.$nombre,
            'con_descuentos_ley' => false, 'alta_el' => '2026-01-01', 'sueldo_mensual' => $sueldo,
            'sueldo_desde' => $sueldo === '' ? null : '2026-01-01', 'confirmar_bajo_minimo' => true,
        ]);
    }

    private function adelanto(string $importe = '50.00'): PlanillaAnticipo
    {
        return app(RegistrarAnticipo::class)->registrar($this->dueno, $this->ana, [
            'fecha' => now()->toDateString(), 'importe' => $importe, 'moneda' => 'USD', 'referencia' => 'recibo de prueba',
        ]);
    }

    private function generar(string $tipo, string $fecha, string $clase = 'regular', string $pago = '', ?int $empleado = null): Planilla
    {
        return app(GenerarPlanilla::class)->generar($this->dueno, [
            'tipo_periodo' => $tipo, 'fecha' => $fecha, 'clase' => $clase, 'moneda' => 'USD', 'fecha_pago' => $pago, 'empleado' => $empleado,
        ]);
    }

    // ─────────────────────── Las manos ───────────────────────

    private function abrir(string $ruta): self
    {
        $this->pantalla = $this->followingRedirects()->get(route($ruta))->assertOk();
        $this->toques = [];

        return $this;
    }

    /** Toca el enlace o el botón con ese texto, el que se ve en la pantalla de ahora. */
    private function tocar(string $texto): self
    {
        foreach ($this->controles() as $control) {
            if ($this->rotulo($control) !== $texto) {
                continue;
            }

            $this->toques[] = $texto;
            // Como el navegador: dice de qué pantalla viene.
            $this->from($this->pantalla->baseRequest->fullUrl());

            if ($control->getAttribute('onclick') === 'window.print()') {
                return $this;
            }

            if ($control->tagName === 'a') {
                $this->pantalla = $this->followingRedirects()->get($control->getAttribute('href'));

                return $this;
            }

            [$metodo, $direccion, $datos] = $this->formulario($control);
            $this->pantalla = $this->followingRedirects()->call($metodo, $direccion, $datos);

            return $this;
        }

        $this->fail("No se ve «{$texto}». Se ve: ".implode(' · ', array_map($this->rotulo(...), $this->controles())));
    }

    /** @return array{0: string, 1: string, 2: array<string, string>} */
    private function formulario(DOMElement $boton): array
    {
        for ($form = $boton; $form instanceof DOMElement && $form->tagName !== 'form';) {
            $form = $form->parentNode;
        }

        $datos = [];
        foreach ($form->getElementsByTagName('input') as $campo) {
            $datos[$campo->getAttribute('name')] = $campo->getAttribute('value');
        }

        return [strtoupper($form->getAttribute('method')), $form->getAttribute('action'), $datos];
    }

    /** @return array<int, DOMElement> */
    private function controles(): array
    {
        return iterator_to_array($this->ver('//a[@href] | //button'), false);
    }

    /** Lo que se lee, sin lo que solo oye el lector de pantalla. */
    private function rotulo(DOMElement $control): string
    {
        $copia = $control->cloneNode(true);
        foreach (iterator_to_array($copia->getElementsByTagName('span')) as $span) {
            if (str_contains($span->getAttribute('class'), 'sr-only')) {
                $span->parentNode->removeChild($span);
            }
        }

        return $this->limpio($copia->textContent);
    }

    private function ver(string $xpath): \DOMNodeList
    {
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8">'.$this->pantalla->getContent());

        return (new DOMXPath($doc))->query($xpath);
    }

    private function limpio(string $texto): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $texto));
    }

    /** Lo que dice la tarjeta de la que toca, o null si no está. */
    private function tarjeta(string $ruta = 'dashboard'): ?string
    {
        $this->abrir($ruta);
        $tarjeta = $this->ver('//section[@aria-labelledby="planilla-que-toca"]');

        return $tarjeta->length === 0 ? null : $this->limpio($tarjeta->item(0)->textContent);
    }

    /** Las corridas del planificador de un día, de 7 a 18. Devuelve los asuntos que salieron. */
    private function correosDel(string $dia): array
    {
        $antes = Mail::sent(RecordatorioPlanillaCorreo::class)->count();

        for ($hora = 7; $hora <= 18; $hora++) {
            $this->travelTo(sprintf('%s %02d:00:00', $dia, $hora));
            $this->artisan('planilla:recordatorio')->assertSuccessful();
        }

        return Mail::sent(RecordatorioPlanillaCorreo::class)->slice($antes)
            ->map(fn (RecordatorioPlanillaCorreo $c) => $c->envelope()->subject)->values()->all();
    }

    // ─────────────────────── De punta a punta ───────────────────────

    public function test_la_quincena_entera_del_aviso_al_papel(): void
    {
        // El lunes 28 no hay nada que hacer: ni correo ni tarjeta.
        $this->assertSame([], $this->correosDel('2026-12-28'));
        $this->assertNull($this->tarjeta());

        // El martes 29, dos días de trabajo antes: un correo y la tarjeta.
        $this->assertSame(['El jueves 31 toca pagar la planilla'], $this->correosDel('2026-12-29'));
        $this->assertStringContainsString('Toca la planilla de la segunda quincena de diciembre Se paga el jueves 31/12/2026.', (string) $this->tarjeta());

        // Mirar no guarda nada, y «Cancelar» vuelve sin dejar rastro.
        $this->tocar('Hacer la planilla');
        $this->pantalla->assertSee('Ana Ficticia')->assertSee('525.00');
        $this->tocar('Cancelar');
        $this->assertSame([0, 0], [Planilla::count(), Gasto::count()]);

        // Del Inicio al papel, tres toques; con los recibos, cuatro.
        $this->abrir('dashboard')->tocar('Hacer la planilla')->tocar('Sí, generar la planilla');
        $this->pantalla->assertSee('Planilla para firma')->assertDontSee('Recibo de pago');
        $this->tocar('Imprimir');
        $this->assertCount(3, $this->toques);

        $this->tocar('Hoja y recibos');
        $this->pantalla->assertSeeInOrder(['Planilla para firma', 'Recibo de pago', 'Ana Ficticia', '31/12/2026', 'Recibo de pago', 'Bruno Ficticia', '31/12/2026']);
        $this->tocar('Imprimir');

        $planilla = Planilla::sole();
        $this->assertSame(['confirmada', '2026-12-Q2', '2026-12-31'], [$planilla->estado, $planilla->periodo, $planilla->fecha_pago->toDateString()]);

        // Hecha: el Inicio queda limpio, no llega otro correo y Planillas ofrece el papel.
        $this->assertNull($this->tarjeta());
        $this->assertSame([], $this->correosDel('2026-12-30'));
        $this->assertSame([], $this->correosDel('2026-12-31'));
        $this->assertStringContainsString('Ya está hecha. Fecha de pago: jueves 31/12/2026.', (string) $this->tarjeta('planilla.index'));
        $this->tocar('Imprimir');
        $this->pantalla->assertSee('Planilla para firma');

        // Cambia el año: la del 15 de enero avisa el miércoles 13.
        foreach (['2027-01-01', '2027-01-11', '2027-01-12'] as $dia) {
            $this->assertSame([], $this->correosDel($dia));
            $this->assertNull($this->tarjeta());
        }
        $this->assertSame(['El viernes 15 toca pagar la planilla'], $this->correosDel('2027-01-13'));
        $this->assertStringContainsString('Toca la planilla de la primera quincena de enero Se paga el viernes 15/01/2027.', (string) $this->tarjeta());
    }

    public function test_con_un_adelanto_queda_a_medias_se_sigue_otro_dia_y_el_papel_lo_descuenta(): void
    {
        $this->travelTo('2026-12-29 08:00:00');
        $adelanto = $this->adelanto();
        $this->assertStringContainsString('1 persona tiene adelanto por descontar.', (string) $this->tarjeta());

        $this->tocar('Hacer la planilla')->tocar('Seguir a revisar la planilla');
        $borrador = Planilla::sole();
        $this->assertSame('borrador', $borrador->estado);
        $this->pantalla->assertSee('quedó en borrador');

        // La deja a medias: al otro día el correo y la tarjeta lo dicen, y «Seguir» abre esa misma.
        $this->assertSame(['El jueves 31 toca pagar la planilla'], $this->correosDel('2026-12-30'));
        $this->assertStringContainsString('Quedó a medias la planilla de la segunda quincena de diciembre', (string) $this->tarjeta());
        $this->tocar('Seguir');
        $this->pantalla->assertViewIs('planilla.preparar')->assertSee('tiene un adelanto por descontar de USD 50.00');

        $lineas = $borrador->detalles()->orderBy('id')->get()->map(fn ($d) => [
            'planilla_empleado_id' => $d->planilla_empleado_id, 'salario' => (string) $d->salario,
            'conceptos' => $d->planilla_empleado_id === $this->ana->id ? [[
                'tipo' => 'descuento', 'concepto' => 'Adelanto', 'importe' => '50.00', 'destino' => 'anticipo', 'planilla_anticipo_id' => $adelanto->id,
            ]] : [],
        ])->all();
        $this->generarDesdePreparar($this->dueno, $borrador, $lineas)->assertRedirect(route('planilla.impresos', $borrador));

        $this->assertNull($this->tarjeta());
        $this->assertSame([], $this->correosDel('2026-12-31'));

        // El recibo de Ana lleva el descuento y no dice que no debe nada.
        $this->tarjeta('planilla.index');
        $this->tocar('Imprimir')->tocar('Hoja y recibos');
        $this->pantalla->assertSeeInOrder(['Recibo de pago', 'Ana Ficticia', 'Adelanto', '50.00', 'USD 175.00', 'Pago completo'])->assertDontSee('saldo pendiente');
    }

    public function test_la_anterior_sin_hacer_va_primero_y_al_hacerla_sale_la_de_ahora(): void
    {
        $this->travelTo('2026-12-14 09:00:00');
        $this->generar('quincenal', '2026-12-01');

        // Pasó diciembre sin hacer la segunda. El 13 de enero el correo es el de enero y la nombra.
        $this->travelTo('2027-01-13 07:00:00');
        $this->assertSame(['El viernes 15 toca pagar la planilla'], $this->correosDel('2027-01-13'));
        $correo = Mail::sent(RecordatorioPlanillaCorreo::class)->last()->render();
        $this->assertStringContainsString('También falta la de la segunda quincena de diciembre: hacé esa primero.', $this->limpio(strip_tags($correo)));

        $this->assertStringContainsString('Falta la planilla de la segunda quincena de diciembre Tocaba pagarla el jueves 31/12/2026.', (string) $this->tarjeta());
        $this->tocar('Hacer la planilla')->tocar('Sí, generar la planilla');

        $this->assertStringContainsString('Toca la planilla de la primera quincena de enero', (string) $this->tarjeta());
        $this->tocar('Hacer la planilla')->tocar('Sí, generar la planilla');

        $this->assertNull($this->tarjeta());
        $this->assertSame(['2026-12-Q1', '2026-12-Q2', '2027-01-Q1'], Planilla::orderBy('desde')->pluck('periodo')->all());
    }

    public function test_la_que_se_paga_tarde_sale_con_la_fecha_de_hoy_en_todo_el_papel(): void
    {
        $this->travelTo('2026-12-14 09:00:00');
        $this->generar('quincenal', '2026-12-01');

        // Tocaba el 31/12 y se hace el martes 5 de enero: lo que se firma dice cuándo se paga de verdad.
        $this->travelTo('2027-01-05 09:00:00');
        $this->assertStringContainsString('Tocaba pagarla el jueves 31/12/2026.', (string) $this->tarjeta());
        $this->tocar('Hacer la planilla');
        $this->pantalla->assertSee('16/12/2026 al 31/12/2026')->assertSee('pago el 05/01/2027')->assertSee('525.00');
        $this->tocar('Sí, generar la planilla')->tocar('Hoja y recibos');
        $this->pantalla->assertSeeInOrder(['Pagada el 05/01/2027', 'Fecha del pago', '05/01/2027', 'Fecha del pago', '05/01/2027'])
            ->assertDontSee('Pagada el 31/12/2026');

        // Sigue siendo la quincena de diciembre: solo cambia cuándo se pagó.
        $planilla = Planilla::latest('id')->first();
        $this->assertSame(['2026-12-Q2', '2027-01-05'], [$planilla->periodo, $planilla->fecha_pago->toDateString()]);
    }

    #[TestWith(['2027-01-27', '2027-01-28', 'El sábado 30 toca pagar la planilla', 'segunda quincena de enero', '30/01/2027', '2027-01-31'])]
    #[TestWith(['2027-02-24', '2027-02-25', 'El sábado 27 toca pagar la planilla', 'segunda quincena de febrero', '27/02/2027', '2027-02-28'])]
    #[TestWith(['2027-08-11', '2027-08-12', 'El sábado 14 toca pagar la planilla', 'primera quincena de agosto', '14/08/2027', '2027-08-15'])]
    #[TestWith(['2028-02-25', '2028-02-26', 'El martes 29 toca pagar la planilla', 'segunda quincena de febrero', '29/02/2028', '2028-02-29'])]
    public function test_si_cae_domingo_se_paga_el_sabado_y_el_papel_lleva_esa_fecha(string $vispera, string $aviso, string $asunto, string $quincena, string $pago, string $hasta): void
    {
        $this->assertSame([], $this->correosDel($vispera));
        $this->assertNull($this->tarjeta());

        $this->assertSame([$asunto], $this->correosDel($aviso));
        $this->assertStringContainsString($quincena, (string) $this->tarjeta());
        $this->tocar('Hacer la planilla')->tocar('Sí, generar la planilla')->tocar('Hoja y recibos');

        // La quincena sigue entera hasta el último día; lo que se corre es el pago.
        $this->assertSame($hasta, Planilla::sole()->hasta->toDateString());
        $this->pantalla->assertSeeInOrder(['Pagada el '.$pago, 'Fecha del pago', $pago]);
    }

    // ─────────────────────── Deshacer y rehacer ───────────────────────

    public function test_anulada_o_borrada_vuelve_la_tarjeta_y_no_llega_otro_correo(): void
    {
        $this->correosDel('2026-12-29');
        $this->abrir('dashboard')->tocar('Hacer la planilla')->tocar('Sí, generar la planilla');
        $primera = Planilla::sole();

        $this->post(route('planilla.anular', $primera), ['motivo' => 'Faltó un adelanto'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Toca la planilla de la segunda quincena de diciembre', (string) $this->tarjeta());
        $this->assertSame([], $this->correosDel('2026-12-30'), 'Uno solo por quincena.');

        // Rehecha: el papel dice que es la segunda versión.
        $this->abrir('dashboard')->tocar('Hacer la planilla')->tocar('Sí, generar la planilla');
        $this->pantalla->assertSee('versión 2');
        $this->assertNull($this->tarjeta());

        $segunda = Planilla::where('estado', 'confirmada')->sole();
        $this->delete(route('planilla.destroy', $segunda))->assertSessionHasNoErrors();
        $this->assertStringContainsString('Toca la planilla de la segunda quincena de diciembre', (string) $this->tarjeta());
        $this->tocar('Hacer la planilla')->tocar('Sí, generar la planilla');
        $this->assertNull($this->tarjeta());
        $this->assertSame([], $this->correosDel('2026-12-31'));
    }

    // ─────────────────────── Tocar dos veces, o desde otra pestaña ───────────────────────

    public function test_doble_toque_en_generar_deja_una_sola_y_lo_dice(): void
    {
        $this->travelTo('2026-12-29 08:00:00');
        $this->abrir('dashboard')->tocar('Hacer la planilla');
        $revision = $this->pantalla;

        $this->tocar('Sí, generar la planilla');
        $this->pantalla = $revision;
        $this->tocar('Sí, generar la planilla');

        $this->pantalla->assertOk()->assertViewIs('planilla.show')->assertSee('La planilla «Segunda quincena de diciembre de 2026» ya existe (confirmada)');
        $this->assertSame(1, Planilla::count());
    }

    public function test_una_pestania_vieja_no_repite_la_planilla(): void
    {
        $this->travelTo('2026-12-29 08:00:00');
        $this->abrir('dashboard');
        $inicioViejo = $this->pantalla;
        $this->tocar('Hacer la planilla')->tocar('Sí, generar la planilla');

        $this->pantalla = $inicioViejo;
        $this->tocar('Hacer la planilla');

        $this->pantalla->assertOk()->assertViewIs('planilla.show')->assertSee('ya existe (confirmada)');
        $this->assertSame(1, Planilla::count());

        // Con un borrador pasa lo mismo: lleva a ese, no arma otro.
        $this->travelTo('2027-01-13 08:00:00');
        $this->abrir('dashboard');
        $inicioViejo = $this->pantalla;
        $this->adelanto();
        $this->tocar('Hacer la planilla')->tocar('Seguir a revisar la planilla');
        $this->pantalla = $inicioViejo;
        $this->tocar('Hacer la planilla');
        $this->pantalla->assertOk()->assertViewIs('planilla.show')->assertSee('Ya hay un borrador de «Primera quincena de enero de 2027»');
        $this->assertSame(2, Planilla::count());
    }

    public function test_si_aparece_un_adelanto_mientras_se_revisa_no_se_genera_sin_mirarlo(): void
    {
        $this->travelTo('2026-12-29 08:00:00');
        $this->abrir('dashboard')->tocar('Hacer la planilla');
        $this->adelanto();
        $this->tocar('Sí, generar la planilla');

        $this->pantalla->assertViewIs('planilla.preparar')->assertSee('tiene un adelanto por descontar de USD 50.00');
        $this->assertSame('borrador', Planilla::sole()->estado);
    }

    // ─────────────────────── Quién la ve ───────────────────────

    public function test_sin_los_permisos_no_hay_tarjeta_ni_atajo_que_valga(): void
    {
        $this->travelTo('2026-12-29 08:00:00');
        $this->abrir('dashboard');
        $atajo = $this->ver('//section[@aria-labelledby="planilla-que-toca"]//a')->item(0)->getAttribute('href');

        $faltando = [
            'sin importes' => array_diff(PermisoSistema::todos(), [PermisoSistema::PlanillaSalarios->value]),
            'solo mirar' => [PermisoSistema::DteVer->value, PermisoSistema::DashboardVer->value, PermisoSistema::PlanillaVer->value],
            'sin Planilla' => [PermisoSistema::DteVer->value, PermisoSistema::DashboardVer->value],
        ];

        foreach ($faltando as $quien => $permisos) {
            $this->actingAs($this->usuario(array_values($permisos)));
            $this->assertNull($this->tarjeta(), $quien);
            $this->get($atajo)->assertForbidden();
            $this->post(route('planilla.store'), ['tipo_periodo' => 'quincenal', 'fecha' => '2026-12-16', 'clase' => 'regular', 'moneda' => 'USD'])->assertForbidden();
        }

        // Quien solo mira ve la lista, sin la tarjeta y sin importes.
        $this->actingAs($this->usuario($faltando['solo mirar']));
        $this->generar('quincenal', '2026-12-01');
        $this->assertNull($this->tarjeta('planilla.index'));
        $this->pantalla->assertSee('Primera quincena de diciembre')->assertDontSee('525.00')->assertDontSee('Renta antes del sistema');

        // Un usuario desactivado sale del sistema.
        $this->actingAs($this->usuario(PermisoSistema::todos(), activo: false));
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertSame(1, Planilla::count());
    }

    public function test_con_planilla_apagada_ni_tarjeta_ni_correo_ni_atajo_y_al_encenderla_vuelve(): void
    {
        $this->travelTo('2026-12-29 08:00:00');
        $this->abrir('dashboard');
        $atajo = $this->ver('//section[@aria-labelledby="planilla-que-toca"]//a')->item(0)->getAttribute('href');

        config(['planilla.enabled' => false]);
        $this->assertNull($this->tarjeta());
        $this->get($atajo)->assertNotFound();
        $this->assertSame([], $this->correosDel('2026-12-29'));

        config(['planilla.enabled' => true]);
        $this->assertNotNull($this->tarjeta());
        $this->assertSame(['El jueves 31 toca pagar la planilla'], $this->correosDel('2026-12-30'));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_no_depende_de_asistencia(bool $encendida): void
    {
        config(['asistencia.enabled' => $encendida]);
        $this->travelTo('2026-12-29 08:00:00');

        $this->assertNotNull($this->tarjeta());
        $this->tocar('Hacer la planilla')->tocar('Sí, generar la planilla');
        $this->assertSame('confirmada', Planilla::sole()->estado);
    }

    // ─────────────────────── La gente ───────────────────────

    public function test_sin_nadie_activo_no_avisa_y_planillas_ofrece_el_boton_de_siempre(): void
    {
        PlanillaEmpleado::query()->update(['activo' => false, 'baja_el' => '2026-11-30']);

        $this->assertSame([], $this->correosDel('2026-12-29'));
        $this->assertNull($this->tarjeta());
        $this->assertNull($this->tarjeta('planilla.index'));
        $this->tocar('Generar una planilla');
        $this->pantalla->assertSee('¿Qué período?');
    }

    public function test_con_alguien_sin_sueldo_dice_quien_es_y_no_deja_nada_a_medias(): void
    {
        $this->persona('Carla', '');
        $this->travelTo('2026-12-29 08:00:00');

        $this->abrir('dashboard')->tocar('Hacer la planilla');
        $this->pantalla->assertSee('Antes de generar hay que resolver')->assertSeeText('Carla Ficticia: el total de ingresos es cero.')
            ->assertDontSee('Sí, generar la planilla');
        $this->tocar('Cancelar');

        $this->assertSame(0, Planilla::count());
        $this->assertNotNull($this->tarjeta());
    }

    // ─────────────────────── Otras planillas del mismo período ───────────────────────

    public function test_aguinaldo_quincena_25_vacaciones_y_fuera_de_calendario_no_cuentan_como_la_quincena(): void
    {
        $this->travelTo('2026-12-29 08:00:00');
        $this->generar('mensual', '2026-12-18', 'aguinaldo', '2026-12-18');
        $this->generar('quincenal', '2026-12-16', 'extraordinaria');
        $this->generar('mensual', '2026-12-29', 'vacaciones', '2026-12-29', $this->ana->id);

        $this->assertStringContainsString('Toca la planilla de la segunda quincena de diciembre', (string) $this->tarjeta());
        $this->assertSame(['El jueves 31 toca pagar la planilla'], $this->correosDel('2026-12-29'));

        // En la lista cada una se reconoce, y la quincena se genera igual.
        $this->abrir('planilla.index');
        $this->pantalla->assertSee('Aguinaldo 2026')->assertSee('Fuera de calendario')->assertSee('Vacaciones');
        $this->tocar('Hacer la planilla')->tocar('Sí, generar la planilla');
        $this->assertNull($this->tarjeta());
        $this->assertSame(1, Planilla::where('clase', 'regular')->count());

        // En enero, la Quincena 25 tampoco reemplaza a la segunda de enero.
        $this->travelTo('2027-01-28 08:00:00');
        $this->generar('quincenal', '2027-01-01');
        $this->generar('mensual', '2027-01-25', 'quincena25', '2027-01-25');
        $this->assertStringContainsString('Toca la planilla de la segunda quincena de enero', (string) $this->tarjeta());
    }

    public function test_con_la_mensual_ya_pagada_la_quincena_no_deja_pagar_dos_veces(): void
    {
        $this->travelTo('2026-12-29 08:00:00');
        $this->generar('mensual', '2026-12-01');

        // La mensual no cuenta como la quincenal: la tarjeta sigue, pero la revisión frena y dice por qué.
        $this->assertNotNull($this->tarjeta());
        $this->tocar('Hacer la planilla');
        $this->pantalla->assertSeeText('Ana Ficticia: ya está en la planilla «Mes de diciembre» con fechas que se cruzan con esta.')->assertDontSee('Sí, generar la planilla');
    }

    // ─────────────────────── Los botones de al lado ───────────────────────

    public function test_los_botones_vecinos_siguen_llevando_a_su_lugar(): void
    {
        $this->travelTo('2026-12-29 08:00:00');

        $this->abrir('planilla.index')->tocar('Otra planilla');
        $this->pantalla->assertViewIs('planilla.create')->assertSee('¿Qué período?');
        $this->tocar('Cancelar');
        $this->pantalla->assertViewIs('planilla.index');

        $this->tocar('Renta antes del sistema');
        $this->pantalla->assertOk()->assertViewIs('planilla.renta');

        // «Otra planilla» sirve para la que se quiera; «Cancelar» en la revisión vuelve a Planillas.
        $this->pantalla = $this->get(route('planilla.revisar', ['tipo_periodo' => 'quincenal', 'fecha' => '2026-12-01', 'clase' => 'regular', 'moneda' => 'USD', 'fecha_pago' => '']))->assertOk();
        $this->tocar('Cancelar');
        $this->pantalla->assertViewIs('planilla.index');

        $this->tocar('Hacer la planilla')->tocar('Sí, generar la planilla')->tocar('Recibos');
        $this->pantalla->assertSee('Recibo de pago')->assertDontSee('Planilla para firma');
        $this->tocar('Hoja para firmas');
        $this->pantalla->assertSee('Planilla para firma')->assertDontSee('Recibo de pago');
        $this->tocar('Volver');
        $this->pantalla->assertViewIs('planilla.show')->assertSee('Segunda quincena de diciembre');
    }
}

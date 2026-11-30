<?php

namespace Tests\Feature\Rutas;

use App\Enums\AreaSistema;
use App\Enums\EstadoPedidoSala;
use App\Models\Cliente;
use App\Models\ClienteSucursal;
use App\Models\Dte;
use App\Models\DteLinea;
use App\Models\Empresa;
use App\Models\Establecimiento;
use App\Models\PedidoSala;
use App\Models\PersonalRuta;
use App\Models\Producto;
use App\Models\Ruta;
use App\Models\UnidadMedida;
use App\Models\User;
use App\Services\Rutas\PedidosFabrica;
use App\Services\Rutas\PedidosYEntregas;
use App\Services\Rutas\VentasRutas;
use App\Services\Rutas\Viajes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\QuienEntrega;
use Tests\TestCase;

/**
 * «Pedidos y entregas» (Melqui, 26/11/2026): la pantalla de solo mirar de la dueña (Jefatura),
 * pensada para el celular. Qué pidieron las salas, qué está en la fábrica, qué se entregó y
 * cuánto se vendió: hoy, el día anterior (el lunes, el sábado: el domingo no se trabaja), un
 * día suelto con las flechas o los últimos 7 días (30/11/2026). Los números salen de lo mismo
 * que el correo diario y la pantalla de Ventas. Datos inventados.
 */
class PedidosYEntregasTest extends TestCase
{
    use RefreshDatabase;

    private ClienteSucursal $norte;

    private ClienteSucursal $sur;

    private User $vendedor;

    private PersonalRuta $persona;

    private User $fabrica;

    private Producto $galleta;

    private Establecimiento $establecimiento;

    /** @var array<string, PedidoSala> */
    private array $p = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Jueves 26: el día anterior es el miércoles 25 y los últimos 7 días van del viernes 20 a hoy.
        $this->travelTo('2026-11-26 15:00:00');
        config(['dte.ambiente' => '01', 'rutas.entregas_desde' => '2026-09-28', 'rutas.ambiente_ccf' => null]);

        $cliente = Cliente::factory()->create(['nombre' => 'Cliente de prueba']);
        $this->norte = $cliente->sucursales()->create(['nombre' => 'Sala de prueba Norte', 'codigo' => '7101', 'ruta_id' => Ruta::create(['nombre' => 'Zona de prueba Norte'])->id]);
        $this->sur = $cliente->sucursales()->create(['nombre' => 'Sala de prueba Sur', 'codigo' => '7102', 'ruta_id' => Ruta::create(['nombre' => 'Zona de prueba Sur'])->id]);

        $this->vendedor = User::factory()->create(['name' => 'Vendedor de prueba', 'activo' => true])->assignRole('vendedor');
        $this->persona = PersonalRuta::create(['nombre' => 'Vendedor de prueba', 'user_id' => $this->vendedor->id]);
        $this->fabrica = User::factory()->create(['activo' => true])->assignRole('fabrica');

        UnidadMedida::create(['codigo' => '59', 'nombre' => 'Unidad', 'abreviatura' => 'u', 'activo' => true]);
        $this->galleta = Producto::factory()->create(['nombre' => 'Galleta de prueba', 'codigo' => 'G01']);
        $empresa = Empresa::create(['razon_social' => 'Empresa de prueba', 'ambiente' => '01', 'activo' => true]);
        $this->establecimiento = Establecimiento::create(['empresa_id' => $empresa->id, 'codigo' => 'M001', 'nombre' => 'Casa', 'activo' => true]);
    }

    private function usuario(string $rol, string $nombre = 'Usuario de prueba'): User
    {
        return User::factory()->create(['name' => $nombre, 'activo' => true])->assignRole($rol);
    }

    private function pedido(ClienteSucursal $sala, string $cantidad = '12'): PedidoSala
    {
        $pedido = PedidoSala::create([
            'cliente_sucursal_id' => $sala->id, 'ruta_id' => $sala->ruta_id,
            'sacado_por_id' => $this->persona->id, 'registrado_por' => $this->vendedor->id,
            'fecha' => now()->toDateString(), 'estado' => EstadoPedidoSala::Registrado,
        ]);
        $pedido->lineas()->create(['producto_id' => $this->galleta->id, 'cantidad' => $cantidad]);

        return $pedido;
    }

    private function version(PedidoSala $pedido): string
    {
        return PedidoSala::query()->with(app(PedidosFabrica::class)->relaciones())->findOrFail($pedido->id)->versionProduccion();
    }

    private function mandar(PedidoSala $pedido, string $cantidad, bool $sigue = false): void
    {
        app(PedidosFabrica::class)->mandar($pedido, [
            'clave' => (string) Str::uuid(), 'version' => $this->version($pedido),
            'cantidades' => [$pedido->lineas()->value('id') => $cantidad], 'motivos' => [], 'sigue' => $sigue,
        ], $this->fabrica);
    }

    /** Un CCF real de hoy (aceptado por Hacienda, en producción), sin IVA, para la sala. */
    private function ccf(ClienteSucursal $sala, float $monto): Dte
    {
        return Dte::withoutEvents(function () use ($sala, $monto) {
            $dte = Dte::create([
                'establecimiento_id' => $this->establecimiento->id, 'tipo_dte' => '03', 'estado' => 'aceptado', 'ambiente' => '01',
                'sello_recepcion' => (string) Str::uuid(), 'fecha_procesamiento_mh' => now(),
                'cliente_id' => $sala->cliente_id, 'cliente_sucursal_id' => $sala->id,
                'numero_control' => 'DTE-03-M001P001-'.str_pad((string) (Dte::count() + 1), 15, '0', STR_PAD_LEFT),
                'fecha_emision' => now()->toDateString(), 'hora_emision' => '08:00:00',
                'subtotal' => $monto, 'total_descuento' => 0, 'total_pagar' => $monto,
            ]);
            DteLinea::withoutEvents(fn () => DteLinea::create([
                'dte_id' => $dte->id, 'numero_linea' => 1, 'tipo_impuesto' => 'gravado', 'producto_id' => $this->galleta->id,
                'descripcion' => 'Galleta de prueba', 'cantidad' => 1, 'precio_unitario' => $monto, 'venta_gravada' => $monto, 'total_linea' => $monto,
            ]));

            return $dte;
        });
    }

    /** El vendedor marca el CCF en «Por entregar»: entregado (en efectivo) o «No se pudo». */
    private function marcar(Dte $dte, bool $entregado = true): void
    {
        $datos = $entregado ? ['resultado' => 'entregado', 'forma_cobro' => 'efectivo'] : ['resultado' => 'no_entregado', 'motivo_no_entrega' => 'sala_cerrada'];
        $this->actingAs($this->vendedor)->post(route('rutas.por-entregar.marcar', $dte), QuienEntrega::yo($datos))
            ->assertSessionHasNoErrors()->assertSessionMissing('error');
    }

    /**
     * Una semana con movimiento, de domingo 22 (semana pasada) a jueves 26 (hoy). Termina
     * hoy a las 15:00.
     */
    private function semana(): void
    {
        $fabrica = app(PedidosFabrica::class);

        // Domingo 22, la semana pasada: queda en la fábrica, sin empezar.
        $this->travelTo('2026-11-22 10:00:00');
        $this->p['viejo'] = $this->pedido($this->norte);
        $this->marcar($this->ccf($this->norte, 100));

        // Martes 24: sale completo ese día.
        $this->travelTo('2026-11-24 10:00:00');
        $this->p['martes'] = $this->pedido($this->sur);
        $this->marcar($this->ccf($this->norte, 200));
        $this->travelTo('2026-11-24 16:00:00');
        $this->mandar($this->p['martes'], '12');

        // Ayer, miércoles 25: uno que se arma hoy, uno que sale en parte hoy y uno anulado.
        $this->travelTo('2026-11-25 10:00:00');
        $this->p['armando'] = $this->pedido($this->norte);
        $this->p['parte'] = $this->pedido($this->norte, '10');
        $anulado = $this->pedido($this->sur);
        $anulado->update(['estado' => EstadoPedidoSala::Anulado]);
        $this->marcar($this->ccf($this->sur, 300), entregado: false);

        // Hoy, jueves 26.
        $this->travelTo('2026-11-26 09:00:00');
        $this->p['pendiente'] = $this->pedido($this->sur);
        $this->p['listo'] = $this->pedido($this->norte);
        $this->p['no_se_trae'] = $this->pedido($this->sur);
        $this->travelTo('2026-11-26 10:00:00');
        $this->marcar($this->ccf($this->norte, 40));
        $this->marcar($this->ccf($this->sur, 50.50));
        $this->marcar($this->ccf($this->norte, 10), entregado: false);
        $this->travelTo('2026-11-26 11:00:00');
        $this->mandar($this->p['parte'], '4', sigue: true);
        $fabrica->guardarBorrador($this->p['armando'], ['cantidades' => [$this->p['armando']->lineas()->value('id') => '1']], $this->fabrica);
        $fabrica->marcarListo($this->p['listo'], true, $this->fabrica, $this->version($this->p['listo']));
        $fabrica->cerrar($this->p['no_se_trae'], $this->version($this->p['no_se_trae']), $this->fabrica, 'El cliente canceló');

        $this->travelTo('2026-11-26 15:00:00');
    }

    /** @return list<int> los N.º de una lista, en su orden */
    private function numeros(array $lista): array
    {
        return array_column($lista, 'numero');
    }

    // ══════════════════════════════ quién la ve

    public function test_jefatura_y_el_administrador_la_ven(): void
    {
        foreach (['jefatura', 'administrador'] as $rol) {
            $this->actingAs($this->usuario($rol))->get(route('rutas.pedidos-entregas'))->assertOk()
                ->assertSee('<h1', false)->assertSee('Pedidos y entregas')
                ->assertSee('26/11/2026')->assertSee('Actualizado a las 15:00');
        }
        $this->assertSame('/rutas/pedidos-y-entregas', route('rutas.pedidos-entregas', [], false));
    }

    public function test_los_demas_roles_reciben_403(): void
    {
        foreach (['vendedor', 'jefe_vendedores', 'fabrica', 'facturacion', 'contabilidad', 'produccion'] as $rol) {
            $this->actingAs($this->usuario($rol))->get(route('rutas.pedidos-entregas'))->assertForbidden();
        }
    }

    public function test_sin_sesion_va_al_login(): void
    {
        $this->get(route('rutas.pedidos-entregas'))->assertRedirect(route('login'));
    }

    public function test_el_permiso_es_de_jefatura_y_del_administrador(): void
    {
        $this->assertTrue($this->usuario('jefatura')->can('rutas.pedidos-entregas.ver'));
        $this->assertTrue($this->usuario('administrador')->can('rutas.pedidos-entregas.ver'));
        foreach (['vendedor', 'jefe_vendedores', 'fabrica', 'facturacion', 'contabilidad', 'produccion'] as $rol) {
            $this->assertFalse($this->usuario($rol)->can('rutas.pedidos-entregas.ver'), $rol);
        }
    }

    // ══════════════════════════════ por dónde entra

    /**
     * Jefatura y el administrador entran a Rutas por esta pantalla (pedido de Melqui,
     * 26/11/2026). El jefe de vendedores sigue entrando por el Tablero.
     */
    public function test_jefatura_y_el_administrador_entran_a_rutas_por_esta_pantalla(): void
    {
        $jefatura = $this->usuario('jefatura');
        $admin = $this->usuario('administrador');

        foreach ([$jefatura, $admin] as $usuario) {
            $this->assertSame('rutas.pedidos-entregas', AreaSistema::Rutas->rutaInicioPara($usuario));
            // El selector de áreas la lleva ahí.
            $this->actingAs($usuario)->get(route('rutas.dashboard'))->assertOk()
                ->assertSee('href="'.route('rutas.pedidos-entregas').'"', false);
        }
        $this->assertSame('rutas.dashboard', AreaSistema::Rutas->rutaInicioPara($this->usuario('jefe_vendedores')));

        // Al iniciar sesión siguen llegando adonde llegaban: al Inicio de Facturación.
        foreach ([$jefatura, $admin] as $usuario) {
            $this->assertSame(AreaSistema::Facturacion, AreaSistema::principalPara($usuario));
            $this->actingAs($usuario)->get(route('dashboard'))->assertOk();
        }
    }

    public function test_en_el_menu_va_primero_solo_con_el_permiso(): void
    {
        // Las opciones de Rutas en la barra lateral, sin el selector de áreas que va arriba.
        $menu = function (User $usuario): string {
            $html = $this->actingAs($usuario)->get(route('rutas.dashboard'))->assertOk()->getContent();
            $aside = substr($html, strpos($html, '<aside'), strpos($html, '</aside>') - strpos($html, '<aside'));
            $areas = strpos($aside, '<nav aria-label="Áreas de trabajo"');

            return $areas === false ? $aside : substr_replace($aside, '', $areas, strpos($aside, '</nav>', $areas) + 6 - $areas);
        };
        $enlace = fn (string $ruta) => 'href="'.route($ruta).'"';

        foreach (['jefatura', 'administrador'] as $rol) {
            $aside = $menu($this->usuario($rol));
            $this->assertStringContainsString('Pedidos y entregas', $aside);
            $this->assertNotFalse(strpos($aside, $enlace('rutas.pedidos-entregas')), $rol);
            $this->assertLessThan(strpos($aside, $enlace('rutas.dashboard')), strpos($aside, $enlace('rutas.pedidos-entregas')), $rol);
        }

        // Facturación ve Rutas pero no esta pantalla.
        $this->assertStringNotContainsString($enlace('rutas.pedidos-entregas'), $menu($this->usuario('facturacion')));
    }

    // ══════════════════════════════ el período

    /** La pastilla elegida: la única con `aria-current`. */
    private function elegida(string $html): string
    {
        $this->assertSame(1, preg_match_all('/href="[^"]*\?periodo=(\w+)"\s+aria-current="page"/', $html, $m));

        return $m[1][0];
    }

    public function test_abre_en_hoy_y_un_periodo_raro_vuelve_a_hoy(): void
    {
        $jefatura = $this->usuario('jefatura');

        foreach ([[], ['periodo' => 'mes'], ['periodo' => ['semana']], ['periodo' => 'SEMANA']] as $consulta) {
            $respuesta = $this->actingAs($jefatura)->get(route('rutas.pedidos-entregas', $consulta))->assertOk();
            $this->assertSame('hoy', $respuesta->viewData('periodo'), json_encode($consulta));
            $this->assertSame('hoy', $this->elegida($respuesta->getContent()));
            $respuesta->assertSee('26/11/2026');
        }

        $anterior = $this->get(route('rutas.pedidos-entregas', ['periodo' => 'anterior']))->assertOk()
            ->assertSee('Miércoles 25/11/2026')->assertDontSee('26/11/2026');
        $this->assertSame('anterior', $this->elegida($anterior->getContent()));
        $siete = $this->get(route('rutas.pedidos-entregas', ['periodo' => '7dias']))->assertOk()
            ->assertSee('20/11/2026 al 26/11/2026');
        $this->assertSame('7dias', $this->elegida($siete->getContent()));
        // Las tres pastillas, con su nombre de ahora.
        $this->assertStringContainsString('Hoy Día anterior Últimos 7 días', $this->texto($siete->getContent()));
    }

    /** El día anterior es el último día de trabajo antes de hoy: el domingo no se trabaja. */
    public function test_el_dia_anterior_se_salta_el_domingo(): void
    {
        foreach ([
            '2026-11-30 08:00:00' => '2026-11-28', // lunes: el sábado
            '2026-11-29 10:00:00' => '2026-11-28', // domingo: también el sábado
            '2026-11-25 08:00:00' => '2026-11-24', // miércoles: el martes
        ] as $ahora => $esperado) {
            $this->travelTo($ahora);

            $datos = app(PedidosYEntregas::class)->calcular('anterior');

            $this->assertSame([$esperado, $esperado], [$datos['desde']->toDateString(), $datos['hasta']->toDateString()], $ahora);
        }

        // El lunes, lo del sábado se ve, con su día en grande.
        $this->travelTo('2026-11-28 10:00:00');
        $sabado = $this->pedido($this->norte);
        $this->travelTo('2026-11-30 08:00:00');
        $respuesta = $this->actingAs($this->usuario('jefatura'))->get(route('rutas.pedidos-entregas', ['periodo' => 'anterior']))->assertOk()
            ->assertSee('Sábado 28/11/2026');
        $this->assertSame('anterior', $this->elegida($respuesta->getContent()));
        $this->assertSame([$sabado->id], $this->numeros($respuesta->viewData('pedidos')['lista']));
    }

    public function test_los_ultimos_7_dias_el_lunes_cubren_el_sabado(): void
    {
        $this->travelTo('2026-11-28 10:00:00');
        $sabado = $this->pedido($this->norte);
        $this->travelTo('2026-11-30 08:00:00');
        $lunes = $this->pedido($this->sur);

        $datos = app(PedidosYEntregas::class)->calcular('7dias');

        $this->assertSame(['2026-11-24', '2026-11-30'], [$datos['desde']->toDateString(), $datos['hasta']->toDateString()]);
        $this->assertEqualsCanonicalizing([$sabado->id, $lunes->id], $this->numeros($datos['pedidos']['lista']));
    }

    /** Las flechas de la página: texto visible => el día al que lleva (`?dia=`). */
    private function flechas(string $html): array
    {
        preg_match_all('/<a href="[^"]*\?dia=([0-9-]+)"[^>]*>(.*?)<\/a>/s', $html, $m, PREG_SET_ORDER);

        return collect($m)->mapWithKeys(fn (array $a) => [$this->texto($a[2]) => $a[1]])->all();
    }

    public function test_las_flechas_van_de_a_un_dia_sin_domingos_y_no_pasan_de_hoy(): void
    {
        $this->travelTo('2026-11-30 08:00:00');
        $jefatura = $this->usuario('jefatura');

        // Hoy, lunes: ‹ va al sábado y no hay ›.
        $hoy = $this->actingAs($jefatura)->get(route('rutas.pedidos-entregas'))->assertOk()->assertSee('Lunes 30/11/2026');
        $this->assertSame(['‹ Día anterior' => '2026-11-28'], $this->flechas($hoy->getContent()));

        // El sábado: › vuelve al lunes y ‹ va al viernes. Es el día anterior: esa pastilla va elegida.
        $sabado = $this->get(route('rutas.pedidos-entregas', ['dia' => '2026-11-28']))->assertOk()->assertSee('Sábado 28/11/2026');
        $this->assertSame(['‹ Día anterior' => '2026-11-27', 'Día siguiente ›' => '2026-11-30'], $this->flechas($sabado->getContent()));
        $this->assertSame('anterior', $this->elegida($sabado->getContent()));
        $this->assertSame(['2026-11-28', '2026-11-28'], [$sabado->viewData('desde')->toDateString(), $sabado->viewData('hasta')->toDateString()]);

        // Un día más atrás: ninguna pastilla elegida, y las flechas siguen de a un día.
        $jueves = $this->get(route('rutas.pedidos-entregas', ['dia' => '2026-11-26']))->assertOk()->assertSee('Jueves 26/11/2026');
        $this->assertSame(['‹ Día anterior' => '2026-11-25', 'Día siguiente ›' => '2026-11-27'], $this->flechas($jueves->getContent()));
        $this->assertDoesNotMatchRegularExpression('/\?periodo=\w+"\s+aria-current="page"/', $jueves->getContent());
        // Un bloque sin nada nombra ese día: lo que sacaron, lo que salió, lo entregado y lo vendido.
        $this->assertSame(4, substr_count($this->texto($jueves->getContent()), 'Nada el jueves.'));

        // El domingo, si se pide, también se ve; › no pasa de hoy.
        $this->travelTo('2026-11-29 10:00:00');
        $domingo = $this->get(route('rutas.pedidos-entregas', ['dia' => '2026-11-28']))->assertOk();
        $this->assertSame(['‹ Día anterior' => '2026-11-27', 'Día siguiente ›' => '2026-11-29'], $this->flechas($domingo->getContent()));

        // En los últimos 7 días no hay flechas: son de un día.
        $this->assertSame([], $this->flechas($this->get(route('rutas.pedidos-entregas', ['periodo' => '7dias']))->assertOk()->getContent()));
    }

    public function test_un_dia_raro_futuro_o_en_lista_muestra_hoy(): void
    {
        $jefatura = $this->usuario('jefatura');

        foreach ([['dia' => '2026-02-30'], ['dia' => 'ayer'], ['dia' => '26/11/2026'], ['dia' => '2026-11-27'],
            ['dia' => '2026-11-26 00:00:00'], ['dia' => ['2026-11-25']], ['dia' => ''], ['dia' => '2026-09-27']] as $consulta) {
            $respuesta = $this->actingAs($jefatura)->get(route('rutas.pedidos-entregas', $consulta))->assertOk();
            $this->assertSame('hoy', $respuesta->viewData('periodo'), json_encode($consulta));
            $this->assertSame(['2026-11-26', '2026-11-26'], [$respuesta->viewData('desde')->toDateString(), $respuesta->viewData('hasta')->toDateString()], json_encode($consulta));
            $respuesta->assertSee('Jueves 26/11/2026');
        }
    }

    /** No se va más atrás de `rutas.entregas_desde`: lo de antes Rutas no lo controla. */
    public function test_no_va_mas_atras_del_limite_de_rutas(): void
    {
        $respuesta = $this->actingAs($this->usuario('jefatura'))->get(route('rutas.pedidos-entregas', ['dia' => '2026-09-28']))->assertOk()
            ->assertSee('Lunes 28/09/2026');
        $this->assertSame(['Día siguiente ›' => '2026-09-29'], $this->flechas($respuesta->getContent()));
    }

    /** Los favoritos de antes («Ayer» y «Semana») llevan a lo que los reemplazó. */
    public function test_las_direcciones_viejas_siguen_andando(): void
    {
        $this->actingAs($this->usuario('jefatura'));

        $this->get(route('rutas.pedidos-entregas', ['periodo' => 'ayer']))
            ->assertRedirect(route('rutas.pedidos-entregas', ['periodo' => 'anterior']));
        $this->get(route('rutas.pedidos-entregas', ['periodo' => 'semana']))
            ->assertRedirect(route('rutas.pedidos-entregas', ['periodo' => '7dias']));

        $this->followingRedirects()->get(route('rutas.pedidos-entregas', ['periodo' => 'ayer']))->assertOk()->assertSee('Miércoles 25/11/2026');
    }

    // ══════════════════════════════ lo que cuenta cada bloque

    public function test_hoy_cuenta_solo_lo_de_hoy(): void
    {
        $this->semana();

        $datos = app(PedidosYEntregas::class)->calcular('hoy');

        // Los pedidos que entraron hoy, con su estado de ahora.
        $this->assertSame(3, $datos['pedidos']['total']);
        $this->assertSame(['registrado' => 1, 'parcial' => 0, 'listo' => 1, 'enviado' => 0, 'no_se_trae' => 1, 'volvio' => 0], $datos['pedidos']['por_estado']);
        $this->assertEqualsCanonicalizing([$this->p['pendiente']->id, $this->p['listo']->id, $this->p['no_se_trae']->id], $this->numeros($datos['pedidos']['lista']));
        $fila = collect($datos['pedidos']['lista'])->firstWhere('numero', $this->p['listo']->id);
        $this->assertSame(['Sala de prueba Norte', 'Vendedor de prueba', EstadoPedidoSala::Listo], [$fila['sala'], $fila['vendedor'], $fila['estado']]);

        // La fábrica, de cualquier día; lo que salió, solo hoy, y si se sacó otro día lo dice.
        $this->assertFabricaDeAhora($datos);
        $this->assertSame([['numero' => $this->p['parte']->id, 'sala' => 'Sala de prueba Norte', 'hora' => '11:00', 'del' => 'del miércoles']], $datos['salio']);

        // Lo entregado hoy, por zona.
        $this->assertSame([2, 1], [$datos['entregas']['entregadas'], $datos['entregas']['no_se_pudo']]);
        $this->assertSame(
            [['Zona de prueba Norte', 1, 1], ['Zona de prueba Sur', 1, 0]],
            array_map(fn ($z) => [$z['nombre'], $z['entregadas'], $z['no_se_pudo']], $datos['entregas']['zonas']),
        );
        $entrega = $datos['entregas']['zonas'][1]['lista'][0];
        $this->assertSame(['Sala de prueba Sur', 'Vendedor de prueba', '10:00', true], [$entrega['sala'], $entrega['quien'], $entrega['hora'], $entrega['entregado']]);
        $this->assertStringStartsWith('DTE-03-', $entrega['documento']);

        // Lo vendido hoy, sin IVA: lo mismo que el correo de las 18:00.
        $this->assertSame(['monto' => 100.5, 'facturas' => 3], $datos['vendido']['nacional']);
    }

    public function test_el_dia_anterior_cuenta_solo_ese_dia(): void
    {
        $this->semana();

        $datos = app(PedidosYEntregas::class)->calcular('anterior');

        // El anulado no se cuenta.
        $this->assertSame(2, $datos['pedidos']['total']);
        $this->assertSame(['registrado' => 1, 'parcial' => 1, 'listo' => 0, 'enviado' => 0, 'no_se_trae' => 0, 'volvio' => 0], $datos['pedidos']['por_estado']);
        $this->assertEqualsCanonicalizing([$this->p['armando']->id, $this->p['parte']->id], $this->numeros($datos['pedidos']['lista']));

        // Lo que está en la fábrica es lo de ahora, con el atraso contado hasta hoy.
        $this->assertFabricaDeAhora($datos);
        $this->assertSame([], $datos['salio']);

        $this->assertSame([0, 1], [$datos['entregas']['entregadas'], $datos['entregas']['no_se_pudo']]);
        $this->assertSame([['Zona de prueba Sur', 0, 1]], array_map(fn ($z) => [$z['nombre'], $z['entregadas'], $z['no_se_pudo']], $datos['entregas']['zonas']));

        $this->assertSame(['monto' => 300.0, 'facturas' => 1], $datos['vendido']['nacional']);
    }

    public function test_los_ultimos_7_dias_van_de_hace_6_dias_a_hoy(): void
    {
        $this->semana();

        $datos = app(PedidosYEntregas::class)->calcular('7dias');

        $this->assertSame(['2026-11-20', '2026-11-26'], [$datos['desde']->toDateString(), $datos['hasta']->toDateString()]);
        // Con el del domingo 22 y sin el anulado.
        $this->assertSame(7, $datos['pedidos']['total']);
        $this->assertSame(['registrado' => 3, 'parcial' => 1, 'listo' => 1, 'enviado' => 1, 'no_se_trae' => 1, 'volvio' => 0], $datos['pedidos']['por_estado']);
        $this->assertContains($this->p['viejo']->id, $this->numeros($datos['pedidos']['lista']));

        $this->assertFabricaDeAhora($datos);
        // El del martes salió el mismo día en que se sacó; el otro, al día siguiente.
        $this->assertSame([
            ['numero' => $this->p['martes']->id, 'sala' => 'Sala de prueba Sur', 'hora' => '24/11 16:00', 'del' => null],
            ['numero' => $this->p['parte']->id, 'sala' => 'Sala de prueba Norte', 'hora' => '11:00', 'del' => 'del miércoles'],
        ], $datos['salio']);

        $this->assertSame([4, 2], [$datos['entregas']['entregadas'], $datos['entregas']['no_se_pudo']]);
        $this->assertSame(
            [['Zona de prueba Norte', 3, 1], ['Zona de prueba Sur', 1, 1]],
            array_map(fn ($z) => [$z['nombre'], $z['entregadas'], $z['no_se_pudo']], $datos['entregas']['zonas']),
        );
        // Con varios días, la hora lleva el día.
        $this->assertSame('22/11 10:00', $datos['entregas']['zonas'][0]['lista'][0]['hora']);

        // La suma de cada uno de los 7 días, como «Ventas del día» del correo.
        $this->assertSame(['monto' => 700.5, 'facturas' => 6], $datos['vendido']['nacional']);
    }

    private function assertFabricaDeAhora(array $datos): void
    {
        $fabrica = $datos['fabrica'];
        // Del más atrasado al más nuevo.
        $this->assertSame([$this->p['viejo']->id, $this->p['parte']->id, $this->p['pendiente']->id], $this->numeros($fabrica['sin_empezar']));
        $this->assertSame([4, 1, 0], array_column($fabrica['sin_empezar'], 'atraso'));
        $this->assertSame(['22/11/2026', true], [$fabrica['sin_empezar'][0]['fecha'], $fabrica['sin_empezar'][1]['resto']]);
        $this->assertSame([$this->p['armando']->id], $this->numeros($fabrica['armando']));
        $this->assertSame(1, $fabrica['armando'][0]['atraso']);
        $this->assertSame([$this->p['listo']->id], $this->numeros($fabrica['listos']));
        $this->assertSame('Sala de prueba Norte', $fabrica['listos'][0]['sala']);
    }

    /**
     * Concisa (Melqui, 26/11/2026: «más concisa, cuál pedido es»): el total chico en el título
     * y una línea corta por pedido o entrega, a la vista sin tocar nada. Desde el 30/11/2026, sin
     * el N.º de pedido («no tiene que tener correlativo cada pedido»): la sala y quién lo sacó.
     * El CCF de lo entregado se queda: sirve para cobrar.
     */
    public function test_la_pantalla_dice_cual_pedido_es_en_una_linea(): void
    {
        $this->semana();
        $jefatura = $this->usuario('jefatura');

        $respuesta = $this->actingAs($jefatura)->get(route('rutas.pedidos-entregas'))->assertOk()
            ->assertSeeInOrder(['Sacaron los vendedores', 'Salió de la fábrica', 'Sigue en la fábrica', 'Entregado', 'Vendido'])
            ->assertSee('Vendedor de prueba')->assertDontSee('Listo para salir')
            ->assertDontSee('Cliente de prueba')
            // La lista ya está a la vista: nada que abrir con pocas líneas.
            ->assertDontSee('<details', false)->assertDontSee('restantes');
        $texto = $this->texto($respuesta->getContent());
        foreach ([
            'Sacaron los vendedores · 3 Sala de prueba Norte Vendedor de prueba Sala de prueba Sur Vendedor de prueba Sala de prueba Sur Vendedor de prueba',
            'Salió de la fábrica · 1 Sala de prueba Norte del miércoles 11:00',
            'Sigue en la fábrica · 5', 'Terminados, esperan que los traigan · 1', 'Armando · 1',
            'Sin empezar · 3 Sala de prueba Norte hace 4 días Sala de prueba Norte resto Sala de prueba Sur',
            'Entregado · 2 (1 no se pudo)', 'Zona de prueba Norte', 'Sala de prueba Norte · CCF …0004', 'No se pudo',
            '$100.50 sin IVA · 3 facturas',
        ] as $frase) {
            $this->assertStringContainsString($frase, $texto);
        }
        // Ningún N.º de pedido.
        $this->assertStringNotContainsString('N.º', $this->pagina($respuesta->getContent()));
        // Sin frases largas ni números gigantes.
        foreach (['entraron', 'están en la fábrica', 'entregadas hoy', 'El más viejo', 'Ver los 3 pedidos', 'Ver la lista'] as $frase) {
            $this->assertStringNotContainsString($frase, $texto);
        }
        // El atraso solo si pasa de un día.
        $this->assertStringNotContainsString('hace 1 día', $texto);

        // Ayer no hubo entregas, pero sí un «No se pudo».
        $ayer = $this->texto($this->get(route('rutas.pedidos-entregas', ['periodo' => 'anterior']))->assertOk()->getContent());
        $this->assertStringContainsString('Entregado · 0 (1 no se pudo)', $ayer);
        $this->assertStringContainsString('$300.00 sin IVA · 1 factura', $ayer);
    }

    public function test_mas_de_ocho_lineas_por_grupo_se_abren_aparte(): void
    {
        foreach (range(1, 11) as $i) {
            $this->pedido($i % 2 ? $this->norte : $this->sur);
        }
        // En el orden de la lista (por sala, como el correo).
        $numeros = $this->numeros(app(PedidosYEntregas::class)->calcular('hoy')['pedidos']['lista']);
        $this->assertCount(11, $numeros);

        $html = $this->actingAs($this->usuario('jefatura'))->get(route('rutas.pedidos-entregas'))->assertOk()->getContent();

        // Ocho a la vista y los tres que siguen detrás de «Ver los 3 restantes»: en lo que
        // sacaron los vendedores y en «Sin empezar».
        $this->assertSame(2, substr_count($this->texto($html), 'Ver los 3 restantes'));
        $this->assertSame(2, substr_count($html, '<details'));
        $pedidos = substr($html, strpos($html, 'Sacaron los vendedores'), strpos($html, 'Salió de la fábrica') - strpos($html, 'Sacaron los vendedores'));
        [$vista, $resto] = explode('<details', $pedidos);
        $this->assertSame([8, 3], [substr_count($vista, '<li'), substr_count($resto, '<li')]);
    }

    /** La página como la lee la persona: sin etiquetas y con los espacios juntos. */
    private function texto(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html))));
    }

    /** Lo propio de la pantalla, como se lee: del título al final del contenido, sin el menú. */
    private function pagina(string $html): string
    {
        $inicio = strpos($html, '<h1');

        return $this->texto(substr($html, $inicio, strpos($html, '</main>') - $inicio));
    }

    /**
     * El caso de Melqui (30/11/2026): el lunes la pantalla decía «Pedidos de las salas · 1» y,
     * dentro de «En la fábrica», «Salió hoy · 6», porque 5 se habían sacado el sábado. Ahora cada
     * parte va aparte, en el orden en que pasa el día y con su número al lado, y lo que salió y
     * se había sacado otro día lo dice en chico.
     */
    public function test_cada_parte_va_aparte_en_el_orden_del_dia_y_lo_de_otro_dia_lo_dice(): void
    {
        $this->travelTo('2026-11-28 10:00:00');
        $sabado = array_map(fn (int $i) => $this->pedido($i % 2 ? $this->norte : $this->sur), range(1, 5));
        $this->travelTo('2026-11-30 08:30:00');
        $lunes = $this->pedido($this->sur);
        $this->travelTo('2026-11-30 11:00:00');
        foreach ([...$sabado, $lunes] as $pedido) {
            $this->mandar($pedido, '12');
        }
        $this->travelTo('2026-11-30 15:00:00');

        $datos = app(PedidosYEntregas::class)->calcular('hoy');
        $this->assertSame([$lunes->id], $this->numeros($datos['pedidos']['lista']));
        $this->assertSame([...array_map(fn ($p) => $p->id, $sabado), $lunes->id], $this->numeros($datos['salio']));
        $this->assertSame([...array_fill(0, 5, 'del sábado'), null], array_column($datos['salio'], 'del'));

        $respuesta = $this->actingAs($this->usuario('jefatura'))->get(route('rutas.pedidos-entregas'))->assertOk()
            ->assertSeeInOrder(['Sacaron los vendedores', 'Salió de la fábrica', 'Sigue en la fábrica', 'Entregado', 'Vendido']);
        $texto = $this->pagina($respuesta->getContent());
        $this->assertStringContainsString('Sacaron los vendedores · 1 Sala de prueba Sur Vendedor de prueba Salió de la fábrica · 6 Sala de prueba Norte del sábado 11:00', $texto);
        $this->assertSame(5, substr_count($texto, 'del sábado'));
        $this->assertStringContainsString('Sala de prueba Sur 11:00 Sigue en la fábrica Nada en la fábrica.', $texto);
        $this->assertStringNotContainsString('N.º', $texto);
        // «Salió» ya no va adentro de la fábrica.
        $this->assertStringNotContainsString('Salió hoy', $texto);
    }

    public function test_un_periodo_sin_nada_lo_dice_en_una_linea(): void
    {
        $html = $this->actingAs($this->usuario('jefatura'))->get(route('rutas.pedidos-entregas', ['periodo' => 'anterior']))->assertOk()->getContent();
        $texto = $this->texto($html);

        // Lo que sacaron, lo que salió, lo entregado y lo vendido; la fábrica es la de ahora.
        $this->assertSame(4, substr_count($texto, 'Nada ayer.'));
        $this->assertStringContainsString('Sigue en la fábrica Nada en la fábrica.', $texto);
        $this->assertStringNotContainsString('· 0', $texto);
        $this->assertStringNotContainsString('<details', $html);
    }

    public function test_si_falla_la_cuenta_de_ventas_lo_dice_y_lo_demas_sale_igual(): void
    {
        Exceptions::fake();
        $this->mock(VentasRutas::class)->shouldReceive('delDia')->andThrow(new RuntimeException('Falla simulada de ventas'));
        $this->pedido($this->norte);

        $respuesta = $this->actingAs($this->usuario('jefatura'))->get(route('rutas.pedidos-entregas'))->assertOk()
            ->assertSee('No se pudo calcular lo vendido.');
        $this->assertStringContainsString('Sacaron los vendedores · 1', $this->texto($respuesta->getContent()));
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Falla simulada de ventas');
    }

    // ══════════════════════════════ solo mira

    public function test_no_tiene_formularios_y_sacar_pedido_es_un_enlace(): void
    {
        $this->semana();
        $pagina = function (User $usuario): string {
            $html = $this->actingAs($usuario)->get(route('rutas.pedidos-entregas', ['periodo' => '7dias']))->assertOk()->getContent();
            $inicio = strpos($html, '<h1');

            return substr($html, $inicio, strpos($html, '</main>') - $inicio);
        };
        $sacar = '<a href="'.route('rutas.sacar-pedido.index').'"';

        $jefatura = $pagina($this->usuario('jefatura'));
        $this->assertDoesNotMatchRegularExpression('/<form\b/i', $jefatura);
        $this->assertStringContainsString($sacar, $jefatura);
        $this->assertStringContainsString('Sacar un pedido', $jefatura);

        // Quien la mira sin poder sacar pedidos no ve el botón.
        $mira = $this->usuario('facturacion')->givePermissionTo('rutas.pedidos-entregas.ver');
        $this->assertStringNotContainsString($sacar, $pagina($mira));
    }

    // ══════════════════════════════ Jefatura saca pedidos

    public function test_jefatura_saca_un_pedido_de_punta_a_punta(): void
    {
        $jefatura = $this->usuario('jefatura', 'Jefa de prueba');
        $this->assertTrue($jefatura->can('rutas.pedidos.registrar'));
        $this->actingAs($jefatura);

        // Al entrar se le arma su ficha de Rutas, una vez.
        $this->get(route('rutas.sacar-pedido.index', ['q' => 'Sala de prueba']))->assertOk()
            ->assertDontSee('Tu usuario no es vendedor')->assertSee('id="buscar-sala"', false);
        $ficha = PersonalRuta::where('user_id', $jefatura->id)->sole();
        $this->assertSame([true, 'Jefa de prueba'], [$ficha->activo, $ficha->nombre]);

        $this->get(route('rutas.sacar-pedido.create', $this->norte))->assertOk();
        $this->post(route('rutas.sacar-pedido.store', $this->norte), ['cantidades' => [$this->galleta->id => '12']])
            ->assertSessionHasNoErrors()->assertRedirect(route('rutas.sacar-pedido.index'));

        $pedido = PedidoSala::sole();
        $this->assertSame([$ficha->id, $jefatura->id, EstadoPedidoSala::Registrado], [$pedido->sacado_por_id, $pedido->registrado_por, $pedido->estado]);

        // Y lo ve en su pantalla, con su nombre.
        $fila = app(PedidosYEntregas::class)->calcular('hoy')['pedidos']['lista'][0];
        $this->assertSame([$pedido->id, 'Jefa de prueba'], [$fila['numero'], $fila['vendedor']]);
        $this->get(route('rutas.pedidos-entregas'))->assertOk()->assertSee('Jefa de prueba');

        // Sigue sin marcar entregas ni el Inicio del vendedor.
        $this->get(route('rutas.mi-salida.index'))->assertForbidden();
        $this->assertSame(1, PersonalRuta::where('user_id', $jefatura->id)->count());

        // Al día siguiente no se le pregunta «¿Seguís en ese viaje?»: contestar es del Inicio
        // del vendedor, que ella no tiene. Saca el pedido igual.
        $this->travelTo('2026-11-27 09:00:00');
        $this->assertTrue(app(Viajes::class)->preguntarSiSigue($pedido->salida), 'a un vendedor se le preguntaría');
        $this->get(route('rutas.sacar-pedido.index'))->assertOk()
            ->assertDontSee(route('rutas.mi-salida.sigue-viaje', $pedido->salida_ruta_id))
            ->assertDontSee('sigue abierto');
        $this->post(route('rutas.sacar-pedido.store', $this->sur), ['cantidades' => [$this->galleta->id => '6']])
            ->assertSessionHasNoErrors()->assertRedirect(route('rutas.sacar-pedido.index'));
        $this->assertSame(2, PedidoSala::where('sacado_por_id', $ficha->id)->count());
    }
}

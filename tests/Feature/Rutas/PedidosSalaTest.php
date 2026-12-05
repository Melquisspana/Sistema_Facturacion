<?php

namespace Tests\Feature\Rutas;

use App\Enums\EstadoPedidoSala;
use App\Enums\EstadoSalidaRuta;
use App\Enums\PropositoSalida;
use App\Enums\RolSistema;
use App\Models\Cliente;
use App\Models\ClienteSucursal;
use App\Models\Dte;
use App\Models\Empresa;
use App\Models\Establecimiento;
use App\Models\PedidoSala;
use App\Models\PedidoSalaEnvio;
use App\Models\PersonalRuta;
use App\Models\Producto;
use App\Models\Ruta;
use App\Models\SalidaRuta;
use App\Models\UnidadMedida;
use App\Models\User;
use App\Services\Rutas\PedidosSala;
use App\Support\Dte\OrdenProductosOc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\SalidaDePrueba;
use Tests\TestCase;

/**
 * Sacar pedido en la sala desde el celular (docs/PLAN_TABLERO_RUTAS.md, PR 9 y 10): el
 * propósito de la salida, el «Sugerido» de cada sala (sin foto), corregir y anular el mismo
 * día, la lista y el detalle de la oficina y la OC que se agrega después desde ahí. Desde el
 * 10/11/2026 el pedido no va en una salida armada: se suma solo al viaje del vendedor
 * (SacarPedidoSinSalidaTest y ViajeAutomaticoTest). Todos los datos son inventados.
 */
class PedidosSalaTest extends TestCase
{
    use RefreshDatabase;

    private User $vendedor;

    private User $companero;

    private User $oficina;

    private PersonalRuta $persona;

    private PersonalRuta $otraPersona;

    private Ruta $ruta;

    private ClienteSucursal $sala;

    private ClienteSucursal $salaOc;

    private Producto $galleta;

    private Producto $pan;

    private SalidaRuta $salida;

    protected function setUp(): void
    {
        parent::setUp();
        config(['rutas.entregas_desde' => '2026-09-28', 'rutas.ambiente_ccf' => null, 'dte.ambiente' => '01']);
        $this->travelTo('2026-11-05 09:00:00');

        $this->vendedor = User::factory()->create(['activo' => true])->assignRole('vendedor');
        $this->companero = User::factory()->create(['activo' => true])->assignRole('vendedor');
        $this->oficina = User::factory()->create(['activo' => true])->assignRole('facturacion');
        $this->persona = PersonalRuta::create(['nombre' => 'Carlos Inventado', 'user_id' => $this->vendedor->id]);
        $this->otraPersona = PersonalRuta::create(['nombre' => 'Ana Ficticia', 'user_id' => $this->companero->id]);

        $this->ruta = Ruta::create(['nombre' => 'Santa Ana']);
        $this->sala = Cliente::factory()->create(['nombre' => 'Tienda Inventada'])
            ->sucursales()->create(['nombre' => 'Tienda Centro', 'codigo' => '9001', 'ruta_id' => $this->ruta->id]);
        $this->salaOc = Cliente::factory()->create(['nombre' => 'Súper Ficticio', 'requiere_orden_compra' => true])
            ->sucursales()->create(['nombre' => 'Súper Ficticio Norte', 'codigo' => '0236', 'ruta_id' => $this->ruta->id]);

        UnidadMedida::create(['codigo' => '59', 'nombre' => 'Unidad', 'abreviatura' => 'u', 'activo' => true]);
        $this->galleta = Producto::factory()->create(['nombre' => 'Galleta de prueba', 'codigo' => 'G01']);
        $this->pan = Producto::factory()->create(['nombre' => 'Pan de prueba', 'codigo' => 'P01']);

        $this->salida = $this->salidaCon(PropositoSalida::Ambos);
        $this->actingAs($this->vendedor);
    }

    private function salidaCon(PropositoSalida $proposito, EstadoSalidaRuta $estado = EstadoSalidaRuta::EnCurso): SalidaRuta
    {
        $salida = SalidaRuta::create(['ruta_id' => $this->ruta->id, 'fecha_inicio' => '2026-11-05', 'estado' => $estado, 'proposito' => $proposito]);
        SalidaDePrueba::participantes($salida, [$this->persona->id, $this->otraPersona->id], null);

        return $salida;
    }

    /** @param  array<string, mixed>  $extra */
    private function sacar(array $extra = [], ?ClienteSucursal $sala = null): TestResponse
    {
        return $this->post(route('rutas.sacar-pedido.store', $sala ?? $this->sala), $extra + [
            'cantidades' => [$this->galleta->id => '12', $this->pan->id => ''],
        ]);
    }

    /** El viaje al que se sumaron los pedidos (se abre solo con el primero). */
    private function viaje(): SalidaRuta
    {
        return PedidoSala::orderBy('id')->firstOrFail()->salida;
    }

    private function ccf(ClienteSucursal $sala): Dte
    {
        $empresa = Empresa::create(['razon_social' => 'Empresa Inventada', 'ambiente' => '01', 'activo' => true]);
        $establecimiento = Establecimiento::create(['empresa_id' => $empresa->id, 'codigo' => 'M001', 'nombre' => 'Casa Matriz', 'activo' => true]);

        return Dte::create([
            'establecimiento_id' => $establecimiento->id, 'tipo_dte' => '03', 'estado' => 'aceptado', 'ambiente' => '01',
            'sello_recepcion' => '2026'.strtoupper(Str::random(36)), 'fecha_procesamiento_mh' => now(),
            'cliente_id' => $sala->cliente_id, 'cliente_sucursal_id' => $sala->id,
            'numero_control' => 'DTE-03-M001P002-000000000000001', 'fecha_emision' => '2026-11-04', 'hora_emision' => '10:00:00',
            'total_pagar' => 100.00,
        ]);
    }

    // ══════════════════════════════ permisos y propósito

    public function test_permisos_por_rol(): void
    {
        $this->assertSame(['rutas.entregas.registrar', 'rutas.pedidos.registrar', 'rutas.pedidos.ver'], RolSistema::Vendedor->permisos());
        $this->assertContains('rutas.pedidos.registrar', RolSistema::JefeVendedores->permisos());
        $this->assertContains('rutas.pedidos.ver', RolSistema::JefeVendedores->permisos());
        foreach ([RolSistema::Jefatura, RolSistema::Facturacion] as $rol) {
            $this->assertContains('rutas.pedidos.ver', $rol->permisos());
        }
        // Jefatura saca pedidos desde el 26/11/2026 (Melqui); Facturación, no.
        $this->assertContains('rutas.pedidos.registrar', RolSistema::Jefatura->permisos());
        $this->assertNotContains('rutas.pedidos.registrar', RolSistema::Facturacion->permisos());
        foreach ([RolSistema::Contabilidad, RolSistema::Produccion] as $rol) {
            $this->assertNotContains('rutas.pedidos.ver', $rol->permisos());
            $this->assertNotContains('rutas.pedidos.registrar', $rol->permisos());
        }
        $this->assertContains('rutas.pedidos.ver', RolSistema::Administrador->permisos());
        $this->assertContains('rutas.pedidos.registrar', RolSistema::Administrador->permisos());
    }

    public function test_las_salidas_que_ya_existen_quedan_para_entregar_sin_cambios(): void
    {
        $id = DB::table('salidas_ruta')->insertGetId(['ruta_id' => $this->ruta->id, 'fecha_inicio' => '2026-11-05', 'estado' => 'en_curso', 'created_at' => now(), 'updated_at' => now()]);
        $vieja = SalidaRuta::findOrFail($id);
        $this->assertSame(PropositoSalida::Entregar, $vieja->proposito);
        $this->assertSame(PropositoSalida::Entregar, SalidaRuta::create(['ruta_id' => $this->ruta->id, 'fecha_inicio' => '2026-11-05', 'estado' => EstadoSalidaRuta::EnCurso])->proposito);

        SalidaDePrueba::participantes($vieja, [$this->persona->id], null);
        // El pedido ya no va a una salida armada: se suma al viaje del vendedor.
        $this->sacar()->assertSessionHasNoErrors();
        $this->assertSame(0, $vieja->pedidos()->count());
        $this->assertSame(0, $this->salida->pedidos()->count());
        $this->assertTrue($this->viaje()->esViaje());
    }

    // ══════════════════════════════ sacar pedido

    public function test_mi_salida_muestra_sacar_pedido_y_el_formulario_del_sugerido(): void
    {
        $this->get(route('rutas.mi-salida.index'))->assertOk()
            ->assertDontSee('Para entregar y sacar pedido')
            // Sacar pedido ya no lista las salas de la ruta: lleva al buscador de cualquier sala.
            ->assertSee('href="'.route('rutas.sacar-pedido.index').'"', false);

        Producto::factory()->create(['nombre' => 'Producto apagado', 'activo' => false]);
        $this->get(route('rutas.sacar-pedido.create', $this->sala))->assertOk()
            ->assertSee('Pedido de '.$this->sala->nombre)->assertDontSee('Sugerido')->assertDontSee('type="file"', false)->assertDontSee('multipart/form-data', false)
            ->assertSee('Galleta de prueba')->assertDontSee('Producto apagado')
            // Esta sala no usa OC.
            ->assertDontSee('Número de orden de compra');
        $this->get(route('rutas.sacar-pedido.create', $this->salaOc))->assertOk()
            ->assertSee('Número de orden de compra')
            ->assertSeeText('Si ya la tenés, son de 13 a 15 números.')
            ->assertDontSeeText('14 dígitos');
    }

    /**
     * Los productos salen en el orden de Facturación (12/11/2026, pedido del dueño): el de la
     * orden de compra ({@see OrdenProductosOc}, con la posición guardada en el producto, por
     * código de barras o por nombre), que usan el editor del CCF y el CCF emitido; lo que no
     * está en ella, al final por nombre.
     */
    public function test_los_productos_salen_en_el_orden_de_facturacion(): void
    {
        Producto::factory()->create(['nombre' => 'Turrón de prueba', 'codigo' => 'T01', 'codigo_barra' => '2000000002019', 'posicion_oc' => 1]);
        // Calza por NOMBRE: no tiene código de barras. Manda su número (2), no el menor de un
        // archivado que se llama igual.
        Producto::factory()->create(['nombre' => 'Cocada de prueba', 'codigo' => 'C00', 'codigo_barra' => '2000000002095', 'posicion_oc' => 1])->delete();
        Producto::factory()->create(['nombre' => 'COCADA DE PRUEBA', 'codigo' => 'C01', 'codigo_barra' => null, 'posicion_oc' => 2]);
        Producto::factory()->create(['nombre' => 'Alfajor de prueba', 'codigo' => 'A01', 'codigo_barra' => null]);

        $this->get(route('rutas.sacar-pedido.create', $this->sala))->assertOk()
            ->assertSeeInOrder(['Turrón de prueba', 'COCADA DE PRUEBA', 'Alfajor de prueba', 'Galleta de prueba', 'Pan de prueba']);
    }

    public function test_guarda_el_pedido_con_auditoria(): void
    {
        $this->sacar(['notas' => ' Pidió para el viernes '])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('rutas.sacar-pedido.index'))
            ->assertSessionHas('status', 'Pedido de «Tienda Centro» guardado. Se abrió tu viaje: Jueves · Santa Ana.');

        $pedido = PedidoSala::sole();
        $this->assertSame(EstadoPedidoSala::Registrado, $pedido->estado);
        $this->assertSame($this->persona->id, $pedido->sacado_por_id);
        $this->assertSame($this->vendedor->id, $pedido->registrado_por);
        $this->assertSame($this->ruta->id, $pedido->ruta_id);
        $this->assertSame('2026-11-05', $pedido->fecha->toDateString());
        $this->assertSame('Pidió para el viernes', $pedido->notas);
        $this->assertSame([[$this->galleta->id, '12.0000']], $pedido->lineas->map(fn ($l) => [$l->producto_id, $l->cantidad])->all());

        $actividad = Activity::where('log_name', 'pedido_sala')->sole();
        $this->assertSame('sacó el pedido de la sala', $actividad->description);
        $this->assertSame($this->galleta->id, $actividad->properties['lineas'][0]['producto_id']);

        // El viaje no tiene hoja: lo sacado hoy se ve, se corrige y se anula en «Sacar pedido».
        $this->get(route('rutas.sacar-pedido.index'))->assertOk()->assertSee('Tus pedidos de hoy')->assertSee('Galleta de prueba')
            ->assertSee('Anular');

        // Una sola vez por sala: el segundo intento no crea otro.
        $this->sacar()->assertSessionHasErrors('lineas');
        $this->get(route('rutas.sacar-pedido.create', $this->sala))
            ->assertRedirect(route('rutas.sacar-pedido.edit', $pedido));
        $this->assertSame(1, PedidoSala::count());
    }

    public function test_validaciones_del_servidor(): void
    {
        $inactivo = Producto::factory()->create(['activo' => false]);
        $casos = [
            [['cantidades' => [$this->galleta->id => '', $this->pan->id => '']], 'lineas'],
            [['cantidades' => []], 'lineas'],
            [['cantidades' => [$this->galleta->id => '0']], 'lineas.0.cantidad'],
            [['cantidades' => [$this->galleta->id => '-3']], 'lineas.0.cantidad'],
            [['cantidades' => [$this->galleta->id => 'doce']], 'lineas.0.cantidad'],
            [['cantidades' => [$this->galleta->id => '100000']], 'lineas.0.cantidad'],
            [['cantidades' => [$inactivo->id => '2']], 'lineas.0.producto_id'],
            [['cantidades' => [999999 => '2']], 'lineas.0.producto_id'],
            [['notas' => str_repeat('a', 501)], 'notas'],
        ];
        foreach ($casos as [$datos, $campo]) {
            $this->sacar($datos)->assertSessionHasErrors($campo);
        }
        $this->sacar(['cantidades' => [$this->galleta->id => '0']])
            ->assertSessionHasErrors(['lineas.0.cantidad' => 'Cada cantidad tiene que ser mayor que cero.']);
        $this->sacar(['cantidades' => []])->assertSessionHasErrors(['lineas' => 'Anotá al menos un producto con su cantidad.']);
        $this->assertSame(0, PedidoSala::count());

        // Con decimales: se guarda.
        $this->sacar(['cantidades' => [$this->pan->id => '2.5']])->assertSessionHasNoErrors();
        $this->assertSame('2.5000', PedidoSala::sole()->lineas->sole()->cantidad);
    }

    /** Antes la sala tenía que ser de la ruta de la salida; desde el 10/11/2026 sirve cualquiera activa. */
    public function test_cualquier_sala_activa_sirve(): void
    {
        $inactiva = Cliente::factory()->create()->sucursales()->create(['nombre' => 'Sala cerrada', 'ruta_id' => $this->ruta->id, 'activo' => false]);
        // Desactivada: un aviso claro y vuelta a «Sacar pedido», no un 404 seco (28/11/2026).
        $this->get(route('rutas.sacar-pedido.create', $inactiva))
            ->assertRedirect(route('rutas.sacar-pedido.index'))->assertSessionHas('error', PedidosSala::SALA_DESACTIVADA);
        $this->followRedirects($this->get(route('rutas.sacar-pedido.create', $inactiva)))->assertOk()
            ->assertSee('Esta sala está desactivada')->assertDontSee('Sala cerrada');
        $this->sacar([], $inactiva)->assertSessionHasErrors(['lineas' => PedidosSala::SALA_DESACTIVADA]);
        $this->assertSame(0, PedidoSala::count());

        $ajena = Cliente::factory()->create()->sucursales()->create(['nombre' => 'Sala de otra ruta', 'ruta_id' => Ruta::create(['nombre' => 'Otra'])->id]);
        $this->get(route('rutas.sacar-pedido.create', $ajena))->assertOk();
        $this->sacar([], $ajena)->assertSessionHasNoErrors();
        $this->assertSame($ajena->id, PedidoSala::sole()->cliente_sucursal_id);
    }

    /** Antes solo quien iba en la salida en curso; ahora cualquier vendedor con su ficha y el permiso. */
    public function test_saca_cualquier_vendedor_con_ficha_y_permiso(): void
    {
        $ajeno = User::factory()->create(['activo' => true])->assignRole('vendedor');
        $fichaAjena = PersonalRuta::create(['nombre' => 'Vendedor Ajeno', 'user_id' => $ajeno->id]);
        $this->actingAs($ajeno);
        $this->get(route('rutas.sacar-pedido.create', $this->sala))->assertOk();
        $this->sacar()->assertSessionHasNoErrors();
        $this->assertSame($fichaAjena->id, PedidoSala::sole()->sacado_por_id);

        // La oficina no saca pedidos: no tiene el permiso de registrar.
        $this->actingAs($this->oficina);
        $this->sacar([], $this->salaOc)->assertForbidden();
        $this->assertSame(1, PedidoSala::count());

        auth()->logout();
        $this->sacar()->assertRedirect(route('login'));
    }

    // ══════════════════════════════ corregir y anular

    public function test_corrige_el_mismo_dia(): void
    {
        $this->sacar()->assertSessionHasNoErrors();
        $pedido = PedidoSala::sole();
        $this->get(route('rutas.sacar-pedido.edit', $pedido))->assertOk()
            ->assertSee('Guardar cambios')->assertSee('value="12"', false);

        $this->put(route('rutas.sacar-pedido.update', $pedido), [
            'cantidades' => [$this->pan->id => '4'], 'notas' => 'Cambió de idea',
        ])->assertSessionHasNoErrors()->assertSessionHas('status', 'Pedido de «Tienda Centro» corregido.');
        $pedido->refresh();
        $this->assertSame([$this->pan->id], $pedido->lineas->pluck('producto_id')->all());
        $this->assertSame('Cambió de idea', $pedido->notas);
        $this->put(route('rutas.sacar-pedido.update', $pedido), ['cantidades' => [$this->pan->id => '6']])->assertSessionHasNoErrors();
        $this->assertNull($pedido->refresh()->notas);
        $this->assertSame(2, Activity::where('description', 'corrigió el pedido de la sala')->count());

        // El compañero no lo corrige ni lo anula.
        $this->actingAs($this->companero);
        $this->get(route('rutas.sacar-pedido.edit', $pedido))->assertForbidden();
        $this->put(route('rutas.sacar-pedido.update', $pedido), ['cantidades' => [$this->pan->id => '1']])->assertForbidden();
        $this->patch(route('rutas.sacar-pedido.anular', $pedido))->assertForbidden();
        $this->get(route('rutas.sacar-pedido.create', $this->sala))->assertRedirect()->assertSessionHas('error');

        // Al día siguiente todavía lo corrige; después de sacar el de la sala siguiente, ya no
        // (Melqui, 10/11/2026): desde ahí lo corrige la oficina.
        $this->actingAs($this->vendedor);
        $this->travelTo('2026-11-06 09:00:00');
        $this->put(route('rutas.sacar-pedido.update', $pedido), ['cantidades' => [$this->pan->id => '5']])->assertRedirect()->assertSessionHasNoErrors();
        $this->sacar([], $this->salaOc)->assertSessionHasNoErrors();
        $this->put(route('rutas.sacar-pedido.update', $pedido), ['cantidades' => [$this->pan->id => '1']])->assertForbidden();
        $this->patch(route('rutas.sacar-pedido.anular', $pedido))->assertForbidden();
        $this->assertSame('5.0000', $pedido->refresh()->lineas->sole()->cantidad);
    }

    public function test_anular_lo_conserva_y_deja_sacar_de_nuevo(): void
    {
        $this->sacar()->assertSessionHasNoErrors();
        $pedido = PedidoSala::sole();
        $this->patch(route('rutas.sacar-pedido.anular', $pedido))->assertRedirect()
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'anulado'));
        $this->assertSame(EstadoPedidoSala::Anulado, $pedido->refresh()->estado);
        $this->assertSame(1, $pedido->lineas()->count());
        $this->assertTrue(Activity::where('description', 'anuló el pedido de la sala')->exists());

        // Anulado ya no se corrige ni se vuelve a anular, pero la sala se puede sacar de nuevo.
        $this->put(route('rutas.sacar-pedido.update', $pedido), ['cantidades' => [$this->pan->id => '1']])->assertForbidden();
        $this->patch(route('rutas.sacar-pedido.anular', $pedido))->assertForbidden();
        $this->sacar()->assertSessionHasNoErrors();
        $this->assertSame(2, PedidoSala::count());
        $this->assertSame($this->viaje()->id, PedidoSala::latest('id')->first()->salida_ruta_id, 'Vuelve al mismo viaje.');
    }

    // ══════════════════════════════ OC

    public function test_la_oc_es_opcional_y_su_forma_solo_avisa(): void
    {
        $this->sacar([], $this->salaOc)->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn ($m) => str_starts_with($m, 'Pedido de «Súper Ficticio Norte» guardado.'));
        $this->assertNull(PedidoSala::sole()->numero_orden_compra);
        $this->assertSame([], PedidoSala::sole()->avisosOrdenCompra());
        PedidoSala::query()->delete();

        $this->sacar(['numero_orden_compra' => ' 261102360073 '], $this->salaOc)->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'tiene 12 dígitos y deben ser de 13 a 15'));
        $pedido = PedidoSala::sole();
        $this->assertSame('261102360073', $pedido->numero_orden_compra);
        $this->get(route('rutas.sacar-pedido.index'))->assertSee('tiene 12 dígitos y deben ser de 13 a 15');

        $this->put(route('rutas.sacar-pedido.update', $pedido), [
            'cantidades' => [$this->galleta->id => '12'], 'numero_orden_compra' => '26080236007318',
        ])->assertSessionHas('status', fn ($m) => str_contains($m, 'es de 08/2026 y el pedido es del 05/11/2026'));

        $this->put(route('rutas.sacar-pedido.update', $pedido), [
            'cantidades' => [$this->galleta->id => '12'], 'numero_orden_compra' => '26110236007318',
        ])->assertSessionHas('status', 'Pedido de «Súper Ficticio Norte» corregido.');
        $this->assertSame([], $pedido->refresh()->avisosOrdenCompra());
    }

    public function test_la_oficina_agrega_la_oc_despues_con_aviso_y_auditoria(): void
    {
        $this->sacar([], $this->salaOc)->assertSessionHasNoErrors();
        $pedido = PedidoSala::sole();

        $this->actingAs($this->oficina);
        $this->get(route('rutas.pedidos.show', $pedido))->assertOk()->assertSee('Todavía sin OC')->assertSee('Agregar la OC')
            ->assertSeeText('De 13 a 15 números, del portal EDI.')->assertDontSeeText('14 dígitos');
        $this->patch(route('rutas.pedidos.orden-compra', $pedido), ['numero_orden_compra' => '261102360073'])
            ->assertRedirect(route('rutas.pedidos.show', $pedido))
            ->assertSessionHas('status', fn ($m) => str_starts_with($m, 'Orden de compra guardada.') && str_contains($m, '12 dígitos'));
        $this->patch(route('rutas.pedidos.orden-compra', $pedido), ['numero_orden_compra' => '26110236007318'])
            ->assertSessionHas('status', 'Orden de compra guardada.');
        $this->assertSame('26110236007318', $pedido->refresh()->numero_orden_compra);
        $this->patch(route('rutas.pedidos.orden-compra', $pedido), ['numero_orden_compra' => str_repeat('1', 31)])->assertSessionHasErrors('numero_orden_compra');

        $cambios = Activity::where('description', 'cambió la orden de compra del pedido')->orderBy('id')->get();
        $this->assertCount(2, $cambios);
        $this->assertNull($cambios[0]->properties['anterior']);
        $this->assertSame('26110236007318', $cambios[1]->properties['nueva']);
        $this->assertSame($this->oficina->id, $cambios[1]->causer_id);

        // El jefe de vendedores y el vendedor no la cambian (no son la oficina).
        $jefe = User::factory()->create(['activo' => true])->assignRole('jefe_vendedores');
        $this->actingAs($jefe)->get(route('rutas.pedidos.show', $pedido))->assertOk()->assertDontSee('Corregir la OC');
        $this->patch(route('rutas.pedidos.orden-compra', $pedido), ['numero_orden_compra' => '1'])->assertForbidden();
        $this->actingAs($this->vendedor)->patch(route('rutas.pedidos.orden-compra', $pedido), ['numero_orden_compra' => '1'])->assertForbidden();

        // Anulado: ya no se toca.
        $pedido->update(['estado' => EstadoPedidoSala::Anulado]);
        $this->actingAs($this->oficina)->patch(route('rutas.pedidos.orden-compra', $pedido), ['numero_orden_compra' => '26110236007319'])->assertForbidden();
        $this->assertSame('26110236007318', $pedido->refresh()->numero_orden_compra);
    }

    // ══════════════════════════════ oficina

    public function test_la_oficina_filtra_el_historial_por_estado(): void
    {
        $ids = [];
        foreach (EstadoPedidoSala::cases() as $estado) {
            $ids[$estado->value] = PedidoSala::create([
                'cliente_sucursal_id' => $this->sala->id,
                'ruta_id' => $this->ruta->id,
                'salida_ruta_id' => $this->salida->id,
                'sacado_por_id' => $this->persona->id,
                'registrado_por' => $this->vendedor->id,
                'fecha' => '2026-11-05',
                'estado' => $estado,
            ])->id;
        }

        $this->actingAs($this->oficina);
        foreach ([
            '' => array_values(array_diff_key($ids, ['anulado' => true])),
            'anulado' => [$ids['anulado']],
            'todos' => array_values($ids),
            'parcial' => [$ids['parcial']],
            'registrado' => [$ids['registrado']],
            'enviado' => [$ids['enviado']],
            'no_se_trae' => [$ids['no_se_trae']],
        ] as $estado => $esperados) {
            $respuesta = $this->get(route('rutas.pedidos.index', $estado === '' ? [] : ['estado' => $estado]))
                ->assertOk()
                ->assertViewHas('pedidos', function ($pedidos) use ($esperados) {
                    $this->assertEqualsCanonicalizing($esperados, $pedidos->pluck('id')->all());
                    $this->assertSame(25, $pedidos->perPage());

                    return true;
                })
                ->assertViewHas('filtrado', $estado !== '');
            if ($estado === '') {
                $respuesta->assertDontSee('>Limpiar</a>', false);
            } else {
                $respuesta->assertSee('>Limpiar</a>', false);
            }
        }

        $this->get(route('rutas.pedidos.index', ['estado' => '']))
            ->assertOk()->assertViewHas('filtrado', false)->assertDontSee('>Limpiar</a>', false);
        $this->getJson(route('rutas.pedidos.index', ['estado' => 'inventado']))
            ->assertUnprocessable()->assertJsonValidationErrors('estado');

        $filtros = [
            'estado' => 'parcial', 'desde' => '2026-11-05', 'hasta' => '2026-11-05',
            'ruta_id' => $this->ruta->id, 'sala' => $this->sala->codigo, 'salida' => $this->salida->id,
            'mandado_el' => '2026-11-05',
        ];
        PedidoSala::findOrFail($ids['parcial'])->envios()->create([
            'numero' => 1, 'clave' => (string) Str::uuid(), 'fecha' => '2026-11-05',
            'registrado_por' => $this->oficina->id,
        ]);
        $this->get(route('rutas.pedidos.index', $filtros))->assertOk()
            ->assertViewHas('pedidos', fn ($pedidos) => $pedidos->pluck('id')->all() === [$ids['parcial']]);
        $this->get(route('rutas.pedidos.index', array_replace($filtros, ['mandado_el' => '2026-11-06'])))
            ->assertOk()->assertViewHas('pedidos', fn ($pedidos) => $pedidos->isEmpty());
    }

    public function test_la_oficina_ve_la_lista_con_filtros_y_el_detalle(): void
    {
        $this->sacar()->assertSessionHasNoErrors();
        $this->sacar([], $this->salaOc)->assertSessionHasNoErrors();
        $primero = PedidoSala::orderBy('id')->firstOrFail();
        $otraRuta = Ruta::create(['nombre' => 'San Miguel']);

        $this->actingAs($this->oficina);
        $this->get(route('rutas.pedidos.index'))->assertOk()
            ->assertSee('Tienda Centro')->assertSee('Súper Ficticio Norte')->assertDontSee('Falta la foto');
        $this->get(route('rutas.pedidos.index', ['sala' => 'Norte']))->assertOk()->assertSee('Súper Ficticio Norte')->assertDontSee('Tienda Centro');
        $this->get(route('rutas.pedidos.index', ['ruta_id' => $otraRuta->id]))->assertOk()->assertSee('Nada coincide con estos filtros.');
        $this->get(route('rutas.pedidos.index', ['desde' => '2026-11-06']))->assertOk()->assertSee('Nada coincide con estos filtros.');
        $this->get(route('rutas.pedidos.index', ['desde' => '2026-11-05', 'hasta' => '2026-11-05']))->assertOk()->assertSee('Tienda Centro');
        $this->get(route('rutas.pedidos.index', ['salida' => $this->viaje()->id]))->assertOk()->assertSee('Tienda Centro');
        $this->get(route('rutas.pedidos.index', ['desde' => 'ayer']))->assertSessionHasErrors('desde');

        $this->get(route('rutas.pedidos.show', $primero))->assertOk()
            ->assertSee('Pedido de Tienda Centro')->assertSee('Galleta de prueba')->assertSee('Carlos Inventado')->assertDontSee('Falta la foto');
        $this->get(route('rutas.salidas.show', $this->viaje()))->assertOk()->assertSee('2 pedidos sacados');

        // El jefe de vendedores también mira; el vendedor, contabilidad y producción no.
        $this->actingAs(User::factory()->create(['activo' => true])->assignRole('jefe_vendedores'))
            ->get(route('rutas.pedidos.index'))->assertOk();
        foreach (['vendedor', 'contabilidad', 'produccion'] as $rol) {
            $this->actingAs(User::factory()->create(['activo' => true])->assignRole($rol));
            $this->get(route('rutas.pedidos.index'))->assertForbidden();
            $this->get(route('rutas.pedidos.show', $primero))->assertForbidden();
        }
    }

    // ══════════════════════════════ vendedor contra fábrica

    /** Un envío de la fábrica, directo en la base (la pantalla tiene sus propias pruebas). */
    private function envioDeFabrica(PedidoSala $pedido, string $cantidad = '12'): PedidoSalaEnvio
    {
        $envio = $pedido->envios()->create(['numero' => $pedido->envios()->count() + 1, 'clave' => (string) Str::uuid(), 'fecha' => '2026-11-05', 'registrado_por' => $this->oficina->id]);
        $envio->lineas()->create(['pedido_sala_linea_id' => $pedido->lineas()->first()->id, 'cantidad' => $cantidad]);

        return $envio;
    }

    public function test_cuando_la_fabrica_empezo_el_vendedor_ya_no_corrige_ni_anula(): void
    {
        $this->sacar()->assertSessionHasNoErrors();
        $pedido = PedidoSala::sole();
        $envio = $this->envioDeFabrica($pedido);
        $pedido->update(['estado' => EstadoPedidoSala::Enviado]);
        $lineas = $pedido->lineas()->pluck('id')->all();
        // Un solo aviso por motivo en todas sus pantallas (30/11/2026).
        $error = 'Ya está en despacho: si cambió algo, avisá a la oficina.';

        $this->put(route('rutas.sacar-pedido.update', $pedido), ['cantidades' => [$this->pan->id => '4']])
            ->assertSessionHasErrors(['lineas' => $error]);
        $this->patch(route('rutas.sacar-pedido.anular', $pedido))->assertSessionHasErrors(['lineas' => $error]);
        $this->assertSame($lineas, $pedido->lineas()->pluck('id')->all());
        $this->assertSame(EstadoPedidoSala::Enviado, $pedido->refresh()->estado);

        // Con la pantalla vieja o desde la sala: el aviso, no un 403.
        $aviso = $error;
        $this->get(route('rutas.sacar-pedido.edit', $pedido))->assertRedirect()->assertSessionHas('error', $aviso);
        $this->get(route('rutas.sacar-pedido.create', $this->sala))->assertRedirect()->assertSessionHas('error', $aviso);
        // Otro vendedor no lo corrige: 403.
        $ajeno = User::factory()->create(['activo' => true])->assignRole('vendedor');
        PersonalRuta::create(['nombre' => 'Vendedor Ajeno', 'user_id' => $ajeno->id]);
        $this->actingAs($ajeno)->get(route('rutas.sacar-pedido.edit', $pedido))
            ->assertForbidden();
        $this->actingAs($this->vendedor);
        // Sigue en sus pedidos de hoy, sin «Corregir», y no se saca otro en la misma sala.
        $this->get(route('rutas.sacar-pedido.index'))->assertOk()->assertSee('Tienda Centro')->assertDontSee('Corregir');
        $this->sacar()->assertSessionHasErrors('lineas');
        $this->assertSame(1, PedidoSala::count());

        // También con el envío anulado (cuenta igual) y con «No se trae» o el armado empezado.
        $envio->update(['anulado_en' => now(), 'anulado_por' => $this->oficina->id]);
        $pedido->update(['estado' => EstadoPedidoSala::Registrado]);
        $this->put(route('rutas.sacar-pedido.update', $pedido), ['cantidades' => [$this->pan->id => '4']])->assertSessionHasErrors(['lineas' => $error]);

        $this->sacar([], $this->salaOc)->assertSessionHasNoErrors();
        $otro = PedidoSala::where('cliente_sucursal_id', $this->salaOc->id)->sole();
        $otro->update(['estado' => EstadoPedidoSala::NoSeTrae]);
        // Cada motivo con su aviso, el mismo de «Tus pedidos de hoy» (30/11/2026).
        $this->patch(route('rutas.sacar-pedido.anular', $otro))->assertSessionHasErrors(['lineas' => PedidosSala::NO_SE_TRAE]);
        $otro->update(['estado' => EstadoPedidoSala::Registrado, 'armando_desde' => now(), 'armando_por' => $this->oficina->id]);
        $this->put(route('rutas.sacar-pedido.update', $otro), ['cantidades' => [$this->pan->id => '4']])->assertSessionHasErrors(['lineas' => $error]);
        $this->assertSame(EstadoPedidoSala::Registrado, $otro->refresh()->estado);
        // Listo para salir (24/11/2026), aunque no hayan tocado lo marcado: el aviso de «Terminados».
        $otro->update(['estado' => EstadoPedidoSala::Listo, 'armando_desde' => null, 'armando_por' => null]);
        $this->patch(route('rutas.sacar-pedido.anular', $otro))->assertSessionHasErrors(['lineas' => PedidosSala::TERMINADO]);
        $this->assertSame(EstadoPedidoSala::Listo, $otro->refresh()->estado);
    }

    public function test_un_pedido_que_la_fabrica_marco_sigue_contando_como_sacado(): void
    {
        $this->sacar()->assertSessionHasNoErrors();
        $this->sacar([], $this->salaOc)->assertSessionHasNoErrors();
        PedidoSala::where('cliente_sucursal_id', $this->sala->id)->update(['estado' => EstadoPedidoSala::Parcial->value]);
        PedidoSala::where('cliente_sucursal_id', $this->salaOc->id)->update(['estado' => EstadoPedidoSala::NoSeTrae->value]);

        $this->sacar()->assertSessionHasErrors('lineas');
        $this->actingAs($this->oficina)->get(route('rutas.salidas.show', $this->viaje()))->assertOk()->assertSee('2 pedidos sacados');

        // «Sacar pedido» con varios pedidos no hace una consulta por pedido para «Corregir».
        $this->actingAs($this->vendedor);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('rutas.sacar-pedido.index'))->assertOk()->assertSee('Tus pedidos de hoy');
        DB::disableQueryLog();
        // Solo las que buscan envíos de un pedido; el ritmo de las salas también nombra la tabla
        // (deja afuera los CCF que salieron de un pedido) y es una sola consulta para todas.
        $this->assertSame(1, collect(DB::getQueryLog())->filter(fn ($q) => preg_match('/[`"]pedido_sala_envios[`"]\.[`"]pedido_sala_id[`"]/', $q['query']))->count());
    }

    public function test_la_oc_se_agrega_en_un_pedido_mandado_pero_no_en_uno_anulado(): void
    {
        $this->sacar()->assertSessionHasNoErrors();
        $pedido = PedidoSala::sole();
        $this->actingAs($this->oficina);
        foreach ([EstadoPedidoSala::Parcial, EstadoPedidoSala::Enviado, EstadoPedidoSala::NoSeTrae] as $estado) {
            $pedido->update(['estado' => $estado]);
            $this->patch(route('rutas.pedidos.orden-compra', $pedido), ['numero_orden_compra' => '26110236007318'])->assertSessionHasNoErrors()
                ->assertSessionHas('status', 'Orden de compra guardada.');
        }
        $pedido->update(['estado' => EstadoPedidoSala::Anulado]);
        $this->patch(route('rutas.pedidos.orden-compra', $pedido), ['numero_orden_compra' => '1'])->assertForbidden();
    }

    public function test_la_oficina_filtra_por_lo_que_se_mando_un_dia_y_ve_los_envios(): void
    {
        $this->sacar()->assertSessionHasNoErrors();
        $this->sacar([], $this->salaOc)->assertSessionHasNoErrors();
        $pedido = PedidoSala::where('cliente_sucursal_id', $this->sala->id)->sole();
        $otro = PedidoSala::where('cliente_sucursal_id', $this->salaOc->id)->sole();
        $this->envioDeFabrica($pedido, '8');
        $this->envioDeFabrica($otro)->update(['anulado_en' => now(), 'anulado_por' => $this->oficina->id]);
        $pedido->lineas()->first()->update(['motivo_no_enviado' => 'No alcanzó']);
        $pedido->update(['estado' => EstadoPedidoSala::Enviado]);

        $this->actingAs($this->oficina);
        $this->get(route('rutas.pedidos.index'))->assertOk(); // se lleva el aviso de «guardado» del vendedor
        $this->get(route('rutas.pedidos.index', ['mandado_el' => '2026-11-05']))->assertOk()
            ->assertSee('Tienda Centro')->assertDontSee('Súper Ficticio Norte')->assertSee('Mandado el');
        $this->get(route('rutas.pedidos.index', ['mandado_el' => '2026-11-06']))->assertSee('Nada coincide con estos filtros.');
        $this->get(route('rutas.pedidos.index', ['mandado_el' => 'hoy']))->assertSessionHasErrors('mandado_el');

        $this->get(route('rutas.pedidos.show', $pedido))->assertOk()
            ->assertSeeInOrder(['Pidió', 'Mandado', 'Falta', 'Motivo', 'Galleta de prueba', '12', '8', '4', 'No alcanzó'])
            ->assertSee('Envío 1 · 05/11/2026');
        $this->get(route('rutas.pedidos.show', $otro))->assertOk()->assertSee('Anulado por')->assertSee('line-through', false);
    }
}

<?php

namespace Tests\Feature\Dte;

use App\Enums\TipoDte;
use App\Enums\TipoImpuesto;
use App\Models\Cliente;
use App\Models\ClienteSucursal;
use App\Models\Correlativo;
use App\Models\Dte;
use App\Models\Empresa;
use App\Models\Establecimiento;
use App\Models\Producto;
use App\Models\PuntoVenta;
use App\Models\User;
use App\Services\Dte\DteBorradorService;
use App\Services\Dte\DteGeneracionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\PreparaEmisorDte;
use Tests\Concerns\RepresentacionPdfDte;
use Tests\TestCase;

class DteNotaCreditoIndependienteTest extends TestCase
{
    use PreparaEmisorDte;
    use RefreshDatabase;
    use RepresentacionPdfDte;

    private DteBorradorService $borradores;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['administrador', 'facturacion', 'jefatura', 'contabilidad'] as $rol) {
            Role::findOrCreate($rol, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seedCatalogosDte();
        $this->borradores = app(DteBorradorService::class);
    }

    private function usuario(string $rol): User
    {
        return User::factory()->create()->assignRole($rol);
    }

    /** @return array{estab: Establecimiento, pv: PuntoVenta} */
    private function emisor(): array
    {
        ['estab' => $estab, 'pv' => $pv] = $this->crearEmisorDte();
        foreach (['03', '05'] as $t) {
            Correlativo::create(['tipo_dte' => $t, 'establecimiento_id' => $estab->id, 'punto_venta_id' => $pv->id, 'ambiente' => '00', 'ultimo_numero' => 0, 'activo' => true]);
        }

        return compact('estab', 'pv');
    }

    private function ccfGenerado(array $emisor, ?Cliente $cliente = null): Dte
    {
        $dte = $this->borradores->crearBorrador([
            'tipo_dte' => TipoDte::CreditoFiscal,
            'cliente_id' => $cliente ?? Cliente::factory()->contribuyente()->create(),
            'establecimiento_id' => $emisor['estab']->id,
            'punto_venta_id' => $emisor['pv']->id,
        ]);
        $producto = Producto::factory()->create(['precio_unitario' => 10, 'tipo_impuesto' => TipoImpuesto::Gravado->value]);
        $this->borradores->agregarLineaDesdeProducto($dte, $producto, cantidad: 10);
        app(DteGeneracionService::class)->generar($dte);

        // La NC exige un CCF ACEPTADO por Hacienda (regla de negocio).
        return $this->aceptarCcf($dte);
    }

    public function test_existe_boton_nueva_nota_de_credito(): void
    {
        $this->emisor();

        $this->actingAs($this->usuario('facturacion'))
            ->get(route('facturacion.index'))
            ->assertOk()
            ->assertSee('Nueva nota de crédito');
    }

    public function test_se_puede_crear_nc_pronto_pago_desde_ccf_aceptado(): void
    {
        // Regla obligatoria: pronto pago (como toda NC) requiere un CCF aceptado relacionado.
        $emisor = $this->emisor();
        $ccf = $this->ccfGenerado($emisor);

        $this->actingAs($this->usuario('facturacion'))
            ->post(route('facturacion.store-nota-credito'), [
                'tipo' => 'pronto_pago',
                'dte_relacionado_id' => $ccf->id,
                'establecimiento_id' => $emisor['estab']->id,
                'punto_venta_id' => $emisor['pv']->id,
                'motivo' => 'Pronto pago',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('dtes', [
            'tipo_dte' => '05', 'estado' => 'borrador', 'tipo_nota_credito' => 'pronto_pago',
            'cliente_id' => $ccf->cliente_id, 'dte_relacionado_id' => $ccf->id,
        ]);
    }

    public function test_nc_pronto_pago_sin_ccf_relacionado_falla(): void
    {
        // Sin CCF aceptado relacionado no se puede crear NINGUNA NC (ni pronto pago).
        ['estab' => $estab, 'pv' => $pv] = $this->emisor();
        $cliente = Cliente::factory()->contribuyente()->create();

        $this->actingAs($this->usuario('facturacion'))
            ->post(route('facturacion.store-nota-credito'), [
                'tipo' => 'pronto_pago',
                'cliente_id' => $cliente->id,
                'establecimiento_id' => $estab->id,
                'punto_venta_id' => $pv->id,
                'motivo' => 'Pronto pago',
            ])
            ->assertSessionHasErrors('dte_relacionado_id');

        $this->assertDatabaseMissing('dtes', ['tipo_dte' => '05']);
    }

    public function test_se_puede_seleccionar_ccf_relacionado_manualmente(): void
    {
        $emisor = $this->emisor();
        $ccf = $this->ccfGenerado($emisor);

        $this->actingAs($this->usuario('facturacion'))
            ->post(route('facturacion.store-nota-credito'), [
                'tipo' => 'devolucion_producto',
                'dte_relacionado_id' => $ccf->id,
                'establecimiento_id' => $emisor['estab']->id,
                'punto_venta_id' => $emisor['pv']->id,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('dtes', [
            'tipo_dte' => '05', 'dte_relacionado_id' => $ccf->id, 'cliente_id' => $ccf->cliente_id,
        ]);
    }

    /**
     * Sin CCF no se crea nada, salvo la avería de una visita sin pedido (que tiene su
     * propio flujo y sus propias pruebas). El error apunta al CCF, que es lo que falta.
     */
    public function test_nc_sin_ccf_falla_salvo_la_averia_sin_pedido(): void
    {
        ['estab' => $estab, 'pv' => $pv] = $this->emisor();

        $this->actingAs($this->usuario('facturacion'))
            ->post(route('facturacion.store-nota-credito'), [
                'tipo' => 'pronto_pago',
                'establecimiento_id' => $estab->id,
                'punto_venta_id' => $pv->id,
            ])
            ->assertSessionHasErrors('dte_relacionado_id');

        $this->assertDatabaseCount('dtes', 0);
    }

    public function test_crear_nc_desde_ccf_preselecciona_el_ccf(): void
    {
        $emisor = $this->emisor();
        $ccf = $this->ccfGenerado($emisor);

        $this->actingAs($this->usuario('facturacion'))
            ->get(route('facturacion.create-nota-credito', ['ccf' => $ccf->id]))
            ->assertOk()
            ->assertSee($ccf->numero_interno)        // CCF aparece como opción/preseleccionado
            ->assertSee('value="'.$ccf->id.'"', false);
    }

    public function test_listado_nc_excluye_ccf_mock_y_muestra_solo_reales(): void
    {
        $emisor = $this->emisor();
        $real = $this->ccfGenerado($emisor); // aceptado REAL (sello real + fecha_procesamiento_mh)

        // CCF aceptado solo localmente / MOCK: sello "MOCK-…" y sin fecha_procesamiento_mh.
        $mock = $this->ccfGenerado($emisor);
        $mock->sello_recepcion = 'MOCK-SIMULADO-XYZ';
        $mock->fecha_procesamiento_mh = null;
        $mock->save();

        $this->actingAs($this->usuario('facturacion'))
            ->get(route('facturacion.create-nota-credito'))
            ->assertOk()
            ->assertSee($real->numero_interno)       // CCF real disponible
            ->assertDontSee($mock->numero_interno);  // CCF mock NO se ofrece
    }

    /**
     * Pantalla standalone "Nueva nota de crédito": solo debe ofrecer CCF ACEPTADOS por
     * Hacienda (nunca uno solo generado/no aceptado), mostrar el aviso de que la NC se
     * emite contra un CCF aceptado, exponer número de control/fecha/total del CCF, y no
     * sugerir en ningún texto visible que exista una "NC independiente" o "sin documento
     * relacionado" (ese flujo no existe en la práctica: DteBorradorService::crearNotaCredito
     * exige el CCF siempre).
     */
    public function test_pantalla_standalone_solo_ofrece_ccf_aceptados_y_muestra_datos_clave(): void
    {
        $emisor = $this->emisor();
        $aceptado = $this->ccfGenerado($emisor); // aceptado REAL (sello real + fecha_procesamiento_mh)

        // CCF generado pero NO aceptado: no debe aparecer como opción.
        $noAceptado = $this->borradores->crearBorrador([
            'tipo_dte' => TipoDte::CreditoFiscal,
            'cliente_id' => Cliente::factory()->contribuyente()->create(),
            'establecimiento_id' => $emisor['estab']->id,
            'punto_venta_id' => $emisor['pv']->id,
        ]);
        $producto = Producto::factory()->create(['precio_unitario' => 10, 'tipo_impuesto' => TipoImpuesto::Gravado->value]);
        $this->borradores->agregarLineaDesdeProducto($noAceptado, $producto, cantidad: 10);
        app(DteGeneracionService::class)->generar($noAceptado);
        $noAceptado->refresh();

        $this->actingAs($this->usuario('facturacion'))
            ->get(route('facturacion.create-nota-credito'))
            ->assertOk()
            // El formulario dejó de abrir con un bloque explicativo: lo dice el propio
            // buscador, que es lo primero de la pantalla.
            ->assertSee('Buscar CCF relacionado')
            ->assertSee('Solo CCF aceptados por Hacienda')
            ->assertSee($aceptado->numero_control)
            ->assertSee($aceptado->fecha_emision->format('d/m/Y'))
            ->assertSee(number_format((float) $aceptado->total_pagar, 2))
            ->assertDontSee($noAceptado->numero_control)
            // «NC independiente» sigue sin existir: no hay un flujo de nota suelta. Lo que
            // sí existe ahora es la avería de una visita sin pedido, que se registra sin
            // documento relacionado y NO puede emitirse hasta vincularle un CCF; por eso la
            // pantalla sí puede nombrar esa situación.
            ->assertDontSee('NC independiente')
            ->assertDontSee('independiente');
    }

    public function test_consulta_no_puede_crear_nc_independiente(): void
    {
        $this->actingAs($this->usuario('jefatura'))
            ->get(route('facturacion.create-nota-credito'))
            ->assertForbidden();
    }

    // --- Salas por documento + orden de compra vinculada ---

    private function ccfConOrden(array $emisor, string $oc, ?Cliente $cliente = null, ?ClienteSucursal $sucursal = null): Dte
    {
        $cliente ??= Cliente::factory()->contribuyente()->create();
        $dte = $this->borradores->crearBorrador([
            'tipo_dte' => TipoDte::CreditoFiscal,
            'cliente_id' => $cliente,
            'cliente_sucursal_id' => $sucursal?->id,
            'establecimiento_id' => $emisor['estab']->id,
            'punto_venta_id' => $emisor['pv']->id,
            'numero_orden_compra' => $oc,
        ]);
        $producto = Producto::factory()->create(['precio_unitario' => 10, 'tipo_impuesto' => TipoImpuesto::Gravado->value]);
        $this->borradores->agregarLineaDesdeProducto($dte, $producto, cantidad: 10);
        app(DteGeneracionService::class)->generar($dte);

        // La NC exige un CCF ACEPTADO por Hacienda (regla de negocio).
        return $this->aceptarCcf($dte);
    }

    public function test_formulario_nc_con_un_emisor_oculta_selects_y_autoselecciona(): void
    {
        ['estab' => $estab, 'pv' => $pv] = $this->emisor(); // crea 1 establecimiento + 1 PV

        $this->actingAs($this->usuario('facturacion'))
            ->get(route('facturacion.create-nota-credito'))
            ->assertOk()
            // El cliente ya no se elige aparte: lo determina el CCF, y por eso la pantalla
            // abre por el buscador y no por un selector de cliente.
            ->assertSee('Buscar CCF relacionado')
            // Un solo establecimiento y un solo PV → selects ocultos y autoseleccionados.
            ->assertDontSee('Establecimiento emisor')
            ->assertDontSee('Punto de venta emisor')
            ->assertSee('type="hidden" name="establecimiento_id" value="'.$estab->id.'"', false)
            ->assertSee('type="hidden" name="punto_venta_id" value="'.$pv->id.'"', false)
            // texto discreto "Emisor: Casa Matriz · Punto de venta: Caja 1"
            ->assertSee('Emisor:')
            ->assertSee($estab->nombre)
            ->assertSee('Punto de venta:')
            ->assertSee($pv->nombre)
            // La pantalla unificada ofrece las CUATRO modalidades operativas en vez del
            // select plano con las siete internas.
            ->assertSee('Devolución o faltante de entrega')
            ->assertSee('Avería')
            ->assertSee('Pronto pago')
            ->assertSee('Otro ajuste')
            ->assertSee('CCF relacionado');
    }

    public function test_formulario_nc_con_varios_establecimientos_muestra_selects(): void
    {
        $empresa = Empresa::create(['razon_social' => 'Dulces La Negrita', 'ambiente' => '00', 'activo' => true]);
        $e1 = Establecimiento::create(['empresa_id' => $empresa->id, 'codigo' => 'M001', 'nombre' => 'Casa Matriz', 'activo' => true]);
        $e2 = Establecimiento::create(['empresa_id' => $empresa->id, 'codigo' => 'M002', 'nombre' => 'Sucursal Centro', 'activo' => true]);
        PuntoVenta::create(['establecimiento_id' => $e1->id, 'codigo' => 'P001', 'nombre' => 'Caja 1', 'activo' => true]);
        PuntoVenta::create(['establecimiento_id' => $e2->id, 'codigo' => 'P002', 'nombre' => 'Caja 2', 'activo' => true]);
        Cliente::factory()->contribuyente()->create();

        $this->actingAs($this->usuario('facturacion'))
            ->get(route('facturacion.create-nota-credito'))
            ->assertOk()
            // Con varios establecimientos/PV, los selects vuelven a mostrarse.
            ->assertSee('Establecimiento emisor')
            ->assertSee('Punto de venta emisor')
            ->assertSee('Casa Matriz')
            ->assertSee('Sucursal Centro');
    }

    public function test_ccf_no_permite_oficina_central(): void
    {
        // El CCF no admite salas Oficina Central (permite_ccf=false). La NC ya no elige sala
        // propia: hereda la del CCF relacionado (regla obligatoria de CCF aceptado).
        ['estab' => $estab, 'pv' => $pv] = $this->emisor();
        $cliente = Cliente::factory()->contribuyente()->create();
        $oficina = ClienteSucursal::factory()->create([
            'cliente_id' => $cliente->id, 'nombre' => 'Oficina Central',
            'permite_ccf' => false, 'permite_nota_credito' => true,
        ]);

        $this->actingAs($this->usuario('facturacion'))
            ->post(route('facturacion.store-ccf'), [
                'tipo_dte' => '03', 'cliente_id' => $cliente->id, 'cliente_sucursal_id' => $oficina->id,
                'establecimiento_id' => $estab->id, 'punto_venta_id' => $pv->id,
            ])
            ->assertSessionHasErrors('cliente_sucursal_id');
        $this->assertDatabaseMissing('dtes', ['tipo_dte' => '03']);
    }

    public function test_nc_vinculada_a_ccf_copia_orden_de_compra(): void
    {
        $emisor = $this->emisor();
        $ccf = $this->ccfConOrden($emisor, 'OC-2026-001');

        // Desde CCF (flujo del show).
        $this->actingAs($this->usuario('facturacion'))
            ->post(route('facturacion.nota-credito.store', $ccf), ['tipo' => 'devolucion_producto'])
            ->assertRedirect();

        $this->assertDatabaseHas('dtes', ['tipo_dte' => '05', 'dte_relacionado_id' => $ccf->id, 'numero_orden_compra' => 'OC-2026-001']);
    }

    public function test_nc_independiente_con_ccf_copia_orden_y_no_la_puede_forzar(): void
    {
        $emisor = $this->emisor();
        $ccf = $this->ccfConOrden($emisor, 'OC-REAL');

        // El request intenta forzar otra orden distinta a la del CCF.
        $this->actingAs($this->usuario('facturacion'))
            ->post(route('facturacion.store-nota-credito'), [
                'tipo' => 'devolucion_producto', 'dte_relacionado_id' => $ccf->id,
                'establecimiento_id' => $emisor['estab']->id, 'punto_venta_id' => $emisor['pv']->id,
                'numero_orden_compra' => 'OC-FALSA',
            ])
            ->assertRedirect();

        $nc = Dte::where('tipo_dte', '05')->latest('id')->firstOrFail();
        $this->assertSame('OC-REAL', $nc->numero_orden_compra); // copiada del CCF, no la forzada
    }

    public function test_nc_sin_orden_en_ccf_no_guarda_orden(): void
    {
        $emisor = $this->emisor();
        $ccf = $this->ccfGenerado($emisor); // sin orden de compra

        $nc = $this->borradores->crearNotaCredito($ccf, ['tipo' => 'devolucion_producto']);

        $this->assertNull($nc->numero_orden_compra);
    }

    public function test_devolucion_independiente_exige_ccf_relacionado(): void
    {
        ['estab' => $estab, 'pv' => $pv] = $this->emisor();
        $cliente = Cliente::factory()->contribuyente()->create();

        $this->actingAs($this->usuario('facturacion'))
            ->post(route('facturacion.store-nota-credito'), [
                'tipo' => 'devolucion_producto', 'cliente_id' => $cliente->id,
                'establecimiento_id' => $estab->id, 'punto_venta_id' => $pv->id,
            ])
            ->assertSessionHasErrors('dte_relacionado_id');
    }

    public function test_impresion_nc_muestra_sala_tipo_motivo_y_orden(): void
    {
        $emisor = $this->emisor();
        $cliente = Cliente::factory()->contribuyente()->create();
        $sucursal = ClienteSucursal::factory()->create(['cliente_id' => $cliente->id, 'nombre' => 'Sala de prueba Norte']);
        $ccf = $this->ccfConOrden($emisor, 'OC-IMPRESA', $cliente, $sucursal);

        $nc = $this->borradores->crearNotaCredito($ccf, ['tipo' => 'pronto_pago', 'motivo' => 'Pronto pago Calleja']);

        $this->assertImprimeElPdf($nc, $this->usuario('facturacion'));

        $html = $this->htmlDelPdf($nc);
        $this->assertStringContainsString('Sala de prueba Norte', $html);  // sala
        $this->assertStringContainsString('Pronto pago', $html);          // tipo
        $this->assertStringContainsString('Pronto pago Calleja', $html);  // motivo
        $this->assertStringContainsString('OC-IMPRESA', $html);           // orden de compra
    }
}

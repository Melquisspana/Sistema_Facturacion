<?php

namespace Tests\Feature\Rutas;

use App\Enums\EstadoPedidoSala;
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
use App\Models\UnidadMedida;
use App\Models\User;
use App\Services\Rutas\FacturarPedido;
use App\Services\Rutas\PdfFabricaDiario;
use App\Services\Rutas\PedidosFabrica;
use App\Services\Rutas\PedidosOficina;
use App\Services\Rutas\PedidosSala;
use App\Services\Rutas\ResumenDiarioPedidos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Los productos de un pedido de sala salen en el orden de la hoja del cliente (la orden de
 * compra, `productos.posicion_oc`, con OrdenProductosOc::rank() y después el nombre) en todas
 * las pantallas, no en el orden en que se cargaron. Lo que no tiene lugar va al final.
 *
 * Los productos se crean (y se piden) en un orden distinto al de su lugar y al alfabético:
 * Alborotos (lugar 3), Ajonjolí (sin lugar), Turrón (lugar 1) y Cocada (lugar 2, sin código
 * de barras: se encuentra por nombre). Todos los datos son inventados.
 */
class OrdenDeLaHojaPedidosTest extends TestCase
{
    use RefreshDatabase;

    /** El orden de la hoja. */
    private const EN_ORDEN = ['Turrón de prueba', 'Cocada de prueba', 'Alborotos de prueba', 'Ajonjolí de prueba'];

    private User $fabrica;

    private User $oficina;

    private User $vendedor;

    private PersonalRuta $persona;

    private Ruta $ruta;

    private ClienteSucursal $sala;

    /** @var list<Producto> en el orden en que se crearon */
    private array $productos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-07 09:00:00');
        config()->set('planta.enabled', false);

        $this->fabrica = User::factory()->create(['activo' => true])->assignRole('fabrica');
        $this->oficina = User::factory()->create(['activo' => true])->assignRole('facturacion');
        $this->vendedor = User::factory()->create(['activo' => true])->assignRole('vendedor');
        $this->persona = PersonalRuta::create(['nombre' => 'Vendedor de prueba', 'user_id' => $this->vendedor->id]);
        $this->ruta = Ruta::create(['nombre' => 'Zona de prueba']);
        $this->sala = Cliente::factory()->create(['nombre' => 'Cliente de prueba'])
            ->sucursales()->create(['nombre' => 'Sala de prueba Norte', 'codigo' => '9001', 'ruta_id' => $this->ruta->id]);

        UnidadMedida::create(['codigo' => '59', 'nombre' => 'Unidad', 'abreviatura' => 'u', 'activo' => true]);
        $this->productos = [
            Producto::factory()->create(['nombre' => 'Alborotos de prueba', 'codigo' => 'A01', 'codigo_barra' => '2000000009001', 'posicion_oc' => 3]),
            Producto::factory()->create(['nombre' => 'Ajonjolí de prueba', 'codigo' => 'A02', 'codigo_barra' => '2000000009002', 'posicion_oc' => null]),
            Producto::factory()->create(['nombre' => 'Turrón de prueba', 'codigo' => 'T01', 'codigo_barra' => '2000000009003', 'posicion_oc' => 1]),
            Producto::factory()->create(['nombre' => 'Cocada de prueba', 'codigo' => 'C01', 'codigo_barra' => null, 'posicion_oc' => 2]),
        ];
    }

    /**
     * Un pedido con los cuatro productos, cargados en el orden en que se crearon. Sin
     * `$cantidad`, 2, 3, 4 y 5.
     */
    private function pedido(EstadoPedidoSala $estado = EstadoPedidoSala::Registrado, string $fecha = '2026-12-07', ?string $cantidad = null): PedidoSala
    {
        $pedido = PedidoSala::create([
            'cliente_sucursal_id' => $this->sala->id, 'ruta_id' => $this->ruta->id,
            'sacado_por_id' => $this->persona->id, 'registrado_por' => $this->vendedor->id,
            'fecha' => $fecha, 'estado' => $estado,
        ]);
        foreach ($this->productos as $i => $producto) {
            $pedido->lineas()->create(['producto_id' => $producto->id, 'cantidad' => $cantidad ?? (string) ($i + 2)]);
        }

        return $pedido;
    }

    /**
     * La fábrica manda todo menos una caja de cada producto: queda un faltante de cada uno.
     *
     * Las cantidades van por id de línea, no en el orden de la hoja: así las líneas del envío
     * se guardan en otro orden (como los envíos de antes o los de «Terminados») y solo salen
     * en el orden de la hoja si quien las lee las ordena.
     */
    private function mandarCasiTodo(PedidoSala $pedido, bool $sigue = false): PedidoSalaEnvio
    {
        $fabrica = app(PedidosFabrica::class);
        $cargado = PedidoSala::with($fabrica->relaciones())->findOrFail($pedido->id);
        $cantidades = $pedido->lineas()->orderBy('id')->get()->mapWithKeys(fn ($l) => [$l->id => (string) ((int) $l->cantidad - 1)])->all();

        return $fabrica->mandar($pedido, [
            'clave' => (string) Str::uuid(), 'version' => $cargado->versionProduccion(), 'cantidades' => $cantidades, 'sigue' => $sigue,
        ], $this->fabrica);
    }

    /**
     * En `$html`, entre `$desde` y `$hasta`, cada producto aparece por primera vez en el orden
     * de la hoja.
     */
    private function assertEnOrden(string $html, string $desde = '', ?string $hasta = null): void
    {
        $texto = html_entity_decode(strip_tags($html));
        $inicio = $desde === '' ? 0 : mb_strpos($texto, $desde);
        $this->assertNotFalse($inicio, 'No está «'.$desde.'».');
        $fin = $hasta === null ? null : mb_strpos($texto, $hasta, $inicio + mb_strlen($desde));
        $this->assertNotFalse($fin, 'No está «'.$hasta.'».');
        $tramo = mb_substr($texto, $inicio, $fin === null ? null : $fin - $inicio);

        $primera = [];
        foreach (self::EN_ORDEN as $nombre) {
            $posicion = mb_strpos($tramo, $nombre);
            $this->assertNotFalse($posicion, 'No está «'.$nombre.'».');
            $primera[$nombre] = $posicion;
        }
        asort($primera);
        $this->assertSame(self::EN_ORDEN, array_keys($primera));
    }

    // ══════════════════════════════ fábrica

    public function test_la_hoja_que_va_de_la_fabrica_sale_en_el_orden_de_la_hoja(): void
    {
        $pedido = $this->pedido();

        $this->assertEnOrden($this->actingAs($this->fabrica)->get(route('fabrica.pedidos.show', $pedido))->assertOk()->getContent());
    }

    public function test_la_orden_para_la_caja_sale_en_el_orden_de_la_hoja(): void
    {
        $pedido = $this->pedido();

        $this->assertEnOrden($this->actingAs($this->fabrica)->get(route('fabrica.pedidos.caja', $pedido))->assertOk()->getContent());
    }

    public function test_la_hoja_de_despacho_lleva_lo_que_va_y_lo_que_no_va_en_el_orden_de_la_hoja(): void
    {
        $pedido = $this->pedido();
        $envio = $this->mandarCasiTodo($pedido);

        $html = $this->actingAs($this->fabrica)->get(route('fabrica.pedidos.imprimir', [$pedido, $envio]))->assertOk()->getContent();
        $this->assertEnOrden($html, 'Lo que va', 'No va');
        $this->assertEnOrden($html, 'No va');
    }

    public function test_hechos_hoy_lista_el_envio_y_lo_que_falto_en_el_orden_de_la_hoja(): void
    {
        $this->mandarCasiTodo($this->pedido());

        $html = $this->actingAs($this->fabrica)->get(route('fabrica.pedidos.index', ['ver' => 'hechos']))->assertOk()->getContent();
        $this->assertEnOrden($html, '', 'Cerrados con faltantes');
        $this->assertEnOrden($html, 'Cerrados con faltantes');
    }

    // ══════════════════════════════ correo del día

    public function test_el_correo_del_dia_trae_los_productos_y_la_hoja_de_despacho_en_el_orden_de_la_hoja(): void
    {
        $this->pedido();
        $this->mandarCasiTodo($this->pedido());

        $contenido = app(ResumenDiarioPedidos::class)->contenido(Carbon::parse('2026-12-07'), now());
        $sala = $contenido['salas']['Sala de prueba Norte'];
        foreach ($sala['llego'] as $pedido) {
            $this->assertSame(self::EN_ORDEN, array_column($pedido['productos'], 'nombre'));
        }
        $this->assertSame(self::EN_ORDEN, array_column($sala['salio'][0]['productos'], 'nombre'));
        $this->assertSame(self::EN_ORDEN, array_column($sala['cerrados'][0]['productos'], 'nombre'));
        $this->assertSame(self::EN_ORDEN, array_column($sala['por_mandar'][0]['productos'], 'nombre'));

        // El PDF adjunto: la hoja de despacho del envío, lo que va y lo que no va.
        $pdf = app(PdfFabricaDiario::class)->html($contenido);
        $this->assertEnOrden($pdf, 'Lo que va', 'No va');
        $this->assertEnOrden($pdf, 'No va');
    }

    // ══════════════════════════════ oficina

    public function test_el_detalle_del_pedido_lista_los_productos_y_lo_despachado_en_el_orden_de_la_hoja(): void
    {
        $pedido = $this->pedido();
        $this->mandarCasiTodo($pedido);

        $html = $this->actingAs($this->oficina)->get(route('rutas.pedidos.show', $pedido))->assertOk()->getContent();
        $this->assertEnOrden($html, '', 'Lo que se despachó');
        $this->assertEnOrden($html, 'Lo que se despachó');
    }

    public function test_la_hoja_del_pedido_sale_en_el_orden_de_la_hoja(): void
    {
        $pedido = $this->pedido();
        $this->mandarCasiTodo($pedido);

        $html = $this->actingAs($this->oficina)->get(route('rutas.pedidos.hoja', $pedido))->assertOk()->getContent();
        $this->assertEnOrden($html, 'Lo que se pidió y lo que llegó', 'Observaciones');
        $this->assertEnOrden($html, 'Observaciones');
    }

    public function test_corregir_anular_y_no_mandar_muestran_los_productos_en_el_orden_de_la_hoja(): void
    {
        $this->actingAs($this->oficina);
        $pedido = $this->pedido();
        $this->assertEnOrden($this->get(route('rutas.pedidos.corregir', $pedido))->assertOk()->getContent());
        $this->assertEnOrden($this->get(route('rutas.pedidos.anular', $pedido))->assertOk()->getContent());

        $enParte = $this->pedido();
        $this->mandarCasiTodo($enParte, sigue: true);
        $this->assertEnOrden($this->get(route('rutas.pedidos.no-mandar', $enParte))->assertOk()->getContent());
    }

    public function test_el_aviso_de_cantidades_al_corregir_va_en_el_orden_de_la_hoja(): void
    {
        // Tres pedidos de 1 de cada uno: ya hay con qué comparar, y 10 es más del triple.
        foreach (['2026-11-16', '2026-11-23', '2026-11-30'] as $fecha) {
            $this->pedido(EstadoPedidoSala::Enviado, $fecha, '1');
        }
        $pedido = $this->pedido(cantidad: '10');

        $this->assertSame(
            array_map(fn (string $nombre) => 'Revisá: '.$nombre.' lleva 10 y esta sala suele llevar 1.', self::EN_ORDEN),
            app(PedidosSala::class)->avisosCantidad($pedido),
        );
    }

    public function test_la_auditoria_de_la_correccion_guarda_los_productos_en_el_orden_de_la_hoja(): void
    {
        $pedido = $this->pedido();
        $lineas = $pedido->lineas()->pluck('id', 'producto_id');
        $version = PedidosOficina::version(PedidoSala::with(app(PedidosFabrica::class)->relaciones())->findOrFail($pedido->id));

        $this->actingAs($this->oficina)->put(route('rutas.pedidos.corregir.guardar', $pedido), [
            'version' => $version, 'motivo' => 'El vendedor se equivocó.',
            'cantidades' => [$lineas[$this->productos[2]->id] => '9'],
        ])->assertSessionHasNoErrors();

        $log = Activity::where('description', PedidosOficina::AUDITORIA_CORRIGE)->sole();
        $this->assertSame(self::EN_ORDEN, array_column($log->properties['antes']['lineas'], 'producto'));
        $this->assertSame(self::EN_ORDEN, array_column($log->properties['despues']['lineas'], 'producto'));
    }

    // ══════════════════════════════ vendedor

    public function test_el_vendedor_ve_sus_pedidos_de_hoy_en_el_orden_de_la_hoja(): void
    {
        $this->pedido();

        $this->assertEnOrden($this->actingAs($this->vendedor)->get(route('rutas.sacar-pedido.index'))->assertOk()->getContent());
    }

    public function test_por_entregar_dice_lo_que_no_vino_en_el_orden_de_la_hoja(): void
    {
        config(['dte.ambiente' => '01', 'rutas.entregas_desde' => '2026-09-28', 'rutas.ambiente_ccf' => null]);
        $pedido = $this->pedido();
        $envio = $this->mandarCasiTodo($pedido);
        $establecimiento = Establecimiento::create(['empresa_id' => Empresa::create(['razon_social' => 'Empresa de prueba', 'ambiente' => '01', 'activo' => true])->id,
            'codigo' => 'M001', 'nombre' => 'Casa', 'activo' => true]);
        $dte = Dte::create([
            'establecimiento_id' => $establecimiento->id, 'tipo_dte' => '03', 'estado' => 'aceptado', 'ambiente' => '01',
            'sello_recepcion' => '2026'.strtoupper(Str::random(36)), 'fecha_procesamiento_mh' => now(),
            'cliente_id' => $this->sala->cliente_id, 'cliente_sucursal_id' => $this->sala->id,
            'numero_control' => 'DTE-03-M001P002-000000000000701', 'fecha_emision' => now()->toDateString(), 'hora_emision' => '07:00:00', 'total_pagar' => '10.00',
        ]);
        $envio->update(['dte_id' => $dte->id]);

        $html = $this->actingAs($this->vendedor)->get(route('rutas.por-entregar.index'))->assertOk()->getContent();
        $this->assertStringContainsString('No vino:', $html);
        $this->assertEnOrden($html);
    }

    public function test_clientes_muestra_lo_que_se_saco_en_el_orden_de_la_hoja(): void
    {
        $this->pedido();
        $this->actingAs($this->vendedor);

        $this->assertEnOrden($this->get(route('rutas.clientes.index'))->assertOk()->getContent());
        $this->assertEnOrden($this->get(route('rutas.clientes.show', $this->sala))->assertOk()->getContent());
    }

    // ══════════════════════════════ facturación

    public function test_llego_de_pedidos_muestra_los_productos_en_el_orden_de_la_hoja(): void
    {
        $this->mandarCasiTodo($this->pedido());

        $this->assertEnOrden($this->actingAs($this->oficina)->get(route('facturacion.llego-de-fabrica'))->assertOk()->getContent());
    }

    public function test_lo_que_llego_para_el_ccf_va_en_el_orden_de_la_hoja(): void
    {
        $pedido = $this->pedido();
        $this->mandarCasiTodo($pedido);

        $this->assertSame(self::EN_ORDEN, array_column(app(FacturarPedido::class)->propuesta($pedido)['lineas'], 'nombre'));
    }
}

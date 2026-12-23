<?php

namespace Tests\Feature\Claude;

use App\Enums\Cobros\OrigenCobroDocumento;
use App\Enums\EstadoDte;
use App\Enums\PermisoSistema;
use App\Enums\RolSistema;
use App\Enums\TipoDte;
use App\Models\Cobros\CobroDocumento;
use App\Models\Dte;
use App\Models\User;
use App\Services\Dte\DteBorradorService;
use App\Services\Dte\Refacturacion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\PreparaPedidoDeClaude;
use Tests\TestCase;

/**
 * Lo que se ve de un borrador que dejó Claude: el aviso en la ficha y en el editor, la
 * etiqueta en la lista, y lo que se sumó a la ficha para revisarlo antes de emitir (la orden
 * repetida y la condición). Datos inventados.
 */
class PantallasDeClaudeTest extends TestCase
{
    use PreparaPedidoDeClaude;
    use RefreshDatabase;

    private const ETIQUETA = '>De Claude</span>';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (PermisoSistema::todos() as $permiso) {
            Permission::findOrCreate($permiso, 'web');
        }
        foreach (RolSistema::cases() as $rol) {
            Role::findOrCreate($rol->value, 'web')->syncPermissions(PermisoSistema::paraRol($rol));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->prepararVenta();
    }

    private function ver(string $ruta, mixed $de = [], RolSistema $rol = RolSistema::Facturacion): TestResponse
    {
        return $this->actingAs(User::factory()->create()->assignRole($rol->value))->get(route($ruta, $de))->assertOk();
    }

    /** @param  array<string, mixed>  $cambios */
    private function deClaude(array $cambios = []): Dte
    {
        $respuesta = $this->dejar($cambios);
        $this->assertSame('hecho', $respuesta['estado'], $respuesta['texto']);

        return Dte::query()->latest('id')->firstOrFail();
    }

    /** Un borrador hecho en la pantalla, por una persona. */
    private function aMano(?string $orden = null): Dte
    {
        $borradores = app(DteBorradorService::class);
        $dte = $borradores->crearBorrador([
            'tipo_dte' => TipoDte::CreditoFiscal->value,
            'cliente_id' => $this->cliente->id,
            'cliente_sucursal_id' => $this->sala->id,
            'establecimiento_id' => $this->emisor['estab']->id,
            'punto_venta_id' => $this->emisor['pv']->id,
            'numero_orden_compra' => $orden,
        ]);
        $borradores->establecerCantidadProducto($dte, $this->leche, 24);

        return $dte->refresh();
    }

    // --- El aviso ---

    /** @return array<string, array{string}> */
    public static function pantallas(): array
    {
        return ['la ficha' => ['facturacion.show'], 'el editor' => ['facturacion.edit']];
    }

    #[DataProvider('pantallas')]
    public function test_el_borrador_dice_que_lo_dejo_claude_que_se_pidio_y_que_revisar(string $ruta): void
    {
        $this->ver($ruta, $this->deClaude())
            ->assertSeeText('Lo dejó Claude el 21/12/2026 09:00')
            // Lo abre cualquiera de la oficina, no solo quien lo pidió.
            ->assertSeeText('Lo que se pidió: «haceme un CCF para súper ejemplo centro, 24 de leche y 12 de coco»')
            ->assertSeeText('NIT 0614-010101-101-1 · NRC 123456-7')
            ->assertSeeText('Revisá cliente, sala, orden, productos, cantidades, precios y total antes de emitir.')
            ->assertSeeText('Un producto o una cantidad se corrigen con «Editar».')
            ->assertSeeText('eliminá este borrador en la lista de Facturación y hacelo de nuevo.')
            ->assertDontSeeText('Lo que pediste')
            ->assertDontSeeText('volvé a pedirlo')
            ->assertDontSeeText('Avisó al dejarlo');
    }

    #[DataProvider('pantallas')]
    public function test_lo_que_aviso_al_dejarlo_lo_ve_tambien_quien_lo_emite(string $ruta): void
    {
        $this->deClaude(['orden_compra' => 'PEDIDO-<b>76</b>']);
        $dte = $this->deClaude(['orden_compra' => 'PEDIDO-77']);

        $this->ver($ruta, $dte)
            ->assertSeeText('Avisó al dejarlo: ya hay otro borrador para esta sala con los mismos productos y cantidades, con la orden PEDIDO-<b>76</b>.')
            ->assertDontSee('PEDIDO-<b>76</b>', false)
            ->assertDontSeeText('Ojo:');

        // Ya emitido no hay nada que revisar.
        $this->ver('facturacion.show', $this->poner($dte, EstadoDte::Aceptado, ['sello_recepcion' => 'SELLO-DE-PRUEBA']))->assertDontSeeText('Avisó al dejarlo');
    }

    #[DataProvider('pantallas')]
    public function test_lo_que_se_pidio_sale_como_texto_aunque_traiga_codigo(string $ruta): void
    {
        $this->ver($ruta, $this->deClaude(['mensaje' => 'CCF <script>alert("x")</script> centro']))
            ->assertDontSee('<script>alert("x")</script>', false)
            ->assertSee('CCF &lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; centro', false);
    }

    #[DataProvider('pantallas')]
    public function test_uno_hecho_a_mano_no_dice_nada_de_claude(string $ruta): void
    {
        $this->ver($ruta, $this->aMano())->assertDontSee('Claude');
    }

    public function test_ya_emitido_queda_una_linea_sin_pedir_que_se_revise(): void
    {
        $dte = $this->poner($this->deClaude(), EstadoDte::Aceptado, ['sello_recepcion' => 'SELLO-DE-PRUEBA']);

        $this->ver('facturacion.show', $dte)
            ->assertSeeText('Lo dejó Claude el 21/12/2026 09:00')
            ->assertDontSeeText('Lo que se pidió')
            ->assertDontSeeText('Revisá cliente, sala');
    }

    // --- La etiqueta de la lista ---

    public function test_la_lista_marca_los_de_claude_en_la_tabla_y_en_el_celular(): void
    {
        $dte = $this->deClaude();
        $this->aMano();

        // Dos documentos, cada uno dibujado dos veces: solo se marca el de Claude.
        $this->assertSame(2, substr_count($this->ver('facturacion.index')->getContent(), self::ETIQUETA));

        // Emitido, ya no hace falta distinguirlo.
        $this->poner($dte, EstadoDte::Aceptado);
        $this->ver('facturacion.index')->assertDontSee(self::ETIQUETA, false);
    }

    public function test_la_lista_no_consulta_la_bitacora_por_cada_fila(): void
    {
        foreach (['Norte', 'Sur', 'Este'] as $sala) {
            $this->salaDePrueba(['nombre' => $sala, 'codigo' => $sala]);
            $this->deClaude(['sala' => $sala]);
        }
        DB::enableQueryLog();

        $this->assertSame(6, substr_count($this->ver('facturacion.index')->getContent(), self::ETIQUETA));

        // Solo las lecturas: crear al usuario de la prueba también escribe en la bitácora.
        $lecturas = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $q) => str_starts_with($q, 'select') && str_contains($q, 'activity_log'));
        $this->assertCount(1, $lecturas, implode("\n", $lecturas));
    }

    public function test_auditoria_usa_la_misma_tabla_y_sigue_igual(): void
    {
        $this->deClaude();

        $this->ver('auditoria.documentos_prueba', rol: RolSistema::Administrador)
            ->assertSee('Súper Ejemplo, S.A. de C.V.')
            ->assertDontSee(self::ETIQUETA, false);
    }

    // --- La orden repetida, también donde se emite ---

    public function test_la_ficha_de_un_borrador_avisa_si_la_orden_ya_se_uso(): void
    {
        $dte = $this->deClaude(['orden_compra' => 'PEDIDO-77']);
        $this->ver('facturacion.show', $dte)->assertDontSee('ya se usó en el CCF');

        // La oficina factura la misma orden después de que Claude dejó el suyo.
        $otro = $this->poner($this->aMano('PEDIDO-77'), EstadoDte::Generado);

        $this->ver('facturacion.show', $dte)
            ->assertSee('ya se usó en el CCF')
            ->assertSee(route('facturacion.show', $otro), false);
    }

    public function test_la_ficha_de_uno_ya_emitido_no_avisa_de_la_orden(): void
    {
        $this->poner($this->aMano('PEDIDO-77'), EstadoDte::Generado);
        $emitido = $this->poner($this->aMano('PEDIDO-77'), EstadoDte::Aceptado, ['sello_recepcion' => 'SELLO-DE-PRUEBA']);

        $this->ver('facturacion.show', $emitido)->assertDontSee('ya se usó en el CCF');
    }

    public function test_el_ccf_nuevo_de_una_refacturacion_no_avisa_de_la_orden_que_repite_a_proposito(): void
    {
        $viejo = $this->poner($this->aMano('PEDIDO-77'), EstadoDte::Aceptado, [
            'numero_control' => 'DTE-03-M001P001-000000000000777',
            'codigo_generacion' => strtoupper((string) Str::uuid()),
            'sello_recepcion' => 'SELLO-DE-PRUEBA',
            'fecha_procesamiento_mh' => now(),
        ]);
        $nuevo = app(Refacturacion::class)->preparar($viejo, Refacturacion::DUPLICAR, 'Motivo de prueba.', User::factory()->create())['ccf_nuevo'];

        $this->ver('facturacion.show', $nuevo)
            ->assertSeeText('Es la misma venta')
            ->assertDontSee('ya se usó en el CCF');

        // Si la orden está además en un tercero, sí hay algo que mirar.
        $otro = $this->poner($this->aMano('PEDIDO-77'), EstadoDte::Generado);
        $this->ver('facturacion.show', $nuevo)->assertSee('ya se usó en el CCF')->assertSee(route('facturacion.show', $otro), false);
    }

    // --- La condición ---

    public function test_los_datos_del_documento_dicen_si_es_contado_o_credito(): void
    {
        $this->sala->update(['condicion_operacion_default' => 2]);
        $credito = $this->deClaude();
        $this->ver('facturacion.show', $credito)->assertSeeTextInOrder(['Condición', 'Crédito', 'ID técnico']);

        $contado = $this->poner($credito, EstadoDte::Borrador, ['condicion_operacion' => 1]);
        $this->ver('facturacion.show', $contado)->assertSeeTextInOrder(['Condición', 'Contado', 'ID técnico']);
    }

    public function test_cobros_tambien_dice_la_condicion_pero_no_a_jefatura(): void
    {
        $dte = $this->poner($this->deClaude(), EstadoDte::Aceptado, [
            'numero_control' => 'DTE-03-M001P001-000000000000777',
            'codigo_generacion' => strtoupper((string) Str::uuid()),
            'sello_recepcion' => 'SELLO-DE-PRUEBA',
            'fecha_emision' => '2026-12-21',
        ]);
        $cobro = CobroDocumento::create([
            'cliente_id' => $dte->cliente_id,
            'origen' => OrigenCobroDocumento::Dte->value,
            'dte_id' => $dte->id,
            'tipo_dte' => '03',
            'numero_control' => $dte->numero_control,
            'fecha_emision' => '2026-12-21',
            'monto' => $dte->total_pagar,
        ]);
        $condicion = '<dt class="text-gray-500">Condición</dt>';

        $this->ver('cobros.documentos.show', $cobro, RolSistema::Administrador)->assertSee($condicion, false)->assertDontSee('Claude');
        $this->ver('cobros.documentos.show', $cobro, RolSistema::Jefatura)->assertDontSee($condicion, false);
    }
}

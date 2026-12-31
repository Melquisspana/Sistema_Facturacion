<?php

namespace Tests\Feature\Claude;

use App\Enums\CondicionPago;
use App\Enums\EstadoDte;
use App\Enums\EstadoPedidoSala;
use App\Enums\TipoCliente;
use App\Enums\TipoDte;
use App\Models\ClienteSucursal;
use App\Models\Correlativo;
use App\Models\Dte;
use App\Models\DteEstadoHistorial;
use App\Models\DteLinea;
use App\Models\OrdenCompraRecibida;
use App\Models\PedidoSala;
use App\Models\PedidoSalaEnvio;
use App\Models\PersonalRuta;
use App\Models\Producto;
use App\Models\ProductoPrecioCliente;
use App\Models\PuntoVenta;
use App\Models\Ruta;
use App\Models\User;
use App\Services\Dte\BorradorDeClaude;
use App\Services\Dte\DteBorradorService;
use App\Services\Dte\ValidacionPreJsonService;
use App\Services\Ppq\OrdenCompraParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\ConsultasConCandado;
use Tests\Concerns\PreparaPedidoDeClaude;
use Tests\Feature\Ordenes\OrdenCompraParserTest;
use Tests\TestCase;

/**
 * Claude deja un crédito fiscal en BORRADOR a partir de las palabras del dueño. Si algo no
 * calza no crea nada y dice qué preguntar. Nunca genera, firma, transmite ni toca otro
 * documento. Clientes, salas, órdenes y productos inventados.
 */
class BorradorDeClaudeTest extends TestCase
{
    use ConsultasConCandado;
    use PreparaPedidoDeClaude;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararVenta();
    }

    // --- Los datos que Hacienda no aceptaría, mirados sobre un borrador ---

    public function test_los_problemas_de_datos_se_miran_en_un_borrador_y_validar_sigue_pidiendo_el_estado(): void
    {
        $this->sala->update(['distrito_id' => null]);
        $dte = app(DteBorradorService::class)->crearBorrador([
            'tipo_dte' => TipoDte::CreditoFiscal->value,
            'cliente_id' => $this->cliente->id,
            'cliente_sucursal_id' => $this->sala->id,
            'establecimiento_id' => $this->emisor['estab']->id,
            'punto_venta_id' => $this->emisor['pv']->id,
        ]);
        $validacion = app(ValidacionPreJsonService::class);

        $problemas = $validacion->problemasDeDatos(Dte::findOrFail($dte->id));

        $this->assertSame('El documento no tiene líneas.', $problemas[0]);
        $this->assertContains('Falta distrito (CAT-008) en la sala de entrega "Centro".', $problemas);
        $this->assertSame(
            ['El documento debe estar en estado generado.', ...$problemas],
            $validacion->validar(Dte::findOrFail($dte->id)),
        );
    }

    // --- Cabal como lo deja la pantalla ---

    public function test_queda_igual_que_el_mismo_ccf_hecho_en_la_pantalla(): void
    {
        $this->sala->update(['condicion_operacion_default' => CondicionPago::Credito->value, 'descuento_global_default' => 5, 'requiere_orden_compra' => true]);
        $this->cliente->update(['es_agente_retencion' => true, 'condicion_operacion_default' => CondicionPago::Contado->value]);
        ProductoPrecioCliente::create(['producto_id' => $this->leche->id, 'cliente_id' => $this->cliente->id, 'cliente_sucursal_id' => $this->sala->id, 'precio' => 1.0375, 'activo' => true]);
        ProductoPrecioCliente::create(['producto_id' => $this->coco->id, 'cliente_id' => $this->cliente->id, 'precio' => 0.9, 'activo' => true]);

        // En la pantalla: el CCF y después la cantidad de cada producto, en el orden de la hoja.
        $this->actingAs(User::factory()->create(['activo' => true])->assignRole('facturacion'));
        $this->post(route('facturacion.store-ccf'), [
            'tipo_dte' => '03', 'cliente_id' => $this->cliente->id, 'cliente_sucursal_id' => $this->sala->id, 'numero_orden_compra' => '26120960001726',
        ])->assertSessionHasNoErrors();
        $aMano = Dte::sole();
        foreach ([[$this->coco, 12], [$this->leche, 200]] as [$producto, $cantidad]) {
            $this->postJson(route('facturacion.productos.cantidad', [$aMano, $producto]), ['cantidad' => $cantidad])->assertOk();
        }
        $this->app['auth']->logout();
        $deLaPantalla = $this->foto($aMano);
        // Se saca del medio: con un borrador abierto de la misma sala, Claude no hace otro.
        $aMano->refresh()->delete();

        $respuesta = $this->dejar(['orden_compra' => '26120960001726', 'productos' => [
            ['producto' => 'leche', 'cantidad' => 200], ['producto' => 'coco', 'cantidad' => 12],
        ]]);

        $this->assertSame('hecho', $respuesta['estado'], $respuesta['texto']);
        $deClaude = Dte::sole();
        $this->assertSame($deLaPantalla, $this->foto($deClaude));
        // Y son estos: 200 × 1.0375 + 12 × 0.90 = 218.30, menos 5 % (10.92).
        $this->assertSame('218.30', $deClaude->subtotal);
        $this->assertSame('5.00', $deClaude->descuento_porcentaje_aplicado);
        $this->assertTrue($deClaude->aplica_retencion_iva);
        $this->assertSame(CondicionPago::Credito, $deClaude->condicion_operacion);
    }

    /** @return array<string, mixed> lo que tiene que ser igual en los dos */
    private function foto(Dte $dte): array
    {
        $dte = Dte::findOrFail($dte->id);

        return $dte->only([
            'tipo_dte', 'estado', 'ambiente', 'cliente_id', 'cliente_sucursal_id', 'establecimiento_id', 'punto_venta_id',
            'condicion_operacion', 'numero_orden_compra', 'moneda', 'descuento_porcentaje_aplicado', 'total_descuento', 'subtotal',
            'total_gravado', 'iva', 'aplica_retencion_iva', 'iva_retenido', 'total_pagar', 'observaciones',
        ]) + ['lineas' => $dte->lineas->map(fn (DteLinea $l) => $l->only([
            'numero_linea', 'producto_id', 'descripcion', 'cantidad', 'precio_unitario', 'descuento_monto', 'venta_gravada', 'iva_linea', 'total_linea',
        ]))->all()];
    }

    public function test_la_retencion_mira_la_base_ya_descontada_y_no_se_aplica_en_cien_justos(): void
    {
        $this->cliente->update(['es_agente_retencion' => true]);
        $casos = [
            ['100.00', '0', false],
            ['100.01', '0', true],
            // 105.26 menos 5 % son 100.00: no retiene. 105.28 menos 5 % son 100.02: retiene.
            ['105.26', '5', false],
            ['105.28', '5', true],
        ];
        foreach ($casos as $i => [$precio, $descuento, $retiene]) {
            $sala = $this->salaDePrueba(['nombre' => 'Retención '.$i, 'codigo' => null, 'descuento_global_default' => $descuento]);
            $this->leche->update(['precio_unitario' => $precio]);

            $respuesta = $this->dejar(['sala' => 'sala:'.$sala->id, 'productos' => [['producto' => 'leche', 'cantidad' => 1]]]);

            $this->assertSame('hecho', $respuesta['estado'], $respuesta['texto']);
            $dte = Dte::where('cliente_sucursal_id', $sala->id)->sole();
            $this->assertSame($retiene, $dte->aplica_retencion_iva, $precio.' con '.$descuento.' %');
            $this->assertSame($retiene ? '1.00' : '0.00', $dte->iva_retenido);
        }
    }

    public function test_queda_en_borrador_sin_numero_sin_firma_y_sin_hablar_con_nadie(): void
    {
        Http::fake();
        $serie = Correlativo::create([
            'tipo_dte' => '03', 'establecimiento_id' => $this->emisor['estab']->id, 'punto_venta_id' => $this->emisor['pv']->id,
            'ambiente' => '00', 'ultimo_numero' => 41, 'activo' => true,
        ]);

        $this->assertSame('hecho', $this->dejar()['estado']);

        $dte = Dte::sole();
        $this->assertSame(EstadoDte::Borrador, $dte->estado);
        foreach (['numero_control', 'numero_interno', 'numero_sistema', 'codigo_generacion', 'correlativo_id', 'json_generado_path', 'json_firmado_path', 'sello_recepcion', 'created_by'] as $campo) {
            $this->assertNull($dte->{$campo}, $campo);
        }
        $this->assertSame(41, $serie->refresh()->ultimo_numero);
        Http::assertNothingSent();
    }

    public function test_deja_escrito_que_fue_claude_con_lo_que_le_pidieron(): void
    {
        $this->dejar();

        $dte = Dte::sole();
        $marca = $dte->marcaDeClaude;
        $this->assertInstanceOf(Activity::class, $marca);
        $this->assertSame(BorradorDeClaude::BITACORA, $marca->log_name);
        $this->assertNull($marca->causer_id);
        $this->assertSame('haceme un CCF para súper ejemplo centro, 24 de leche y 12 de coco', $marca->getExtraProperty('mensaje'));
        $this->assertNull($marca->getExtraProperty('orden_compra'));
        $this->assertEquals([
            ['producto_id' => $this->leche->id, 'cantidad' => 24], ['producto_id' => $this->coco->id, 'cantidad' => 12],
        ], $marca->getExtraProperty('productos'));
        $this->assertSame($dte->total_pagar, $marca->getExtraProperty('total'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $marca->getExtraProperty('huella'));
        // La marca es del documento: el que se hace a mano no la tiene.
        $this->assertNull((new Dte)->marcaDeClaude);
    }

    public function test_la_respuesta_cuenta_todo_lo_que_quedo_y_lleva_a_la_ficha_por_la_direccion_publica(): void
    {
        config(['app.url' => 'https://facturacion.example.com/']);
        $this->sala->update(['condicion_operacion_default' => CondicionPago::Credito->value]);
        ProductoPrecioCliente::create(['producto_id' => $this->leche->id, 'cliente_id' => $this->cliente->id, 'cliente_sucursal_id' => $this->sala->id, 'precio' => 1.05, 'activo' => true]);

        $respuesta = $this->dejar(['orden_compra' => ' 26120960001726 ']);

        $dte = Dte::sole();
        $this->assertSame([
            'estado' => 'hecho',
            'texto' => implode("\n", [
                'Ya está el borrador.',
                'Cliente: Súper Ejemplo, S.A. de C.V. (NIT 0614-010101-101-1, NRC 123456-7)',
                'Sala: Centro',
                'Orden: 26120960001726',
                'Condición: Crédito',
                '- 12 × Coco 100 g a $0.95 (precio general)',
                '- 24 × Dulce de leche a $1.05 (precio de la sala)',
                'Los precios van sin IVA.',
                'Descuento: 0 %',
                'Retención: no lleva',
                'Total a pagar, con IVA: $41.36',
                'Revisalo y emitilo vos.',
            ]),
            'enlace' => 'https://facturacion.example.com/facturacion/'.$dte->id,
            'preguntas' => [],
        ], $respuesta);
        $this->assertSame('26120960001726', $dte->numero_orden_compra);
    }

    public function test_los_avisos_van_cada_uno_en_su_renglon_y_antes_del_resumen(): void
    {
        $this->pedidoALaFabrica($this->sala, EstadoPedidoSala::Registrado);
        $this->ccf(null, null, EstadoDte::Aceptado, ['numero_control' => 'DTE-03-M001P001-000000000000777']);
        $this->ordenDelCorreo('26120960001726', $this->sala, '37.65');

        $renglones = explode("\n", $this->dejar(['orden_compra' => '26120960001726'])['texto']);

        $this->assertSame('Ya está el borrador.', $renglones[0]);
        $this->assertSame('Ojo: hoy ya salió el CCF 777 para esta sala.', $renglones[1]);
        $this->assertStringStartsWith('Ojo: la sala tiene un pedido que la fábrica todavía no mandó', $renglones[2]);
        $this->assertStringStartsWith('Ojo: la orden que llegó por correo suma $37.65', $renglones[3]);
        $this->assertStringStartsWith('Cliente: ', $renglones[4]);
        $this->assertSame('Revisalo y emitilo vos.', end($renglones));
    }

    public function test_avisa_si_ya_hay_otro_borrador_de_la_misma_sala_con_lo_mismo(): void
    {
        // Dictó mal la orden y pidió la buena antes de eliminar el primero: son dos de una venta.
        $this->dejar(['orden_compra' => '26120960001786']);
        $texto = $this->dejar(['orden_compra' => '26120960001726'])['texto'];

        $this->assertSame(2, Dte::count());
        $this->assertStringContainsString("Ojo: ya hay otro borrador para esta sala con los mismos productos y cantidades, con la orden 26120960001786. Si es la misma venta, hay que eliminar el que sobra en la lista de Facturación y no emitir los dos.\n", $texto);
    }

    public function test_si_la_respuesta_se_perdio_el_mismo_pedido_trae_otra_vez_los_avisos(): void
    {
        $this->ordenDelCorreo('26120960001726', $this->sala, '37.65');
        $avisos = fn (): array => array_values(preg_grep('/^Ojo: /', explode("\n", $this->dejar(['orden_compra' => '26120960001726'])['texto'])));

        $primera = $avisos();
        $this->assertCount(1, $primera);
        $this->assertSame($primera, $avisos());

        // Ya emitido, no hay nada que revisar.
        $this->poner(Dte::sole(), EstadoDte::Aceptado);
        $this->assertSame([], $avisos());
    }

    public function test_si_ese_otro_borrador_es_de_la_oficina_dice_que_se_pregunte(): void
    {
        $this->dejar(['orden_compra' => '26120960001786']);
        Activity::query()->delete();

        $this->assertStringContainsString('y no emitir los dos. No lo dejó Claude: preguntá en la oficina antes de eliminarlo.', $this->dejar(['orden_compra' => '26120960001726'])['texto']);
    }

    public function test_otro_borrador_con_otra_cantidad_otra_sala_o_ya_emitido_no_avisa(): void
    {
        $norte = $this->salaDePrueba(['nombre' => 'Norte', 'codigo' => '0961']);
        $this->dejar(['sala' => 'norte', 'orden_compra' => '26120961000001']);
        $this->dejar(['orden_compra' => '26120960001786', 'productos' => [['producto' => 'coco', 'cantidad' => 12]]]);
        $this->poner(Dte::where('cliente_sucursal_id', $norte->id)->sole(), EstadoDte::Borrador);
        $this->assertStringNotContainsString('otro borrador', $this->dejar(['orden_compra' => '26120960001726'])['texto']);

        $this->poner(Dte::where('numero_orden_compra', '26120960001726')->sole(), EstadoDte::Aceptado);
        $this->assertStringNotContainsString('otro borrador', $this->dejar(['orden_compra' => '26120960001800'])['texto']);
    }

    public function test_un_nombre_con_salto_de_linea_no_parte_su_renglon(): void
    {
        $this->cliente->update(['nombre' => "Súper\nEjemplo"]);
        $this->sala->update(['nombre' => "Sala\r\nCentro"]);
        $this->coco->update(['nombre' => "Coco\nrallado"]);

        $renglones = explode("\n", $this->dejar(['productos' => [['producto' => 'CO-01', 'cantidad' => 3]]])['texto']);
        $this->assertContains('Cliente: Súper Ejemplo (NIT 0614-010101-101-1, NRC 123456-7)', $renglones);
        $this->assertContains('Sala: Sala Centro', $renglones);
        $this->assertContains('- 3 × Coco rallado a $0.95 (precio general)', $renglones);
    }

    public function test_el_resumen_dice_el_descuento_y_la_retencion(): void
    {
        $this->cliente->update(['es_agente_retencion' => true]);
        $this->sala->update(['descuento_global_default' => 5]);

        // 200 × 1.05 = 210.00, menos 5 % = 199.50: retiene 2.00 y se pagan 199.50 + 25.94 − 2.00.
        $texto = $this->dejar(['productos' => [['producto' => 'leche', 'cantidad' => 200]]])['texto'];
        $this->assertStringContainsString("\nDescuento: 5 %\nRetención: $2.00\nTotal a pagar, con IVA: $223.44\n", $texto);
    }

    public function test_los_productos_van_en_el_orden_de_la_hoja_del_cliente(): void
    {
        $this->coco->update(['posicion_oc' => 9]);
        $this->leche->update(['posicion_oc' => 2]);

        $this->dejar(['productos' => [['producto' => 'coco', 'cantidad' => 1], ['producto' => 'leche', 'cantidad' => 1]]]);

        $this->assertSame([$this->leche->id, $this->coco->id], Dte::sole()->lineas->pluck('producto_id')->all());
    }

    // --- Encontrar al cliente ---

    /** @param  list<string>  $opciones */
    private function assertPregunta(array $respuesta, string $campo, string $texto, array $opciones = []): void
    {
        $this->assertSame('falta', $respuesta['estado'], $respuesta['texto']);
        $de = collect($respuesta['preguntas'])->where('campo', $campo)->values();
        $this->assertCount(1, $de, 'No hay una sola pregunta de '.$campo.': '.$respuesta['texto']);
        $this->assertStringContainsString($texto, $de[0]['pregunta']);
        // Sin mirar el orden: el de los nombres con comas depende de la collation de la base.
        $this->assertEqualsCanonicalizing($opciones, array_column($de[0]['opciones'], 'valor'));
        $this->assertStringContainsString($de[0]['pregunta'], $respuesta['texto']);
        $this->assertSame(0, Dte::count(), 'Con una pregunta pendiente no se crea nada.');
    }

    /** @return array<string, array{string}> */
    public static function formasDeDecirElCliente(): array
    {
        return [
            'NIT con guiones' => ['0614-010101-101-1'],
            'NIT sin guiones' => ['06140101011011'],
            'NRC con guion' => ['123456-7'],
            'NRC sin guion' => ['1234567'],
            'nombre completo, sin tildes ni puntos' => ['SUPER EJEMPLO SA DE CV'],
            'nombre comercial' => ['la tiendona de prueba'],
            'unas palabras' => ['ejemplo'],
        ];
    }

    #[DataProvider('formasDeDecirElCliente')]
    public function test_encuentra_al_cliente_como_lo_diga(string $dicho): void
    {
        $this->cliente->update(['nombre_comercial' => 'La Tiendona de Prueba']);
        $this->clienteDePrueba(['nombre' => 'Otro Cliente', 'num_documento' => '0614-020202-102-2', 'nrc' => '765432-1']);

        $respuesta = $this->dejar(['cliente' => $dicho]);

        $this->assertSame('hecho', $respuesta['estado'], $respuesta['texto']);
        $this->assertSame($this->cliente->id, Dte::sole()->cliente_id);
    }

    public function test_con_dos_clientes_parecidos_pregunta_cual_y_la_opcion_elegida_sirve(): void
    {
        $norte = $this->clienteDePrueba(['nombre' => 'Súper Ejemplo del Norte', 'num_documento' => '0614-020202-102-2', 'nrc' => '765432-1']);
        $this->salaDePrueba(['nombre' => 'Centro'], $norte);

        $respuesta = $this->dejar();
        $this->assertPregunta($respuesta, 'cliente', '¿Cuál «súper ejemplo»?', ['cliente:'.$norte->id, 'cliente:'.$this->cliente->id]);
        $this->assertContains('Súper Ejemplo del Norte (NIT 0614-020202-102-2, NRC 765432-1)', array_column($respuesta['preguntas'][0]['opciones'], 'texto'));
        $this->assertNull($respuesta['enlace']);

        $this->assertSame('hecho', $this->dejar(['cliente' => 'cliente:'.$norte->id])['estado']);
        $this->assertSame($norte->id, Dte::sole()->cliente_id);
    }

    public function test_el_nombre_completo_gana_aunque_otro_lo_contenga(): void
    {
        $corto = $this->clienteDePrueba(['nombre' => 'Súper Ejemplo', 'num_documento' => '0614-020202-102-2', 'nrc' => '765432-1']);

        $this->assertSame('hecho', $this->dejar(['sala' => null])['estado']);
        $this->assertSame($corto->id, Dte::sole()->cliente_id);
    }

    public function test_dos_clientes_con_el_mismo_nrc_se_preguntan(): void
    {
        $otro = $this->clienteDePrueba(['nombre' => 'Zeta de Prueba', 'num_documento' => '0614-020202-102-2', 'nrc' => '1234567']);

        $this->assertPregunta($this->dejar(['cliente' => '123456-7']), 'cliente', '¿Cuál', ['cliente:'.$this->cliente->id, 'cliente:'.$otro->id]);
    }

    public function test_ofrece_seis_opciones_como_mucho(): void
    {
        foreach (range(1, 8) as $n) {
            $this->clienteDePrueba(['nombre' => 'Tienda Repetida '.$n]);
        }

        $respuesta = $this->dejar(['cliente' => 'tienda repetida']);
        $this->assertCount(6, $respuesta['preguntas'][0]['opciones']);
        $this->assertSame('¿Cuál «tienda repetida»? Son 8; acá van 6. Si no es ninguna, decime el nombre más completo o el código.', $respuesta['preguntas'][0]['pregunta']);
    }

    public function test_un_cliente_que_no_se_puede_usar_no_deja_lugar_a_uno_parecido(): void
    {
        $exacto = $this->clienteDePrueba(['nombre' => 'Súper Ejemplo', 'num_documento' => '0614-020202-102-2', 'nrc' => '765432-1', 'activo' => false]);
        $this->assertPregunta($this->dejar(), 'cliente', 'está inactivo en Clientes.');

        $exacto->update(['activo' => true, 'tipo_cliente' => TipoCliente::ConsumidorFinal->value]);
        $this->assertPregunta($this->dejar(), 'cliente', 'no es contribuyente: no lleva crédito fiscal.');
        $this->assertPregunta($this->dejar(['cliente' => 'cliente:'.$exacto->id]), 'cliente', 'no es contribuyente');
    }

    public function test_el_cliente_que_no_esta_se_dice_y_no_se_inventa(): void
    {
        $borrado = $this->clienteDePrueba(['nombre' => 'Cliente Borrado']);
        $borrado->delete();

        foreach (['no existe', 'cliente borrado', 'cliente:'.$borrado->id, 'cliente:999999', '¿?', 'de la'] as $dicho) {
            $this->assertPregunta($this->dejar(['cliente' => $dicho]), 'cliente', 'No encontré un cliente activo y contribuyente que se llame «'.$dicho.'».');
        }
    }

    public function test_un_nombre_que_solo_empieza_igual_se_pregunta_y_no_se_elige(): void
    {
        $rosales = $this->clienteDePrueba(['nombre' => 'Rosales e Hijos', 'num_documento' => '0614-020202-102-2', 'nrc' => '765432-1']);
        $this->assertPregunta($this->dejar(['cliente' => 'rosa', 'sala' => null]), 'cliente', '¿Cuál «rosa»?', ['cliente:'.$rosales->id]);

        // Un producto apagado tampoco deja lugar a otra palabra: «coco» no es «Cocoa».
        $this->coco->update(['activo' => false]);
        $cocoa = Producto::factory()->create(['codigo' => 'CC-01', 'nombre' => 'Cocoa en polvo 100 g', 'precio_unitario' => 4]);
        $this->assertPregunta($this->dejar(), 'productos.1', '«Coco 100 g (CO-01)» está inactivo en Productos.');
        $this->coco->delete();
        $this->assertPregunta($this->dejar(), 'productos.1', '¿Cuál «coco»?', ['producto:'.$cocoa->id]);
    }

    public function test_si_lo_dicho_como_cliente_es_una_sala_pide_tambien_el_cliente(): void
    {
        $this->salaDePrueba(['nombre' => 'Lourdes', 'codigo' => '0101']);

        $this->assertPregunta($this->dejar(['cliente' => 'la de lourdes', 'sala' => null]), 'cliente', 'Si es el nombre de una sala, decime también de qué cliente es.');
    }

    // --- Encontrar la sala ---

    public function test_la_sala_se_pregunta_si_no_se_dijo_y_el_cliente_tiene_salas(): void
    {
        $norte = $this->salaDePrueba(['nombre' => 'Norte', 'codigo' => null]);
        $this->salaDePrueba(['nombre' => 'Cerrada', 'activo' => false]);
        $this->salaDePrueba(['nombre' => 'Sin crédito fiscal', 'permite_ccf' => false]);

        $respuesta = $this->dejar(['sala' => null]);
        $this->assertPregunta($respuesta, 'sala', '¿Para qué sala de Súper Ejemplo, S.A. de C.V.?', ['sala:'.$this->sala->id, 'sala:'.$norte->id]);
        $this->assertSame(['Centro (0960)', 'Norte'], array_column($respuesta['preguntas'][0]['opciones'], 'texto'));
    }

    public function test_un_cliente_sin_salas_activas_se_factura_sin_sala(): void
    {
        $this->sala->update(['activo' => false]);

        $respuesta = $this->dejar(['sala' => null]);
        $this->assertSame('hecho', $respuesta['estado'], $respuesta['texto']);
        $this->assertNull(Dte::sole()->cliente_sucursal_id);
        $this->assertStringNotContainsString('sala', $respuesta['texto']);
    }

    /** @return array<string, array{string, string}> */
    public static function codigosDeSala(): array
    {
        return ['guardado con cero' => ['0960', '960'], 'guardado sin cero' => ['960', '0960']];
    }

    #[DataProvider('codigosDeSala')]
    public function test_la_sala_se_encuentra_por_su_codigo_con_o_sin_el_cero(string $guardado, string $dicho): void
    {
        $this->sala->update(['codigo' => $guardado]);
        $this->salaDePrueba(['nombre' => 'Norte', 'codigo' => '0961']);

        $this->assertSame('hecho', $this->dejar(['sala' => $dicho])['estado']);
        $this->assertSame($this->sala->id, Dte::sole()->cliente_sucursal_id);
    }

    /** @return array<string, array{string, bool}> lo que se dijo y si alcanza para elegirla */
    public static function formasDeDecirLaSala(): array
    {
        return [
            'con «sala»' => ['sala lourdes', true],
            'con «pa la de»' => ['pa la de lourdes', true],
            'su código y otra palabra' => ['la 0109', false],
            'su código sin el cero' => ['sala 109', false],
            'el texto de una opción' => ['Lourdes (0109)', false],
            'con el nombre del cliente' => ['súper ejemplo lourdes', false],
        ];
    }

    #[DataProvider('formasDeDecirLaSala')]
    public function test_la_sala_se_encuentra_o_se_ofrece_como_la_diga(string $dicho, bool $alcanza): void
    {
        $lourdes = $this->salaDePrueba(['nombre' => 'Lourdes', 'codigo' => '0109']);
        $this->salaDePrueba(['nombre' => 'Norte', 'codigo' => '0961']);

        $respuesta = $this->dejar(['sala' => $dicho]);
        if ($alcanza) {
            $this->assertSame('hecho', $respuesta['estado'], $respuesta['texto']);
            $this->assertSame($lourdes->id, Dte::sole()->cliente_sucursal_id);

            return;
        }
        $this->assertPregunta($respuesta, 'sala', 'que se llame «'.$dicho.'». ¿Es alguna de estas opciones?', ['sala:'.$lourdes->id]);
        $this->assertStringNotContainsString('cargala', $respuesta['texto']);
    }

    public function test_la_sala_que_no_calza_se_pregunta_o_se_dice_por_que_no(): void
    {
        $uno = $this->salaDePrueba(['nombre' => 'Feria Uno', 'codigo' => '0001']);
        $dos = $this->salaDePrueba(['nombre' => 'Feria Dos', 'codigo' => '0002']);
        $this->assertPregunta($this->dejar(['sala' => 'feria']), 'sala', '¿Cuál «feria»?', ['sala:'.$dos->id, 'sala:'.$uno->id]);

        // «Feria Uno Alta» no se elige sola cuando la que se nombró está apagada.
        $uno->update(['activo' => false]);
        $this->salaDePrueba(['nombre' => 'Feria Uno Alta', 'codigo' => '0003']);
        $this->assertPregunta($this->dejar(['sala' => 'feria uno']), 'sala', '«Feria Uno (0001)» está inactiva');

        $dos->update(['permite_ccf' => false]);
        $this->assertPregunta($this->dejar(['sala' => 'sala:'.$dos->id]), 'sala', 'no permite crédito fiscal');

        $dos->delete();
        $this->assertPregunta($this->dejar(['sala' => 'sala:'.$dos->id]), 'sala', 'No encontré una sala activa de');

        $ajena = $this->salaDePrueba(['nombre' => 'Ajena'], $this->clienteDePrueba(['nombre' => 'Otro Cliente']));
        $this->assertPregunta($this->dejar(['sala' => 'sala:'.$ajena->id]), 'sala', 'No encontré una sala activa de');
        $this->assertPregunta($this->dejar(['sala' => 'ajena']), 'sala', 'No encontré una sala activa de');
    }

    // --- Encontrar los productos y su precio ---

    /** @return array<string, array{string}> */
    public static function formasDeDecirElProducto(): array
    {
        return [
            'código' => ['co-01'], 'nombre completo' => ['COCO 100G'], 'una palabra' => ['cocos'], 'código de barras' => ['7400000000024'],
        ];
    }

    #[DataProvider('formasDeDecirElProducto')]
    public function test_encuentra_el_producto_como_lo_diga(string $dicho): void
    {
        $this->coco->update(['codigo_barra' => '7400000000024']);

        $this->assertSame('hecho', $this->dejar(['productos' => [['producto' => $dicho, 'cantidad' => 3]]])['estado']);
        $this->assertSame([$this->coco->id], Dte::sole()->lineas->pluck('producto_id')->all());
    }

    /** @return array<string, array{string, string}> */
    public static function plurales(): array
    {
        return [
            'dicho en plural' => ['Turrón de maní', 'turrones de maní'],
            'guardado en plural' => ['Turrones de maní', 'turrón'],
            'con ene' => ['Marañón confitado', 'marañones'],
            'termina en e' => ['Dulce surtido', 'dulces surtidos'],
            'abreviado' => ['Dulce de tamarindo', 'dulce d tamarindo'],
        ];
    }

    #[DataProvider('plurales')]
    public function test_el_plural_no_cambia_el_producto(string $nombre, string $dicho): void
    {
        $producto = Producto::factory()->create(['codigo' => 'ZZ-01', 'nombre' => $nombre, 'precio_unitario' => 2]);

        $respuesta = $this->dejar(['productos' => [['producto' => $dicho, 'cantidad' => 3]]]);
        $this->assertSame('hecho', $respuesta['estado'], $respuesta['texto']);
        $this->assertSame([$producto->id], Dte::sole()->lineas->pluck('producto_id')->all());
    }

    public function test_si_no_lo_encuentra_ofrece_los_que_comparten_una_palabra_y_primero_los_mas_parecidos(): void
    {
        $otros = [];
        foreach (range(1, 7) as $n) {
            $otros[] = Producto::factory()->create(['codigo' => 'AA-'.$n, 'nombre' => 'Almendra rayada '.$n, 'precio_unitario' => 1])->id;
        }
        $pedir = fn (string $dicho) => $this->dejar(['productos' => [['producto' => $dicho, 'cantidad' => 1]]]);

        // El peso solo no hace parecido a otro producto, ni una palabra de una o dos letras.
        foreach (['coco 100 gramos', 'bolsas de coco', 'Coco 100 g (CO-01)'] as $dicho) {
            $this->assertPregunta($pedir($dicho), 'productos.0', 'No encontré un producto activo que se llame «'.$dicho.'». ¿Es alguna de estas opciones?', ['producto:'.$this->coco->id]);
        }

        $exacto = Producto::factory()->create(['codigo' => 'ZZ-02', 'nombre' => 'Zapote con almendra rayada', 'precio_unitario' => 1]);
        $respuesta = $pedir('zapote almendra rayada molida');
        $this->assertSame('producto:'.$exacto->id, $respuesta['preguntas'][0]['opciones'][0]['valor']);
        $this->assertStringContainsString('Son 8; acá van 6.', $respuesta['texto']);

        $this->assertPregunta($pedir('guayaba'), 'productos.0', 'No encontré un producto activo que se llame «guayaba». Revisá el nombre o cargalo en Productos.');
    }

    public function test_el_producto_que_no_calza_se_pregunta_o_se_dice_por_que_no(): void
    {
        $grande = Producto::factory()->create(['codigo' => 'CO-02', 'nombre' => 'Coco 250 g', 'precio_unitario' => 2]);
        $pedir = fn (string $dicho) => $this->dejar(['productos' => [['producto' => 'leche', 'cantidad' => 1], ['producto' => $dicho, 'cantidad' => 1]]]);

        $respuesta = $pedir('coco');
        $this->assertPregunta($respuesta, 'productos.1', '¿Cuál «coco»?', ['producto:'.$this->coco->id, 'producto:'.$grande->id]);
        $this->assertSame('No lo hice todavía. 1) ¿Cuál «coco»? Coco 100 g (CO-01) / Coco 250 g (CO-02).', $respuesta['texto']);

        // Un número distinto es otro producto: «coco 1000 g» no es «coco 100 g».
        $this->assertPregunta($pedir('coco 1000 g'), 'productos.1', 'No encontré un producto activo que se llame «coco 1000 g».', ['producto:'.$this->coco->id, 'producto:'.$grande->id]);

        $grande->update(['activo' => false]);
        $this->assertPregunta($pedir('coco 250 g'), 'productos.1', '«Coco 250 g (CO-02)» está inactivo en Productos.');

        $grande->delete();
        $this->assertPregunta($pedir('coco 250 g'), 'productos.1', 'No encontré un producto activo que se llame «coco 250 g».', ['producto:'.$this->coco->id]);
        // Una referencia que ya no está no se busca como palabras.
        $this->assertPregunta($pedir('producto:'.$grande->id), 'productos.1', 'No encontré un producto activo que se llame «producto:'.$grande->id.'».');
    }

    public function test_un_producto_sin_precio_no_se_factura(): void
    {
        foreach ([null, '0.0000'] as $precio) {
            Producto::whereKey($this->coco->id)->update(['precio_unitario' => $precio ?? 0]);
            if ($precio === null) {
                ProductoPrecioCliente::create(['producto_id' => $this->coco->id, 'cliente_id' => $this->cliente->id, 'precio' => 0, 'activo' => true]);
            }
            $this->assertPregunta($this->dejar(), 'productos.1', '«Coco 100 g» no tiene precio para este cliente. Cargalo en Productos y volvé a pedirlo.');
        }
    }

    public function test_el_mismo_producto_en_dos_renglones_pregunta_cuantos_son(): void
    {
        $respuesta = $this->dejar(['productos' => [['producto' => 'coco', 'cantidad' => 3], ['producto' => 'CO-01', 'cantidad' => 4]]]);

        $this->assertPregunta($respuesta, 'productos.1', '«Coco 100 g» viene dos veces. ¿Cuántos son en total?');
    }

    public function test_el_precio_que_se_dijo_se_compara_con_todos_los_decimales_y_nunca_se_guarda(): void
    {
        $this->coco->update(['precio_unitario' => 1.0375]);
        $con = fn (mixed $precio) => ['productos' => [['producto' => 'coco', 'cantidad' => 10, 'precio' => $precio]]];

        $this->assertPregunta($this->dejar($con('1.04')), 'productos.0', 'Dijiste $1.04 para «Coco 100 g» y en el sistema está a $1.0375 sin IVA (precio general).');

        $this->assertSame('hecho', $this->dejar($con(1.0375))['estado']);
        $this->assertSame('1.037500', Dte::sole()->lineas->sole()->precio_unitario);
    }

    public function test_todas_las_dudas_salen_en_una_sola_respuesta(): void
    {
        $this->sala->update(['requiere_orden_compra' => true]);

        $respuesta = $this->dejar(['productos' => [
            ['producto' => 'dulce de leche', 'cantidad' => 1, 'precio' => '1.10'], ['producto' => 'no existe', 'cantidad' => 1],
        ]]);

        $this->assertSame(['productos.0', 'productos.1', 'orden_compra'], array_column($respuesta['preguntas'], 'campo'));
        foreach (['1) ', '2) ', '3) '] as $numero) {
            $this->assertStringContainsString($numero, $respuesta['texto']);
        }
        $this->assertSame(0, Dte::count());
    }

    public function test_sin_saber_el_cliente_igual_dice_los_productos_que_no_encontro(): void
    {
        $respuesta = $this->dejar(['cliente' => 'no existe', 'productos' => [['producto' => 'tampoco', 'cantidad' => 1]]]);

        $this->assertSame(['cliente', 'productos.0'], array_column($respuesta['preguntas'], 'campo'));
    }

    // --- La orden de compra y el emisor ---

    private function ordenDelCorreo(string $numero, ClienteSucursal $sala, ?string $total = '22.90', string $creada = '2026-12-19', bool $leida = true, ?array $lineas = null): OrdenCompraRecibida
    {
        return OrdenCompraRecibida::create([
            'numero' => $leida ? $numero : null, 'sala_codigo' => $sala->codigo, 'cliente_sucursal_id' => $sala->id, 'fecha_creacion' => $creada, 'total' => $total, 'lineas' => $lineas,
            'pdf_path' => 'ppq/ordenes-compra/'.$numero.'.pdf', 'pdf_hash' => hash('sha256', $numero), 'gmail_message_id' => 'm-'.$numero, 'estado' => $leida ? OrdenCompraRecibida::LEIDA : OrdenCompraRecibida::SIN_LEER,
        ]);
    }

    public function test_si_falta_la_orden_ofrece_las_del_correo_de_esa_sala(): void
    {
        $this->cliente->update(['requiere_orden_compra' => true]);
        $this->ordenDelCorreo('26120961000001', $this->salaDePrueba(['nombre' => 'Norte', 'codigo' => '0961']));
        $this->assertPregunta($this->dejar(), 'orden_compra', '¿Qué orden de compra lleva? No hay ninguna del correo sin facturar para esta sala.');

        $this->ordenDelCorreo('26120960001726', $this->sala);
        $respuesta = $this->dejar();
        $this->assertPregunta($respuesta, 'orden_compra', '¿Qué orden de compra lleva?', ['26120960001726']);
        $this->assertSame('26120960001726 · Creada 19/12/2026 · $22.90 sin IVA', $respuesta['preguntas'][0]['opciones'][0]['texto']);

        $this->assertSame('hecho', $this->dejar(['orden_compra' => '26120960001726'])['estado']);
        $this->assertSame('26120960001726', Dte::sole()->numero_orden_compra);
    }

    public function test_la_orden_que_no_cuadra_frena_en_vez_de_avisar(): void
    {
        $this->sala->update(['requiere_orden_compra' => true]);

        $this->assertPregunta($this->dejar(['orden_compra' => 'A-123']), 'orden_compra', 'tiene caracteres que no son números. Si está bien así, hacelo por la pantalla.');
        $this->assertPregunta($this->dejar(['orden_compra' => '26120961000001']), 'orden_compra', 'es de la sala 0961');

        $this->sala->update(['codigo' => null]);
        $this->assertPregunta($this->dejar(['orden_compra' => '26120960001726']), 'orden_compra', 'no tiene cargado su código de sala');
        // Falta la orden y además la sala no tiene código: las dos en la misma vuelta.
        $this->assertCount(2, $this->dejar()['preguntas']);
    }

    public function test_avisa_si_la_orden_del_correo_suma_otra_cosa_y_lo_deja_igual(): void
    {
        // Dictó 24 de leche y la orden trae 25: 25 × 1.05 + 12 × 0.95 = 37.65.
        $this->ordenDelCorreo('26120960001726', $this->sala, '37.65');

        $respuesta = $this->dejar(['orden_compra' => '26120960001726']);
        $this->assertSame('hecho', $respuesta['estado'], $respuesta['texto']);
        $this->assertStringContainsString('Ojo: la orden que llegó por correo suma $37.65 y este borrador $36.60, los dos sin IVA y antes del descuento.', $respuesta['texto']);
    }

    public function test_si_la_orden_del_correo_trae_otros_productos_dice_cuales_y_lo_deja_igual(): void
    {
        // Trae las cantidades al revés de como se dictaron.
        $lineas = [];
        foreach ([['dulce de leche', '7400000000011', '12.000', '1.0500'], ['cocada', '7400000000028', '24.000', '1.0000']] as $i => [$nombre, $barra, $cantidad, $precio]) {
            $producto = Producto::factory()->create(['codigo' => 'ORD-'.$i, 'codigo_barra' => $barra, 'nombre' => 'Prueba '.$nombre, 'precio_unitario' => $precio]);
            $lineas[] = ['codigo' => $barra, 'articulo' => 'CORTADO', 'cantidad' => $cantidad, 'precio' => $precio, 'total' => bcmul($cantidad, $precio, 2)];
        }
        $this->ordenDelCorreo('26120960001726', $this->sala, '36.60', lineas: $lineas);
        $productos = fn (int $leche, int $cocada): array => [['producto' => 'ORD-0', 'cantidad' => $leche], ['producto' => 'ORD-1', 'cantidad' => $cocada]];

        $respuesta = $this->dejar(['orden_compra' => '26120960001726', 'productos' => $productos(24, 12)]);
        $this->assertSame('hecho', $respuesta['estado'], $respuesta['texto']);
        $this->assertStringContainsString("Ojo: la orden de compra no es igual a este borrador. Prueba cocada: orden 24, borrador 12. Prueba dulce de leche: orden 12, borrador 24. La orden suma \$36.60 y este borrador \$37.20, sin IVA y antes del descuento.\n", $respuesta['texto']);
        Dte::sole()->delete();

        $this->assertStringNotContainsString('Ojo', $this->dejar(['orden_compra' => '26120960001726', 'productos' => $productos(12, 24)])['texto']);
    }

    public function test_la_orden_cabal_leida_de_su_pdf_no_avisa_aunque_haya_descuento_e_iva(): void
    {
        $sala = $this->salaDePrueba(['nombre' => 'Colinas', 'codigo' => '0917', 'descuento_global_default' => 5]);
        $orden = (new OrdenCompraParser)->desdeTexto(OrdenCompraParserTest::textoEdi());
        $this->ordenDelCorreo($orden['numero'], $sala, $orden['total']);
        $productos = [];
        foreach (OrdenCompraParserTest::LINEAS_EDI as $i => [$barra, $nombre, $precio, $cantidad]) {
            Producto::factory()->create(['codigo' => 'EDI-'.$i, 'codigo_barra' => $barra, 'nombre' => $nombre, 'precio_unitario' => $precio]);
            $productos[] = ['producto' => $barra, 'cantidad' => (int) $cantidad];
        }

        $respuesta = $this->dejar(['sala' => 'colinas', 'orden_compra' => $orden['numero'], 'productos' => $productos]);
        $this->assertSame('hecho', $respuesta['estado'], $respuesta['texto']);
        $this->assertStringNotContainsString('Ojo', $respuesta['texto']);
        // La orden dice 77.94. Con el 5 % menos y el IVA, el CCF se paga a otro monto.
        $this->assertSame(['77.94', '83.67'], [Dte::sole()->subtotal, Dte::sole()->total_pagar]);
    }

    /** @return array<string, array{string, int, string}> precio, cantidad de cada producto y total de la orden */
    public static function ordenesDeTreintaRenglones(): array
    {
        return [
            // 2 × 1.0375 = 2.075: cada renglón del CCF queda en 2.08.
            'sumada ya redondeada' => ['1.0375', 2, '62.40'],
            'sumada con todos los decimales' => ['1.0375', 2, '62.25'],
            'de algo muy barato' => ['0.1050', 10, '31.50'],
        ];
    }

    #[DataProvider('ordenesDeTreintaRenglones')]
    public function test_con_treinta_renglones_el_redondeo_no_avisa_y_una_unidad_de_menos_si(string $precio, int $cantidad, string $total): void
    {
        $this->sala->update(['descuento_global_default' => 5]);
        $this->ordenDelCorreo('26120960001726', $this->sala, $total);
        $productos = [];
        foreach (range(1, 30) as $n) {
            Producto::factory()->create(['codigo' => 'ZZ-'.$n, 'nombre' => 'Dulce surtido '.$n, 'precio_unitario' => $precio]);
            $productos[] = ['producto' => 'ZZ-'.$n, 'cantidad' => $cantidad];
        }

        $cabal = $this->dejar(['orden_compra' => '26120960001726', 'productos' => $productos]);
        $this->assertSame('hecho', $cabal['estado'], $cabal['texto']);
        $this->assertStringNotContainsString('Ojo', $cabal['texto']);
        Dte::sole()->delete();

        $productos[7]['cantidad']--;
        $this->assertStringContainsString('Ojo: la orden que llegó por correo suma $'.$total, $this->dejar(['orden_compra' => '26120960001726', 'productos' => $productos])['texto']);
    }

    public function test_si_la_orden_no_llego_por_correo_avisa_cual_de_esa_sala_falta_facturar(): void
    {
        $this->ordenDelCorreo('26120960001726', $this->sala, '22.90', '2026-12-18');
        $this->ordenDelCorreo('26120960005480', $this->sala, null);

        // Dos números cambiados de lugar: nombra la que se le parece, aunque no sea la más nueva.
        $respuesta = $this->dejar(['orden_compra' => '26120960001762']);
        $this->assertSame('hecho', $respuesta['estado'], $respuesta['texto']);
        $this->assertStringContainsString('Ojo: la orden 26120960001762 no está entre las que se pudieron leer del correo. De esta sala está sin facturar la 26120960001726 (creada 18/12/2026 · $22.90 sin IVA) y 1 más. Si está mal dictada, hay que eliminar este borrador en la lista de Facturación y hacerlo de nuevo.', $respuesta['texto']);
        Dte::sole()->delete();

        // Si ninguna se le parece más que otra, la más nueva.
        $this->assertStringContainsString('está sin facturar la 26120960005480 (creada 19/12/2026) y 1 más.', $this->dejar(['orden_compra' => 'PEDIDO-9'])['texto']);
    }

    public function test_con_un_cero_de_menos_nombra_la_misma_orden_y_no_otra_igual_de_parecida(): void
    {
        $this->ordenDelCorreo('26120960000990', $this->sala, creada: '2026-12-18');
        $this->ordenDelCorreo('26120960001990', $this->sala);

        $this->assertStringContainsString('está sin facturar la 26120960000990 (creada 18/12/2026 · $22.90 sin IVA) y 1 más.', $this->dejar(['orden_compra' => '2612096000990'])['texto']);
    }

    public function test_la_que_llego_por_correo_y_quedo_sin_leer_no_se_da_por_no_llegada(): void
    {
        $this->ordenDelCorreo('26120960001726', $this->sala, null, leida: false);
        $this->ordenDelCorreo('26120960001500', $this->sala);

        $this->assertStringContainsString('Ojo: la orden 26120960001726 no está entre las que se pudieron leer del correo.', $this->dejar(['orden_compra' => '26120960001726'])['texto']);
    }

    public function test_la_del_correo_que_ya_se_facturo_con_un_cero_menos_no_se_da_por_sin_facturar(): void
    {
        $this->sala->update(['codigo' => '0104', 'requiere_orden_compra' => true]);
        $this->ordenDelCorreo('26120104000990', $this->sala);
        $this->ccf('2612010400990', null, EstadoDte::Aceptado, ['fecha_emision' => '2026-12-19']);

        $this->assertFrena($this->dejar(), 'orden_compra', 'No hay ninguna del correo sin facturar para esta sala.', null, 1);
        $respuesta = $this->dejar(['orden_compra' => '26120104001500']);
        $this->assertSame('hecho', $respuesta['estado'], $respuesta['texto']);
        $this->assertStringNotContainsString('Ojo', $respuesta['texto']);
    }

    public function test_sin_nada_que_comparar_con_el_correo_no_avisa(): void
    {
        // La sala no tiene órdenes del correo; las de otra sala o ya facturadas no cuentan.
        $norte = $this->salaDePrueba(['nombre' => 'Norte', 'codigo' => '0961']);
        $this->ordenDelCorreo('26120961000001', $norte);
        $this->ordenDelCorreo('26120960000001', $this->sala);
        $this->ccf('26120960000001', null, EstadoDte::Aceptado, ['fecha_emision' => '2026-12-19']);
        $this->assertStringNotContainsString('Ojo', $this->dejar(['orden_compra' => '26120960001726'])['texto']);
        Dte::latest('id')->first()->delete();

        // Llegó, pero de su PDF no se pudo leer el total.
        $this->ordenDelCorreo('26120960001726', $this->sala, null);
        $this->assertStringNotContainsString('Ojo', $this->dejar(['orden_compra' => '26120960001726'])['texto']);
        Dte::latest('id')->first()->delete();

        // Sin orden dicha no hay qué comparar, aunque quede alguna sin facturar.
        $this->assertStringNotContainsString('Ojo', $this->dejar()['texto']);
    }

    public function test_si_se_exige_la_orden_los_espacios_y_guiones_no_cuentan_y_queda_limpia(): void
    {
        $this->sala->update(['requiere_orden_compra' => true]);
        $usada = $this->ccf('26120960000990', null, EstadoDte::Aceptado);
        $this->assertFrena($this->dejar(['orden_compra' => '2612 0960-000990']), 'orden_compra', 'La orden 26120960000990 ya está en ', $this->ficha($usada), 1);

        $respuesta = $this->dejar(['orden_compra' => '2612 0960-001726']);
        $this->assertSame('hecho', $respuesta['estado'], $respuesta['texto']);
        $this->assertSame('26120960001726', Dte::latest('id')->first()->numero_orden_compra);
        // Dicha limpia es el mismo pedido, no otro.
        $this->assertSame('ya_estaba', $this->dejar(['orden_compra' => '26120960001726'])['estado']);
    }

    /** @return array<string, array{string}> */
    public static function ordenesConAlgoDespues(): array
    {
        return [
            'una barra' => ['26120104000990/1'],
            'un guion' => ['26120104000990-2'],
            'un decimal' => ['26120104000990.0'],
            'otro número' => ['26120104000990 1'],
            'dos órdenes juntas' => ['2612010493857, 58'],
        ];
    }

    #[DataProvider('ordenesConAlgoDespues')]
    public function test_lo_que_va_despues_de_la_orden_no_se_le_pega_y_pregunta(string $dicha): void
    {
        $this->sala->update(['codigo' => '0104', 'requiere_orden_compra' => true]);
        $this->ccf('26120104000990', null, EstadoDte::Aceptado);

        $this->assertFrena($this->dejar(['orden_compra' => $dicha]), 'orden_compra', 'La orden de compra «'.$dicha.'» tiene caracteres que no son números.', null, 1);
    }

    /** @return array<string, array{string}> */
    public static function ordenesPartidas(): array
    {
        return [
            'cada parte aparte' => ['# 2612 0104 00 0990.'],
            'el año y el mes aparte' => ['26/12/0104/000990'],
            'con la raya del celular' => ['2612 – 0104 – 000990'],
        ];
    }

    #[DataProvider('ordenesPartidas')]
    public function test_los_signos_entre_las_partes_de_la_orden_no_la_cambian(string $dicha): void
    {
        $this->sala->update(['codigo' => '0104', 'requiere_orden_compra' => true]);
        $usada = $this->ccf('26120104000990', null, EstadoDte::Aceptado);

        $this->assertFrena($this->dejar(['orden_compra' => $dicha]), 'orden_compra', 'La orden 26120104000990 ya está en ', $this->ficha($usada), 1);
    }

    public function test_si_no_se_exige_la_orden_queda_escrita_como_se_dijo(): void
    {
        $this->dejar(['orden_compra' => '2612 0960-001726']);

        $this->assertSame('2612 0960-001726', Dte::sole()->numero_orden_compra);
    }

    public function test_sin_un_punto_de_venta_claro_no_crea_nada(): void
    {
        config(['dte.punto_venta_predeterminado' => 'P999']);
        $this->assertPregunta($this->dejar(), 'sistema', 'El punto de venta predeterminado configurado ("P999") no existe');

        config(['dte.punto_venta_predeterminado' => '']);
        PuntoVenta::create(['establecimiento_id' => $this->emisor['estab']->id, 'codigo' => 'P002', 'nombre' => 'Caja 2', 'activo' => true]);
        $this->assertPregunta($this->dejar(), 'sistema', 'No se sabe con qué punto de venta facturar');
    }

    // --- No duplicar ---

    /** Un CCF hecho por la oficina para esa sala. */
    private function ccf(?string $orden = null, ?ClienteSucursal $sala = null, EstadoDte $estado = EstadoDte::Borrador, array $datos = []): Dte
    {
        $sala ??= $this->sala;
        $borradores = app(DteBorradorService::class);
        $dte = $borradores->crearBorrador([
            'tipo_dte' => TipoDte::CreditoFiscal->value, 'cliente_id' => $sala->cliente_id, 'cliente_sucursal_id' => $sala->id,
            'establecimiento_id' => $this->emisor['estab']->id, 'punto_venta_id' => $this->emisor['pv']->id, 'numero_orden_compra' => $orden,
        ]);
        $borradores->establecerCantidadProducto($dte, $this->leche, 1);

        return $this->poner($dte, $estado, $datos);
    }

    private function assertFrena(array $respuesta, string $campo, string $texto, ?string $enlace, int $documentos): void
    {
        $this->assertSame('falta', $respuesta['estado'], $respuesta['texto']);
        $this->assertSame([$campo], array_column($respuesta['preguntas'], 'campo'));
        $this->assertSame([], $respuesta['preguntas'][0]['opciones']);
        $this->assertStringContainsString($texto, $respuesta['preguntas'][0]['pregunta']);
        $this->assertSame($enlace, $respuesta['enlace']);
        $this->assertSame($documentos, Dte::count());
    }

    private function ficha(Dte $dte): string
    {
        return rtrim(config('app.url'), '/').'/facturacion/'.$dte->id;
    }

    public function test_el_mismo_pedido_dos_veces_deja_un_solo_documento_y_el_mismo_enlace(): void
    {
        $primero = $this->dejar();
        // Las mismas cosas dichas de otra forma y en otro orden siguen siendo el mismo pedido.
        $segundo = $this->dejar(['mensaje' => 'otra vez', 'cliente' => '06140101011011', 'sala' => '960', 'productos' => [
            ['producto' => 'CO-01', 'cantidad' => 12, 'precio' => '0.95'], ['producto' => 'leche', 'cantidad' => 24],
        ]]);

        $this->assertSame('ya_estaba', $segundo['estado'], $segundo['texto']);
        $this->assertSame($primero['enlace'], $segundo['enlace']);
        $this->assertStringStartsWith('Ese ya estaba hecho y sigue en borrador.'."\n".'Cliente: Súper Ejemplo', $segundo['texto']);
        $this->assertStringEndsWith("\nSi es otra venta, hacela por la pantalla.\nSi es esta, falta revisarlo y emitirlo.", $segundo['texto']);
        $this->assertSame([], $segundo['preguntas']);
        $this->assertSame(1, Dte::count());
        $this->assertSame(1, Activity::where('log_name', BorradorDeClaude::BITACORA)->count());

        $this->poner(Dte::sole(), EstadoDte::Aceptado);
        $tercero = $this->dejar();
        $this->assertSame('ya_estaba', $tercero['estado']);
        $this->assertStringStartsWith("Ese ya estaba hecho y está aceptado.\n", $tercero['texto']);
        $this->assertStringEndsWith('Si es otra venta, hacela por la pantalla.', $tercero['texto']);
        $this->assertSame(1, Dte::count());
    }

    public function test_si_se_elimino_o_paso_un_dia_se_puede_volver_a_pedir(): void
    {
        $this->dejar();
        Dte::sole()->delete();

        $this->assertSame('hecho', $this->dejar()['estado']);
        $this->poner(Dte::sole(), EstadoDte::Aceptado);

        $this->travel(25)->hours();
        $this->assertSame('hecho', $this->dejar()['estado']);
        $this->assertSame(2, Dte::count());
    }

    public function test_si_el_rechazado_ya_se_rehizo_el_mismo_pedido_devuelve_el_que_vale(): void
    {
        $this->dejar();
        $rechazado = $this->poner(Dte::sole(), EstadoDte::Rechazado);
        $copia = $this->poner(app(DteBorradorService::class)->duplicarCcf($rechazado), EstadoDte::Aceptado);

        $this->travel(23)->hours();
        $respuesta = $this->dejar();
        $this->assertSame(['ya_estaba', $this->ficha($copia)], [$respuesta['estado'], $respuesta['enlace']], $respuesta['texto']);

        // La copia también se rechazó y se volvió a duplicar.
        $this->poner($copia, EstadoDte::Rechazado);
        $segunda = $this->poner(app(DteBorradorService::class)->duplicarCcf($copia), EstadoDte::Aceptado);
        $this->assertSame($this->ficha($segunda), $this->dejar()['enlace']);
        $this->assertSame(3, Dte::count());
    }

    public function test_el_mismo_pedido_no_devuelve_el_documento_de_otro_ambiente(): void
    {
        $this->dejar();
        config(['dte.ambiente' => '01']);

        $respuesta = $this->dejar();
        $this->assertSame('hecho', $respuesta['estado'], $respuesta['texto']);
        $this->assertSame(2, Dte::count());
    }

    public function test_un_borrador_abierto_de_esa_sala_frena_sea_de_quien_sea(): void
    {
        $aMano = $this->ccf();
        $frenoAjeno = $this->dejar();
        $this->assertFrena($frenoAjeno, 'duplicado', 'Ya hay un CCF en borrador para Súper Ejemplo, S.A. de C.V., sala Centro', $this->ficha($aMano), 1);
        $this->assertStringContainsString('No lo dejó Claude: preguntá en la oficina antes de eliminarlo.', $frenoAjeno['texto']);
        $aMano->delete();

        // El de Claude con otra cantidad: no es el mismo pedido, pero el primero sigue abierto.
        $this->dejar();
        $freno = $this->dejar(['productos' => [['producto' => 'coco', 'cantidad' => 99]]]);
        $this->assertFrena($freno, 'duplicado', 'Ya hay un CCF en borrador', $this->ficha(Dte::sole()), 1);
        $this->assertStringNotContainsString('No lo dejó Claude', $freno['texto']);
        // «Editar» está en la ficha; «Eliminar», solo en la lista.
        foreach (['corregilo con «Editar»', 'eliminalo en la lista de Facturación'] as $salida) {
            $this->assertStringContainsString($salida, $freno['texto']);
            $this->assertStringContainsString($salida, $frenoAjeno['texto']);
        }
    }

    public function test_el_borrador_abierto_no_frena_con_otra_orden_ni_en_otra_sala_ni_en_otro_ambiente(): void
    {
        $this->ccf('26120960000001');
        // Uno sin orden no se puede distinguir del que ya está.
        $this->assertFrena($this->dejar(), 'duplicado', 'Ya hay un CCF en borrador', $this->ficha(Dte::sole()), 1);
        $this->assertSame('hecho', $this->dejar(['orden_compra' => '26120960000002'])['estado']);

        $norte = $this->salaDePrueba(['nombre' => 'Norte', 'codigo' => '0961']);
        $this->ccf(null, $norte, EstadoDte::Borrador, ['ambiente' => '01']);
        $this->assertSame('hecho', $this->dejar(['sala' => 'norte'])['estado']);
    }

    public function test_un_cliente_sin_salas_tambien_frena_por_su_borrador_abierto(): void
    {
        $this->sala->update(['activo' => false]);
        $this->dejar(['sala' => null]);

        $this->assertFrena($this->dejar(['sala' => null, 'productos' => [['producto' => 'coco', 'cantidad' => 1]]]),
            'duplicado', 'Ya hay un CCF en borrador para Súper Ejemplo, S.A. de C.V.,', $this->ficha(Dte::sole()), 1);
    }

    /** @return array<string, array{string, string, EstadoDte}> */
    public static function ordenesYaUsadas(): array
    {
        return [
            'en un CCF emitido' => ['26120960001726', '26120960001726', EstadoDte::Aceptado],
            'en un borrador' => ['26120960001726', '26120960001726', EstadoDte::Borrador],
            'guardada con guiones' => ['2612-0960-001726', '26120960001726', EstadoDte::Aceptado],
            'con letras' => ['OC-77-B', 'OC-77-B', EstadoDte::Aceptado],
            'con espacio en vez de guion' => ['OC-77', 'OC 77', EstadoDte::Aceptado],
            'todo junto' => ['OC-77', 'OC77', EstadoDte::Aceptado],
            'en minúsculas y junto' => ['OC-77', 'oc77', EstadoDte::Aceptado],
            'con numeral' => ['77', '#77', EstadoDte::Aceptado],
            'con OC adelante' => ['26120960001726', 'OC 26120960001726', EstadoDte::Aceptado],
            'sin el OC que tenía' => ['Orden 77', '77', EstadoDte::Aceptado],
            'con un cero menos después de la sala' => ['26120104000990', '2612010400990', EstadoDte::Aceptado],
            'con un cero de más después de la sala' => ['26120104000990', '261201040000990', EstadoDte::Borrador],
            'sin los ceros de después de la sala' => ['26120104000990', '26120104990', EstadoDte::Aceptado],
        ];
    }

    #[DataProvider('ordenesYaUsadas')]
    public function test_una_orden_que_ya_esta_en_un_ccf_frena(string $guardada, string $dicha, EstadoDte $estado): void
    {
        $otro = $this->ccf($guardada, $this->salaDePrueba(['nombre' => 'Norte', 'codigo' => '0961']), $estado);

        $this->assertFrena($this->dejar(['orden_compra' => $dicha]), 'orden_compra', 'La orden '.$dicha.' ya está en ', $this->ficha($otro), 1);
    }

    public function test_si_la_orden_esta_en_un_borrador_dice_que_se_corrige_con_editar(): void
    {
        $orden = ['orden_compra' => '26120960001726'];
        $borrador = $this->ccf('26120960001726');
        $freno = $this->dejar($orden);
        $this->assertFrena($freno, 'orden_compra', 'ya está en un CCF en borrador. Revisalo antes de facturarla otra vez. Si es esta misma venta, corregilo con «Editar».', $this->ficha($borrador), 1);
        $this->assertStringNotContainsString('La orden no se edita', $freno['texto']);

        // Uno emitido no se edita.
        $this->poner($borrador, EstadoDte::Aceptado);
        $this->assertStringNotContainsString('«Editar»', $this->dejar($orden)['texto']);
    }

    public function test_la_orden_se_puede_usar_si_su_ccf_se_invalido_o_si_es_otra(): void
    {
        $norte = $this->salaDePrueba(['nombre' => 'Norte', 'codigo' => '0961']);
        $this->ccf('26120960001726', $norte, EstadoDte::Invalidado);
        // «OC-77» no es la orden «77» de otro cliente.
        $this->ccf('77', $this->salaDePrueba(['nombre' => 'Ajena'], $this->clienteDePrueba(['nombre' => 'Otro Cliente'])), EstadoDte::Aceptado);

        $this->assertSame('hecho', $this->dejar(['orden_compra' => '26120960001726'])['estado']);
        $this->assertSame('hecho', $this->dejar(['orden_compra' => 'OC-77'])['estado']);
    }

    public function test_un_cero_de_mas_o_de_menos_solo_iguala_la_misma_orden_del_mismo_cliente(): void
    {
        $norte = $this->salaDePrueba(['nombre' => 'Norte', 'codigo' => '0104']);
        // Otro pedido, otra sala y un número que no tiene el largo de una orden.
        foreach (['26120104009900', '26120104000099', '26120140000990', '1234567805'] as $otra) {
            $this->ccf($otra, $norte, EstadoDte::Aceptado);
        }
        // El número de otro cliente se busca tal cual.
        $this->ccf('26120104000990', $this->salaDePrueba(['nombre' => 'Ajena'], $this->clienteDePrueba(['nombre' => 'Otro Cliente'])), EstadoDte::Aceptado);

        foreach (['2612010400990', '123456785'] as $orden) {
            $respuesta = $this->dejar(['orden_compra' => $orden]);
            $this->assertSame('hecho', $respuesta['estado'], $respuesta['texto']);
        }
    }

    public function test_si_la_orden_esta_escrita_distinto_en_el_otro_ccf_dice_como(): void
    {
        $this->sala->update(['codigo' => '0104', 'requiere_orden_compra' => true]);
        $otro = $this->ccf('26120104000990', null, EstadoDte::Aceptado, ['numero_control' => 'DTE-03-M001P001-000000000000777']);

        $this->assertFrena($this->dejar(['orden_compra' => '2612010400990']), 'orden_compra',
            'La orden 2612010400990 ya está en el CCF 777, escrita «26120104000990». Si es otra entrega, lleva su propia orden: volvé a pedirlo con el número que viene en ella.', $this->ficha($otro), 1);

        // La orden de un borrador no se cambia con «Editar»: si la mala es la de ahí, se hace de nuevo.
        $this->poner($otro, EstadoDte::Borrador);
        $this->assertFrena($this->dejar(['orden_compra' => '2612010400990']), 'orden_compra',
            'corregilo con «Editar». La orden no se edita: si la de ese borrador está mal, eliminalo en la lista de Facturación y volvé a pedirlo. No lo dejó Claude: preguntá en la oficina antes de eliminarlo.', $this->ficha($otro), 1);
        $otro->delete();

        // El que dejó Claude se elimina sin preguntarle a nadie.
        $this->dejar(['orden_compra' => '26120104000990']);
        $freno = $this->dejar(['orden_compra' => '2612010400990']);
        $this->assertFrena($freno, 'orden_compra', 'eliminalo en la lista de Facturación y volvé a pedirlo.', $this->ficha(Dte::sole()), 1);
        $this->assertStringNotContainsString('No lo dejó Claude', $freno['texto']);
    }

    public function test_un_rechazado_sin_rehacer_manda_a_duplicarlo(): void
    {
        $rechazado = $this->ccf(null, null, EstadoDte::Rechazado, ['fecha_emision' => '2026-12-15']);
        $this->assertFrena($this->dejar(), 'duplicado', 'tocá «Duplicar»', $this->ficha($rechazado), 1);

        // Sus envíos de la fábrica vuelven a «por facturar»: igual manda a duplicar, que se los queda.
        $envio = $this->envioDeLaFabrica($this->sala, ['dte_id' => $rechazado->id]);
        $this->assertFrena($this->dejar(), 'duplicado', 'tocá «Duplicar»', $this->ficha($rechazado), 1);
        $envio->update(['anulado_en' => now()]);

        // Con más de 7 días y sin orden ya no es la misma venta.
        $this->poner($rechazado, EstadoDte::Rechazado, ['fecha_emision' => '2026-12-13']);
        $this->assertSame('hecho', $this->dejar()['estado']);
    }

    public function test_el_rechazado_con_orden_solo_frena_a_esa_orden(): void
    {
        $rechazado = $this->ccf('2612-0960-000001', null, EstadoDte::Rechazado, ['fecha_emision' => '2026-11-30']);

        foreach (['26120960000001', 'OC 26120960000001'] as $orden) {
            $this->assertFrena($this->dejar(['orden_compra' => $orden]), 'duplicado', 'tocá «Duplicar»', $this->ficha($rechazado), 1);
        }
        $this->assertSame('hecho', $this->dejar(['orden_compra' => '26120960000002'])['estado']);
    }

    public function test_el_rechazado_dice_que_hacer_si_ya_se_volvio_a_facturar_sin_duplicarlo(): void
    {
        // Rehecho a mano o con «Facturar»: de eso no queda anotada una copia.
        $rechazado = $this->ccf(null, null, EstadoDte::Rechazado, ['fecha_emision' => '2026-12-18']);
        $this->ccf(null, null, EstadoDte::Aceptado, ['fecha_emision' => '2026-12-19']);

        $respuesta = $this->dejar();
        $this->assertFrena($respuesta, 'duplicado', 'no hay una copia hecha con «Duplicar». Si falta rehacerlo, abrilo y tocá «Duplicar».', $this->ficha($rechazado), 2);
        $this->assertStringContainsString('Si ya se volvió a facturar, archivalo en esa misma ficha y volvé a pedirlo.', $respuesta['texto']);
        $this->assertStringNotContainsString('todavía no se rehízo', $respuesta['texto']);

        $this->poner($rechazado, EstadoDte::Rechazado, ['archivado' => true]);
        $this->assertSame('hecho', $this->dejar()['estado']);
    }

    public function test_el_rechazado_que_ya_se_rehizo_o_se_archivo_no_frena(): void
    {
        $archivado = $this->ccf(null, null, EstadoDte::Rechazado, ['archivado' => true]);
        $rehecho = $this->ccf(null, null, EstadoDte::Rechazado);
        $copia = app(DteBorradorService::class)->duplicarCcf($rehecho);
        $this->poner($copia, EstadoDte::Aceptado, ['fecha_emision' => '2026-12-20']);

        $this->assertSame('hecho', $this->dejar()['estado']);
        $this->assertTrue($archivado->refresh()->archivado);
    }

    private function pedidoALaFabrica(ClienteSucursal $sala, EstadoPedidoSala $estado): PedidoSala
    {
        $usuario = User::factory()->create(['activo' => true]);

        return PedidoSala::create([
            'cliente_sucursal_id' => $sala->id, 'registrado_por' => $usuario->id, 'fecha' => '2026-12-20', 'estado' => $estado,
            'sacado_por_id' => PersonalRuta::create(['nombre' => 'Vendedor de prueba', 'user_id' => $usuario->id])->id,
            'ruta_id' => Ruta::create(['nombre' => 'Ruta de prueba '.$usuario->id])->id,
        ]);
    }

    private function envioDeLaFabrica(ClienteSucursal $sala, array $datos = []): PedidoSalaEnvio
    {
        $pedido = $this->pedidoALaFabrica($sala, EstadoPedidoSala::Enviado);

        return $pedido->envios()->create($datos + ['numero' => 1, 'clave' => (string) Str::uuid(), 'fecha' => '2026-12-20', 'registrado_por' => $pedido->registrado_por]);
    }

    public function test_lo_que_llego_de_la_fabrica_se_factura_desde_llego_de_pedidos(): void
    {
        $this->envioDeLaFabrica($this->salaDePrueba(['nombre' => 'Norte', 'codigo' => '0961']));
        $this->envioDeLaFabrica($this->sala, ['anulado_en' => now()]);
        $envio = $this->envioDeLaFabrica($this->sala);

        $enlace = rtrim(config('app.url'), '/').'/facturacion/llego-de-fabrica';
        $this->assertFrena($this->dejar(), 'fabrica', '«Llegó de pedidos»', $enlace, 0);

        // Facturado con el botón, ya no frena.
        $envio->update(['dte_id' => $this->ccf(null, null, EstadoDte::Aceptado)->id]);
        $this->assertSame('hecho', $this->dejar()['estado']);
    }

    public function test_si_la_fabrica_todavia_no_mando_el_pedido_de_la_sala_lo_avisa_y_lo_deja_igual(): void
    {
        $this->pedidoALaFabrica($this->salaDePrueba(['nombre' => 'Norte', 'codigo' => '0961']), EstadoPedidoSala::Registrado);
        $this->pedidoALaFabrica($this->sala, EstadoPedidoSala::Anulado);
        $this->assertStringNotContainsString('Ojo', $this->dejar()['texto']);
        Dte::sole()->delete();

        $this->pedidoALaFabrica($this->sala, EstadoPedidoSala::Registrado);
        $respuesta = $this->dejar();
        $this->assertSame('hecho', $respuesta['estado'], $respuesta['texto']);
        $this->assertStringContainsString('Ojo: la sala tiene un pedido que la fábrica todavía no mandó; si es esta misma venta, facturalo cuando llegue y no emitas este.', $respuesta['texto']);
    }

    public function test_si_hoy_ya_salio_otro_ccf_para_la_sala_lo_avisa_y_lo_deja_igual(): void
    {
        $this->ccf(null, null, EstadoDte::Aceptado, ['fecha_emision' => '2026-12-20']);
        $this->assertStringNotContainsString('Ojo', $this->dejar()['texto']);
        Dte::where('estado', 'borrador')->sole()->delete();

        $this->ccf(null, null, EstadoDte::Aceptado, ['numero_control' => 'DTE-03-M001P001-000000000000777']);
        $respuesta = $this->dejar();
        $this->assertSame('hecho', $respuesta['estado']);
        $this->assertStringContainsString('Ojo: hoy ya salió el CCF 777 para esta sala.', $respuesta['texto']);
    }

    public function test_no_deja_un_sexto_borrador_sin_emitir(): void
    {
        foreach (range(1, 7) as $n) {
            $this->salaDePrueba(['nombre' => 'Feria '.$n]);
        }
        foreach (range(1, 5) as $n) {
            $this->assertSame('hecho', $this->dejar(['sala' => 'feria '.$n])['estado']);
        }
        // Los que hace la oficina no cuentan.
        $this->ccf();
        $this->assertFrena($this->dejar(['sala' => 'feria 6']), 'sistema', 'Ya hay 5 borradores de Claude sin emitir',
            rtrim(config('app.url'), '/').'/facturacion?estado=borrador', 6);

        // Al emitir uno se puede, y al eliminar otro también.
        $deClaude = Dte::has('marcaDeClaude')->orderBy('id')->get();
        $this->poner($deClaude[0], EstadoDte::Aceptado);
        $this->assertSame('hecho', $this->dejar(['sala' => 'feria 6'])['estado']);
        $this->assertSame('falta', $this->dejar(['sala' => 'feria 7'])['estado']);
        $deClaude[1]->delete();
        $this->assertSame('hecho', $this->dejar(['sala' => 'feria 7'])['estado']);
    }

    public function test_los_borradores_de_otro_ambiente_no_cuentan_para_el_tope(): void
    {
        foreach (range(1, 5) as $n) {
            $this->salaDePrueba(['nombre' => 'Feria '.$n]);
            $this->assertSame('hecho', $this->dejar(['sala' => 'feria '.$n])['estado']);
        }

        // La lista de Facturación ya no los muestra: no se podrían emitir ni eliminar.
        config(['dte.ambiente' => '01']);
        $respuesta = $this->dejar();
        $this->assertSame('hecho', $respuesta['estado'], $respuesta['texto']);
    }

    // --- Todo o nada ---

    private function assertNoQuedoNada(array $respuesta, string $campo, string $texto): void
    {
        $this->assertFrena($respuesta, $campo, $texto, null, 0);
        $this->assertSame(0, Dte::withTrashed()->count());
        $this->assertSame(0, DteLinea::count());
        $this->assertSame(0, DteEstadoHistorial::count());
        $this->assertSame(0, Activity::where('log_name', BorradorDeClaude::BITACORA)->count());
    }

    public function test_sin_un_dato_que_hacienda_pide_no_queda_nada_y_dice_cual_falta(): void
    {
        $this->sala->update(['distrito_id' => null]);
        $this->cliente->update(['nrc' => null]);

        $respuesta = $this->dejar();
        $this->assertSame(0, Dte::withTrashed()->count() + DteLinea::count() + DteEstadoHistorial::count());
        $this->assertSame(['datos', 'datos'], array_column($respuesta['preguntas'], 'campo'));
        // Con palabras que se entienden desde el celular, y con el enlace a donde se carga.
        $this->assertSame('No lo hice todavía. 1) Falta NRC del cliente. 2) Falta distrito en la sala de entrega "Centro". Eso se carga en la ficha del cliente, en Clientes.', $respuesta['texto']);
        $this->assertSame(rtrim(config('app.url'), '/').'/clientes/'.$this->cliente->id, $respuesta['enlace']);
    }

    public function test_si_lo_que_falta_no_es_del_cliente_no_manda_a_su_ficha(): void
    {
        $this->emisor['empresa']->update(['nrc' => null]);

        $respuesta = $this->dejar();
        $this->assertStringContainsString('Falta NRC del emisor.', $respuesta['texto']);
        $this->assertStringNotContainsString('en Clientes', $respuesta['texto']);
        $this->assertNull($respuesta['enlace']);
    }

    public function test_si_falla_el_segundo_producto_no_queda_nada_y_no_revienta(): void
    {
        Exceptions::fake();
        DteLinea::creating(function (DteLinea $linea) {
            if ($linea->producto_id === $this->leche->id) {
                throw new \RuntimeException('falla de prueba');
            }
        });

        $this->assertNoQuedoNada($this->dejar(), 'sistema', 'No quedó nada guardado');
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'falla de prueba');
    }

    public function test_sin_poder_anotarlo_en_la_bitacora_no_queda_nada(): void
    {
        Exceptions::fake();
        Activity::creating(function (Activity $a) {
            if ($a->log_name === BorradorDeClaude::BITACORA) {
                throw new \RuntimeException('falla de prueba');
            }
        });
        $this->assertNoQuedoNada($this->dejar(), 'sistema', 'No quedó nada guardado');

        // Con la bitácora apagada en el servidor no habría cómo reconocer un pedido repetido.
        activity()->disableLogging();
        $this->assertNoQuedoNada($this->dejar(), 'sistema', 'No quedó nada guardado');
        activity()->enableLogging();
    }

    public function test_lo_primero_de_la_transaccion_es_el_candado_del_cliente(): void
    {
        $consultas = $this->consultasEnTransaccion();

        $this->assertSame('hecho', $this->dejar()['estado']);

        $this->assertTrue($this->nombra($consultas[0]['sql'], 'clientes'), $consultas[0]['sql']);
        $this->assertTrue($this->llevaCandado($consultas[0]['sql']), $consultas[0]['sql']);
        $this->assertSame([$this->cliente->id], array_slice($consultas[0]['valores'], 0, 1));
    }
}

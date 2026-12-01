<?php

namespace Tests\Feature\Fabrica;

use App\Enums\EstadoDte;
use App\Enums\EstadoPedidoSala;
use App\Enums\EstadoPedidoWeb;
use App\Enums\OrigenPedidoSala;
use App\Enums\TipoDte;
use App\Mail\AlertaSistemaCorreo;
use App\Mail\DteCorreo;
use App\Mail\Pedidos\ResumenDiarioPedidosCorreo;
use App\Models\Cliente;
use App\Models\ClienteSucursal;
use App\Models\Dte;
use App\Models\DteLinea;
use App\Models\Empresa;
use App\Models\Establecimiento;
use App\Models\PedidoSala;
use App\Models\PedidoWeb;
use App\Models\PersonalRuta;
use App\Models\Producto;
use App\Models\Ruta;
use App\Models\UnidadMedida;
use App\Models\User;
use App\Services\Rutas\PdfFabricaDiario;
use App\Services\Rutas\PedidosFabrica;
use App\Support\Correo\CandadoCorreoReal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * El correo de las 18:00 en un día como los de la fábrica (Melqui, 25/11/2026): pedidos que
 * llegan de mañana y de tarde, uno que sale entero, uno que sale en parte con lo que faltó,
 * uno listo que no salió, uno que se está armando desde el sábado, uno que nadie tocó en tres días
 * y uno de la tienda web. Se mira el correo como se lee (HTML y texto), el PDF adjunto y el
 * mensaje tal como saldría: el logo dentro del correo y ningún enlace al sistema.
 *
 * Datos y correos inventados. Mail::fake y, para ver el mensaje armado, el transporte de
 * prueba (array), que lo guarda en memoria y no lo entrega a nadie.
 */
class CorreoDiarioDiaRealTest extends TestCase
{
    use RefreshDatabase;

    private const PARTES = ['Llegó de los vendedores', 'Salió de la fábrica', 'Quedó allá', 'Ventas del día'];

    private User $fabrica;

    private PersonalRuta $persona;

    private Ruta $ruta;

    private Establecimiento $establecimiento;

    private Producto $galleta;

    private Producto $canilla;

    private Producto $quesadilla;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-09 08:00:00');
        Http::preventStrayRequests();
        config()->set('pedidos.correo_resumen_diario', 'oficina@ejemplo.test');
        config(['dte.ambiente' => '01']);

        $this->fabrica = User::factory()->create(['activo' => true])->assignRole('fabrica');
        $vendedor = User::factory()->create(['activo' => true])->assignRole('vendedor');
        $this->persona = PersonalRuta::create(['nombre' => 'Carlos Inventado', 'user_id' => $vendedor->id]);
        $this->ruta = Ruta::create(['nombre' => 'Ruta Inventada']);
        $empresa = Empresa::create(['razon_social' => 'Empresa de prueba, S.A. de C.V.', 'nombre_comercial' => 'Confitería de prueba', 'ambiente' => '01', 'activo' => true]);
        $this->establecimiento = Establecimiento::create(['empresa_id' => $empresa->id, 'codigo' => 'M001', 'nombre' => 'Casa', 'activo' => true]);

        UnidadMedida::create(['codigo' => '59', 'nombre' => 'Unidad', 'abreviatura' => 'u', 'activo' => true]);
        $this->galleta = Producto::factory()->create(['nombre' => 'Galleta de prueba', 'codigo' => 'G01']);
        $this->canilla = Producto::factory()->create(['nombre' => 'Canilla de prueba', 'codigo' => 'C01']);
        $this->quesadilla = Producto::factory()->create(['nombre' => 'Quesadilla de prueba', 'codigo' => 'Q01']);

        // Se sustituye el candado, no el entorno: la suite no puede mandar correo real.
        $this->app->instance(CandadoCorreoReal::class, new class extends CandadoCorreoReal
        {
            public function debeSimular(): bool
            {
                return false;
            }
        });
        Mail::fake();
    }

    // ══════════════════════════════ ayudas

    private function sala(string $nombre): ClienteSucursal
    {
        return Cliente::factory()->create(['nombre' => $nombre])
            ->sucursales()->create(['nombre' => $nombre, 'codigo' => (string) random_int(1000, 9999), 'ruta_id' => $this->ruta->id]);
    }

    /**
     * Un pedido que el vendedor sacó ahora (la hora del viaje en el tiempo).
     *
     * @param  array<int, string>  $cantidades  [producto_id => cantidad]
     */
    private function pedido(ClienteSucursal $sala, array $cantidades, ?string $fecha = null): PedidoSala
    {
        $pedido = PedidoSala::create([
            'cliente_sucursal_id' => $sala->id, 'ruta_id' => $this->ruta->id,
            'sacado_por_id' => $this->persona->id, 'registrado_por' => $this->persona->user_id,
            'fecha' => $fecha ?? now()->toDateString(), 'estado' => EstadoPedidoSala::Registrado,
        ]);
        foreach ($cantidades as $producto => $cantidad) {
            $pedido->lineas()->create(['producto_id' => $producto, 'cantidad' => $cantidad]);
        }

        return $pedido;
    }

    /**
     * Un pedido de la tienda web, pagado y con su factura aceptada: la fábrica ya lo puede mandar.
     *
     * @param  list<array<string, mixed>>|null  $cajitas  el detalle de cajitas; por defecto, 2 de «La clásica»
     */
    private function pedidoWeb(?array $cajitas = null): PedidoSala
    {
        $pedido = PedidoSala::create(['origen' => OrigenPedidoSala::Web, 'fecha' => now()->toDateString(), 'estado' => EstadoPedidoSala::Registrado]);
        $pedido->lineas()->create(['producto_id' => $this->galleta->id, 'cantidad' => 12]);
        $dte = Dte::withoutEvents(fn () => Dte::create([
            'tipo_dte' => TipoDte::Factura, 'estado' => EstadoDte::Aceptado, 'ambiente' => '00',
            'establecimiento_id' => $this->establecimiento->id, 'fecha_emision' => now()->toDateString(), 'hora_emision' => now()->format('H:i:s'),
            'receptor_nombre' => 'Compradora Inventada', 'receptor_correo' => 'compradora@example.test',
        ]));
        $n = PedidoWeb::count() + 1;
        PedidoWeb::create([
            'pedido_sala_id' => $pedido->id, 'web_id' => $n, 'codigo' => 'LN-TEST-0000-000'.$n, 'idioma' => 'es',
            'pagado_en' => now(), 'total_centavos' => 98765, 'moneda' => 'USD',
            'cliente_nombre' => 'Compradora Inventada', 'cliente_correo' => 'compradora@example.test', 'cliente_telefono' => 'telefono-secreto',
            'direccion' => 'direccion-secreta', 'entrega_tipo' => 'recoger', 'pasarela' => 'prueba',
            'estado' => EstadoPedidoWeb::Facturado, 'informado_preparando_en' => now(), 'dte_id' => $dte->id,
            'lineas' => [['producto' => 'gall', 'nombre' => 'Galleta de prueba', 'cantidad' => 12, 'precio' => 98765]],
            'cajitas_detalle' => $cajitas ?? [['n' => 1, 'clase' => 'surtido', 'surtido' => 'La clásica', 'tam' => 12, 'cantidad' => 2, 'contenido' => ['gall' => 6], 'precio' => 98765]],
        ]);

        return $pedido;
    }

    private function version(PedidoSala $pedido): string
    {
        return PedidoSala::query()->with(app(PedidosFabrica::class)->relaciones())->findOrFail($pedido->id)->versionProduccion();
    }

    private function linea(PedidoSala $pedido, Producto $producto): int
    {
        return (int) $pedido->lineas()->where('producto_id', $producto->id)->value('id');
    }

    /** @param  array<int, string>  $cantidades  [producto_id => cantidad] */
    private function mandar(PedidoSala $pedido, array $cantidades, array $motivos = [], bool $sigue = false): void
    {
        $porLinea = fn (array $datos) => collect($datos)->mapWithKeys(
            fn ($valor, $producto) => [$pedido->lineas()->where('producto_id', $producto)->value('id') => $valor],
        )->all();

        app(PedidosFabrica::class)->mandar($pedido, [
            'clave' => (string) Str::uuid(), 'version' => $this->version($pedido),
            'cantidades' => $porLinea($cantidades), 'motivos' => $porLinea($motivos), 'sigue' => $sigue,
        ], $this->fabrica);
    }

    /** Un CCF aceptado de hoy por `$monto` sin IVA, de los que cuenta la pantalla de Ventas. */
    private function venta(float $monto): void
    {
        $cliente = Cliente::factory()->create(['nombre' => 'Cliente de prueba']);
        Dte::withoutEvents(function () use ($monto, $cliente) {
            $dte = Dte::create([
                'establecimiento_id' => $this->establecimiento->id, 'tipo_dte' => '03', 'estado' => 'aceptado', 'ambiente' => '01',
                'sello_recepcion' => (string) Str::uuid(), 'fecha_procesamiento_mh' => now(), 'cliente_id' => $cliente->id,
                'numero_control' => 'DTE-03-M001P001-'.str_pad((string) (Dte::count() + 1), 15, '0', STR_PAD_LEFT),
                'fecha_emision' => now()->toDateString(), 'hora_emision' => '10:00:00',
                'subtotal' => $monto, 'total_descuento' => 0, 'total_pagar' => $monto,
            ]);
            DteLinea::withoutEvents(fn () => DteLinea::create([
                'dte_id' => $dte->id, 'numero_linea' => 1, 'tipo_impuesto' => 'gravado', 'producto_id' => $this->galleta->id,
                'descripcion' => 'Galleta de prueba', 'cantidad' => 1, 'precio_unitario' => $monto, 'venta_gravada' => $monto, 'total_linea' => $monto,
            ]));
        });
    }

    /** @return list<ResumenDiarioPedidosCorreo> */
    private function enviados(): array
    {
        return Mail::sent(ResumenDiarioPedidosCorreo::class)->values()->all();
    }

    /** Un HTML como lo lee la persona: sin etiquetas ni estilos, en una línea. */
    private function leido(string $html): string
    {
        $cuerpo = (string) preg_replace('/^.*<body[^>]*>/s', '', $html);

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($cuerpo))));
    }

    /**
     * El mensaje tal como saldría, armado por el transporte de prueba (array): se queda en
     * memoria y no se entrega. Un MailManager aparte, porque el de la fachada está falseado.
     */
    private function mensaje(ResumenDiarioPedidosCorreo $correo): Email
    {
        $mailer = (new MailManager($this->app))->mailer('array');
        $mailer->to('oficina@ejemplo.test')->send($correo);

        return $mailer->getSymfonyTransport()->messages()->last()->getOriginalMessage();
    }

    private function plano(ResumenDiarioPedidosCorreo $correo): string
    {
        return (string) preg_replace('/\s+/u', ' ', (string) $this->mensaje($correo)->getTextBody());
    }

    /** Lo que dice una parte, sin su título: hasta el título de la parte que sigue. */
    private function parte(string $texto, string $titulo): string
    {
        $inicio = strpos($texto, $titulo);
        $this->assertNotFalse($inicio, 'Falta la parte «'.$titulo.'»');
        $inicio += strlen($titulo);
        $siguiente = self::PARTES[array_search($titulo, self::PARTES, true) + 1] ?? null;
        $fin = $siguiente !== null ? strpos($texto, $siguiente, $inicio) : false;

        return trim(substr($texto, $inicio, $fin === false ? null : $fin - $inicio));
    }

    /** @param  list<string>  $textos */
    private function assertEnOrden(string $texto, array $textos, string $donde): void
    {
        $posiciones = array_map(fn (string $t) => strpos($texto, $t), $textos);
        $this->assertNotContains(false, $posiciones, $donde.': falta algo de '.implode(' / ', $textos));
        $ordenadas = $posiciones;
        sort($ordenadas);
        $this->assertSame($ordenadas, $posiciones, $donde.': no va en este orden: '.implode(' / ', $textos));
    }

    // ══════════════════════════════ un día real

    public function test_un_dia_real_sale_en_tres_partes_en_el_html_el_texto_y_el_pdf(): void
    {
        $fabrica = app(PedidosFabrica::class);

        // Viernes 06/11: un pedido que nadie toca en tres días.
        $this->travelTo('2026-11-06 09:00:00');
        $abarrotes = $this->pedido($this->sala('Abarrotes Inventados'), [$this->canilla->id => '2']);

        // Sábado 07/11: uno que empiezan a armar y el correo del sábado, a la 1 (el domingo no sale).
        $this->travelTo('2026-11-07 10:00:00');
        $kiosco = $this->pedido($this->sala('Kiosco Inventado'), [$this->galleta->id => '8']);
        $this->travelTo('2026-11-07 12:00:00');
        $fabrica->guardarBorrador($kiosco, ['cantidades' => [$this->linea($kiosco, $this->galleta) => '4']], $this->fabrica);
        $this->travelTo('2026-11-07 13:00:00');
        $this->artisan('pedidos:correo-diario')->expectsOutput('Resumen enviado.')->assertSuccessful();
        $this->assertMatchesRegularExpression('/Armando\s*Kiosco Inventado: de hoy/u', $this->leido($this->enviados()[0]->render()));

        // Sábado 19:30, después del correo: un vendedor deja sacado el del lunes. El domingo no sale nada.
        $this->travelTo('2026-11-07 19:30:00');
        $panaderia = $this->pedido($this->sala('Panadería Ficticia'), [$this->quesadilla->id => '3'], '2026-11-09');
        $this->travelTo('2026-11-08 18:00:00');
        $this->artisan('pedidos:correo-diario')->assertSuccessful();
        $this->assertCount(1, $this->enviados());

        // Lunes 09/11, de mañana.
        $this->travelTo('2026-11-09 08:15:00');
        $centro = $this->sala('Súper Ficticio Centro');
        $entero = $this->pedido($centro, [$this->galleta->id => '24', $this->canilla->id => '6']);
        $this->travelTo('2026-11-09 09:40:00');
        $norte = $this->pedido($this->sala('Tienda Inventada Norte'), [$this->galleta->id => '10', $this->canilla->id => '5']);
        $this->travelTo('2026-11-09 10:05:00');
        $web = $this->pedidoWeb();
        $this->travelTo('2026-11-09 11:00:00');
        $this->mandar($entero, [$this->galleta->id => '24', $this->canilla->id => '6']);
        $this->travelTo('2026-11-09 12:00:00');
        $this->mandar($web, [$this->galleta->id => '12']);

        // De tarde.
        $this->travelTo('2026-11-09 14:30:00');
        $listo = $this->pedido($this->sala('Bodega Inventada Sur'), [$this->galleta->id => '6']);
        $this->travelTo('2026-11-09 15:00:00');
        $this->mandar($norte, [$this->galleta->id => '10', $this->canilla->id => '2'], [$this->canilla->id => 'Sin harina']);
        $this->travelTo('2026-11-09 15:10:00');
        $enParte = $this->pedido($centro, [$this->quesadilla->id => '4']);
        $this->travelTo('2026-11-09 16:00:00');
        $this->assertTrue($fabrica->marcarListo($listo, true, $this->fabrica, $this->version($listo)));
        $this->travelTo('2026-11-09 16:30:00');
        $this->mandar($enParte, [$this->quesadilla->id => '1'], sigue: true);
        $this->travelTo('2026-11-09 17:00:00');
        $nuevo = $this->pedido($this->sala('Mini Súper Inventado'), [$this->galleta->id => '2']);

        // 18:00: sale el correo, y no se repite.
        $this->travelTo('2026-11-09 18:00:00');
        $this->artisan('pedidos:correo-diario')->expectsOutput('Resumen enviado.')->assertSuccessful();
        $this->travelTo('2026-11-09 18:05:00');
        $this->artisan('pedidos:correo-diario')->expectsOutput('El resumen de hoy ya se había mandado.')->assertSuccessful();
        $this->assertCount(2, $this->enviados());
        $correo = $this->enviados()[1];
        $this->assertSame('Pedidos del 09/11/2026', $correo->envelope()->subject);

        // ── El correo como se lee.
        $texto = $this->leido($correo->render());
        $this->assertEnOrden($texto, self::PARTES, 'HTML');

        // Sin N.º de pedido ni productos (Melqui, 30/11/2026): un renglón por pedido.
        // 1. Llegó: desde el correo del sábado a la 1, de mañana y de tarde: la sala y quién lo sacó.
        // La sala con dos pedidos del mismo día sale dos veces, sin nada más: no hace falta distinguirlos.
        $this->assertSame(
            'Bodega Inventada Sur: Carlos Inventado'
            .' Mini Súper Inventado: Carlos Inventado'
            .' Panadería Ficticia: Carlos Inventado'
            .' Pedido web · Compradora I.'
            .' Súper Ficticio Centro: Carlos Inventado'
            .' Súper Ficticio Centro: Carlos Inventado'
            .' Tienda Inventada Norte: Carlos Inventado',
            $this->parte($texto, 'Llegó de los vendedores'),
        );

        // 2. Salió: la sala y la hora, un renglón por pedido; lo que faltó, en corto y con su motivo.
        $this->assertSame(
            'Pedido web · Compradora I.: 12:00.'
            .' Súper Ficticio Centro: 11:00.'
            .' Súper Ficticio Centro: 16:30.'
            .' Tienda Inventada Norte: 15:00. Faltó 1 producto: Sin harina.',
            $this->parte($texto, 'Salió de la fábrica'),
        );

        // 3. Quedó allá: listos, armando y sin empezar, cada uno con su día.
        $this->assertSame(
            'Terminados, esperan que los traigan Bodega Inventada Sur: de hoy'
            .' Armando Kiosco Inventado: del 07/11'
            .' Sin empezar Abarrotes Inventados: del 06/11'
            .' Mini Súper Inventado: de hoy'
            .' Panadería Ficticia: de hoy'
            .' Súper Ficticio Centro: el resto del pedido de hoy',
            $this->parte($texto, 'Quedó allá'),
        );
        $this->assertStringNotContainsString('N.º', $texto);
        $this->assertStringStartsWith('Hoy no se facturó nada.', $this->parte($texto, 'Ventas del día'));
        foreach (['Por mandar:', 'Faltaron cosas', 'Ver en el sistema', 'No llegaron', 'Hoy no salió', 'No quedó nada'] as $noVa) {
            $this->assertStringNotContainsString($noVa, $texto);
        }
        $this->assertDoesNotMatchRegularExpression('/\b0 (productos?|pedidos?|salas?|envíos?|cajitas?)\b/u', $texto);

        // ── El PDF adjunto: el resumen con las mismas partes, igual de corto, y después cada envío.
        $this->assertStringStartsWith('%PDF', $correo->pdf['Pedidos del 09-11-2026.pdf'] ?? '');
        $pdf = $this->leido(app(PdfFabricaDiario::class)->html($correo->contenido));
        $this->assertEnOrden($pdf, ['RESUMEN DE PEDIDOS', 'Llegó de los vendedores', 'Salió de la fábrica', 'Quedó allá', 'Terminados, esperan que los traigan', 'Armando', 'Sin empezar', 'HOJA DE DESPACHO'], 'PDF');
        $this->assertSame(1, substr_count($pdf, 'RESUMEN DE PEDIDOS'));
        $this->assertSame(4, substr_count($pdf, 'HOJA DE DESPACHO'), 'una hoja por envío: el entero, el web, el de Norte y el que va en parte');
        $resumenPdf = substr($pdf, 0, (int) strpos($pdf, 'HOJA DE DESPACHO'));
        foreach (['N.º', 'Galleta de prueba', 'Canilla de prueba', 'Quesadilla de prueba', 'cajitas'] as $noVa) {
            $this->assertStringNotContainsString($noVa, $resumenPdf);
        }
        $llegoPdf = $this->parte($pdf, 'Llegó de los vendedores');
        $this->assertSame(
            'Sala Vendedor Bodega Inventada Sur Carlos Inventado Mini Súper Inventado Carlos Inventado Panadería Ficticia Carlos Inventado'
            .' Pedido web · Compradora I. — Súper Ficticio Centro Carlos Inventado Súper Ficticio Centro Carlos Inventado Tienda Inventada Norte Carlos Inventado',
            $llegoPdf,
        );
        $this->assertSame(
            'Sala Hora Qué faltó y por qué Pedido web · Compradora I. 12:00 Súper Ficticio Centro 11:00 Súper Ficticio Centro 16:30'
            .' Tienda Inventada Norte 15:00 Faltó 1 producto: Sin harina. La hoja de despacho de cada envío va después, una por página.',
            $this->parte($pdf, 'Salió de la fábrica'),
        );
        $quedoPdf = $this->parte($pdf, 'Quedó allá');
        // Cada grupo con la sala y el día de cada pedido.
        $this->assertStringStartsWith(
            'Terminados, esperan que los traigan Sala Del Bodega Inventada Sur 09/11/2026'
            .' Armando Sala Del Kiosco Inventado 07/11/2026'
            .' Sin empezar Sala Del Abarrotes Inventados 06/11/2026 Mini Súper Inventado 09/11/2026 Panadería Ficticia 09/11/2026 Súper Ficticio Centro 09/11/2026 (el resto)',
            $quedoPdf,
        );
        // Las hojas de despacho siguen con todo el detalle.
        $hojas = substr($pdf, (int) strpos($pdf, 'HOJA DE DESPACHO'));
        foreach (['Galleta de prueba 24', 'Canilla de prueba 6', 'Cajita 1 · 2 cajitas', 'Quesadilla de prueba 1', 'Canilla de prueba 3 Sin harina'] as $detalle) {
            $this->assertStringContainsString($detalle, $hojas);
        }
        // Lo privado del cliente de la tienda no va ni en el correo ni en el PDF.
        foreach (['Compradora Inventada', 'compradora@example.test', 'telefono-secreto', 'direccion-secreta', '98765', '987.65'] as $privado) {
            $this->assertStringNotContainsString($privado, $texto);
            $this->assertStringNotContainsString($privado, $pdf);
        }

        // ── El mensaje tal como sale: el texto plano en el mismo orden y el logo dentro del correo.
        $mensaje = $this->mensaje($correo);
        $plano = (string) preg_replace('/\s+/u', ' ', (string) $mensaje->getTextBody());
        $this->assertEnOrden($plano, self::PARTES, 'texto plano');
        $this->assertEnOrden($plano, [
            'Bodega Inventada Sur**: Carlos Inventado',
            'Tienda Inventada Norte**: 15:00. Faltó 1 producto: Sin harina.',
            'Terminados, esperan que los traigan', 'Bodega Inventada Sur**: de hoy',
            'Armando', 'Kiosco Inventado**: del 07/11',
            'Sin empezar', 'Abarrotes Inventados**: del 06/11',
            'Súper Ficticio Centro**: el resto del pedido de hoy',
            'Hoy no se facturó nada.',
            'La hoja de despacho de cada envío, con sus productos, va en el PDF adjunto «Pedidos del 09-11-2026.pdf».',
        ], 'texto plano');
        // Se lee limpio: sin etiquetas, sin enlaces y sin las barras con que el HTML escapa el markdown.
        $this->assertDoesNotMatchRegularExpression('/<[a-z\/][^>]*>/i', $plano);
        $this->assertStringNotContainsString('http', $plano);
        $this->assertStringContainsString('Pedido web · Compradora I.**: 12:00.', $plano);
        $this->assertStringNotContainsString('N.º', $plano);
        $this->assertStringNotContainsString('\\', $plano);

        $html = (string) $mensaje->getHtmlBody();
        // Sin imágenes (30/11/2026): lo único adjunto es el PDF del día, que lleva el logo.
        $this->assertDoesNotMatchRegularExpression('/<img\b/i', $html);
        $this->assertDoesNotMatchRegularExpression('/<a\b/i', $html);
        $this->assertStringNotContainsString((string) config('app.url'), $html);
        $this->assertSame(['Pedidos del 09-11-2026.pdf'], collect($mensaje->getAttachments())->map(fn ($a) => $a->getFilename())->values()->all());
    }

    public function test_un_pedido_que_sale_en_dos_envios_el_mismo_dia_es_un_renglon_con_sus_dos_horas(): void
    {
        // De mañana sale una parte y de tarde el resto: es un pedido, no dos.
        $this->travelTo('2026-11-09 08:00:00');
        $pedido = $this->pedido($this->sala('Súper Ficticio Centro'), [$this->galleta->id => '24', $this->canilla->id => '6']);
        // Dos presentaciones con el mismo nombre (otro código) son dos productos, aunque se lean igual.
        $otra = Producto::factory()->create(['nombre' => 'Quesadilla de prueba', 'codigo' => 'Q02']);
        $norte = $this->pedido($this->sala('Tienda Inventada Norte'), [$this->quesadilla->id => '3', $otra->id => '2']);
        $this->travelTo('2026-11-09 10:00:00');
        $this->mandar($pedido, [$this->galleta->id => '10', $this->canilla->id => '2'], sigue: true);
        $this->travelTo('2026-11-09 11:00:00');
        $this->mandar($norte, [$this->quesadilla->id => '3', $otra->id => '2']);
        $this->travelTo('2026-11-09 16:00:00');
        $this->mandar($pedido, [$this->galleta->id => '14', $this->canilla->id => '4']);

        $this->travelTo('2026-11-09 18:00:00');
        $this->artisan('pedidos:correo-diario')->expectsOutput('Resumen enviado.')->assertSuccessful();
        $correo = $this->enviados()[0];

        $texto = $this->leido($correo->render());
        $this->assertSame(
            'Súper Ficticio Centro: Carlos Inventado Tienda Inventada Norte: Carlos Inventado',
            $this->parte($texto, 'Llegó de los vendedores'),
        );
        $this->assertSame(
            'Súper Ficticio Centro: 10:00 y 16:00. Tienda Inventada Norte: 11:00.',
            $this->parte($texto, 'Salió de la fábrica'),
        );
        $this->assertSame('No quedó nada por mandar.', $this->parte($texto, 'Quedó allá'));
        // El PDF: un renglón con las dos horas y una hoja por envío, con lo que llevó cada uno.
        $pdf = $this->leido(app(PdfFabricaDiario::class)->html($correo->contenido));
        $this->assertStringContainsString('Súper Ficticio Centro 10:00 y 16:00 Tienda Inventada Norte 11:00', $pdf);
        $this->assertSame(3, substr_count($pdf, 'HOJA DE DESPACHO'), 'los dos envíos del pedido en parte y el de Norte');
        $hojas = substr($pdf, (int) strpos($pdf, 'HOJA DE DESPACHO'));
        foreach (['Galleta de prueba 10', 'Canilla de prueba 2', 'Galleta de prueba 14', 'Canilla de prueba 4'] as $detalle) {
            $this->assertStringContainsString($detalle, $hojas);
        }
    }

    public function test_los_pedidos_de_la_tienda_salen_por_su_nombre_sin_numero_ni_cajitas(): void
    {
        $this->travelTo('2026-11-09 09:00:00');
        $web = $this->pedidoWeb();
        $suelto = $this->pedidoWeb([]);
        $suelto->pedidoWeb->update(['cliente_nombre' => 'Otra Inventada']);
        $this->travelTo('2026-11-09 10:00:00');
        $this->mandar($web, [$this->galleta->id => '12']);
        $this->mandar($suelto, [$this->galleta->id => '12']);

        $this->travelTo('2026-11-09 18:00:00');
        $this->artisan('pedidos:correo-diario')->expectsOutput('Resumen enviado.')->assertSuccessful();
        $texto = $this->leido($this->enviados()[0]->render());

        $this->assertSame('Pedido web · Compradora I. Pedido web · Otra I.', $this->parte($texto, 'Llegó de los vendedores'));
        $this->assertSame('Pedido web · Compradora I.: 10:00. Pedido web · Otra I.: 10:00.', $this->parte($texto, 'Salió de la fábrica'));
        $this->assertDoesNotMatchRegularExpression('/cajita|producto|N\.º/u', $this->parte($texto, 'Llegó de los vendedores').$this->parte($texto, 'Quedó allá'));
    }

    public function test_el_texto_plano_lleva_lo_escrito_tal_cual_sin_las_barras_del_markdown(): void
    {
        // En el HTML, lo escrito se escapa para que el markdown no arme enlaces ni títulos; el
        // texto plano no pasa por markdown, así que ahí las barras quedaban a la vista.
        $this->travelTo('2026-11-09 09:00:00');
        $pedido = $this->pedido($this->sala('Súper 2-B (Centro) S.A.'), [$this->galleta->id => '4', $this->canilla->id => '2']);
        $this->travelTo('2026-11-09 15:00:00');
        $this->mandar($pedido, [$this->galleta->id => '4', $this->canilla->id => '0'], [$this->canilla->id => 'No hubo masa (se acabó) - mañana']);

        $this->travelTo('2026-11-09 18:00:00');
        $this->artisan('pedidos:correo-diario')->expectsOutput('Resumen enviado.')->assertSuccessful();
        $correo = $this->enviados()[0];

        $plano = $this->plano($correo);
        $this->assertStringContainsString('Súper 2-B (Centro) S.A.**: Carlos Inventado', $plano);
        $this->assertStringContainsString('Súper 2-B (Centro) S.A.**: 15:00. Faltó 1 producto: No hubo masa (se acabó) - mañana.', $plano);
        $this->assertStringNotContainsString('\\', $plano);
        // El HTML sigue igual: se lee tal cual y sin barras.
        $texto = $this->leido($correo->render());
        $this->assertStringContainsString('Súper 2-B (Centro) S.A.: 15:00. Faltó 1 producto: No hubo masa (se acabó) - mañana.', $texto);
        $this->assertStringNotContainsString('\\', $texto);
    }

    // ══════════════════════════════ días sin pedidos

    public function test_un_dia_sin_nada_dice_las_tres_frases_tambien_en_el_texto_y_no_adjunta_el_pdf(): void
    {
        $this->travelTo('2026-11-09 18:00:00');
        $this->artisan('pedidos:correo-diario')->expectsOutput('Resumen enviado.')->assertSuccessful();

        $correo = $this->enviados()[0];
        $this->assertSame([], $correo->pdf);
        $texto = $this->leido($correo->render());
        $this->assertSame('No llegaron pedidos nuevos.', $this->parte($texto, 'Llegó de los vendedores'));
        $this->assertSame('Hoy no salió ningún pedido.', $this->parte($texto, 'Salió de la fábrica'));
        $this->assertSame('No quedó nada por mandar.', $this->parte($texto, 'Quedó allá'));
        $this->assertStringContainsString('Hoy no se facturó nada.', $texto);
        $this->assertStringNotContainsString('PDF adjunto', $texto);

        $plano = $this->plano($correo);
        $this->assertEnOrden($plano, ['No llegaron pedidos nuevos.', 'Hoy no salió ningún pedido.', 'No quedó nada por mandar.', 'Hoy no se facturó nada.'], 'texto plano');
        foreach (['Terminados, esperan que los traigan', 'Armando', 'Sin empezar', 'PDF adjunto'] as $noVa) {
            $this->assertStringNotContainsString($noVa, $plano);
        }
    }

    public function test_un_dia_con_solo_ventas_dice_lo_vendido_y_las_tres_partes_vacias(): void
    {
        $this->travelTo('2026-11-09 10:00:00');
        $this->venta(150.25);
        $this->venta(49.75);

        $this->travelTo('2026-11-09 18:00:00');
        $this->artisan('pedidos:correo-diario')->expectsOutput('Resumen enviado.')->assertSuccessful();

        $correo = $this->enviados()[0];
        $this->assertSame([], $correo->pdf);
        $vendido = 'Vendido hoy hasta las 6 de la tarde: $200.00 en 2 facturas.';
        $texto = $this->leido($correo->render());
        $this->assertEnOrden($texto, ['No llegaron pedidos nuevos.', 'Hoy no salió ningún pedido.', 'No quedó nada por mandar.', $vendido], 'HTML');
        $this->assertStringNotContainsString('Hoy no se facturó nada', $texto);
        $this->assertStringNotContainsString('PDF adjunto', $texto);
        $this->assertEnOrden($this->plano($correo), ['No quedó nada por mandar.', $vendido], 'texto plano');
    }

    // ══════════════════════════════ a mano y el de las 18:00

    public function test_a_mano_sale_con_su_hora_y_el_de_las_seis_sale_igual_una_sola_vez(): void
    {
        $this->travelTo('2026-11-09 09:00:00');
        $manana = $this->pedido($this->sala('Súper Ficticio Centro'), [$this->galleta->id => '5']);
        $this->venta(10);

        // A mano a mediodía: sale ya, con la hora en que salió.
        $this->travelTo('2026-11-09 12:30:00');
        $this->artisan('pedidos:correo-diario', ['--forzar' => true])->expectsOutput('Resumen enviado.')->assertSuccessful();
        $aMano = $this->leido($this->enviados()[0]->render());
        $this->assertSame('Súper Ficticio Centro: Carlos Inventado', $this->parte($aMano, 'Llegó de los vendedores'));
        $this->assertStringContainsString('Vendido hoy hasta las 12:30 de la tarde: $10.00 en 1 factura.', $aMano);

        // De tarde llega otro; el de las 18:00 trae los dos.
        $this->travelTo('2026-11-09 15:00:00');
        $tarde = $this->pedido($this->sala('Tienda Inventada Norte'), [$this->canilla->id => '3']);
        $this->travelTo('2026-11-09 18:00:00');
        $this->artisan('pedidos:correo-diario')->expectsOutput('Resumen enviado.')->assertSuccessful();
        $seis = $this->leido($this->enviados()[1]->render());
        $this->assertSame(
            'Súper Ficticio Centro: Carlos Inventado Tienda Inventada Norte: Carlos Inventado',
            $this->parte($seis, 'Llegó de los vendedores'),
        );
        $this->assertStringContainsString('Vendido hoy hasta las 6 de la tarde: $10.00 en 1 factura.', $seis);

        // Correrlo otra vez no lo repite.
        $this->travelTo('2026-11-09 18:01:00');
        $this->artisan('pedidos:correo-diario')->expectsOutput('El resumen de hoy ya se había mandado.')->assertSuccessful();
        $this->assertCount(2, $this->enviados());

        // A mano después de las 18:00: solo lo que llegó desde ese correo; lo que quedó, todo.
        $this->travelTo('2026-11-09 18:40:00');
        $noche = $this->pedido($this->sala('Bodega Inventada Sur'), [$this->galleta->id => '1']);
        $this->travelTo('2026-11-09 19:00:00');
        $this->artisan('pedidos:correo-diario', ['--forzar' => true])->expectsOutput('Resumen enviado.')->assertSuccessful();
        $this->assertCount(3, $this->enviados());
        $despues = $this->leido($this->enviados()[2]->render());
        $this->assertSame('Bodega Inventada Sur: Carlos Inventado', $this->parte($despues, 'Llegó de los vendedores'));
        $this->assertSame(
            'Sin empezar Bodega Inventada Sur: de hoy Súper Ficticio Centro: de hoy Tienda Inventada Norte: de hoy',
            $this->parte($despues, 'Quedó allá'),
        );
        $this->assertStringContainsString('Vendido hoy hasta las 7 de la noche: $10.00 en 1 factura.', $despues);
    }

    // ══════════════════════════════ el logo, por su dirección (30/11/2026)

    /** El correo del día tal como sale, con `mail.logo_url` en `$logo`: el HTML y lo adjunto. */
    private function conLogo(mixed $logo): Email
    {
        config(['mail.logo_url' => $logo]);
        $this->travelTo('2026-11-09 18:00:00');
        $this->artisan('pedidos:correo-diario', ['--forzar' => true])->expectsOutput('Resumen enviado.')->assertSuccessful();

        return $this->mensaje(collect($this->enviados())->last());
    }

    /** Ninguna imagen adjunta ni incrustada (con pedidos, lo único adjunto es el PDF: ver el día real). */
    private function assertSinImagenesAdjuntas(Email $mensaje): void
    {
        $this->assertSame([], collect($mensaje->getAttachments())
            ->filter(fn ($a) => $a->getDisposition() === 'inline' || str_starts_with((string) $a->getContentType(), 'image/'))->all());
    }

    /** @return list<\DOMElement> las imágenes del HTML, leído como lo lee el programa de correo */
    private function imagenes(string $html): array
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $this->assertSame(0, $dom->getElementsByTagName('script')->length, 'nada de lo escrito en la dirección se vuelve una etiqueta');

        return iterator_to_array($dom->getElementsByTagName('img'), false);
    }

    public function test_con_la_direccion_del_logo_el_sello_se_ve_y_no_va_adjunto(): void
    {
        // Melqui: el logo se tiene que ver, pero incrustado le llegaba como una imagen adjunta
        // más. Va por su dirección (la publica la página web), nunca adjunto.
        $mensaje = $this->conLogo('https://example.com/marca/sello-correo.png');

        $imagenes = $this->imagenes((string) $mensaje->getHtmlBody());
        $this->assertCount(1, $imagenes);
        $this->assertSame(
            ['https://example.com/marca/sello-correo.png', '72', '72', 'doc-logo', 'Logo de Confitería de prueba'],
            [$imagenes[0]->getAttribute('src'), $imagenes[0]->getAttribute('width'), $imagenes[0]->getAttribute('height'), $imagenes[0]->getAttribute('class'), $imagenes[0]->getAttribute('alt')],
        );
        // En su celda de 72 px, con las reglas del tema (a 64 o menos, Gmail oscuro lo invierte).
        $this->assertMatchesRegularExpression('/<td class="doc-logo-cell" width="72"[^>]*>\s*<img src="https:\/\/example\.com\/marca\/sello-correo\.png" class="doc-logo" width="72" height="72"[^>]*style="[^"]*width: 72px/', (string) $mensaje->getHtmlBody());
        $this->assertSinImagenesAdjuntas($mensaje);
        $this->assertSame([], $mensaje->getAttachments());
    }

    public function test_sin_direccion_o_si_no_es_https_el_correo_sale_sin_logo(): void
    {
        $this->assertFileExists((string) config('dte.pdf.logo_path'), 'hay logo en el sistema, y aun así no va');
        foreach ([null, '', 'sello.png', 'http://example.com/marca/sello-correo.png', 'javascript:alert(1)', 'https://', ['https://example.com/x.png']] as $logo) {
            $mensaje = $this->conLogo($logo);
            $html = (string) $mensaje->getHtmlBody();

            $this->assertSame([], $this->imagenes($html), json_encode($logo));
            $this->assertStringNotContainsString('doc-logo-cell', $html, json_encode($logo));
            $this->assertStringContainsString('Confitería de prueba', $html);
            $this->assertSinImagenesAdjuntas($mensaje);
        }
    }

    public function test_la_direccion_del_logo_sale_escapada(): void
    {
        $url = 'https://example.com/marca/sello.png?v=1&t="><script>alert(1)</script>';
        $mensaje = $this->conLogo($url);
        $html = (string) $mensaje->getHtmlBody();

        // Se lee entera como la dirección de la imagen: no corta el atributo ni agrega etiquetas
        // (al pasar los estilos a línea, la comilla puede quedar como %22, que es lo mismo).
        $imagenes = $this->imagenes($html);
        $this->assertCount(1, $imagenes);
        $this->assertContains($imagenes[0]->getAttribute('src'), [$url, str_replace('"', '%22', $url)]);
        $this->assertSame('72', $imagenes[0]->getAttribute('width'));
        $this->assertStringNotContainsString('"><script>', $html);
        $this->assertStringNotContainsString('?v=1&t=', $html);
    }

    // ══════════════════════════════ los demás correos no cambian

    public function test_los_demas_correos_siguen_con_el_tema_de_laravel_y_sin_los_colores_del_resumen(): void
    {
        // Primero el resumen, en el mismo proceso: su tema no se le pega al correo que sigue.
        $this->travelTo('2026-11-09 18:00:00');
        $this->artisan('pedidos:correo-diario')->assertSuccessful();
        $resumen = $this->enviados()[0]->render();

        $colores = fn (string $archivo) => collect(preg_match_all('/#[0-9a-f]{6}\b/i', (string) file_get_contents($archivo), $m) ? $m[0] : [])
            ->map(fn ($c) => strtoupper($c))->unique();
        $propios = $colores(resource_path('views/vendor/mail/html/themes/documento.css'))
            ->diff($colores(dirname((new \ReflectionClass(Markdown::class))->getFileName()).'/resources/views/html/themes/default.css'))->values();
        $this->assertContains('#C23B26', $propios->all());
        $this->assertStringContainsStringIgnoringCase('#C23B26', $resumen);

        $dte = Dte::withoutEvents(fn () => Dte::create([
            'tipo_dte' => TipoDte::CreditoFiscal->value, 'estado' => 'aceptado', 'ambiente' => '01',
            'establecimiento_id' => $this->establecimiento->id, 'cliente_id' => Cliente::factory()->contribuyente()->create(['nombre' => 'Cliente de prueba'])->id,
            'numero_control' => 'DTE-03-M001P001-000000000000001', 'fecha_emision' => '2026-11-09', 'hora_emision' => '09:00:00', 'total_pagar' => 150.00,
        ]));
        $otros = [
            'la factura al cliente' => (new DteCorreo($dte, 'pdf'))->render(),
            'el aviso del sistema' => (new AlertaSistemaCorreo('normalizado', 'Prueba inventada', null, '09/11/2026 10:00', 'https://sistema.example.test/alertas'))->render(),
        ];
        foreach ($otros as $cual => $html) {
            foreach ($propios as $color) {
                $this->assertStringNotContainsStringIgnoringCase($color, $html, $cual.' no lleva '.$color.' del tema del resumen');
            }
            $this->assertStringNotContainsString('doc-logo', $html, $cual);
            $this->assertStringNotContainsString('doc-ttl', $html, $cual);
            // El fondo y el texto del tema de Laravel, como antes.
            $this->assertStringContainsStringIgnoringCase('background-color: #fafafa', $html, $cual);
            $this->assertStringContainsStringIgnoringCase('color: #52525b', $html, $cual);
        }
    }
}

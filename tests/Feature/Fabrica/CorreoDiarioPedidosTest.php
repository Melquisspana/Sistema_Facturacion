<?php

namespace Tests\Feature\Fabrica;

use App\Ajustes\CatalogoAjustes;
use App\Ajustes\Correo\ConfiguracionCorreoRuntime;
use App\Ajustes\Definicion\NivelConfirmacion;
use App\Enums\EstadoPedidoSala;
use App\Mail\Pedidos\ResumenDiarioPedidosCorreo;
use App\Models\Cliente;
use App\Models\ClienteSucursal;
use App\Models\Empresa;
use App\Models\PedidoSala;
use App\Models\PersonalRuta;
use App\Models\Producto;
use App\Models\Ruta;
use App\Models\UnidadMedida;
use App\Models\User;
use App\Services\Rutas\PdfFabricaDiario;
use App\Services\Rutas\PedidosFabrica;
use App\Services\Rutas\PedidosSala;
use App\Services\Rutas\ResumenDiarioPedidos;
use App\Support\Correo\CandadoCorreoReal;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * El correo de las 18:00 con lo que hizo la fábrica en el día (punto G). Datos inventados y
 * correos de ejemplo: los de verdad se cargan en Configuración, nunca en el repositorio.
 */
class CorreoDiarioPedidosTest extends TestCase
{
    use RefreshDatabase;

    private User $fabrica;

    private PersonalRuta $persona;

    private Ruta $ruta;

    private Producto $galleta;

    private Producto $canilla;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-09 18:00:00');
        config()->set('pedidos.correo_resumen_diario', 'oficina@ejemplo.test, fabrica@ejemplo.test');

        $this->fabrica = User::factory()->create(['activo' => true])->assignRole('fabrica');
        $vendedor = User::factory()->create(['activo' => true])->assignRole('vendedor');
        $this->persona = PersonalRuta::create(['nombre' => 'Carlos Inventado', 'user_id' => $vendedor->id]);
        $this->ruta = Ruta::create(['nombre' => 'Ruta Inventada']);

        UnidadMedida::create(['codigo' => '59', 'nombre' => 'Unidad', 'abreviatura' => 'u', 'activo' => true]);
        $this->galleta = Producto::factory()->create(['nombre' => 'Galleta de prueba', 'codigo' => 'G01', 'precio_unitario' => 7.77]);
        $this->canilla = Producto::factory()->create(['nombre' => 'Canilla de prueba', 'codigo' => 'C01']);
    }

    /** Se sustituye el candado, no el entorno: la suite no puede mandar correo real. */
    private function correoReal(): void
    {
        $this->app->instance(CandadoCorreoReal::class, new class extends CandadoCorreoReal
        {
            public function debeSimular(): bool
            {
                return false;
            }
        });
    }

    private function sala(string $nombre): ClienteSucursal
    {
        return Cliente::factory()->create(['nombre' => $nombre])
            ->sucursales()->create(['nombre' => $nombre, 'codigo' => (string) random_int(1000, 9999), 'ruta_id' => $this->ruta->id]);
    }

    /** @param  array<int, string>  $cantidades  [producto_id => cantidad] */
    private function pedido(ClienteSucursal $sala, array $cantidades, string $fecha = '2026-11-09'): PedidoSala
    {
        $pedido = PedidoSala::create([
            'cliente_sucursal_id' => $sala->id, 'ruta_id' => $this->ruta->id,
            'sacado_por_id' => $this->persona->id, 'registrado_por' => $this->persona->user_id,
            'fecha' => $fecha, 'estado' => EstadoPedidoSala::Registrado,
        ]);
        foreach ($cantidades as $producto => $cantidad) {
            $pedido->lineas()->create(['producto_id' => $producto, 'cantidad' => $cantidad]);
        }

        return $pedido;
    }

    private function version(PedidoSala $pedido): string
    {
        return PedidoSala::query()->with(app(PedidosFabrica::class)->relaciones())->findOrFail($pedido->id)->versionProduccion();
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

    private function enviado(): ResumenDiarioPedidosCorreo
    {
        $correos = Mail::sent(ResumenDiarioPedidosCorreo::class);
        $this->assertCount(1, $correos);

        return $correos->first();
    }

    private function detalle(ResumenDiarioPedidosCorreo $correo): string
    {
        return html_entity_decode(strip_tags(app(PdfFabricaDiario::class)->html($correo->contenido)));
    }

    /** El cuerpo del correo como lo lee la persona: sin etiquetas ni estilos, en una línea. */
    private function texto(ResumenDiarioPedidosCorreo $correo): string
    {
        $cuerpo = (string) preg_replace('/^.*<body[^>]*>/s', '', $correo->render());

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($cuerpo))));
    }

    /** Las partes del correo, en el orden que aprobó Melqui (25/11/2026). */
    private const PARTES = ['Llegó de los vendedores', 'Salió de la fábrica', 'Quedó allá', 'Ventas del día'];

    /** Lo que dice una parte: desde su título hasta el de la parte que sigue. */
    private function parte(string $texto, string $titulo): string
    {
        $inicio = strpos($texto, $titulo);
        $this->assertNotFalse($inicio, 'Falta la parte «'.$titulo.'»');
        $siguiente = self::PARTES[array_search($titulo, self::PARTES, true) + 1] ?? null;
        $fin = $siguiente !== null ? strpos($texto, $siguiente, $inicio) : false;

        return substr($texto, $inicio, $fin === false ? null : $fin - $inicio);
    }

    public function test_sin_movimiento_ni_pendientes_no_adjunta_pdf_de_fabrica(): void
    {
        Mail::fake();
        $this->correoReal();
        $this->artisan('pedidos:correo-diario')->assertSuccessful();
        $correo = $this->enviado();
        $this->assertSame([], $correo->pdf);
        $this->assertStringNotContainsString('PDF adjunto', $this->texto($correo));
    }

    // ══════════════════════════════ las tres partes (Melqui, 25/11/2026)

    public function test_el_correo_va_en_tres_partes_y_al_final_las_ventas(): void
    {
        Mail::fake();
        $this->correoReal();
        $fabrica = app(PedidosFabrica::class);

        // De días anteriores: no llegaron desde el correo anterior.
        $this->travelTo('2026-11-06 09:00:00');
        $armando = $this->pedido($this->sala('Abarrotes Inventados'), [$this->canilla->id => '2'], '2026-11-06');
        $this->travelTo('2026-11-07 09:00:00');
        $cancelado = $this->pedido($this->sala('Kiosco Inventado'), [$this->galleta->id => '3'], '2026-11-07');
        $this->travelTo('2026-11-08 09:00:00');
        $listo = $this->pedido($this->sala('Tienda Inventada Norte'), [$this->galleta->id => '5'], '2026-11-08');

        // Hoy llegaron dos.
        $this->travelTo('2026-11-09 10:00:00');
        $salio = $this->pedido($this->sala('Súper Ficticio Centro'), [$this->galleta->id => '24', $this->canilla->id => '6']);
        $this->travelTo('2026-11-09 11:00:00');
        $nuevo = $this->pedido($this->sala('Bodega Inventada Sur'), [$this->galleta->id => '1']);

        // Lo que hizo la fábrica.
        $this->travelTo('2026-11-09 15:00:00');
        $this->mandar($salio, [$this->galleta->id => '24', $this->canilla->id => '0'], [$this->canilla->id => 'Sin harina']);
        $fabrica->cerrar($cancelado, $this->version($cancelado), $this->fabrica, 'El cliente canceló');
        $fabrica->marcarListo($listo, true, $this->fabrica, $this->version($listo));
        $fabrica->guardarBorrador($armando, ['cantidades' => [$armando->lineas()->value('id') => '1']], $this->fabrica);

        $this->travelTo('2026-11-09 18:00:00');
        $this->artisan('pedidos:correo-diario')->assertSuccessful();
        $correo = $this->enviado();
        $texto = $this->texto($correo);

        // Las tres partes en orden y lo de ventas al final.
        $posiciones = array_map(fn (string $titulo) => strpos($texto, $titulo), self::PARTES);
        $this->assertNotContains(false, $posiciones);
        $enOrden = $posiciones;
        sort($enOrden);
        $this->assertSame($enOrden, $posiciones, 'Llegó, Salió, Quedó allá y Ventas, en ese orden');

        // 1. Una línea por sala con el N.º, quién lo sacó y cuántos productos.
        $llego = $this->parte($texto, 'Llegó de los vendedores');
        $this->assertStringContainsString('Bodega Inventada Sur: N.º '.$nuevo->id.' · Carlos Inventado · 1 producto', $llego);
        $this->assertStringContainsString('Súper Ficticio Centro: N.º '.$salio->id.' · Carlos Inventado · 2 productos', $llego);
        foreach (['Tienda Inventada Norte', 'Abarrotes Inventados', 'Kiosco Inventado'] as $deAntes) {
            $this->assertStringNotContainsString($deAntes, $llego);
        }

        // 2. Lo que salió, por sala, con lo que faltó y por qué.
        $salioParte = $this->parte($texto, 'Salió de la fábrica');
        $this->assertStringContainsString('Súper Ficticio Centro: pedido N.º '.$salio->id.', 1 producto. Faltó Canilla de prueba 6 (Sin harina).', $salioParte);
        $this->assertStringContainsString('Kiosco Inventado: no se mandó el pedido N.º '.$cancelado->id.' (El cliente canceló).', $salioParte);
        $this->assertStringNotContainsString('Hoy no salió ningún pedido', $salioParte);

        // 3. Lo que quedó: primero lo listo, después lo que están armando y al final lo que nadie tocó, con su día.
        $this->assertMatchesRegularExpression(
            '/^Quedó allá\s*Terminados, esperan que los traigan\s*Tienda Inventada Norte: N\.º '.$listo->id.', de ayer\s*'
            .'Armando\s*Abarrotes Inventados: N\.º '.$armando->id.', del 06\/11\s*'
            .'Sin empezar\s*Bodega Inventada Sur: N\.º '.$nuevo->id.', de hoy\s*$/u',
            $this->parte($texto, 'Quedó allá'),
        );

        // 4. Ventas, como siempre.
        $this->assertStringContainsString('Hoy no se facturó nada.', $this->parte($texto, 'Ventas del día'));

        // Los ceros no se dicen y no queda nada de la forma de antes.
        $this->assertDoesNotMatchRegularExpression('/\b0 (productos?|pedidos?|salas?|envíos?|cajitas?)\b/u', $texto);
        foreach (['Por mandar:', 'Faltaron cosas', 'Sigue por mandar'] as $viejo) {
            $this->assertStringNotContainsString($viejo, $texto);
        }
        // Dice cuál de los PDF adjuntos es: un día con entregas llega también el de cada vendedor.
        $this->assertStringContainsString('El detalle de cada pedido, con sus productos, va en el PDF adjunto «Pedidos del 09/11/2026».', $texto);

        // El PDF, con las mismas tres partes y después la hoja de cada envío.
        $pdf = preg_replace('/\s+/u', ' ', $this->detalle($correo));
        $this->assertMatchesRegularExpression('/RESUMEN DE PEDIDOS.*Llegó de los vendedores.*Salió de la fábrica.*Quedó allá.*Terminados, esperan que los traigan.*Armando.*Sin empezar.*HOJA DE DESPACHO/s', $pdf);
        $this->assertStringContainsString('Súper Ficticio Centro N.º '.$salio->id.' Carlos Inventado Galleta de prueba 24, Canilla de prueba 6', $pdf);
        $this->assertStringContainsString('N.º '.$salio->id.' · 15:00: Galleta de prueba 24 Canilla de prueba 6 — Sin harina', $pdf);
        $this->assertStringContainsString('No se mandó el pedido N.º '.$cancelado->id.': Galleta de prueba 3 — El cliente canceló', $pdf);
        $this->assertStringContainsString('Tienda Inventada Norte N.º '.$listo->id.' 08/11/2026 Galleta de prueba 5', $pdf);
        $this->assertStringContainsString('Abarrotes Inventados N.º '.$armando->id.' 06/11/2026 Canilla de prueba 2', $pdf);
        $this->assertStringContainsString('Bodega Inventada Sur N.º '.$nuevo->id.' 09/11/2026 Galleta de prueba 1', $pdf);
    }

    public function test_un_pedido_que_el_vendedor_anulo_no_sale_en_llego_ni_en_el_correo_ni_en_el_pdf(): void
    {
        Mail::fake();
        $this->correoReal();
        $this->travelTo('2026-11-09 09:00:00');
        $vigente = $this->pedido($this->sala('Súper Ficticio Centro'), [$this->galleta->id => '5']);
        $anulado = $this->pedido($this->sala('Kiosco Inventado'), [$this->galleta->id => '3']);
        $this->travelTo('2026-11-09 10:00:00');
        app(PedidosSala::class)->anular($anulado, $this->persona->user);
        $this->assertSame(EstadoPedidoSala::Anulado, $anulado->fresh()->estado);

        $this->travelTo('2026-11-09 18:00:00');
        $this->artisan('pedidos:correo-diario')->assertSuccessful();
        $correo = $this->enviado();

        $texto = $this->texto($correo);
        $pdf = (string) preg_replace('/\s+/u', ' ', $this->detalle($correo));
        foreach (['correo' => $texto, 'PDF' => $pdf] as $donde => $leido) {
            $llego = $this->parte($leido, 'Llegó de los vendedores');
            $this->assertStringContainsString('N.º '.$vigente->id, $llego, $donde);
            $this->assertStringNotContainsString('Kiosco Inventado', $llego, $donde);
            $this->assertStringNotContainsString('N.º '.$anulado->id, $leido, $donde);
        }
    }

    public function test_si_no_hubo_nada_cada_parte_lo_dice_en_una_frase_corta(): void
    {
        Mail::fake();
        $this->correoReal();

        $this->artisan('pedidos:correo-diario')->assertSuccessful();

        $texto = $this->texto($this->enviado());
        $this->assertStringContainsString('Llegó de los vendedores No llegaron pedidos nuevos.', $texto);
        $this->assertStringContainsString('Salió de la fábrica Hoy no salió ningún pedido.', $texto);
        $this->assertStringContainsString('Quedó allá No quedó nada por mandar.', $texto);
        foreach (['Terminados, esperan que los traigan', 'Armando', 'Sin empezar'] as $grupoVacio) {
            $this->assertStringNotContainsString($grupoVacio, $texto);
        }
        $this->assertDoesNotMatchRegularExpression('/\b0 (productos?|pedidos?|salas?|envíos?|cajitas?)\b/u', $texto);
    }

    public function test_el_correo_no_lleva_el_boton_ni_enlaces_al_sistema(): void
    {
        Mail::fake();
        $this->correoReal();
        $this->pedido($this->sala('Súper Ficticio Centro'), [$this->galleta->id => '5']);

        $this->artisan('pedidos:correo-diario')->assertSuccessful();

        // «Ver en el sistema» llevaba a la pantalla de la fábrica: el resumen y el PDF bastan.
        $html = $this->enviado()->render();
        $this->assertStringNotContainsString('Ver en el sistema', $html);
        $this->assertStringNotContainsString('fabrica/pedidos', $html);
        $this->assertDoesNotMatchRegularExpression('/<a\b/i', $html);
    }

    /** El resumen tal como saldría, por el transporte de prueba (array), que lo guarda y no lo entrega. */
    private function mensajeConLogo(): Email
    {
        Empresa::create(['razon_social' => 'Empresa de prueba, S.A. de C.V.', 'nombre_comercial' => 'Confitería de prueba', 'activo' => true]);
        $contenido = app(ResumenDiarioPedidos::class)->contenido(Carbon::parse('2026-11-09'), now());
        Mail::mailer('array')->to('oficina@ejemplo.test')->send(new ResumenDiarioPedidosCorreo($contenido));

        return Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    }

    public function test_el_logo_va_incrustado_en_el_correo_con_fondo_blanco_y_su_nombre(): void
    {
        $mensaje = $this->mensajeConLogo();
        $html = $mensaje->getHtmlBody();

        // Va dentro del correo (cid:): no se pide al sistema por una dirección.
        $this->assertSame(1, preg_match('/<img src="cid:([^"]+)" class="doc-logo"[^>]*width="72" height="72" alt="Logo de Confitería de prueba"/', $html, $m));
        $this->assertStringNotContainsString('images/dte', $html);
        $this->assertStringNotContainsString('data:image', $html);
        $logo = collect($mensaje->getAttachments())->filter(fn ($parte) => $parte->getContentId() === $m[1]);
        $this->assertCount(1, $logo);
        $this->assertSame('inline', $logo->first()->getDisposition());
        $this->assertSame('image/png', $logo->first()->getContentType());

        // Con su propio círculo blanco: en el modo oscuro de Gmail el fondo se oscurece y el
        // dibujo negro del logo, sin fondo, se perdía.
        $imagen = imagecreatefromstring($logo->first()->getBody());
        $this->assertSame([216, 216], [imagesx($imagen), imagesy($imagen)], '3 veces los 72 px, nítido en el celular');
        $color = fn (int $x, int $y) => imagecolorsforindex($imagen, imagecolorat($imagen, $x, $y));
        $this->assertSame(127, $color(2, 2)['alpha'], 'afuera del círculo, transparente');
        $this->assertSame(['red' => 255, 'green' => 255, 'blue' => 255, 'alpha' => 0], $color(14, 108), 'adentro, blanco');
    }

    public function test_el_logo_se_muestra_a_mas_de_64_px_para_que_gmail_oscuro_no_lo_invierta(): void
    {
        // Gmail para Android en modo oscuro (26/11/2026) mostraba el sello invertido: círculo
        // negro, pelo blanco. Su visor es Chromium, que toma por «ícono» la imagen que se
        // muestra a 64 px o menos de ancho Y de alto (kMaxImageLength en
        // core/paint/paint_auto_dark_mode.cc) y, si tiene pocos colores como el sello, le
        // invierte la luminosidad. Una de más de 64 px es una «foto» y no la toca.
        $html = $this->mensajeConLogo()->getHtmlBody();

        $this->assertSame(1, preg_match('/<img src="cid:[^"]+" class="doc-logo"[^>]*>/', $html, $img));
        $this->assertSame(1, preg_match('/ width="(\d+)" height="(\d+)"/', $img[0], $atributos));
        $this->assertSame(1, preg_match('/style="([^"]*)"/', $img[0], $estilo));
        $this->assertSame(1, preg_match('/(?<![-\w])width:\s*(\d+)px/', $estilo[1], $ancho));
        $this->assertSame(1, preg_match('/(?<![-\w])height:\s*(\d+)px/', $estilo[1], $alto));
        // Por los atributos (si el cliente quita los estilos) y por el estilo en línea.
        foreach (['ancho' => $atributos[1], 'alto' => $atributos[2], 'ancho del estilo' => $ancho[1], 'alto del estilo' => $alto[1]] as $que => $px) {
            $this->assertGreaterThan(64, (int) $px, "el $que del logo: a 64 px o menos, Chromium lo invierte");
        }
        // La celda no lo achica.
        $this->assertSame(1, preg_match('/<td class="doc-logo-cell" width="(\d+)"/', $html, $celda));
        $this->assertSame((int) $atributos[1], (int) $celda[1]);
    }

    public function test_si_falla_el_pdf_de_fabrica_sale_el_correo_con_aviso(): void
    {
        Mail::fake();
        $this->correoReal();
        Exceptions::fake();
        $this->pedido($this->sala('Sala inventada'), [$this->galleta->id => '2']);
        $this->mock(PdfFabricaDiario::class)->shouldReceive('binario')->once()
            ->andThrow(new \RuntimeException('Falla inventada con datos privados'));
        $this->artisan('pedidos:correo-diario')->assertSuccessful();
        $correo = $this->enviado();
        $this->assertSame([], $correo->pdf);
        // Con el mismo nombre que la nota del final, y esa nota no promete un PDF que no fue.
        $this->assertStringContainsString('No se pudo adjuntar el PDF «Pedidos del 09/11/2026».', $this->texto($correo));
        $this->assertStringNotContainsString('va en el PDF adjunto', $this->texto($correo));
        Exceptions::assertReported(fn (\RuntimeException $e) => str_contains($e->getMessage(), 'No se pudo adjuntar el PDF de la fábrica')
            && ! str_contains($e->getMessage(), 'datos privados'));
    }

    public function test_treinta_envios_caben_en_unos_pocos_mb(): void
    {
        Mail::fake();
        $this->correoReal();
        for ($i = 1; $i <= 30; $i++) {
            $pedido = $this->pedido($this->sala('Sala inventada '.$i), [$this->galleta->id => '12']);
            $this->mandar($pedido, [$this->galleta->id => '12']);
        }
        $this->artisan('pedidos:correo-diario')->assertSuccessful();
        $correo = $this->enviado();
        $pdf = $correo->pdf['pedidos-del-2026-11-09.pdf'];
        $this->assertStringStartsWith('%PDF', $pdf);
        // El resumen (unas pocas páginas) y una página por envío.
        $this->assertThat(preg_match_all('/\/Type \/Page\b/', $pdf), $this->logicalAnd($this->greaterThan(30), $this->lessThan(36)));
        $this->assertLessThan(3 * 1024 * 1024, strlen(base64_encode($pdf)) + strlen($correo->render()));
        $html = app(PdfFabricaDiario::class)->html($correo->contenido);
        $this->assertSame(30, substr_count($html, 'HOJA DE DESPACHO'));
        $this->assertSame(1, substr_count($html, 'RESUMEN DE PEDIDOS'));
    }
    // ══════════════════════════════ contenido

    public function test_el_correo_dice_por_sala_lo_que_salio_lo_que_falto_lo_que_no_se_trae_y_lo_que_sigue(): void
    {
        Mail::fake();
        $this->correoReal();
        config(['app.name' => 'Sistema de prueba']);
        Empresa::create(['razon_social' => 'Empresa de prueba, S.A. de C.V.', 'nombre_comercial' => 'Confitería de prueba', 'activo' => true]);

        $centro = $this->pedido($this->sala('Súper Ficticio Centro'), [$this->galleta->id => '24', $this->canilla->id => '6']);
        $this->mandar($centro, [$this->galleta->id => '24', $this->canilla->id => '0'], [$this->canilla->id => 'Sin harina']);

        $norte = $this->pedido($this->sala('Tienda Inventada Norte'), [$this->galleta->id => '3']);
        app(PedidosFabrica::class)->cerrar($norte, $this->version($norte), $this->fabrica, 'El cliente canceló');

        $this->pedido($this->sala('Abarrotes Inventados'), [$this->canilla->id => '2.5'], '2026-11-06');

        $this->artisan('pedidos:correo-diario')->expectsOutput('Resumen enviado.')->assertSuccessful();

        $correo = $this->enviado();
        $this->assertTrue($correo->hasTo('oficina@ejemplo.test') && $correo->hasTo('fabrica@ejemplo.test'));
        $this->assertSame('Pedidos del 09/11/2026', $correo->envelope()->subject);

        $html = $correo->render();
        $texto = $this->texto($correo);
        $this->assertStringNotContainsString('Hoy no salió ningún pedido', $texto);
        $this->assertStringNotContainsString('7.77', $html, 'el resumen no lleva precios');
        // Con el nombre de Configuración › Empresa emisora, no con el del .env, y una sola vez arriba.
        $this->assertStringContainsString('Confitería de prueba', $html);
        $this->assertStringNotContainsString('Sistema de prueba', $html);
        // Los colores de la marca (25/11/2026): el rojo del logo solo de acento, en la franja de
        // arriba, la marca de cada parte y el nombre del correo; nada del azul pizarra de antes.
        $this->assertMatchesRegularExpression('/<img src="data:image\/png;base64,[^"]+" class="doc-logo"/', $html);
        $this->assertMatchesRegularExpression('/<span class="doc-ttl"[^>]*color: #C23B26[^>]*>Resumen diario<\/span>/', $html);
        $this->assertStringContainsString('border-top: 4px solid #C23B26', $html);
        $this->assertMatchesRegularExpression('/<h2 style="[^"]*border-left: 4px solid #C23B26[^"]*">Salió de la fábrica<\/h2>/', $html);
        foreach (['#2B4A6F', '#3B5F8A', 'Correo interno'] as $deAntes) {
            $this->assertStringNotContainsString($deAntes, $html);
        }
        // El título de cada grupo de «Quedó allá» es lo único que dice si la caja está lista o
        // nadie la tocó: en la tinta y del tamaño del texto, no chico, gris y en mayúsculas.
        $this->assertSame(1, preg_match('/<h3 style="([^"]*)">Sin empezar<\/h3>/', $html, $grupo));
        $this->assertStringContainsString('color: #2B2421', $grupo[1]);
        $this->assertStringContainsString('font-size: 16px', $grupo[1]);
        $this->assertStringNotContainsString('uppercase', $grupo[1]);
        // Lo que faltó y por qué ahora va en el correo; lo que salió, sin la lista de productos.
        $this->assertStringContainsString('Súper Ficticio Centro: pedido N.º '.$centro->id.', 1 producto. Faltó Canilla de prueba 6 (Sin harina).', $texto);
        $this->assertStringContainsString('Tienda Inventada Norte: no se mandó el pedido N.º '.$norte->id.' (El cliente canceló).', $texto);
        $this->assertStringNotContainsString('Galleta de prueba', $texto);
        $this->assertMatchesRegularExpression('/Sin empezar\s*Abarrotes Inventados: N\.º \d+, del 06\/11/', $texto);
        $this->assertArrayHasKey('pedidos-del-2026-11-09.pdf', $correo->pdf);
        $this->assertStringStartsWith('%PDF', $correo->pdf['pedidos-del-2026-11-09.pdf']);
        $html = preg_replace('/\s+/u', ' ', $this->detalle($correo));
        $this->assertStringContainsString('HOJA DE DESPACHO', $html);
        $this->assertStringContainsString('Lo que va', $html);
        $this->assertMatchesRegularExpression('/Quedó allá.*Sin empezar.*Abarrotes Inventados N\.º \d+ 06\/11\/2026 Canilla de prueba 2\.5/s', $html);
        $this->assertMatchesRegularExpression('/Salió de la fábrica.*Súper Ficticio Centro N\.º '.$centro->id.' · 18:00: Galleta de prueba 24 Canilla de prueba 6 — Sin harina/s', $html);
        $this->assertMatchesRegularExpression('/Salió de la fábrica.*Tienda Inventada Norte No se mandó el pedido N\.º '.$norte->id.': Galleta de prueba 3 — El cliente canceló/s', $html);

        $this->assertTrue(strpos($texto, 'Súper Ficticio Centro: pedido') < strpos($texto, 'Tienda Inventada Norte: no se mandó'));
    }

    public function test_lo_que_falta_y_se_da_por_perdido_otro_dia_sale_en_falto_ese_dia(): void
    {
        Mail::fake();
        $this->correoReal();

        // Lunes: sale una parte y lo que falta iba a ir en otro envío.
        $this->travelTo('2026-11-09 10:00:00');
        $pedido = $this->pedido($this->sala('Súper Ficticio Centro'), [$this->galleta->id => '24', $this->canilla->id => '6']);
        $this->mandar($pedido, [$this->galleta->id => '24', $this->canilla->id => '0'], [$this->canilla->id => 'Sin harina'], sigue: true);

        // Martes: «Lo que falta no se trae», sin envío ese día.
        $this->travelTo('2026-11-10 10:00:00');
        app(PedidosFabrica::class)->cerrar($pedido, $this->version($pedido), $this->fabrica, 'No hay producto');

        $this->travelTo('2026-11-10 18:00:00');
        $this->artisan('pedidos:correo-diario')->assertSuccessful();

        $this->assertStringContainsString('Súper Ficticio Centro: faltó Canilla de prueba 6 (Sin harina). Lo que faltó ya no va: No hay producto.', $this->texto($this->enviado()));
        $html = preg_replace('/\s+/u', ' ', $this->detalle($this->enviado()));
        $this->assertMatchesRegularExpression('/Salió de la fábrica.*Súper Ficticio Centro Canilla de prueba 6 — Sin harina Lo que faltó ya no va: No hay producto/s', $html);
        $this->assertStringContainsString('No quedó nada por mandar.', $html);
    }

    public function test_lo_que_pasa_despues_de_las_seis_sale_en_el_correo_del_dia_siguiente(): void
    {
        Mail::fake();
        $this->correoReal();
        $centro = $this->pedido($this->sala('Súper Ficticio Centro'), [$this->galleta->id => '5']);
        $norte = $this->pedido($this->sala('Tienda Inventada Norte'), [$this->galleta->id => '3']);
        $sur = $this->pedido($this->sala('Abarrotes Inventados Sur'), [$this->canilla->id => '2']);

        // Lunes: lo de las 16:00 sale en el correo de las 18:00.
        $this->travelTo('2026-11-09 16:00:00');
        $this->mandar($centro, [$this->galleta->id => '5']);
        $this->travelTo('2026-11-09 18:00:00');
        $this->artisan('pedidos:correo-diario')->assertSuccessful();

        // Después de que salió el correo.
        $this->travelTo('2026-11-09 18:20:00');
        $this->mandar($norte, [$this->galleta->id => '3']);
        $this->travelTo('2026-11-09 18:30:00');
        app(PedidosFabrica::class)->anularEnvio($centro, $centro->envios()->sole(), $this->fabrica);
        $this->travelTo('2026-11-09 18:40:00');
        app(PedidosFabrica::class)->cerrar($sur, $this->version($sur), $this->fabrica, 'No hay producto');

        $this->travelTo('2026-11-10 18:00:00');
        $this->artisan('pedidos:correo-diario')->assertSuccessful();

        $correos = Mail::sent(ResumenDiarioPedidosCorreo::class);
        $this->assertCount(2, $correos);
        $html = preg_replace('/\s+/u', ' ', $this->detalle($correos->last()));
        $this->assertMatchesRegularExpression('/Salió de la fábrica.*Tienda Inventada Norte N\.º '.$norte->id.' · 09\/11 18:20: Galleta de prueba 3/s', $html);
        $this->assertMatchesRegularExpression('/Salió de la fábrica.*Abarrotes Inventados Sur No se mandó el pedido N\.º '.$sur->id.': Canilla de prueba 2 — No hay producto/s', $html);
        // El envío que el correo del lunes dio por salido se deshizo: se avisa y vuelve a quedar allá.
        $this->assertMatchesRegularExpression('/Salió de la fábrica.*Súper Ficticio Centro Se deshizo el envío del N\.º '.$centro->id.' \(09\/11 16:00\): Galleta de prueba 5\. Había salido en el correo anterior\..*Quedó allá.*Súper Ficticio Centro N\.º '.$centro->id.'/s', $html);
        $this->assertStringNotContainsString('Hoy no salió ningún pedido', $html);
        $texto = $this->texto($correos->last());
        $this->assertStringContainsString('Súper Ficticio Centro: se deshizo 1 envío que había salido en el correo anterior.', $texto);
        $this->assertStringContainsString('Abarrotes Inventados Sur: no se mandó el pedido N.º '.$sur->id.' (No hay producto).', $texto);
    }

    public function test_lo_escrito_en_la_fabrica_no_mete_enlaces_ni_imagenes_en_el_correo(): void
    {
        Mail::fake();
        $this->correoReal();
        $trampa = '![](https://rastreo.example/p.gif) [Ver detalle](https://phishing.example/login) <img src="https://rastreo.example/x">';

        $pedido = $this->pedido($this->sala('Súper [Ficticio](https://phishing.example/sala) Centro'), [$this->galleta->id => '4', $this->canilla->id => '2']);
        $this->mandar($pedido, [$this->galleta->id => '4', $this->canilla->id => '0'], [$this->canilla->id => $trampa]);

        $this->artisan('pedidos:correo-diario')->assertSuccessful();

        $correo = $this->enviado();
        $pdfHtml = app(PdfFabricaDiario::class)->html($correo->contenido);
        // Ni una etiqueta de imagen ni un enlace hacia afuera: lo escrito queda como texto.
        foreach ([$correo->render(), $pdfHtml] as $html) {
            $this->assertDoesNotMatchRegularExpression('/<img\b[^>]*rastreo\.example/i', $html);
            $this->assertDoesNotMatchRegularExpression('/<a\b[^>]*phishing\.example/i', $html);
            $this->assertStringContainsString('&lt;img', $html);
        }
        // Se lee tal cual se escribió, en el PDF y ahora también en el correo (el motivo de lo que faltó).
        foreach ([$this->detalle($correo), $this->texto($correo)] as $html) {
            $this->assertStringContainsString('[Ver detalle](https://phishing.example/login)', $html);
            $this->assertStringContainsString('Súper [Ficticio](https://phishing.example/sala) Centro', $html);
        }
    }

    public function test_si_no_salio_nada_dice_hoy_no_salio_ningun_pedido_con_los_pendientes(): void
    {
        Mail::fake();
        $this->correoReal();
        $pedido = $this->pedido($this->sala('Súper Ficticio Centro'), [$this->galleta->id => '5'], '2026-11-08');

        $this->artisan('pedidos:correo-diario')->assertSuccessful();

        $texto = $this->texto($this->enviado());
        $this->assertStringContainsString('Salió de la fábrica Hoy no salió ningún pedido.', $texto);
        $this->assertMatchesRegularExpression('/Sin empezar\s*Súper Ficticio Centro: N\.º '.$pedido->id.', de ayer/', $texto);
        $html = preg_replace('/\s+/u', ' ', $this->detalle($this->enviado()));
        $this->assertMatchesRegularExpression('/Quedó allá.*Sin empezar.*Súper Ficticio Centro N\.º '.$pedido->id.' 08\/11\/2026 Galleta de prueba 5/s', $html);
    }

    public function test_las_cajas_listas_salen_en_listos_para_salir_y_no_en_lo_que_sigue_por_mandar(): void
    {
        Mail::fake();
        $this->correoReal();
        $listo = $this->pedido($this->sala('Súper Ficticio Centro'), [$this->galleta->id => '24', $this->canilla->id => '6'], '2026-11-08');
        $otro = $this->pedido($this->sala('Abarrotes Inventados'), [$this->canilla->id => '2.5'], '2026-11-07');
        $fabrica = app(PedidosFabrica::class);
        // La caja va con 20 galletas y sin canillas (no hay).
        $fabrica->guardarBorrador($listo, ['cantidades' => [
            $listo->lineas()->where('producto_id', $this->galleta->id)->value('id') => '20',
            $listo->lineas()->where('producto_id', $this->canilla->id)->value('id') => '0',
        ]], $this->fabrica);
        $fabrica->marcarListo($listo, true, $this->fabrica, $this->version($listo));

        $sala = app(ResumenDiarioPedidos::class)->contenido(Carbon::parse('2026-11-09'), now())['salas']['Súper Ficticio Centro'];
        $this->assertSame([], $sala['por_mandar']);
        $this->assertSame([['numero' => $listo->id, 'fecha' => '08/11/2026', 'atraso' => 1, 'resto' => false, 'productos' => [['nombre' => 'Galleta de prueba', 'cantidad' => '20']]]], $sala['listos']);

        $this->artisan('pedidos:correo-diario')->assertSuccessful();

        $correo = $this->enviado();
        $texto = $this->texto($correo);
        // La caja terminada que espera allá (en la fábrica, «Terminados», 28/11/2026) va antes
        // de lo que nadie tocó; sin «Armando» si no hay ninguno armándose.
        $this->assertMatchesRegularExpression('/Quedó allá\s*Terminados, esperan que los traigan\s*Súper Ficticio Centro: N\.º '.$listo->id.', de ayer\s*Sin empezar\s*Abarrotes Inventados: N\.º '.$otro->id.', del 07\/11/', $texto);
        $this->assertStringNotContainsString('Armando', $texto);
        $this->assertStringNotContainsString('Armados', $texto);

        $pdf = preg_replace('/\s+/u', ' ', $this->detalle($correo));
        $this->assertMatchesRegularExpression('/Terminados, esperan que los traigan.*Súper Ficticio Centro N\.º '.$listo->id.' 08\/11\/2026 Galleta de prueba 20.*Sin empezar.*Abarrotes Inventados N\.º '.$otro->id.' 07\/11\/2026 Canilla de prueba 2\.5/s', $pdf);
        $this->assertStringNotContainsString('Armados', $pdf);
        $this->assertSame(1, substr_count($pdf, 'Sin empezar'));
    }

    public function test_lo_que_falta_y_va_en_otro_envio_sale_con_lo_que_sigue_por_mandar(): void
    {
        $pedido = $this->pedido($this->sala('Súper Ficticio Centro'), [$this->galleta->id => '12'], '2026-11-09');
        app(PedidosFabrica::class)->mandar($pedido, [
            'clave' => (string) Str::uuid(), 'version' => $this->version($pedido), 'sigue' => true,
            'cantidades' => [$pedido->lineas()->value('id') => '8'],
        ], $this->fabrica);

        $sala = app(ResumenDiarioPedidos::class)->contenido(Carbon::parse('2026-11-09'), now())['salas']['Súper Ficticio Centro'];

        $this->assertSame([], $sala['cerrados']);
        $this->assertSame([['numero' => $pedido->id, 'fecha' => '09/11/2026', 'atraso' => 0, 'resto' => true, 'armando' => false, 'productos' => [['nombre' => 'Galleta de prueba', 'cantidad' => '4']]]], $sala['por_mandar']);
    }

    // ══════════════════════════════ cuándo no se manda

    public function test_sin_correo_cargado_no_manda_nada_y_lo_deja_en_el_log(): void
    {
        Mail::fake();
        $this->correoReal();
        Log::spy();
        config()->set('pedidos.correo_resumen_diario', null);

        $this->artisan('pedidos:correo-diario')
            ->expectsOutput('No se mandó: falta el correo en Configuración › Rutas.')
            ->assertSuccessful();

        Mail::assertNothingSent();
        Log::shouldHaveReceived('info')->withArgs(fn ($mensaje) => str_contains($mensaje, 'resumen diario NO enviado'))->once();
        $this->assertSame(0, Activity::where('description', ResumenDiarioPedidos::AUDITORIA)->count());
    }

    public function test_no_se_repite_el_mismo_dia_aunque_se_borre_la_cache_y_al_otro_dia_si(): void
    {
        Mail::fake();
        $this->correoReal();

        $this->artisan('pedidos:correo-diario')->assertSuccessful();
        Cache::flush(); // como un cache:clear del despliegue: la auditoría sigue marcando
        $this->artisan('pedidos:correo-diario')->expectsOutput('El resumen de hoy ya se había mandado.')->assertSuccessful();

        Mail::assertSentCount(1);
        $auditoria = Activity::where('log_name', 'pedido_sala')->where('description', ResumenDiarioPedidos::AUDITORIA)->sole();
        // assertEquals: MySQL reordena las claves de la columna JSON.
        $this->assertEquals(['fecha' => '2026-11-09', 'estado' => 'enviado', 'destinatarios' => 2, 'hasta' => '2026-11-09 18:00:00', 'adjuntos' => 0], $auditoria->properties->all());
        $this->assertStringNotContainsString('ejemplo.test', $auditoria->properties->toJson(), 'los correos son datos personales');

        $this->travelTo('2026-11-10 18:00:00');
        $this->artisan('pedidos:correo-diario')->assertSuccessful();
        Mail::assertSentCount(2);
    }

    public function test_a_mano_antes_de_las_seis_no_sale_y_con_forzar_sale_sin_quitar_el_de_las_seis(): void
    {
        Mail::fake();
        $this->correoReal();
        $this->travelTo('2026-11-09 09:00:00');
        $pedido = $this->pedido($this->sala('Súper Ficticio Centro'), [$this->galleta->id => '5']);
        $this->mandar($pedido, [$this->galleta->id => '5']);

        $this->travelTo('2026-11-09 17:59:00');
        $this->artisan('pedidos:correo-diario')
            ->expectsOutputToContain('Todavía no son las 6 de la tarde')
            ->assertSuccessful();
        Mail::assertNothingSent();
        $this->assertSame(0, Activity::where('description', ResumenDiarioPedidos::AUDITORIA)->count());

        // Para probarlo: sale ya, pero no cuenta como el de las 6.
        $this->artisan('pedidos:correo-diario', ['--forzar' => true])->expectsOutput('Resumen enviado.')->assertSuccessful();
        Mail::assertSentCount(1);

        $this->travelTo('2026-11-09 18:00:00');
        $this->artisan('pedidos:correo-diario')->expectsOutput('Resumen enviado.')->assertSuccessful();
        Mail::assertSentCount(2);
        // El de las 6 trae el día entero, también lo que ya iba en el de prueba.
        $this->assertMatchesRegularExpression('/Súper Ficticio Centro.*Galleta de prueba.*5/s', $this->detalle(Mail::sent(ResumenDiarioPedidosCorreo::class)->last()));

        // Reenviarlo después de las 6 también se puede, solo con --forzar.
        $this->artisan('pedidos:correo-diario')->expectsOutput('El resumen de hoy ya se había mandado.')->assertSuccessful();
        $this->artisan('pedidos:correo-diario', ['--forzar' => true])->expectsOutput('Resumen enviado.')->assertSuccessful();
        Mail::assertSentCount(3);
        $this->assertSame(1, Activity::where('description', ResumenDiarioPedidos::AUDITORIA)->count());
    }

    public function test_si_el_envio_falla_no_queda_marcado_y_se_puede_reintentar(): void
    {
        Mail::fake();
        $this->correoReal();
        $this->mock(ConfiguracionCorreoRuntime::class)->shouldReceive('aplicar')->once()
            ->andThrow(new \RuntimeException('El servidor de correo no responde'));

        $this->artisan('pedidos:correo-diario')->assertFailed();
        Mail::assertNothingSent();
        $this->assertSame(0, Activity::where('description', ResumenDiarioPedidos::AUDITORIA)->count());

        $this->app->forgetInstance(ConfiguracionCorreoRuntime::class);
        $this->artisan('pedidos:correo-diario')->expectsOutput('Resumen enviado.')->assertSuccessful();
        Mail::assertSentCount(1);
    }

    public function test_fuera_de_produccion_no_sale_y_queda_como_simulado(): void
    {
        Mail::fake();

        $this->artisan('pedidos:correo-diario')->expectsOutput('Resumen SIMULADO: fuera de producción el correo no sale.')->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertSame('simulado', Activity::where('description', ResumenDiarioPedidos::AUDITORIA)->sole()->properties['estado']);
    }

    // ══════════════════════════════ programación y ajuste

    /** De lunes a viernes a las 18:00 y el sábado a las 13:00, hora de El Salvador; el domingo no (Melqui, 30/11/2026). */
    public function test_se_programa_de_lunes_a_viernes_a_las_seis_y_el_sabado_a_la_una_sin_domingo(): void
    {
        ScheduleFacade::swap(new Schedule(config('app.timezone')));
        require base_path('routes/console.php');

        $tareas = array_values(array_filter(
            app(Schedule::class)->events(),
            fn (Event $evento) => str_contains((string) $evento->command, 'pedidos:correo-diario'),
        ));

        $this->assertEqualsCanonicalizing(['0 18 * * 1-5', '0 13 * * 6'], array_map(fn (Event $t) => $t->expression, $tareas));
        foreach ($tareas as $tarea) {
            $this->assertSame('America/El_Salvador', (string) $tarea->timezone);
            $this->assertTrue($tarea->withoutOverlapping);
        }
        // Ningún domingo: ni sábado y lunes juntos ni todos los días.
        foreach (['2026-11-29 18:00:00', '2026-11-29 13:00:00'] as $domingo) {
            $this->travelTo(Carbon::parse($domingo, 'America/El_Salvador'));
            $this->assertFalse(collect($tareas)->contains(fn (Event $t) => $t->isDue($this->app)), $domingo);
        }
        $this->travelTo(Carbon::parse('2026-11-28 13:00:00', 'America/El_Salvador'));
        $this->assertTrue(collect($tareas)->contains(fn (Event $t) => $t->isDue($this->app)));
    }

    public function test_el_sabado_sale_a_la_una_y_antes_dice_que_todavia_no(): void
    {
        Mail::fake();
        $this->correoReal();

        $this->travelTo('2026-11-28 12:59:00');
        $this->artisan('pedidos:correo-diario')
            ->expectsOutputToContain('Todavía no es la 1 de la tarde')
            ->assertSuccessful();
        Mail::assertNothingSent();

        $this->travelTo('2026-11-28 13:00:00');
        $this->artisan('pedidos:correo-diario')->expectsOutput('Resumen enviado.')->assertSuccessful();
        // La foto es de la 1: lo vendido y lo marcado, hasta esa hora.
        $this->assertSame('la 1 de la tarde', $this->enviado()->contenido['hasta_las']);
        $this->assertStringContainsString('Este resumen llega de lunes a viernes a las 6 de la tarde y el sábado a la 1.', $this->texto($this->enviado()));
        // assertEquals: MySQL guarda el JSON con las claves en otro orden (lo mismo que en VolvioALaFabricaTest).
        $this->assertEquals(['fecha' => '2026-11-28', 'estado' => 'enviado', 'destinatarios' => 2, 'hasta' => '2026-11-28 13:00:00', 'adjuntos' => 0],
            Activity::where('description', ResumenDiarioPedidos::AUDITORIA)->sole()->properties->all());

        // Sigue saliendo una vez por día.
        $this->travelTo('2026-11-28 18:00:00');
        $this->artisan('pedidos:correo-diario')->expectsOutput('El resumen de hoy ya se había mandado.')->assertSuccessful();
        Mail::assertSentCount(1);
    }

    public function test_el_domingo_no_sale_y_a_mano_si(): void
    {
        Mail::fake();
        $this->correoReal();
        $this->travelTo('2026-11-29 18:00:00');

        $this->artisan('pedidos:correo-diario')
            ->expectsOutputToContain('El domingo el resumen no sale')
            ->assertSuccessful();
        Mail::assertNothingSent();
        $this->assertSame(0, Activity::where('description', ResumenDiarioPedidos::AUDITORIA)->count());

        $this->artisan('pedidos:correo-diario', ['--forzar' => true])->expectsOutput('Resumen enviado.')->assertSuccessful();
        Mail::assertSentCount(1);
    }

    public function test_el_ajuste_es_una_lista_de_correos_n2_y_dato_personal(): void
    {
        $definicion = app(CatalogoAjustes::class)->definicion('pedidos.correo_resumen_diario');

        $this->assertTrue($definicion->esDatoPersonal());
        $this->assertFalse($definicion->valorAuditable());
        $this->assertSame(NivelConfirmacion::N2, $definicion->nivel);
        $this->assertSame('rutas', $definicion->seccion);
        $this->assertContains('correos', $definicion->reglas);
        // Quien agregue una dirección tiene que saber cuándo llega y que lleva dinero.
        $this->assertSame('A quién va el resumen de pedidos del día', $definicion->etiqueta);
        $this->assertStringContainsString('De lunes a viernes a las 6 de la tarde y el sábado a la 1 reciben', $definicion->descripcion);
        $this->assertStringContainsString('ventas y los cobros del día', $definicion->descripcion);
    }
}

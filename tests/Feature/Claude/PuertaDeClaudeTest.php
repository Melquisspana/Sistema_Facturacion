<?php

namespace Tests\Feature\Claude;

use App\Enums\EstadoDte;
use App\Enums\ModuloSistema;
use App\Facades\Ajustes;
use App\Models\Dte;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as Ruta;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\PreparaPedidoDeClaude;
use Tests\TestCase;

/**
 * La puerta por la que entra Claude: una sola ruta, solo desde la IP exacta del puente, solo
 * con su clave y solo con el módulo prendido. Para cualquier otro no existe.
 */
class PuertaDeClaudeTest extends TestCase
{
    use PreparaPedidoDeClaude;
    use RefreshDatabase;

    private const PUENTE = '172.30.1.10';

    /** Inventada para la prueba. */
    private const CLAVE = 'clave-de-prueba';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararVenta();
        config([
            'claude.borradores_enabled' => true,
            'claude.puente_ip' => self::PUENTE,
            'claude.clave_sha256' => hash('sha256', self::CLAVE),
        ]);
    }

    /**
     * Como lo manda el puente: JSON, con su clave y sin decir qué acepta.
     *
     * @param  array<string, mixed>|string  $pedido
     * @param  array<string, string>  $servidor
     */
    private function pedir(array|string $pedido = [], string $desde = self::PUENTE, ?string $clave = self::CLAVE, array $servidor = []): TestResponse
    {
        return $this->call('POST', '/api/claude/borradores', [], [], [], $servidor + array_filter([
            'REMOTE_ADDR' => $desde,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => $clave === null ? null : 'Bearer '.$clave,
        ]), is_string($pedido) ? $pedido : (string) json_encode($this->pedidoDeClaude($pedido)));
    }

    // --- Con todo en regla ---

    public function test_deja_el_borrador_y_no_emite_nada(): void
    {
        Http::fake();

        $respuesta = $this->pedir()->assertCreated()
            ->assertJsonPath('estado', 'hecho')->assertJsonPath('preguntas', []);

        $dte = Dte::sole();
        $this->assertStringEndsWith('/facturacion/'.$dte->id, $respuesta->json('enlace'));
        $this->assertSame(EstadoDte::Borrador, $dte->estado);
        $this->assertNull($dte->created_by);
        $this->assertNull($dte->marcaDeClaude->causer_id);
        Http::assertNothingSent();

        $this->pedir()->assertOk()->assertJsonPath('estado', 'ya_estaba')->assertJsonPath('enlace', $respuesta->json('enlace'));
        $this->assertSame(1, Dte::count());
    }

    public function test_el_texto_llega_en_json_con_un_dato_por_renglon(): void
    {
        $respuesta = $this->pedir()->assertCreated();

        $this->assertStringContainsString('Ya está el borrador.', $respuesta->json('texto'));
        $this->assertContains('- 24 × Dulce de leche a $1.05 (precio general)', explode("\n", $respuesta->json('texto')));
        // En lo que viaja, el salto va escapado, como pide JSON.
        $this->assertStringContainsString('borrador.\nCliente: ', (string) $respuesta->getContent());
    }

    public function test_una_duda_contesta_422_con_lo_que_hay_que_preguntar(): void
    {
        $this->pedir(['cliente' => 'no existe'])->assertUnprocessable()
            ->assertJsonPath('estado', 'falta')->assertJsonPath('enlace', null)->assertJsonPath('preguntas.0.campo', 'cliente');
        $this->assertSame(0, Dte::count());
    }

    public function test_lo_que_no_esta_en_la_lista_se_ignora(): void
    {
        $this->pedir([
            'ambiente' => '01', 'fecha_emision' => '2020-01-01', 'observaciones' => 'no va', 'correlativo_id' => 9, 'condicion_operacion' => 3,
            'descuento_global' => 50, 'aplica_retencion' => true, 'created_by' => 1, 'cliente_id' => 999, 'aparte_de' => 1,
            'productos' => [['producto' => 'coco', 'cantidad' => 1, 'descuento_monto' => 1, 'precio_unitario' => 9]],
        ])->assertCreated();

        $dte = Dte::sole();
        $this->assertSame('00', $dte->ambiente->value);
        $this->assertSame('2026-12-21', $dte->fecha_emision->format('Y-m-d'));
        foreach (['observaciones', 'correlativo_id', 'created_by'] as $campo) {
            $this->assertNull($dte->{$campo}, $campo);
        }
        $this->assertSame(2, $dte->condicion_operacion->value);
        $this->assertSame('0.00', $dte->total_descuento);
        $this->assertFalse($dte->aplica_retencion_iva);
        $this->assertSame('0.950000', $dte->lineas->sole()->precio_unitario);
        $this->assertSame('0.00', $dte->lineas->sole()->descuento_monto);
    }

    public function test_un_pedido_largo_entra_con_la_frase_tal_cual(): void
    {
        $productos = [];
        foreach (range(1, 60) as $n) {
            Producto::factory()->create(['codigo' => 'ZZ-'.$n, 'nombre' => 'Dulce surtido '.$n, 'precio_unitario' => 1]);
            $productos[] = ['producto' => 'dulce surtido '.$n, 'cantidad' => 12];
        }
        $frase = 'haceme uno para súper ejemplo centro con '.collect($productos)->map(fn (array $p) => $p['cantidad'].' '.$p['producto'])->implode(', ');
        $this->assertGreaterThan(1200, mb_strlen($frase));

        $this->pedir(['mensaje' => $frase, 'productos' => $productos])->assertCreated();
        $this->assertSame($frase, Dte::sole()->marcaDeClaude->getExtraProperty('mensaje'));
    }

    public function test_hay_una_sola_ruta_y_solo_deja_borradores(): void
    {
        $rutas = collect(Route::getRoutes()->getRoutes())->filter(fn (Ruta $r) => str_starts_with($r->uri(), 'api/claude'))->values();

        $this->assertCount(1, $rutas);
        $this->assertSame(['POST'], $rutas[0]->methods());
        $this->assertSame('api/claude/borradores', $rutas[0]->uri());
        $this->assertSame('api.claude.borradores', $rutas[0]->getName());
        $this->assertContains('claude.puerta', $rutas[0]->gatherMiddleware());
        $this->assertContains('throttle:claude', $rutas[0]->gatherMiddleware());
    }

    // --- Quién no pasa ---

    /** @return array<string, array{array<string, mixed>}> */
    public static function sinConfigurar(): array
    {
        return [
            'módulo apagado' => [['claude.borradores_enabled' => false]],
            'sin la IP del puente' => [['claude.puente_ip' => null]],
            'sin la huella de la clave' => [['claude.clave_sha256' => null]],
            'sin nada' => [['claude.puente_ip' => '', 'claude.clave_sha256' => '']],
        ];
    }

    /** @param  array<string, mixed>  $config */
    #[DataProvider('sinConfigurar')]
    public function test_apagada_o_sin_configurar_no_existe(array $config): void
    {
        config($config);

        $this->pedir()->assertNotFound();
        $this->pedir(clave: null)->assertNotFound();
        $this->assertSame(0, Dte::count());
    }

    public function test_desde_otro_lugar_no_existe_aunque_traiga_la_clave_o_diga_ser_el_puente(): void
    {
        $this->pedir(desde: '192.168.50.20')->assertNotFound();
        // La puerta de enlace de la misma red tampoco.
        $this->pedir(desde: '172.30.1.1')->assertNotFound();
        $this->pedir(desde: '192.168.50.20', servidor: ['HTTP_X_FORWARDED_FOR' => self::PUENTE])->assertNotFound();

        // Y por el proxy de confianza, donde Laravel sí le cree a esa cabecera.
        config(['trustedproxy.proxies' => ['172.30.0.10']]);
        $this->pedir(desde: '172.30.0.10', servidor: ['HTTP_X_FORWARDED_FOR' => self::PUENTE])->assertNotFound();
        $this->assertSame(0, Dte::count());
    }

    public function test_sin_la_clave_o_con_otra_contesta_401(): void
    {
        $this->pedir(clave: null)->assertUnauthorized()->assertJsonStructure(['message']);
        $this->pedir(clave: 'otra')->assertUnauthorized();
        // La huella que está en el servidor no sirve de clave.
        $this->pedir(clave: hash('sha256', self::CLAVE))->assertUnauthorized();

        // Si al generarla quedó la huella de «nada», sin clave tampoco se entra.
        config(['claude.clave_sha256' => hash('sha256', '')]);
        $this->pedir(clave: null)->assertUnauthorized();
        $this->assertSame(0, Dte::count());
    }

    // --- Un pedido mal armado ---

    /** @return array<string, array{array<string, mixed>|string, list<string>}> */
    public static function malArmados(): array
    {
        $con = fn (array $linea) => ['productos' => [['producto' => 'leche', 'cantidad' => 1], $linea + ['producto' => 'coco', 'cantidad' => 1]]];

        return [
            'vacío' => ['{}', ['sistema', 'cliente', 'productos.0']],
            'no es JSON' => ['{mal', ['sistema', 'cliente', 'productos.0']],
            'mensaje muy largo' => [['mensaje' => str_repeat('a', 3001)], ['sistema']],
            'cliente que no es texto' => [['cliente' => ['id' => 1]], ['cliente']],
            'sala muy larga' => [['sala' => str_repeat('a', 201)], ['sala']],
            'orden muy larga' => [['orden_compra' => str_repeat('1', 51)], ['orden_compra']],
            'sin productos' => [['productos' => []], ['productos.0']],
            'productos que no son una lista' => [['productos' => ['a' => ['producto' => 'coco', 'cantidad' => 1]]], ['productos.0']],
            'demasiados productos' => [['productos' => array_fill(0, 61, ['producto' => 'coco', 'cantidad' => 1])], ['productos.0']],
            'producto vacío' => [$con(['producto' => ' ']), ['productos.1']],
            'cantidad cero' => [$con(['cantidad' => 0]), ['productos.1']],
            'cantidad con decimales' => [$con(['cantidad' => 1.5]), ['productos.1']],
            'cantidad de más' => [$con(['cantidad' => 1000000]), ['productos.1']],
            'cantidad que no es un número' => [$con(['cantidad' => true]), ['productos.1']],
            'precio cero' => [$con(['precio' => 0]), ['productos.1']],
            'precio con la e' => [$con(['precio' => '1e3']), ['productos.1']],
            'precio con más decimales de los que se comparan' => [$con(['precio' => '1.037500001']), ['productos.1']],
        ];
    }

    /**
     * @param  array<string, mixed>|string  $pedido
     * @param  list<string>  $campos
     */
    #[DataProvider('malArmados')]
    public function test_un_pedido_mal_armado_contesta_con_el_mismo_formato(array|string $pedido, array $campos): void
    {
        $respuesta = $this->pedir($pedido)->assertUnprocessable()->assertJsonPath('estado', 'falta')->assertJsonPath('enlace', null);

        $this->assertStringStartsWith('application/json', (string) $respuesta->headers->get('Content-Type'));
        $this->assertSame($campos, array_values(array_unique(array_column($respuesta->json('preguntas'), 'campo'))));
        foreach ($respuesta->json('preguntas') as $pregunta) {
            $this->assertDoesNotMatchRegularExpression('/validation\.|productos\.\d|orden_compra|mensaje tiene/', $pregunta['pregunta']);
        }
        $this->assertSame(0, Dte::count());
    }

    // --- El límite ---

    public function test_pasado_el_limite_contesta_429_y_otra_ip_no_gasta_el_del_puente(): void
    {
        foreach (range(1, 11) as $n) {
            $otra = $this->pedir('{}', desde: '192.168.50.20');
        }
        $otra->assertTooManyRequests();

        foreach (range(1, 10) as $n) {
            $this->pedir('{}')->assertUnprocessable();
        }
        $respuesta = $this->pedir('{}')->assertTooManyRequests()->assertJsonStructure(['message']);
        $this->assertGreaterThan(0, (int) $respuesta->headers->get('Retry-After'));

        $this->travel(61)->seconds();
        $this->pedir('{}')->assertUnprocessable();
    }

    public function test_hasta_sesenta_por_dia(): void
    {
        foreach (range(1, 6) as $minuto) {
            foreach (range(1, 10) as $n) {
                $this->pedir('{}')->assertUnprocessable();
            }
            $this->travel(61)->seconds();
        }
        $this->pedir('{}')->assertTooManyRequests();

        $this->travel(1)->days();
        $this->pedir('{}')->assertUnprocessable();
    }

    // --- El interruptor ---

    public function test_nace_apagado_y_se_prende_y_se_apaga_desde_configuracion(): void
    {
        config([
            'claude.borradores_enabled' => (require config_path('claude.php'))['borradores_enabled'],
            // Es el único módulo que viene prendido: sin él, el formulario apagaría algo más.
            'planilla.pagos_enabled' => false,
        ]);
        $modulo = ModuloSistema::BorradoresClaude;
        $this->assertFalse($modulo->activo());
        $this->assertSame('modulos.borradores_claude', $modulo->clave());
        $this->pedir()->assertNotFound();

        $admin = User::factory()->create(['activo' => true])->assignRole('administrador');
        $this->actingAs($admin)->get(route('configuracion.modulos'))->assertOk()
            ->assertSee('Borradores de Claude')->assertSee('emitirlos lo hace una persona');
        $this->actingAs($admin)->put(route('configuracion.modulos.update'), ['borradores_claude' => '1'])->assertSessionHasNoErrors();
        $this->app['auth']->logout();

        $this->assertTrue(Ajustes::bool($modulo->clave()));
        $cambio = Activity::where('log_name', 'ajustes')->latest('id')->firstOrFail();
        $this->assertSame([$modulo->clave(), $admin->id], [$cambio->getExtraProperty('clave'), $cambio->causer_id]);
        $this->pedir()->assertCreated();

        // Apagar pide confirmar, y lo que ya dejó sigue ahí.
        $this->actingAs($admin)->put(route('configuracion.modulos.update'), [])->assertOk()->assertSee('Claude ya no puede dejar borradores.');
        $this->actingAs($admin)->put(route('configuracion.modulos.update'), ['confirmacion' => '1'])->assertSessionHasNoErrors();
        $this->pedir()->assertNotFound();
        $this->assertSame(1, Dte::count());
    }
}

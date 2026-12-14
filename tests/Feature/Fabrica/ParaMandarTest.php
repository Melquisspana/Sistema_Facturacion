<?php

namespace Tests\Feature\Fabrica;

use App\Enums\EstadoPedidoSala;
use App\Mail\Pedidos\ResumenDiarioPedidosCorreo;
use App\Models\Cliente;
use App\Models\ClienteSucursal;
use App\Models\PedidoSala;
use App\Models\PedidoSalaEnvio;
use App\Models\PersonalRuta;
use App\Models\Producto;
use App\Models\Ruta;
use App\Models\UnidadMedida;
use App\Models\User;
use App\Services\Rutas\PdfFabricaDiario;
use App\Services\Rutas\PedidosFabrica;
use App\Support\Correo\CandadoCorreoReal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * «Terminados» (Melqui, 28/11/2026): los pedidos se arman en la fábrica («allá») y alguien
 * lleva las cajas a la casa («aquí»), donde se facturan. «Imprimir sin mandar» y «Listo para
 * salir» dejan la caja terminada en su propio apartado, sin envío; «Mandar» registra el envío
 * igual que «Imprimir y mandar», pero sin imprimir: la caja ya tiene su papel encima. Recién
 * entonces llega a facturación y el correo de las 18:00 lo da por salido. Datos inventados.
 */
class ParaMandarTest extends TestCase
{
    use RefreshDatabase;

    private User $fabrica;

    private User $vendedor;

    private PersonalRuta $persona;

    private Ruta $ruta;

    private ClienteSucursal $sala;

    private ClienteSucursal $otraSala;

    private Producto $galleta;

    private Producto $canilla;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-09 09:00:00');
        config()->set('planta.enabled', false);

        $this->fabrica = User::factory()->create(['activo' => true, 'name' => 'Pedidos Inventada'])->assignRole('fabrica');
        $this->vendedor = User::factory()->create(['activo' => true])->assignRole('vendedor');
        $this->persona = PersonalRuta::create(['nombre' => 'Carlos Inventado', 'user_id' => $this->vendedor->id]);
        $this->ruta = Ruta::create(['nombre' => 'Ruta Inventada']);
        $this->sala = $this->sala('Súper Ficticio Centro', '9001');
        $this->otraSala = $this->sala('Tienda Inventada Norte', '9002');

        UnidadMedida::create(['codigo' => '59', 'nombre' => 'Unidad', 'abreviatura' => 'u', 'activo' => true]);
        // Con su lugar en la hoja del cliente (posicion_oc): así salen en todas las pantallas.
        $this->galleta = Producto::factory()->create(['nombre' => 'Galleta de prueba', 'codigo' => 'G01', 'precio_unitario' => 7.77, 'posicion_oc' => 1]);
        $this->canilla = Producto::factory()->create(['nombre' => 'Canilla de prueba', 'codigo' => 'C01', 'precio_unitario' => 3.33, 'posicion_oc' => 2]);

        $this->actingAs($this->fabrica);
    }

    private function sala(string $nombre, string $codigo): ClienteSucursal
    {
        return Cliente::factory()->create(['nombre' => $nombre])
            ->sucursales()->create(['nombre' => $nombre, 'codigo' => $codigo, 'ruta_id' => $this->ruta->id]);
    }

    /** @param  array<int, string>  $cantidades  [producto_id => cantidad] */
    private function pedido(array $cantidades, ?ClienteSucursal $sala = null): PedidoSala
    {
        $pedido = PedidoSala::create([
            'cliente_sucursal_id' => ($sala ?? $this->sala)->id, 'ruta_id' => $this->ruta->id,
            'sacado_por_id' => $this->persona->id, 'registrado_por' => $this->vendedor->id,
            'fecha' => '2026-11-09', 'estado' => EstadoPedidoSala::Registrado,
        ]);
        foreach ($cantidades as $producto => $cantidad) {
            $pedido->lineas()->create(['producto_id' => $producto, 'cantidad' => $cantidad]);
        }

        return $pedido;
    }

    private function linea(PedidoSala $pedido, Producto $producto): int
    {
        return $pedido->lineas()->where('producto_id', $producto->id)->value('id');
    }

    private function version(PedidoSala $pedido): string
    {
        return PedidoSala::query()->with(app(PedidosFabrica::class)->relaciones())->findOrFail($pedido->id)->versionProduccion();
    }

    /** Lo marcado en la hoja, que se guarda solo. */
    private function marcar(PedidoSala $pedido, array $cantidades, array $motivos = [], bool $sigue = false): void
    {
        $porLinea = fn (array $datos) => collect($datos)->mapWithKeys(fn ($v, $producto) => [$this->linea($pedido, Producto::findOrFail($producto)) => $v])->all();
        $this->patchJson(route('fabrica.pedidos.borrador', $pedido), [
            'cantidades' => $porLinea($cantidades), 'motivos' => $porLinea($motivos), 'sigue' => $sigue,
        ])->assertOk();
    }

    /** «Imprimir sin mandar» desde la hoja: su formulario lleva la versión con que se abrió. */
    private function imprimirSinMandar(PedidoSala $pedido, ?string $version = null): TestResponse
    {
        return $this->patch(route('fabrica.pedidos.listo', $pedido), ['listo' => '1', 'papel' => '1', 'version' => $version ?? $this->version($pedido)]);
    }

    /** «Listo para salir» (con la versión de la hoja) o «Quitar de Terminados» (sin versión). */
    private function listo(PedidoSala $pedido, bool $listo = true): TestResponse
    {
        return $this->patch(route('fabrica.pedidos.listo', $pedido), $listo ? ['listo' => '1', 'version' => $this->version($pedido)] : ['listo' => '0']);
    }

    /** «Mandar» (o «Imprimir y mandar» con `imprimir`) desde la tarjeta de «Terminados». */
    private function mandarCaja(PedidoSala $pedido, ?string $clave = null, ?string $version = null, bool $imprimir = false): TestResponse
    {
        return $this->post(route('fabrica.pedidos.mandar-caja', $pedido), [
            'clave' => $clave ?? (string) Str::uuid(), 'version' => $version ?? $this->version($pedido),
        ] + ($imprimir ? ['imprimir' => '1'] : []));
    }

    private function paraMandar(): string
    {
        return $this->get(route('fabrica.pedidos.index', ['ver' => 'para-mandar']))->assertOk()->getContent();
    }

    /** La tarjeta de la lista de ese pedido, con sus botones; null si no está. */
    private function tarjeta(string $html, PedidoSala $pedido): ?string
    {
        return preg_match('/<li\b[^>]*>(?:(?!<\/li>).)*id="pedido-'.$pedido->id.'"(?:(?!<\/li>).)*<\/li>/s', $html, $m) ? $m[0] : null;
    }

    private function seccion(string $html, string $titulo): ?string
    {
        return preg_match('/<section aria-label="'.preg_quote($titulo, '/').'"[^>]*>(.*?)<\/section>/s', $html, $m) ? $m[1] : null;
    }

    private function cuantas(PedidoSala $pedido, string $descripcion): int
    {
        return Activity::query()->where('log_name', 'pedido_sala')->where('subject_id', $pedido->id)->where('description', $descripcion)->count();
    }

    // ══════════════════════════════ 1. a «Terminados», sin envío

    public function test_imprimir_sin_mandar_saca_el_papel_y_deja_el_pedido_en_para_mandar_sin_envio(): void
    {
        $pedido = $this->pedido([$this->galleta->id => '10', $this->canilla->id => '5']);
        $this->marcar($pedido, [$this->canilla->id => '0'], [$this->canilla->id => 'No hay canillas']);

        // La hoja: termina de guardar lo marcado y manda su formulario, con la versión de la hoja.
        $html = $this->get(route('fabrica.pedidos.show', $pedido))->assertOk()->getContent();
        $this->assertSame(1, preg_match_all('/<button type="button" @click="salir\(\(\) => \$refs\.caja\.submit\(\)\)"[^>]*>\s*Imprimir sin mandar\s*<\/button>/', $html), 'una sola vez, en la barra, también en el celular');
        $this->assertMatchesRegularExpression('/<form method="POST" action="'.preg_quote(route('fabrica.pedidos.listo', $pedido), '/').'" x-ref="caja"[^>]*>'
            .'(?:(?!<\/form>).)*name="listo" value="1"(?:(?!<\/form>).)*name="papel" value="1"(?:(?!<\/form>).)*name="version" value="'.$this->version($pedido).'"/s', $html);

        $this->imprimirSinMandar($pedido)->assertSessionHasNoErrors()
            ->assertRedirect(route('fabrica.pedidos.caja', $pedido))
            ->assertSessionHas('status', 'El pedido de Súper Ficticio Centro quedó en «Terminados».');

        // El papel sale como siempre y se imprime solo; el aviso sigue para cuando vuelvan a la lista.
        $this->get(route('fabrica.pedidos.caja', $pedido))->assertOk()
            ->assertSee('ORDEN PARA LA CAJA')->assertSee('Todavía no salió')->assertSee('window.print()', false)
            ->assertSeeInOrder(['Galleta de prueba', '10', 'Canilla de prueba', '0', '5', 'No hay canillas']);
        $this->get(route('fabrica.pedidos.index'))->assertSee('El pedido de Súper Ficticio Centro quedó en «Terminados».');

        // La caja sigue allá: sin envío, sin facturación, y quién sacó el papel queda anotado.
        $this->assertSame(EstadoPedidoSala::Listo, $pedido->refresh()->estado);
        $this->assertSame(0, PedidoSalaEnvio::count());
        $this->assertSame(0, PedidoSalaEnvio::query()->porFacturar()->count());
        $this->assertSame(1, $this->cuantas($pedido, PedidosFabrica::AUDITORIA_LISTO));
        $papel = Activity::query()->where('subject_id', $pedido->id)->where('description', PedidosFabrica::AUDITORIA_PAPEL)->sole();
        $this->assertSame($this->fabrica->id, $papel->causer_id);

        // En la lista sale de «Por mandar» y pasa a su propio apartado, con «Mandar» y sin
        // «Imprimir y mandar»: la caja ya tiene su papel.
        $this->get(route('fabrica.pedidos.index'))->assertOk()
            ->assertSeeInOrder(['Por mandar (0)', 'Terminados (1)', 'Hechos hoy'])
            ->assertDontSee('id="pedido-'.$pedido->id.'"', false);
        $tarjeta = $this->tarjeta((string) $this->seccion($this->paraMandar(), 'Terminados'), $pedido);
        $this->assertNotNull($tarjeta);
        $this->assertStringContainsString('action="'.route('fabrica.pedidos.mandar-caja', $pedido).'"', $tarjeta);
        $this->assertMatchesRegularExpression('/>\s*Mandar<span class="sr-only"> el pedido de Súper Ficticio Centro<\/span>\s*<\/button>/', $tarjeta);
        $this->assertStringContainsString('name="version" value="'.$this->version($pedido).'"', $tarjeta);
        $this->assertStringNotContainsString('Imprimir y mandar', $tarjeta);
        $this->assertStringNotContainsString('name="imprimir"', $tarjeta);
    }

    public function test_imprimir_sin_mandar_con_la_hoja_vieja_avisa_y_no_saca_el_papel(): void
    {
        $pedido = $this->pedido([$this->galleta->id => '10']);
        $vieja = $this->version($pedido);
        // Mientras arman, el vendedor sube las galletas.
        $pedido->lineas()->update(['cantidad' => '20']);

        $this->from(route('fabrica.pedidos.show', $pedido))->imprimirSinMandar($pedido, $vieja)
            ->assertRedirect(route('fabrica.pedidos.show', $pedido))
            ->assertSessionHasErrors(['pedido' => PedidosFabrica::CAMBIO]);
        $this->assertSame(EstadoPedidoSala::Registrado, $pedido->refresh()->estado);
        $this->assertSame(0, $this->cuantas($pedido, PedidosFabrica::AUDITORIA_PAPEL));
    }

    public function test_listo_para_salir_tambien_va_a_para_mandar_y_sin_papel_queda_imprimir_y_mandar(): void
    {
        $sinPapel = $this->pedido([$this->galleta->id => '10']);
        $conPapel = $this->pedido([$this->canilla->id => '6'], $this->otraSala);

        $this->listo($sinPapel)->assertRedirect(route('fabrica.pedidos.index'))
            ->assertSessionHas('status', 'El pedido de Súper Ficticio Centro quedó en «Terminados».')
            ->assertSessionHas('deshacer', ['tipo' => 'listo', 'pedido' => $sinPapel->id]);
        // Listo primero y el papel después: el segundo toque no lo cambia, pero el papel queda anotado.
        $this->listo($conPapel);
        $this->imprimirSinMandar($conPapel)->assertRedirect(route('fabrica.pedidos.caja', $conPapel))
            ->assertSessionHas('status', 'El pedido de Tienda Inventada Norte ya estaba en «Terminados».');
        $this->assertSame(1, $this->cuantas($conPapel, PedidosFabrica::AUDITORIA_LISTO));

        $html = $this->paraMandar();
        $this->assertStringContainsString('Terminados (2)', $html);
        // El que nunca sacó su papel: «Mandar» y, a mano, «Imprimir y mandar».
        $tarjeta = (string) $this->tarjeta($html, $sinPapel);
        $this->assertSame(2, substr_count($tarjeta, 'action="'.route('fabrica.pedidos.mandar-caja', $sinPapel).'"'));
        $this->assertMatchesRegularExpression('/name="imprimir" value="1"(?:(?!<\/form>).)*>\s*Imprimir y mandar<span class="sr-only"> el pedido de Súper Ficticio Centro<\/span>\s*<\/button>/s', $tarjeta);
        // El que ya tiene su papel: solo «Mandar».
        $this->assertStringNotContainsString('Imprimir y mandar', (string) $this->tarjeta($html, $conPapel));

        // «Imprimir y mandar» desde ahí: registra el envío y abre la hoja para imprimir, como siempre.
        $this->mandarCaja($sinPapel, imprimir: true)->assertSessionHasNoErrors()
            ->assertRedirect(route('fabrica.pedidos.imprimir', [$sinPapel, PedidoSalaEnvio::where('pedido_sala_id', $sinPapel->id)->sole()]))
            ->assertSessionHas('status', 'Salió el pedido de Súper Ficticio Centro.');
        $this->assertSame(EstadoPedidoSala::Enviado, $sinPapel->refresh()->estado);
    }

    // ══════════════════════════════ 2. «Mandar»

    public function test_mandar_registra_el_mismo_envio_que_imprimir_y_mandar_sin_imprimir_y_una_sola_vez(): void
    {
        $uno = $this->pedido([$this->galleta->id => '10', $this->canilla->id => '5']);
        $dos = $this->pedido([$this->galleta->id => '10', $this->canilla->id => '5'], $this->otraSala);
        foreach ([$uno, $dos] as $pedido) {
            $this->marcar($pedido, [$this->galleta->id => '7'], [$this->galleta->id => 'Se quemaron']);
            $this->imprimirSinMandar($pedido)->assertSessionHasNoErrors();
        }

        // Uno, con «Imprimir y mandar» desde la hoja: manda lo que la hoja tiene puesto.
        $this->post(route('fabrica.pedidos.mandar', $uno), [
            'clave' => (string) Str::uuid(), 'version' => $this->version($uno),
            'cantidades' => [$this->linea($uno, $this->galleta) => '7', $this->linea($uno, $this->canilla) => '5'],
            'motivos' => [$this->linea($uno, $this->galleta) => 'Se quemaron'],
        ])->assertSessionHasNoErrors();

        // Dos, con «Mandar» desde «Terminados»: la tarjeta solo lleva la clave y la versión.
        $this->travelTo('2026-11-09 15:00:00');
        $clave = (string) Str::uuid();
        $respuesta = $this->from(route('fabrica.pedidos.index', ['ver' => 'para-mandar']))->mandarCaja($dos, $clave)->assertSessionHasNoErrors();
        $envio = PedidoSalaEnvio::where('pedido_sala_id', $dos->id)->sole();
        // No devuelve la hoja: vuelve a la lista con el aviso y «Deshacer».
        $respuesta->assertRedirect(route('fabrica.pedidos.index', ['ver' => 'para-mandar']))
            ->assertSessionHas('status', 'Salió el pedido de Tienda Inventada Norte. Lo que faltó no va.')
            ->assertSessionHas('deshacer', ['tipo' => 'envio', 'pedido' => $dos->id, 'envio' => $envio->id]);

        // El mismo envío: lo que lleva, el estado, el motivo, quién y la auditoría.
        $lleva = fn (PedidoSala $p) => PedidoSalaEnvio::where('pedido_sala_id', $p->id)->sole()->lineas()->with('linea')->get()
            ->mapWithKeys(fn ($l) => [$l->linea->producto_id => (string) $l->cantidad])->sortKeys()->all();
        $this->assertSame([$this->galleta->id => '7.0000', $this->canilla->id => '5.0000'], $lleva($dos));
        $this->assertSame($lleva($uno), $lleva($dos));
        foreach ([$uno, $dos] as $pedido) {
            $this->assertSame(EstadoPedidoSala::Enviado, $pedido->refresh()->estado);
            $this->assertSame('Se quemaron', $pedido->lineas()->where('producto_id', $this->galleta->id)->value('motivo_no_enviado'));
            $this->assertSame(0, $pedido->lineas()->whereNotNull('va_borrador')->count());
            $this->assertNull($pedido->armando_desde);
            $this->assertSame(1, $this->cuantas($pedido, PedidosFabrica::AUDITORIA_PARTE));
        }
        $this->assertSame(1, $envio->numero);
        $this->assertSame($this->fabrica->id, $envio->registrado_por);
        $this->assertSame('2026-11-09', $envio->fecha->toDateString());
        // Recién ahora llega a facturación.
        $this->assertSame(2, PedidoSalaEnvio::query()->porFacturar()->count());

        // Tocado dos veces: un solo envío, sin error.
        $this->mandarCaja($dos, $clave)->assertSessionHasNoErrors()
            ->assertRedirect(route('fabrica.pedidos.index', ['ver' => 'para-mandar']));
        $this->assertSame(1, PedidoSalaEnvio::where('pedido_sala_id', $dos->id)->count());
        $this->assertSame(1, $this->cuantas($dos, PedidosFabrica::AUDITORIA_PARTE));

        // Ya no espera allá; «Deshacer» desde la lista lo vuelve a dejar por mandar.
        $this->assertNull($this->tarjeta($this->paraMandar(), $dos));
        $this->from(route('fabrica.pedidos.index', ['ver' => 'para-mandar']))
            ->patch(route('fabrica.pedidos.anular-envio', [$dos, $envio]))->assertSessionHasNoErrors();
        $this->assertTrue($dos->refresh()->estaPorMandar());
    }

    public function test_mandar_respeta_lo_que_falta_va_en_otro_envio(): void
    {
        $pedido = $this->pedido([$this->galleta->id => '10', $this->canilla->id => '5']);
        $this->marcar($pedido, [$this->galleta->id => '10', $this->canilla->id => '0'], sigue: true);
        $this->listo($pedido);

        $this->mandarCaja($pedido)->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Salió una parte de Súper Ficticio Centro. Lo que falta sigue pendiente.');
        $this->assertSame(EstadoPedidoSala::Parcial, $pedido->refresh()->estado);
        $this->assertSame(['10.0000'], PedidoSalaEnvio::sole()->lineas()->pluck('cantidad')->map(fn ($c) => (string) $c)->all());
    }

    public function test_mandar_con_la_tarjeta_vieja_avisa_en_vez_de_mandar_otra_cosa(): void
    {
        $pedido = $this->pedido([$this->galleta->id => '10']);
        $this->imprimirSinMandar($pedido);
        $vieja = $this->version($pedido);
        $lista = route('fabrica.pedidos.index', ['ver' => 'para-mandar']);

        // Con la tarjeta en pantalla, el pedido cambió y sigue en «Terminados».
        $pedido->lineas()->update(['cantidad' => '20']);
        $this->from($lista)->mandarCaja($pedido, version: $vieja)
            ->assertRedirect($lista)->assertSessionHasErrors(['pedido' => PedidosFabrica::CAMBIO]);
        $this->assertSame(0, PedidoSalaEnvio::count());
        $this->assertSame(EstadoPedidoSala::Listo, $pedido->refresh()->estado);

        // Ya no está en «Terminados» (la caja quedó a medias): tampoco, aunque la versión sea la de ahora.
        $this->listo($pedido, false);
        $this->from($lista)->mandarCaja($pedido)->assertSessionHasErrors(['pedido' => PedidosFabrica::NO_ESTA_PARA_MANDAR]);
        $this->assertSame(0, PedidoSalaEnvio::count());

        // Sin clave ni versión: la pantalla quedó vieja.
        $this->post(route('fabrica.pedidos.mandar-caja', $pedido), [])->assertSessionHasErrors(['clave', 'version']);
        $this->assertSame(0, PedidoSalaEnvio::count());
    }

    public function test_mandar_es_solo_de_quien_arma(): void
    {
        $pedido = $this->pedido([$this->galleta->id => '10']);
        $this->listo($pedido);

        $this->actingAs($this->vendedor);
        $this->mandarCaja($pedido)->assertForbidden();
        auth()->logout();
        $this->mandarCaja($pedido)->assertRedirect(route('login'));

        $this->assertSame(0, PedidoSalaEnvio::count());
        $this->assertSame(EstadoPedidoSala::Listo, $pedido->refresh()->estado);
    }

    // ══════════════════════════════ 3. quitar de «Terminados»

    public function test_quitar_de_para_mandar_lo_devuelve_a_la_lista(): void
    {
        $pedido = $this->pedido([$this->galleta->id => '10']);
        $this->imprimirSinMandar($pedido);

        // En la hoja, el botón dice adónde vuelve.
        $this->get(route('fabrica.pedidos.show', $pedido))->assertOk()
            ->assertSee('Quitar de «Terminados»')->assertDontSee('Quitar de listos')
            ->assertSee('name="listo" value="0"', false);

        $this->from(route('fabrica.pedidos.show', $pedido))->listo($pedido, false)
            ->assertRedirect(route('fabrica.pedidos.show', $pedido))
            ->assertSessionHas('status', 'El pedido de Súper Ficticio Centro ya no está en «Terminados».');
        $this->assertSame(EstadoPedidoSala::Registrado, $pedido->refresh()->estado);
        $this->assertNotNull($pedido->armando_desde, 'lo que hay en la caja queda anotado y sigue armándose');

        $html = $this->get(route('fabrica.pedidos.index'))->assertOk()->assertSeeInOrder(['Por mandar (1)', 'Terminados (0)'])->getContent();
        $hoy = (string) $this->seccion($html, 'De hoy');
        $this->assertStringContainsString('id="pedido-'.$pedido->id.'"', $hoy);
        $this->assertStringContainsString('Armando', $hoy);
        $this->assertNull($this->tarjeta($this->paraMandar(), $pedido));
        $this->assertStringContainsString('No hay cajas esperando.', $this->paraMandar());
    }

    // ══════════════════════════════ 4. el correo y el vendedor

    public function test_el_correo_separa_lo_que_espera_alla_de_lo_que_salio_hoy(): void
    {
        config()->set('pedidos.correo_resumen_diario', 'oficina@ejemplo.test');
        $armandose = $this->sala('Sala Armándose', '9003');
        $espera = $this->pedido([$this->galleta->id => '10']);
        $vino = $this->pedido([$this->canilla->id => '6'], $this->otraSala);
        $armando = $this->pedido([$this->galleta->id => '3'], $armandose);
        $this->imprimirSinMandar($espera)->assertSessionHasNoErrors();
        $this->listo($vino);
        $this->mandarCaja($vino)->assertSessionHasNoErrors();
        $this->marcar($armando, [$this->galleta->id => '1']);

        Mail::fake();
        $this->app->instance(CandadoCorreoReal::class, new class extends CandadoCorreoReal
        {
            public function debeSimular(): bool
            {
                return false;
            }
        });
        $this->travelTo('2026-11-09 18:00:00');
        $this->artisan('pedidos:correo-diario')->assertSuccessful();
        $correo = Mail::sent(ResumenDiarioPedidosCorreo::class)->sole();
        $leido = fn (string $html) => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) preg_replace('/^.*<body[^>]*>/s', '', $html)))));
        $texto = $leido($correo->render());
        $pdf = $leido(app(PdfFabricaDiario::class)->html($correo->contenido));

        // Lo que vino: solo lo que se mandó.
        $salio = substr($texto, strpos($texto, 'Salió de la fábrica'), strpos($texto, 'Quedó allá') - strpos($texto, 'Salió de la fábrica'));
        $this->assertMatchesRegularExpression('/Tienda Inventada Norte: \d{2}:\d{2}\./u', $salio);
        $this->assertStringNotContainsString('Súper Ficticio Centro', $salio);

        // Lo que está allá: lo terminado que espera que lo traigan, aparte de lo que se arma.
        $this->assertStringContainsString(
            'Quedó allá Terminados, esperan que los traigan Súper Ficticio Centro: de hoy Armando Sala Armándose: de hoy Ventas del día',
            $texto,
        );
        $this->assertStringNotContainsString('Listos para salir', $texto);
        $this->assertMatchesRegularExpression('/Terminados, esperan que los traigan.*Súper Ficticio Centro 09\/11\/2026/s', $pdf);
        $this->assertStringNotContainsString('Listos para salir', $pdf);
    }

    public function test_el_vendedor_ve_que_su_pedido_esta_terminado_y_espera_que_lo_traigan(): void
    {
        $pedido = $this->pedido([$this->galleta->id => '10']);
        $this->imprimirSinMandar($pedido);

        $this->actingAs($this->vendedor)->get(route('rutas.sacar-pedido.index'))->assertOk()
            ->assertSeeInOrder(['Tus pedidos de hoy', 'Súper Ficticio Centro', 'Terminado en la fábrica, espera que lo traigan: si cambió algo, avisá a la oficina.'])
            ->assertDontSee('Ya está en despacho');

        // Mandado, ya salió: «en despacho», como antes.
        $this->actingAs($this->fabrica)->mandarCaja($pedido)->assertSessionHasNoErrors();
        $this->actingAs($this->vendedor)->get(route('rutas.sacar-pedido.index'))->assertOk()
            ->assertSee('Ya está en despacho')->assertDontSee('Terminado en la fábrica');
    }
}

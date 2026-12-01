<?php

namespace Tests\Feature;

use App\Models\PersonalRuta;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * La app del teléfono se pone al día sola (30/11/2026). Cada página lleva en un <meta> la versión
 * con la que se dibujó; al volver a la app, pregunta a /version y, si cambió, se recarga (o
 * avisa, si había algo escrito sin mandar). Datos inventados.
 */
class VersionNuevaTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['activo' => true])->assignRole('administrador');
    }

    private function vendedor(): User
    {
        $vendedor = User::factory()->create(['activo' => true])->assignRole('vendedor');
        PersonalRuta::create(['nombre' => 'Vendedor de prueba', 'user_id' => $vendedor->id]);

        return $vendedor;
    }

    public function test_el_meta_de_los_dos_layouts_es_la_version_que_devuelve_la_ruta(): void
    {
        $admin = $this->admin();
        $version = $this->actingAs($admin)->getJson(route('version'))->assertOk()->json('version');

        // Con el manifiesto de Vite presente (lo arma la CI y cada imagen), nunca vacía.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $version);
        $this->assertStringContainsString('<meta name="app-version" content="'.$version.'">',
            $this->actingAs($admin)->get(route('profile.edit'))->assertOk()->getContent());
        $this->assertStringContainsString('<meta name="app-version" content="'.$version.'">',
            $this->actingAs($this->vendedor())->get(route('rutas.mi-salida.index'))->assertOk()->getContent());
    }

    public function test_la_ruta_no_se_guarda_y_solo_dice_la_version(): void
    {
        $usuario = User::factory()->create(['activo' => true, 'name' => 'Persona ficticia privada', 'email' => 'privada@example.test']);
        $this->actingAs($usuario)->withSession(['dato_privado' => 'Monto ficticio privado']);

        $respuesta = $this->getJson(route('version'))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame(['version'], array_keys($respuesta->json()));
        foreach (['Persona ficticia privada', 'privada@example.test', 'Monto ficticio privado', csrf_token()] as $privado) {
            $this->assertStringNotContainsString($privado, $respuesta->getContent());
        }
    }

    public function test_sin_sesion_no_da_la_version(): void
    {
        // Como pregunta la página (fetch con Accept JSON): 401, sin versión.
        $this->getJson(route('version'))->assertUnauthorized()->assertJsonMissingPath('version');
        // Abierta a mano en el navegador: al login, como cualquier otra pantalla.
        $this->get(route('version'))->assertRedirect(route('login'));
    }

    public function test_un_usuario_desactivado_no_recibe_la_version(): void
    {
        $this->actingAs(User::factory()->create(['activo' => false]))
            ->getJson(route('version'))->assertUnauthorized()->assertJsonMissingPath('version');
    }

    public function test_la_misma_configuracion_alimenta_el_meta_y_la_ruta(): void
    {
        config(['app.version' => 'abcdef123456']);
        $admin = $this->admin();

        $this->actingAs($admin)->getJson(route('version'))->assertExactJson(['version' => 'abcdef123456']);
        $this->actingAs($admin)->get(route('profile.edit'))
            ->assertSee('<meta name="app-version" content="abcdef123456">', false);
    }

    public function test_la_configuracion_junta_el_manifiesto_y_la_etiqueta_de_la_imagen(): void
    {
        // La etiqueta llega por compose.yaml (APP_IMAGE_TAG=r-<commit>): cambia en cada subida.
        try {
            putenv('APP_IMAGE_TAG=r-prueba-uno');
            $una = (require config_path('app.php'))['version'];
            putenv('APP_IMAGE_TAG=r-prueba-dos');
            $otra = (require config_path('app.php'))['version'];
        } finally {
            putenv('APP_IMAGE_TAG');
        }

        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $una);
        $this->assertNotSame($una, $otra);
    }

    public function test_ni_el_aviso_ni_la_ruta_consultan_la_base(): void
    {
        // En producción la caché es la tabla `cache`: un Cache::get también sería una consulta.
        config(['cache.default' => 'database']);
        $usuario = $this->admin();
        $consultas = [];
        DB::listen(function ($consulta) use (&$consultas) {
            $consultas[] = $consulta->sql;
        });

        view('layouts.partials.version-nueva')->render();
        $this->actingAs($usuario)->getJson(route('version'))->assertOk();

        $this->assertSame([], $consultas);
    }

    public function test_los_dos_layouts_traen_el_aviso_y_el_login_no(): void
    {
        $aviso = 'Hay una versión nueva: tocá para actualizar';

        $this->actingAs($this->admin())->get(route('profile.edit'))->assertSee($aviso);
        $this->actingAs($this->vendedor())->get(route('rutas.mi-salida.index'))->assertSee($aviso);
        // Sin sesión /version no contesta: en el login no hay nada que preguntar.
        auth()->logout();
        $this->get(route('login'))->assertOk()->assertDontSee($aviso)->assertDontSee('app-version');
    }

    public function test_el_aviso_pregunta_como_mucho_una_vez_por_minuto_al_volver_a_la_app(): void
    {
        $parcial = view('layouts.partials.version-nueva')->render();

        $this->assertStringContainsString('const CADA_MS = 60 * 1000;', $parcial);
        $this->assertStringContainsString('Date.now() - ultima < CADA_MS', $parcial);
        $this->assertStringContainsString("document.addEventListener('visibilitychange'", $parcial);
        $this->assertStringContainsString("window.addEventListener('pageshow', (evento) => { if (evento.persisted)", $parcial);
        $this->assertStringContainsString("fetch('/version'", $parcial);
        $this->assertStringContainsString("cache: 'no-store'", $parcial);
        // Un 302 (sesión vencida o Cloudflare Access) no se sigue: no es una versión.
        $this->assertStringContainsString("redirect: 'manual'", $parcial);
        // Como pedido de la página: sin sesión da 401 y no queda como «página anterior» de la sesión.
        $this->assertStringContainsString("'X-Requested-With': 'XMLHttpRequest'", $parcial);
        $this->assertStringContainsString('try {', $parcial);
        $this->assertStringContainsString('} catch (error) {', $parcial);
    }

    public function test_con_algo_escrito_avisa_en_vez_de_recargar(): void
    {
        $parcial = view('layouts.partials.version-nueva')->render();

        // La marca: un campo cambiado por la persona o un botón dentro de un formulario.
        $this->assertStringContainsString("['input', 'change', 'click'].forEach", $parcial);
        $this->assertStringContainsString('evento.isTrusted', $parcial);
        $this->assertStringContainsString('form button[type="button"]', $parcial);
        $this->assertStringContainsString('if (tocado) avisar(); else location.reload();', $parcial);
        // El aviso: arriba, fijo, con un botón de 44 px, y sin diálogos del navegador.
        $this->assertStringContainsString('role="status"', $parcial);
        $this->assertStringContainsString('fixed inset-x-0 top-0 z-50', $parcial);
        $this->assertMatchesRegularExpression('/<button type="button" data-actualizar class="[^"]*\bmin-h-11\b[^"]*">Actualizar<\/button>/', $parcial);
        $this->assertStringNotContainsString('alert(', $parcial);
        $this->assertStringNotContainsString('confirm(', $parcial);
    }

    public function test_el_aviso_sin_internet_no_atiende_la_pregunta(): void
    {
        // El service worker de contingencia solo contesta navegaciones: el fetch a /version
        // va directo a la red y, sin señal, falla en silencio (nunca trae la página sin internet).
        $this->assertStringContainsString(
            "if (request.mode !== 'navigate' || request.method !== 'GET') return;",
            (string) file_get_contents(public_path('sw-contingencia.js')),
        );
    }
}

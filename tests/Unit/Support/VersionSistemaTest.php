<?php

namespace Tests\Unit\Support;

use App\Support\VersionSistema;
use PHPUnit\Framework\TestCase;

/** La versión que ve la app del teléfono cambia con cada subida y solo entonces (30/11/2026). */
class VersionSistemaTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/version-sistema-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    private function manifiesto(string $css): string
    {
        $ruta = $this->dir.'/manifest.json';
        file_put_contents($ruta, json_encode(['resources/css/app.css' => ['file' => 'assets/'.$css]]));

        return $ruta;
    }

    public function test_el_mismo_build_da_la_misma_version(): void
    {
        $primera = VersionSistema::calcular($this->manifiesto('app-Aa11.css'), 'r-abc123');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $primera);
        $this->assertSame($primera, VersionSistema::calcular($this->manifiesto('app-Aa11.css'), 'r-abc123'));
    }

    public function test_cambia_cuando_cambia_el_css_o_el_js(): void
    {
        $this->assertNotSame(
            VersionSistema::calcular($this->manifiesto('app-Aa11.css'), 'r-abc123'),
            VersionSistema::calcular($this->manifiesto('app-Bb22.css'), 'r-abc123'),
        );
    }

    public function test_cambia_en_una_subida_que_solo_toca_php(): void
    {
        // El manifiesto queda igual; la etiqueta de la imagen (r-<commit>) cambia.
        $manifiesto = $this->manifiesto('app-Aa11.css');

        $this->assertNotSame(
            VersionSistema::calcular($manifiesto, 'r-abc123'),
            VersionSistema::calcular($manifiesto, 'r-def456'),
        );
    }

    public function test_sin_etiqueta_alcanza_con_el_manifiesto(): void
    {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', VersionSistema::calcular($this->manifiesto('app-Aa11.css'), ''));
    }

    public function test_sin_manifiesto_ni_etiqueta_queda_vacia(): void
    {
        $this->assertSame('', VersionSistema::calcular($this->dir.'/no-existe.json', ''));
    }
}

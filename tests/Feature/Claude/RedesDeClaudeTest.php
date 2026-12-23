<?php

namespace Tests\Feature\Claude;

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Las dos redes por las que entra el puente de Claude en compose.yaml. Son internas y con los
 * miembros justos: por la suya ve solo la web, y por la otra solo la base. El firmador no está
 * en ninguna.
 */
class RedesDeClaudeTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $compose;

    protected function setUp(): void
    {
        parent::setUp();
        $archivo = base_path('compose.yaml');
        if (! is_file($archivo)) {
            $this->markTestSkipped('compose.yaml no va dentro de la imagen: esta prueba corre en el repositorio.');
        }
        $this->compose = Yaml::parseFile($archivo);
    }

    /** @return list<string> los servicios que están en esa red */
    private function miembros(string $red): array
    {
        return array_keys(array_filter($this->compose['services'], function (array $servicio) use ($red) {
            $redes = $servicio['networks'] ?? [];

            return in_array($red, array_is_list($redes) ? $redes : array_keys($redes), true);
        }));
    }

    public function test_por_la_red_del_puente_solo_se_llega_a_la_web(): void
    {
        $red = $this->compose['networks']['claude'];
        $this->assertSame('facturacion-claude', $red['name']);
        $this->assertTrue($red['internal']);
        $this->assertSame([['subnet' => '172.30.1.0/24']], $red['ipam']['config']);

        $this->assertSame(['web'], $this->miembros('claude'));
        // Apache contesta 404 a cualquier otro nombre (docker/apache/facturacion.conf).
        $this->assertSame(['facturacion.test'], $this->compose['services']['web']['networks']['claude']['aliases']);
        $this->assertSame('172.30.1.10', $this->compose['services']['web']['environment']['CLAUDE_PUENTE_IP']);
    }

    public function test_por_la_red_de_consultas_solo_se_llega_a_la_base(): void
    {
        $red = $this->compose['networks']['consultas_base'];
        $this->assertSame('consultas_base', $red['name']);
        $this->assertTrue($red['internal']);

        $this->assertSame(['mysql'], $this->miembros('consultas_base'));
        $this->assertSame(['mysql'], $this->compose['services']['mysql']['networks']['consultas_base']['aliases']);
    }

    public function test_lo_que_ya_estaba_sigue_en_las_mismas_redes(): void
    {
        $this->assertSame(['web', 'worker', 'scheduler', 'mysql', 'firmador'], $this->miembros('backend'));
        $this->assertSame(['web', 'worker', 'scheduler', 'cloudflared'], $this->miembros('frontend'));
    }
}

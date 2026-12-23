<?php

namespace Tests\Feature\Dte;

use App\Enums\EstadoDte;
use App\Models\Dte;
use App\Services\Dte\DteTransmisionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\DocumentosParaEmitir;
use Tests\TestCase;

/**
 * Hacienda puede mandar objetos donde se espera un texto, o un texto suelto donde se espera
 * una lista. La emisión daba error después de haber enviado el documento y el motivo se
 * perdía. Hacienda simulada; nada sale a la red.
 */
class RespuestaMhQueNoEsTextoTest extends TestCase
{
    use DocumentosParaEmitir;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEmisor();
        $this->habilitar();
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: list<string>}> */
    public static function respuestas(): array
    {
        return [
            'objetos' => [
                ['descripcionMsg' => ['codigo' => '010', 'texto' => 'Motivo inventado'], 'observaciones' => [['campo' => 'receptor.nrc', 'detalle' => 'formato inválido'], 'Otra observación']],
                '{"codigo":"010","texto":"Motivo inventado"}',
                ['{"campo":"receptor.nrc","detalle":"formato inválido"}', 'Otra observación'],
            ],
            'observaciones en un texto suelto' => [
                ['descripcionMsg' => 'Motivo inventado', 'observaciones' => 'Observación suelta inventada'],
                'Motivo inventado',
                ['Observación suelta inventada'],
            ],
        ];
    }

    /** @param  array<string, mixed>  $cuerpo */
    private function haciendaContesta(array $cuerpo, int $status): void
    {
        Http::swap(new Factory);
        Http::fake(['*' => Http::response($cuerpo, $status)]);
    }

    /** @param  list<string>  $observaciones */
    private function comprobarGuardado(Dte $dte, EstadoDte $estado, string $descripcion, array $observaciones): void
    {
        $dte->refresh();
        $this->assertSame($estado, $dte->estado);
        $this->assertSame($descripcion, $dte->respuesta_mh['descripcionMsg']);
        $this->assertSame($observaciones, $dte->respuesta_mh['observaciones']);
    }

    /**
     * @param  array<string, mixed>  $respuesta
     * @param  list<string>  $observaciones
     */
    #[DataProvider('respuestas')]
    public function test_al_emitir_se_guarda_como_texto_y_la_ficha_lo_muestra(array $respuesta, string $descripcion, array $observaciones): void
    {
        $dte = $this->firmado();
        $this->haciendaContesta(['estado' => 'RECHAZADO'] + $respuesta, 400);

        $r = app(DteTransmisionService::class)->transmitir($dte);

        $this->assertSame('rechazado', $r['resultado']);
        $this->assertSame($descripcion, $r['mensaje']);
        $this->assertSame($observaciones, $r['observaciones']);
        $this->comprobarGuardado($dte, EstadoDte::Rechazado, $descripcion, $observaciones);
        $this->actingAs($this->usuario())->get(route('facturacion.show', $dte))->assertOk()
            ->assertSee('Motivo de Hacienda:')
            ->assertSee($descripcion.' — '.implode('; ', $observaciones));

        // Aceptado con observaciones: sigue siendo aceptado.
        $aceptado = $this->firmado();
        $this->haciendaContesta(['estado' => 'PROCESADO', 'selloRecibido' => 'SELLO-DE-PRUEBA'] + $respuesta, 200);
        $this->assertSame('aceptado', app(DteTransmisionService::class)->transmitir($aceptado)['resultado']);
        $this->comprobarGuardado($aceptado, EstadoDte::Aceptado, $descripcion, $observaciones);
    }

    /**
     * @param  array<string, mixed>  $respuesta
     * @param  list<string>  $observaciones
     */
    #[DataProvider('respuestas')]
    public function test_al_consultar_se_guarda_como_texto(array $respuesta, string $descripcion, array $observaciones): void
    {
        $dte = $this->firmado();
        $this->haciendaContesta(['estado' => 'RECHAZADO', 'codigoGeneracion' => $dte->codigo_generacion] + $respuesta, 200);
        $this->artisan('dte:consultar', ['dte' => $dte->id, '--consultar' => true, '--aplicar' => true])
            ->expectsOutputToContain('Estado guardado: Rechazado')
            ->assertExitCode(0);
        $this->comprobarGuardado($dte, EstadoDte::Rechazado, $descripcion, $observaciones);

        // Después Hacienda lo informa aceptado: vale el sello, con las mismas observaciones.
        $this->haciendaContesta(['estado' => 'PROCESADO', 'selloRecibido' => 'SELLO-DE-PRUEBA', 'codigoGeneracion' => $dte->codigo_generacion] + $respuesta, 200);
        $this->artisan('dte:consultar', ['dte' => $dte->id, '--consultar' => true, '--aplicar' => true])
            ->expectsOutputToContain('Estado guardado: Aceptado')
            ->assertExitCode(0);
        $this->comprobarGuardado($dte, EstadoDte::Aceptado, $descripcion, $observaciones);
    }
}

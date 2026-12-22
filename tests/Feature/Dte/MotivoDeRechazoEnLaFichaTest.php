<?php

namespace Tests\Feature\Dte;

use App\Enums\EstadoDte;
use App\Enums\TipoDte;
use App\Models\Dte;
use App\Services\Dte\DteTransmisionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\DocumentosParaEmitir;
use Tests\TestCase;

/**
 * El motivo de un rechazo se veía una sola vez, en el aviso al emitir: al volver a abrir la
 * ficha no estaba en ningún lado. Ahora la ficha lo muestra siempre, con qué hacer. Hacienda
 * simulada; nada sale a la red.
 */
class MotivoDeRechazoEnLaFichaTest extends TestCase
{
    use DocumentosParaEmitir;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEmisor();
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function rechazos(): array
    {
        return [
            'motivo solo en la descripción' => [['descripcionMsg' => 'Motivo inventado de rechazo', 'observaciones' => []], 'Motivo inventado de rechazo'],
            'motivo solo en las observaciones' => [['observaciones' => ['Observación inventada uno', 'Observación inventada dos']], 'Observación inventada uno; Observación inventada dos'],
        ];
    }

    #[DataProvider('rechazos')]
    public function test_la_ficha_de_un_rechazado_muestra_el_motivo_y_que_hacer(array $respuesta, string $motivo): void
    {
        $this->habilitar();
        Http::fake(['*/fesv/recepciondte*' => Http::response(['estado' => 'RECHAZADO'] + $respuesta, 400)]);
        $dte = $this->firmado();

        app(DteTransmisionService::class)->transmitir($dte);
        $this->assertSame(EstadoDte::Rechazado, $dte->refresh()->estado);

        $this->actingAs($this->usuario())->get(route('facturacion.show', $dte))
            ->assertOk()
            ->assertSee('Motivo de Hacienda:')
            ->assertSee($motivo)
            ->assertSee('Ver respuesta MH')
            ->assertSee('usá «Duplicar»');
    }

    public function test_un_tipo_sin_duplicar_dice_que_se_haga_de_nuevo(): void
    {
        $dte = $this->rechazado(['descripcionMsg' => 'Motivo inventado', 'observaciones' => []], TipoDte::Factura);

        $this->actingAs($this->usuario())->get(route('facturacion.show', $dte))
            ->assertOk()
            ->assertSee('Motivo inventado')
            ->assertSee('hacé el documento de nuevo')
            ->assertDontSee('usá «Duplicar»');
    }

    /** Lo que mande Hacienda se ve como texto: ni HTML ni un objeto en las observaciones rompen la ficha. */
    public function test_un_motivo_con_html_o_con_observaciones_que_no_son_texto_no_rompe_la_ficha(): void
    {
        $dte = $this->rechazado([
            'descripcionMsg' => '<script>alert("x")</script> Motivo inventado',
            'observaciones' => [['campo' => 'receptor.nrc', 'detalle' => 'formato inválido'], 7, null, ' ', 'Texto suelto'],
        ]);

        $this->actingAs($this->usuario())->get(route('facturacion.show', $dte))
            ->assertOk()
            ->assertDontSee('<script>alert("x")</script>', false)
            ->assertSee('<script>alert("x")</script> Motivo inventado')
            ->assertSee('{"campo":"receptor.nrc","detalle":"formato inválido"}; 7; Texto suelto');
    }

    /** @return array<string, array{0: mixed}> */
    public static function respuestasSinMotivo(): array
    {
        return [
            'sin respuesta guardada' => [null],
            'respuesta vacía' => [['descripcionMsg' => null, 'observaciones' => null]],
            'observaciones como un texto suelto' => [['descripcionMsg' => '', 'observaciones' => '']],
        ];
    }

    #[DataProvider('respuestasSinMotivo')]
    public function test_un_rechazado_sin_motivo_guardado_lo_dice_y_no_da_error(mixed $respuesta): void
    {
        $dte = $this->rechazado($respuesta);

        $this->actingAs($this->usuario())->get(route('facturacion.show', $dte))
            ->assertOk()
            ->assertSee('Motivo de Hacienda:')
            ->assertSee('sin motivo informado.');
    }

    /** Archivado ya se dio por terminado: el motivo sigue a la vista, sin pedir que se corrija. */
    public function test_un_rechazado_archivado_muestra_el_motivo_sin_pedir_que_se_corrija(): void
    {
        $dte = $this->rechazado(['descripcionMsg' => 'Motivo inventado', 'observaciones' => []]);
        Dte::whereKey($dte->id)->update(['archivado' => true, 'archivado_en' => now()]);

        $this->actingAs($this->usuario())->get(route('facturacion.show', $dte))
            ->assertOk()
            ->assertSee('Motivo inventado')
            ->assertDontSee('usá «Duplicar»');
    }

    public function test_un_aceptado_conserva_su_respuesta_y_no_muestra_motivo_de_rechazo(): void
    {
        $dte = $this->aceptarCcf($this->generado());
        $dte->update(['respuesta_mh' => ['estado' => 'PROCESADO', 'codigoMsg' => '001', 'descripcionMsg' => 'RECIBIDO', 'observaciones' => ['Observación inventada']]]);

        $this->actingAs($this->usuario())->get(route('facturacion.show', $dte))
            ->assertOk()
            ->assertSee('Ver respuesta MH')
            ->assertSee('PROCESADO')
            ->assertSee('Observación inventada')
            ->assertDontSee('Motivo de Hacienda:');
    }

    private function rechazado(mixed $respuesta, TipoDte $tipo = TipoDte::CreditoFiscal): Dte
    {
        $dte = $this->generado();
        Dte::whereKey($dte->id)->update([
            'tipo_dte' => $tipo->value, 'estado' => EstadoDte::Rechazado->value,
            'respuesta_mh' => $respuesta === null ? null : json_encode($respuesta),
        ]);

        return $dte->refresh();
    }
}

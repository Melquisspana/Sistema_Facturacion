<?php

namespace Tests\Feature\Dte;

use App\Enums\EstadoDte;
use App\Enums\TipoDte;
use App\Models\Dte;
use App\Models\LoteDte;
use App\Models\Producto;
use App\Models\UnidadMedida;
use App\Models\User;
use App\Services\Dte\DteTransmisionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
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
            ->assertSee('<strong>Motivo de Hacienda:</strong> '.e($motivo).'</p>', false)
            ->assertSee('Ver respuesta MH')
            ->assertSee('Revisá el motivo, corregí lo que haga falta y usá «Duplicar»');
    }

    /** «Sin mensaje.» es el relleno del sistema: no es un motivo ni señala un dato. */
    public function test_un_rechazo_en_linea_sin_motivo_lo_dice_y_no_habla_de_un_dato_que_nadie_senalo(): void
    {
        $this->habilitar();
        Http::fake(['*/fesv/recepciondte*' => Http::response(['estado' => 'RECHAZADO'], 400)]);
        $dte = $this->firmado();

        app(DteTransmisionService::class)->transmitir($dte);

        $this->assertSame('sin motivo informado.', $dte->refresh()->motivoRechazo());
        $this->actingAs($this->usuario())->get(route('facturacion.show', $dte))
            ->assertOk()
            ->assertSee('Motivo de Hacienda:')
            ->assertSee('sin motivo informado.')
            ->assertDontSee('dato que señala');
    }

    public function test_un_tipo_sin_duplicar_dice_que_se_haga_de_nuevo(): void
    {
        $dte = $this->rechazado(['descripcionMsg' => 'Motivo inventado', 'observaciones' => []], TipoDte::Factura);

        $this->actingAs($this->usuario())->get(route('facturacion.show', $dte))
            ->assertOk()
            ->assertSee('Motivo inventado')
            ->assertSee('Revisá el motivo, corregí lo que haga falta y hacé el documento de nuevo')
            ->assertDontSee('usá «Duplicar»');
    }

    /** Volver a duplicar uno ya corregido factura la misma venta dos veces. */
    public function test_un_rechazado_que_ya_se_duplico_manda_a_la_copia_y_no_pide_otra(): void
    {
        $usuario = $this->usuario();
        $dte = $this->rechazado(['descripcionMsg' => 'Motivo inventado', 'observaciones' => []]);
        $this->actingAs($usuario)->post(route('facturacion.duplicar', $dte))->assertRedirect();
        $copia = Dte::latest('id')->firstOrFail();

        $this->get(route('facturacion.show', $dte))->assertOk()
            ->assertSee('Ya se duplicó: seguí desde')
            ->assertSee('<a href="'.route('facturacion.edit', $copia).'" class="underline font-semibold">'.e($copia->tituloDocumento()).'</a> (En edición).', false)
            ->assertSee('No dupliques este otra vez: la misma venta quedaría facturada dos veces.')
            ->assertDontSee('para emitirlo de nuevo');

        // Con la copia borrada no hay de dónde seguir: se vuelve a duplicar.
        $copia->delete();
        $this->get(route('facturacion.show', $dte))->assertOk()
            ->assertDontSee('Ya se duplicó')
            ->assertSee('usá «Duplicar»');

        $this->post(route('facturacion.duplicar', $dte))->assertRedirect();
        $copia = $this->aceptarCcf(Dte::latest('id')->firstOrFail());
        $this->get(route('facturacion.show', $dte))->assertOk()
            ->assertSee('<a href="'.route('facturacion.show', $copia).'" class="underline font-semibold">'.e($copia->tituloDocumento()).'</a> (Aceptado).', false)
            ->assertDontSee('para emitirlo de nuevo');
    }

    /** La copia lleva las líneas como estaban: corregir el producto y duplicar no alcanza. */
    public function test_si_el_dato_malo_es_del_producto_los_pasos_de_la_ficha_mandan_el_corregido(): void
    {
        $dte = $this->rechazado(['descripcionMsg' => 'DATO NO VALIDO', 'observaciones' => ['[cuerpoDocumento.1.uniMedida] VALOR NO ES PERMITIDO']]);
        $producto = Producto::findOrFail($dte->lineas()->sole()->producto_id);
        $this->assertNotSame('99', $dte->lineas()->sole()->unidad_codigo);

        $this->actingAs($this->usuario())->get(route('facturacion.show', $dte))->assertOk()
            ->assertSee('Si el dato es de un producto, en la copia quitá esa línea y volvé a agregarla.');

        $producto->update(['unidad_medida_id' => UnidadMedida::where('codigo', '99')->firstOrFail()->id]);
        $this->post(route('facturacion.duplicar', $dte))->assertRedirect();
        $copia = Dte::latest('id')->firstOrFail();
        $this->delete(route('facturacion.lineas.destroy', [$copia, $copia->lineas()->sole()]))->assertSessionHasNoErrors();
        $this->post(route('facturacion.productos.cantidad', [$copia, $producto]), ['cantidad' => 10])->assertSessionHasNoErrors();
        $this->post(route('facturacion.generar', $copia))->assertSessionHasNoErrors();

        $json = json_decode((string) Storage::disk('local')->get($copia->refresh()->json_generado_path), true);
        $this->assertSame(99, $json['cuerpoDocumento'][0]['uniMedida']);
    }

    /** Contabilidad ve el motivo, pero no tiene «Duplicar» ni puede hacer documentos. */
    public function test_a_quien_solo_mira_no_se_le_pide_que_lo_haga_de_nuevo(): void
    {
        $dte = $this->rechazado(['descripcionMsg' => 'Motivo inventado', 'observaciones' => []]);

        $this->actingAs(User::factory()->create()->assignRole('contabilidad'))->get(route('facturacion.show', $dte))
            ->assertOk()
            ->assertSee('Motivo inventado')
            ->assertDontSee('usá «Duplicar»');
    }

    /** Un rechazado de un lote ya cerrado puede estar aceptado en Hacienda: se pregunta antes de rehacerlo. */
    public function test_un_rechazado_de_un_lote_procesado_pide_consultarlo_antes_de_rehacerlo(): void
    {
        $consultar = 'Primero volvé a consultarlo en Hacienda, en «Pendientes de envío»: puede tenerlo aceptado.';
        $dte = $this->rechazado(['descripcionMsg' => 'Motivo inventado', 'observaciones' => []]);
        $this->actingAs($this->usuario())->get(route('facturacion.show', $dte))->assertOk()->assertDontSee($consultar);

        $lote = LoteDte::create(['id_envio' => 'A0000000-0000-4000-8000-000000000001', 'codigo_lote' => 'LOTE-INVENTADO', 'estado' => 'procesado', 'cantidad' => 1]);
        Dte::whereKey($dte->id)->update(['lote_dte_id' => $lote->id]);

        $this->get(route('facturacion.show', $dte))->assertOk()
            ->assertSeeInOrder(['Motivo inventado', $consultar, 'usá «Duplicar»']);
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
            ->assertSee('El motivo está acá abajo.')
            ->assertDontSee('qué hacer están acá abajo')
            ->assertDontSee('usá «Duplicar»');
    }

    /** En el celular «Ver respuesta MH» es de 44 px y un texto largo sin espacios no corre la página. */
    public function test_la_respuesta_de_hacienda_se_puede_tocar_y_leer_en_el_celular(): void
    {
        $dte = $this->rechazado(['descripcionMsg' => 'Motivo inventado', 'observaciones' => [['campo' => 'receptor.direccion.complemento']]]);

        $html = $this->actingAs($this->usuario())->get(route('facturacion.show', $dte))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~<summary class="min-h-11 sm:min-h-0 py-3 sm:py-0 [^"]*">Ver respuesta MH</summary>~', $html);
        $this->assertMatchesRegularExpression('~<dd class="break-words">Motivo inventado</dd>~', $html);
        $this->assertMatchesRegularExpression('~<ul class="[^"]*break-words[^"]*">\s*<li>\{&quot;campo&quot;~', $html);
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

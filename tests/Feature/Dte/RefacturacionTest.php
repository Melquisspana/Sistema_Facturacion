<?php

namespace Tests\Feature\Dte;

use App\Enums\Cobros\EstadoEventoCobro;
use App\Enums\Cobros\EstadoPagoCobro;
use App\Enums\Cobros\EstadoPresentacionCobro;
use App\Enums\Cobros\EstadoVinculacionAlbaran;
use App\Enums\Cobros\OrigenCobroDocumento;
use App\Enums\Cobros\TipoEventoCobro;
use App\Enums\EstadoDte;
use App\Enums\EstadoPedidoSala;
use App\Enums\OrigenDescuentoNc;
use App\Enums\TipoDte;
use App\Enums\TipoImpuesto;
use App\Enums\TipoNotaCredito;
use App\Exceptions\Dte\DteFirmaException;
use App\Exceptions\Dte\DteTransmisionException;
use App\Exceptions\Dte\GeneracionException;
use App\Models\Cliente;
use App\Models\ClientePerfilDocumento;
use App\Models\ClientePerfilTipoNc;
use App\Models\ClienteSucursal;
use App\Models\Cobros\CobroDocumento;
use App\Models\Cobros\CobroEvento;
use App\Models\Contingencia;
use App\Models\Dte;
use App\Models\DteAlbaran;
use App\Models\PedidoSala;
use App\Models\PedidoSalaEnvio;
use App\Models\PpqAlbaran;
use App\Models\PpqItem;
use App\Models\PpqLote;
use App\Models\Producto;
use App\Models\User;
use App\Services\Cobros\CrearPpqDesdeSeguimiento;
use App\Services\Cobros\ElegibilidadPpqSeguimiento;
use App\Services\Cobros\NoAplicaCobro;
use App\Services\Cobros\VinculadorAlbaranes;
use App\Services\Dte\CopiaDeAceptadoTardio;
use App\Services\Dte\DteFirmaService;
use App\Services\Dte\DteGeneracionService;
use App\Services\Dte\DteTransmisionService;
use App\Services\Dte\LoteDteService;
use App\Services\Dte\PerfilDocumentoResolver;
use App\Services\Dte\Refacturacion;
use App\Services\Dte\SaldoMontoCcf;
use App\Services\Ppq\NcPosterioresLotePpq;
use App\Services\Ppq\QuedanCallejaExporter;
use App\Services\Rutas\AlbaranLocalizador;
use App\Services\Rutas\FacturarPedido;
use App\Services\Rutas\ResolucionAlbaran;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\DocumentosParaEmitir;
use Tests\TestCase;

/**
 * REFACTURAR UN CCF DE UN MES ANTERIOR QUE EL CLIENTE NO PUDO REGISTRAR.
 *
 * Un toque en la ficha del CCF viejo (X) deja dos borradores: el CCF nuevo (Y, la misma venta
 * con fecha de hoy) y la nota de crédito (Z, modalidad «otro») que deja a X en $0.00 al
 * centavo. Si el CCF nuevo o la nota ya existen, se eligen en vez de hacer otros. No se emite
 * nada en este paso, y lo que no cuadra no se crea.
 */
class RefacturacionTest extends TestCase
{
    use DocumentosParaEmitir;
    use RefreshDatabase;

    private Cliente $cliente;

    private ClienteSucursal $sala;

    protected function setUp(): void
    {
        parent::setUp();
        // El DTE toma la fecha de El Salvador (UTC-6): a mediodía UTC es el mismo día.
        $this->travelTo(now()->setTime(12, 0));
        $this->prepararEmisor();

        $this->cliente = Cliente::factory()->contribuyente()->create([
            'nombre' => 'Cliente de prueba', 'descuento_global_default' => 5, 'es_agente_retencion' => true,
        ]);
        $this->sala = ClienteSucursal::factory()->create(['cliente_id' => $this->cliente->id, 'nombre' => 'Sala de prueba Norte']);
    }

    /**
     * El CCF del mes pasado, aceptado de verdad. Por defecto: 3 × $37.37 y 7 × $8.33 gravados
     * ($170.42), con el 5 % del cliente ($8.52): gravado neto $161.90, IVA $21.05, retención
     * $1.62, total $182.95 y a pagar $181.33.
     *
     * @param  array<int, array{0: string, 1: int, 2?: TipoImpuesto}>  $lineas  [precio, cantidad, impuesto]
     */
    private function ccfDelMesPasado(array $lineas = [['37.37', 3], ['8.33', 7]]): Dte
    {
        $dte = $this->borradores->crearBorrador([
            'tipo_dte' => TipoDte::CreditoFiscal,
            'cliente_id' => $this->cliente->id,
            'cliente_sucursal_id' => $this->sala->id,
            'establecimiento_id' => $this->estab->id,
            'punto_venta_id' => $this->pv->id,
            'numero_orden_compra' => '26110917009131',
        ]);
        foreach ($lineas as $l) {
            $producto = Producto::factory()->create([
                'precio_unitario' => $l[0], 'tipo_impuesto' => ($l[2] ?? TipoImpuesto::Gravado)->value,
            ]);
            $this->borradores->agregarLineaDesdeProducto($dte, $producto, cantidad: $l[1]);
        }
        app(DteGeneracionService::class)->generar($dte);
        $this->aceptar($dte->refresh());

        $dte->fecha_emision = now()->subMonth()->toDateString();
        Dte::withoutEvents(fn () => $dte->save());

        return $dte->refresh();
    }

    /** Hacienda lo acepta de verdad: sello real y fecha de procesamiento. */
    private function aceptar(Dte $dte): Dte
    {
        $dte->sello_recepcion = '2026SELLOREAL'.Str::upper(Str::random(27));
        $dte->respuesta_mh = ['estado' => 'PROCESADO'];
        $dte->fecha_procesamiento_mh = now();
        $dte->estado = EstadoDte::Aceptado;
        Dte::withoutEvents(fn () => $dte->save());

        return $dte->refresh();
    }

    private function refacturar(Dte $ccf, array $datos = [], ?User $quien = null): TestResponse
    {
        return $this->actingAs($quien ?? $this->usuario())->from(route('facturacion.show', $ccf))
            ->post(route('facturacion.refacturar', $ccf), $datos + [
                'ccf_nuevo' => 'duplicar',
                'motivo_refacturacion' => 'El cliente no pudo registrar el CCF del mes pasado.',
            ]);
    }

    /**
     * @param  list<Dte>  $otras  notas que X ya tenía (no son la de la refacturación)
     * @return array{0: Dte, 1: Dte} el CCF nuevo y la nota que dejó la refacturación de X
     */
    private function parDe(Dte $ccf, array $otras = []): array
    {
        $y = Dte::where('tipo_dte', TipoDte::CreditoFiscal->value)->whereKeyNot($ccf->id)->sole();
        $z = Dte::where('tipo_dte', TipoDte::NotaCredito->value)->whereKeyNot(array_map(fn (Dte $nc) => $nc->id, $otras))->sole();

        return [$y, $z];
    }

    private function anotacion(Dte $dte, string $descripcion): Activity
    {
        return Activity::where('log_name', CopiaDeAceptadoTardio::BITACORA)->where('description', $descripcion)
            ->where('subject_type', $dte->getMorphClass())->where('subject_id', $dte->id)->sole();
    }

    // ─────────── El toque principal: dos borradores ───────────

    public function test_refacturar_deja_el_ccf_nuevo_y_la_nota_que_deja_al_viejo_en_cero(): void
    {
        $x = $this->ccfDelMesPasado();
        $quien = $this->usuario();

        $this->refacturar($x, [], $quien)
            ->assertRedirect(route('facturacion.show', $x))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Listo. Quedaron dos borradores: el CCF nuevo y la nota de crédito por $181.33 que deja el CCF '
                .$x->correlativoCorto().' en $0.00. Emitilos desde su ficha.');

        [$y, $z] = $this->parDe($x);
        // El CCF nuevo: la misma venta, con fecha de hoy, en borrador.
        $this->assertSame(EstadoDte::Borrador, $y->estado);
        $this->assertSame(now()->toDateString(), $y->fecha_emision->toDateString());
        $this->assertSame('181.33', (string) $y->total_pagar);
        // La nota: «otro», relacionada a X, en borrador y al centavo de X.
        $this->assertSame(EstadoDte::Borrador, $z->estado);
        $this->assertSame(TipoNotaCredito::Otro, $z->tipo_nota_credito);
        $this->assertSame($x->id, $z->dte_relacionado_id);
        $this->assertSame('161.90', (string) $z->baseGravadaNeta());
        $this->assertSame('21.05', (string) $z->iva);
        $this->assertSame('1.62', (string) $z->iva_retenido);
        $this->assertSame('182.95', (string) $z->monto_total_operacion);
        $this->assertSame('181.33', (string) $z->total_pagar);
        $this->assertSame('Anulación total del CCF '.$x->numero_control.': se refactura en un CCF nuevo', $z->motivo);
        $this->assertSame(['Anulación total del CCF '.$x->numero_control.': se refactura en un CCF nuevo'], $z->lineas->pluck('descripcion')->all());

        // Quedan las tres anotaciones, con quién y por qué.
        $refacturado = $this->anotacion($x, Refacturacion::REFACTURADO);
        $this->assertSame($y->id, $refacturado->properties['ccf_nuevo_id']);
        $this->assertSame($z->id, $refacturado->properties['nc_id']);
        $this->assertSame('El cliente no pudo registrar el CCF del mes pasado.', $refacturado->properties['motivo']);
        $this->assertSame($quien->id, $refacturado->causer_id);
        $this->assertSame($x->id, $this->anotacion($y, Refacturacion::REFACTURA)->properties['ccf_id']);
        $anula = $this->anotacion($z, Refacturacion::ANULA);
        $this->assertSame($x->id, $anula->properties['ccf_id']);
        $this->assertSame($y->id, $anula->properties['ccf_nuevo_id']);
        // Nada se emitió: X sigue igual.
        $this->assertSame(EstadoDte::Aceptado, $x->fresh()->estado);
    }

    // ─────────── La nota cuadra al centavo ───────────

    /** El perfil le da a «otro» el % del CCF: la nota lleva su propio 5 % y el mismo neto. */
    public function test_con_el_descuento_del_ccf_en_la_nota_igual_deja_el_mismo_neto(): void
    {
        $this->perfilParaOtro(OrigenDescuentoNc::Ccf);
        $x = $this->ccfDelMesPasado();

        $this->refacturar($x)->assertSessionHasNoErrors();

        [, $z] = $this->parDe($x);
        $this->assertSame('5.00', (string) $z->descuento_porcentaje_aplicado);
        $this->assertSame('170.42', (string) $z->total_gravado);
        $this->assertSame('8.52', (string) $z->descuento_gravado);
        $this->assertSame('161.90', (string) $z->baseGravadaNeta());
        $this->assertSame('21.05', (string) $z->iva);
        $this->assertSame('1.62', (string) $z->iva_retenido);
        $this->assertSame('182.95', (string) $z->monto_total_operacion);
        $this->assertSame('181.33', (string) $z->total_pagar);
    }

    /** Sin retención y con una línea exenta: una línea por bolsa, cada una por su neto. */
    public function test_sin_retencion_y_con_exento_cuadra_bolsa_por_bolsa(): void
    {
        $this->cliente->update(['es_agente_retencion' => false]);
        $x = $this->ccfDelMesPasado([['37.37', 3], ['12.50', 2, TipoImpuesto::Exento]]);
        $this->assertSame('0.00', (string) $x->iva_retenido);

        $this->refacturar($x)->assertSessionHasNoErrors();

        [, $z] = $this->parDe($x);
        $this->assertSame([], app(Refacturacion::class)->diferencias($z, $x));
        $this->assertSame('0.00', (string) $z->iva_retenido);
        $this->assertSame((string) $x->total_pagar, (string) $z->total_pagar);
        $this->assertEqualsCanonicalizing([TipoImpuesto::Gravado, TipoImpuesto::Exento], $z->lineas->pluck('tipo_impuesto')->all());
    }

    /** Base neta justo en el umbral ($100.00): ni el CCF ni la nota retienen. */
    public function test_con_la_base_neta_en_el_umbral_ninguno_retiene(): void
    {
        $x = $this->ccfDelMesPasado([['105.26', 1]]);
        $this->assertSame('100.00', (string) $x->baseGravadaNeta());
        $this->assertSame('0.00', (string) $x->iva_retenido);

        $this->refacturar($x)->assertSessionHasNoErrors();

        [, $z] = $this->parDe($x);
        $this->assertSame('100.00', (string) $z->baseGravadaNeta());
        $this->assertSame('13.00', (string) $z->iva);
        $this->assertSame('0.00', (string) $z->iva_retenido);
        $this->assertSame('113.00', (string) $z->total_pagar);
    }

    /**
     * Con un 10 % propio para «otro», la nota tendría que llevar más gravado que el CCF para
     * llegar al mismo neto: Hacienda la rechazaría. No queda nada creado, ni el CCF nuevo.
     */
    public function test_si_la_nota_no_puede_cuadrar_no_queda_nada_creado(): void
    {
        $this->perfilParaOtro(OrigenDescuentoNc::TasaPropia, '10');
        $x = $this->ccfDelMesPasado();
        $antes = Dte::count();

        $this->refacturar($x)->assertSessionHasErrors('refacturar');

        $this->assertStringContainsString('exactamente en $0.00', session('errors')->first('refacturar'));
        $this->assertSame($antes, Dte::count());
        $this->assertSame(0, Activity::where('log_name', CopiaDeAceptadoTardio::BITACORA)
            ->whereIn('description', [Refacturacion::REFACTURADO, Refacturacion::REFACTURA, Refacturacion::ANULA])->count());
    }

    // ─────────── Lo que el servidor no deja, uno por prueba ───────────

    public function test_sin_permiso_de_gestionar_documentos_no_se_puede(): void
    {
        $x = $this->ccfDelMesPasado();

        $this->refacturar($x, [], $this->usuarioCon(['dte.ver', 'ppq.gestionar']))->assertForbidden();

        $this->assertSame(1, Dte::count());
    }

    public function test_sin_permiso_de_gestionar_ppq_no_se_puede(): void
    {
        $x = $this->ccfDelMesPasado();

        $this->refacturar($x, [], $this->usuarioCon(['dte.ver', 'dte.gestionar']))->assertForbidden();

        $this->assertSame(1, Dte::count());
    }

    public function test_reintentar_el_paso_del_albaran_pide_los_mismos_permisos(): void
    {
        $x = $this->ccfDelMesPasado();

        $this->actingAs($this->usuarioCon(['dte.ver', 'dte.gestionar']))
            ->post(route('facturacion.refacturar.completar', $x))->assertForbidden();
        $this->actingAs($this->usuarioCon(['dte.ver', 'ppq.gestionar']))
            ->post(route('facturacion.refacturar.completar', $x))->assertForbidden();
    }

    public function test_un_ccf_sin_aceptacion_real_no_se_refactura(): void
    {
        $x = $this->ccfDelMesPasado();
        $x->sello_recepcion = 'MOCK-SELLO-DE-PRUEBA';
        Dte::withoutEvents(fn () => $x->save());

        $this->refacturar($x)->assertForbidden();
    }

    public function test_un_ccf_con_invalidacion_no_se_refactura(): void
    {
        $x = $this->ccfDelMesPasado();
        $x->sello_invalidacion = 'SELLO-INVALIDACION-DE-PRUEBA';
        Dte::withoutEvents(fn () => $x->save());

        $this->refacturar($x)->assertForbidden();
    }

    public function test_con_una_nota_parcial_vigente_no_se_anula_con_otra_por_el_total(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->notaDe($x, '10.00');

        $this->refacturar($x)->assertSessionHasErrors('refacturar');

        $this->assertStringContainsString('no lo deja en $0.00', session('errors')->first('refacturar'));
        $this->assertSame(0, Dte::where('estado', EstadoDte::Borrador->value)->count());
    }

    public function test_con_un_borrador_de_nota_pendiente_pide_borrarlo_primero(): void
    {
        $x = $this->ccfDelMesPasado();
        $borrador = $this->notaDe($x, '10.00', aceptada: false);

        $this->refacturar($x)->assertSessionHasErrors([
            'refacturar' => 'Hay un borrador de nota de crédito para este CCF (#'.$borrador->id.'): borralo antes de refacturar.',
        ]);

        $this->assertSame(2, Dte::count());
    }

    public function test_con_un_pago_registrado_en_cobros_no_se_anula(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x)->forceFill(['monto_pagado' => '50.00', 'pago_estado' => EstadoPagoCobro::Parcial->value])->save();

        $this->refacturar($x)->assertSessionHasErrors('refacturar');

        $this->assertStringContainsString('ya tiene un pago registrado', session('errors')->first('refacturar'));
        $this->assertSame(1, Dte::count());
    }

    public function test_con_un_pago_en_revision_en_cobros_pide_decidirlo_primero(): void
    {
        $x = $this->ccfDelMesPasado();
        CobroEvento::create(['cobro_documento_id' => $this->cobroDe($x)->id, 'tipo' => TipoEventoCobro::Pago->value, 'origen' => 'txt',
            'estado' => EstadoEventoCobro::EnRevision->value, 'monto' => '181.33', 'fecha' => today(), 'evidencia_nombre' => 'pago-de-prueba.txt']);

        $this->refacturar($x)->assertSessionHasErrors('refacturar');

        $this->assertStringContainsString('pago en revisión', session('errors')->first('refacturar'));
        $this->assertSame(1, Dte::count());
    }

    public function test_dentro_de_un_ppq_que_todavia_se_arma_pide_sacarlo_primero(): void
    {
        $x = $this->ccfDelMesPasado();
        $lote = $this->loteCon($x);

        $this->refacturar($x)->assertSessionHasErrors('refacturar');

        $this->assertStringContainsString('sacalo primero del PPQ #'.$lote->id, session('errors')->first('refacturar'));
        $this->assertSame(1, Dte::count());
    }

    /** Rechazado, vuelve a la ficha ya parado en «Refacturar», donde se ve el error: no arriba de todo y sin mensaje. */
    public function test_rechazado_vuelve_a_la_seccion_refacturar_de_la_ficha(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x)->forceFill(['monto_pagado' => '50.00', 'pago_estado' => EstadoPagoCobro::Parcial->value])->save();
        $seccion = route('facturacion.show', $x).'#refacturar';

        $this->refacturar($x)->assertRedirect($seccion)->assertSessionHasErrors('refacturar');
        $this->refacturar($x, ['motivo_refacturacion' => ''])->assertRedirect($seccion)->assertSessionHasErrors('motivo_refacturacion');
        $this->assertSame('duplicar', session()->getOldInput('ccf_nuevo'));
    }

    public function test_sin_motivo_o_con_uno_muy_corto_no_se_hace(): void
    {
        $x = $this->ccfDelMesPasado();

        $this->refacturar($x, ['motivo_refacturacion' => ''])->assertSessionHasErrors('motivo_refacturacion');
        $this->refacturar($x, ['motivo_refacturacion' => 'mal'])->assertSessionHasErrors('motivo_refacturacion');

        $this->assertSame(1, Dte::count());
    }

    public function test_un_ccf_nuevo_que_no_esta_entre_los_candidatos_se_rechaza(): void
    {
        $x = $this->ccfDelMesPasado();
        // Del mismo cliente, sala y OC, pero por otro total: no es la misma venta.
        $otro = $this->ccfDelMesPasado([['20.00', 1]]);

        $this->refacturar($x, ['ccf_nuevo' => (string) $otro->id])
            ->assertSessionHasErrors(['ccf_nuevo' => 'Elegí uno de los CCF de la lista, o «Hacer el CCF nuevo ahora».']);
        $this->refacturar($x, ['ccf_nuevo' => '999999'])->assertSessionHasErrors('ccf_nuevo');
        $this->refacturar($x, ['ccf_nuevo' => 'otra-cosa'])->assertSessionHasErrors('ccf_nuevo');

        $this->assertSame(0, Dte::where('tipo_dte', TipoDte::NotaCredito->value)->count());
    }

    public function test_una_copia_editada_que_ya_no_cuadra_se_rechaza(): void
    {
        $x = $this->ccfDelMesPasado();
        $copia = $this->borradores->duplicarCcf($x, $this->usuario());
        $this->borradores->actualizarLinea($copia->lineas()->first(), ['cantidad' => '1']);

        $this->refacturar($x, ['ccf_nuevo' => (string) $copia->id])->assertSessionHasErrors('ccf_nuevo');

        $this->assertStringContainsString('no tiene los mismos montos', session('errors')->first('ccf_nuevo'));
        $this->assertSame(0, Dte::where('tipo_dte', TipoDte::NotaCredito->value)->count());
    }

    public function test_un_ccf_nuevo_rechazado_o_invalidado_no_es_candidato(): void
    {
        $x = $this->ccfDelMesPasado();
        $rechazado = $this->ccfNuevoAceptado($x);
        Dte::withoutEvents(fn () => $rechazado->forceFill(['estado' => EstadoDte::Rechazado->value])->save());
        $invalidado = $this->ccfNuevoAceptado($x);
        Dte::withoutEvents(fn () => $invalidado->forceFill(['estado' => EstadoDte::Invalidado->value])->save());

        $this->assertSame([], app(Refacturacion::class)->candidatos($x)->pluck('id')->all());
        $this->refacturar($x, ['ccf_nuevo' => (string) $rechazado->id])->assertSessionHasErrors('ccf_nuevo');
        $this->refacturar($x, ['ccf_nuevo' => (string) $invalidado->id])->assertSessionHasErrors('ccf_nuevo');
    }

    /** Una copia o una nota hechas a mano no quedan ligadas a la refacturación: se vuelve al CCF viejo. */
    public function test_rechazados_el_ccf_nuevo_y_la_nota_mandan_a_refacturar_otra_vez_desde_el_viejo(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->refacturar($x)->assertSessionHasNoErrors();

        foreach ($this->parDe($x) as $documento) {
            app(DteGeneracionService::class)->generar($documento);
            Dte::whereKey($documento->id)->update(['estado' => EstadoDte::Rechazado->value, 'respuesta_mh' => json_encode(['descripcionMsg' => 'Rechazo de prueba'])]);

            $this->actingAs($this->usuario())->get(route('facturacion.show', $documento))->assertOk()
                ->assertSee('Rechazo de prueba')
                ->assertSee('Corregí lo que haga falta y volvé a tocar «Refacturar» en la ficha del CCF viejo.')
                ->assertSee('<a href="'.route('facturacion.show', $x).'" class="underline font-semibold">', false)
                ->assertDontSee('usá «Duplicar»')
                ->assertDontSee('hacé el documento de nuevo');
        }
    }

    public function test_el_ccf_nuevo_de_otra_refacturacion_no_se_puede_usar_otra_vez(): void
    {
        // Dos CCF viejos del mismo cliente, sala, OC y total; Y ya refacturó al segundo.
        $x = $this->ccfDelMesPasado();
        $otroViejo = $this->ccfDelMesPasado();
        $y = $this->ccfNuevoAceptado($x);
        $this->refacturar($otroViejo, ['ccf_nuevo' => (string) $y->id])->assertSessionHasNoErrors();

        $this->assertNotContains($y->id, app(Refacturacion::class)->candidatos($x)->pluck('id')->all());
        $this->refacturar($x, ['ccf_nuevo' => (string) $y->id])->assertSessionHasErrors('ccf_nuevo');
    }

    public function test_una_nota_ya_hecha_dentro_de_un_ppq_que_se_arma_pide_sacarla(): void
    {
        $x = $this->ccfDelMesPasado();
        $nc = $this->notaDe($x, '161.90');
        $lote = $this->loteCon($nc);

        $this->refacturar($x, ['nc_existente' => (string) $nc->id])->assertSessionHasErrors('nc_existente');

        $this->assertStringContainsString('sacá la NC del PPQ #'.$lote->id, session('errors')->first('nc_existente'));
        $this->assertSame(2, Dte::count());
    }

    public function test_dos_toques_seguidos_dejan_un_solo_par(): void
    {
        $x = $this->ccfDelMesPasado();

        $this->refacturar($x)->assertSessionHasNoErrors();
        $this->refacturar($x)->assertSessionHasErrors('refacturar');

        $this->assertStringContainsString('ya se está refacturando', session('errors')->first('refacturar'));
        $this->parDe($x);
        $this->assertSame(1, Activity::where('description', Refacturacion::REFACTURADO)->count());
    }

    // ─────────── Lo que ya existía se elige ───────────

    public function test_elegir_un_ccf_nuevo_ya_aceptado_crea_solo_la_nota(): void
    {
        $x = $this->ccfDelMesPasado();
        $y = $this->ccfNuevoAceptado($x);

        $this->refacturar($x, ['ccf_nuevo' => (string) $y->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Listo. Quedó el borrador de la nota de crédito por $181.33 que deja el CCF '
                .$x->correlativoCorto().' en $0.00. Emitila desde su ficha.');

        $this->assertSame(2, Dte::where('tipo_dte', TipoDte::CreditoFiscal->value)->count());
        [, $z] = $this->parDe($x);
        $this->assertSame('Anulación total del CCF '.$x->numero_control.': se refacturó en el CCF '.$y->numero_control, $z->motivo);
        $this->assertSame($y->id, $this->anotacion($x, Refacturacion::REFACTURADO)->properties['ccf_nuevo_id']);
        $this->assertSame($x->id, $this->anotacion($y, Refacturacion::REFACTURA)->properties['ccf_id']);
    }

    public function test_elegir_la_nota_ya_hecha_y_el_ccf_nuevo_no_crea_nada(): void
    {
        $x = $this->ccfDelMesPasado();
        $y = $this->ccfNuevoAceptado($x);
        $nc = $this->notaDe($x, '161.90');
        $this->assertSame([$nc->id], app(Refacturacion::class)->ncCandidatas($x)->pluck('id')->all());
        $antes = Dte::count();

        $this->refacturar($x, ['ccf_nuevo' => (string) $y->id, 'nc_existente' => (string) $nc->id])->assertSessionHasNoErrors();

        $this->assertSame($antes, Dte::count());
        $anula = $this->anotacion($nc, Refacturacion::ANULA);
        $this->assertSame($x->id, $anula->properties['ccf_id']);
        $this->assertSame($y->id, $anula->properties['ccf_nuevo_id']);
        $this->assertSame($nc->id, $this->anotacion($x, Refacturacion::REFACTURADO)->properties['nc_id']);
    }

    public function test_elegir_la_nota_ya_hecha_y_duplicar_crea_solo_el_ccf_nuevo(): void
    {
        $x = $this->ccfDelMesPasado();
        $nc = $this->notaDe($x, '161.90');

        $this->refacturar($x, ['nc_existente' => (string) $nc->id])->assertSessionHasNoErrors();

        $this->assertSame(1, Dte::where('tipo_dte', TipoDte::NotaCredito->value)->count());
        [$y] = $this->parDe($x);
        $this->assertSame(EstadoDte::Borrador, $y->estado);
        $this->assertSame($y->id, $this->anotacion($nc, Refacturacion::ANULA)->properties['ccf_nuevo_id']);
    }

    public function test_si_ya_hay_una_nota_que_lo_deja_en_cero_pide_elegirla_en_vez_de_otra(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->notaDe($x, '161.90');

        $this->refacturar($x)->assertSessionHasErrors('refacturar');

        $this->assertStringContainsString('Usar la nota que ya hiciste', session('errors')->first('refacturar'));
        $this->assertSame(1, Dte::where('tipo_dte', TipoDte::NotaCredito->value)->count());
    }

    // ─────────── Los candados de después ───────────

    public function test_la_nota_y_el_ccf_nuevo_sin_tocar_se_generan(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);

        app(DteGeneracionService::class)->generar($z);
        app(DteGeneracionService::class)->generar($y);

        $this->assertSame(EstadoDte::Generado, $z->fresh()->estado);
        $this->assertSame(EstadoDte::Generado, $y->fresh()->estado);
    }

    public function test_una_nota_editada_que_ya_no_deja_al_ccf_en_cero_no_se_genera(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [, $z] = $this->parDe($x);
        $this->borradores->actualizarLinea($z->lineas()->first(), ['cantidad' => '1', 'precio_unitario' => '100.00']);

        try {
            app(DteGeneracionService::class)->generar($z->refresh());
            $this->fail('Una nota que ya no anula el CCF entero no se emite.');
        } catch (GeneracionException $e) {
            $this->assertStringContainsString('ya no lo deja en $0.00', $e->getMessage());
        }

        $this->assertSame(EstadoDte::Borrador, $z->fresh()->estado);
    }

    public function test_un_ccf_nuevo_editado_con_otro_total_no_se_genera(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y] = $this->parDe($x);
        $this->borradores->actualizarLinea($y->lineas()->first(), ['cantidad' => '1']);

        try {
            app(DteGeneracionService::class)->generar($y->refresh());
            $this->fail('Un CCF nuevo que ya no es la misma venta no se emite.');
        } catch (GeneracionException $e) {
            $this->assertStringContainsString('ya no tiene sus mismos montos', $e->getMessage());
        }

        $this->assertSame(EstadoDte::Borrador, $y->fresh()->estado);
    }

    public function test_un_ccf_ya_refacturado_no_se_vuelve_a_duplicar(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y] = $this->parDe($x);

        try {
            $this->borradores->duplicarCcf($x->refresh(), $this->usuario());
            $this->fail('Otra copia del CCF refacturado facturaría la venta dos veces.');
        } catch (ValidationException $e) {
            $this->assertSame('Este CCF ya se refacturó en el CCF borrador #'.$y->id.': otra copia facturaría la venta dos veces.',
                $e->errors()['duplicar'][0]);
        }

        $this->actingAs($this->usuario())->from(route('facturacion.show', $x))
            ->post(route('facturacion.duplicar', $x))
            ->assertSessionHas('error');
        $this->assertSame(2, Dte::where('tipo_dte', TipoDte::CreditoFiscal->value)->count());
    }

    // ─────────── Con notas parciales que el cliente ya descontó ───────────

    /**
     * X: gravado neto $161.90, exento neto $23.75 (el 5 % del cliente sobre $195.42), IVA
     * $21.05, retención $1.62, total $206.70 y a pagar $205.08. La parcial, ya descontada:
     * gravado $10.00, IVA $1.30, sin retención (su base no pasa del umbral), $11.30. La nota
     * de la refacturación va por lo que falta, bolsa por bolsa: gravado $151.90, exento $23.75,
     * IVA $19.75 y total $195.40; retiene por su propia base ($1.52), así que a pagar sale
     * $193.88. El CCF nuevo sigue siendo por la venta entera.
     */
    public function test_con_una_nota_parcial_ya_descontada_la_nota_va_por_lo_que_falta_bolsa_por_bolsa(): void
    {
        $x = $this->ccfDelMesPasado([['37.37', 3], ['8.33', 7], ['12.50', 2, TipoImpuesto::Exento]]);
        $this->assertSame(['161.90', '25.00', '1.25', '21.05', '1.62', '206.70', '205.08'],
            [(string) $x->baseGravadaNeta(), (string) $x->total_exento, (string) $x->descuento_exento,
                (string) $x->iva, (string) $x->iva_retenido, (string) $x->monto_total_operacion, (string) $x->total_pagar]);
        $this->cobroDe($x);
        $parcial = $this->parcialDescontada($x, '10.00');
        $this->assertSame(['0.00', '11.30'], [(string) $parcial->iva_retenido, (string) $parcial->total_pagar]);
        $docParcial = CobroDocumento::where('dte_id', $parcial->id)->sole();

        $this->refacturar($x)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Listo. Quedaron dos borradores: el CCF nuevo y la nota de crédito por $193.88 que deja el CCF '
                .$x->correlativoCorto().' en $0.00 junto con la '.app(Refacturacion::class)->nombre($parcial)
                .', que el cliente ya descontó. Emitilos desde su ficha.');

        [$y, $z] = $this->parDe($x, [$parcial]);
        $this->assertSame('205.08', (string) $y->total_pagar);
        $this->assertSame('151.90', (string) $z->baseGravadaNeta());
        $this->assertSame('23.75', (string) $z->total_exento);
        $this->assertSame('19.75', (string) $z->iva);
        $this->assertSame('1.52', (string) $z->iva_retenido);
        $this->assertSame('195.40', (string) $z->monto_total_operacion);
        $this->assertSame('193.88', (string) $z->total_pagar);
        $this->assertEqualsCanonicalizing([TipoImpuesto::Gravado, TipoImpuesto::Exento], $z->lineas->pluck('tipo_impuesto')->all());
        $this->assertSame('Anulación del saldo del CCF '.$x->numero_control.', después de la NC '.$parcial->numero_control
            .': se refactura en un CCF nuevo', $z->motivo);
        $this->assertSame([$parcial->id], $this->anotacion($x, Refacturacion::REFACTURADO)->properties['notas_previas']);

        // Emitida, X queda en $0.00; la parcial no cambia en Cobros.
        app(DteGeneracionService::class)->generar($z);
        $this->assertSame(EstadoDte::Generado, $z->fresh()->estado);
        $this->assertSame('0.00', app(SaldoMontoCcf::class)->saldo($x->fresh()));
        $this->assertSame([EstadoPagoCobro::Pagado, '11.30'], [$docParcial->fresh()->pago_estado, (string) $docParcial->fresh()->monto_pagado]);
    }

    /**
     * El perfil le da a «otro» el 5 % del CCF, también a la parcial: $10.00 − $0.50 = $9.50,
     * IVA $1.24, $10.74. Lo que falta: neto $152.40, IVA $19.81, total $172.21. La nota lleva su
     * 5 %: $160.42 − $8.02 = $152.40, y retiene $1.52, así que a pagar sale $170.69.
     */
    public function test_con_el_descuento_en_la_nota_y_una_parcial_descontada_va_por_lo_que_falta(): void
    {
        $this->perfilParaOtro(OrigenDescuentoNc::Ccf);
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $parcial = $this->parcialDescontada($x, '10.00');
        $this->assertSame(['9.50', '1.24', '10.74'], [(string) $parcial->baseGravadaNeta(), (string) $parcial->iva, (string) $parcial->total_pagar]);

        $this->refacturar($x)->assertSessionHasNoErrors();

        [, $z] = $this->parDe($x, [$parcial]);
        $this->assertSame('5.00', (string) $z->descuento_porcentaje_aplicado);
        $this->assertSame('160.42', (string) $z->total_gravado);
        $this->assertSame('8.02', (string) $z->descuento_gravado);
        $this->assertSame('152.40', (string) $z->baseGravadaNeta());
        $this->assertSame('19.81', (string) $z->iva);
        $this->assertSame('1.52', (string) $z->iva_retenido);
        $this->assertSame('172.21', (string) $z->monto_total_operacion);
        $this->assertSame('170.69', (string) $z->total_pagar);
    }

    public function test_una_nota_parcial_que_el_cliente_no_desconto_frena_y_la_nombra(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $parcial = $this->notaDe($x, '10.00');
        $this->cobroDe($parcial);

        $this->refacturar($x)->assertSessionHasErrors([
            'refacturar' => 'La '.app(Refacturacion::class)->nombre($parcial).' ($11.30) de este CCF todavía no la descontó el cliente en Cobros, '
                .'y solo se refactura un CCF cuyas notas el cliente ya descontó. Esperá a que llegue su pago en el TXT y volvé a tocar «Refacturar».',
        ]);

        $this->assertSame(2, Dte::count());
    }

    public function test_una_nota_parcial_con_un_pago_en_revision_frena(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $parcial = $this->parcialDescontada($x, '10.00');
        // Ya descontada, pero llegó otro pago que todavía no se decidió.
        CobroEvento::create(['cobro_documento_id' => CobroDocumento::where('dte_id', $parcial->id)->value('id'), 'tipo' => TipoEventoCobro::Pago->value,
            'origen' => 'txt', 'estado' => EstadoEventoCobro::EnRevision->value, 'monto' => '11.30', 'fecha' => today(), 'evidencia_nombre' => 'otro-de-prueba.txt']);

        $this->refacturar($x)->assertSessionHasErrors([
            'refacturar' => 'La '.app(Refacturacion::class)->nombre($parcial).' de este CCF tiene un pago en revisión en Cobros: decidí ese pago primero.',
        ]);

        $this->assertSame(2, Dte::count());
    }

    public function test_una_nota_parcial_descontada_en_un_ppq_que_todavia_se_arma_pide_sacarla(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $parcial = $this->parcialDescontada($x, '10.00');
        $lote = $this->loteCon($parcial);

        $this->refacturar($x)->assertSessionHasErrors([
            'refacturar' => 'La '.app(Refacturacion::class)->nombre($parcial).' de este CCF está en el PPQ #'.$lote->id
                .', que todavía admite cambios: sacala del PPQ #'.$lote->id.' primero.',
        ]);

        $this->assertSame(2, Dte::count());
    }

    /** Sin Cobros no se puede saber si el cliente ya descontó la parcial: sigue sin refacturarse, y se dice cuál es. */
    public function test_sin_cobros_una_nota_parcial_frena_y_la_nombra(): void
    {
        $x = $this->ccfDelMesPasado();
        $parcial = $this->notaDe($x, '10.00');

        $this->refacturar($x)->assertSessionHasErrors([
            'refacturar' => 'Este CCF ya tiene una nota de crédito vigente que no lo deja en $0.00 (la '.app(Refacturacion::class)->nombre($parcial)
                .') y no está en Cobros: no se puede saber si el cliente ya la descontó, así que «Refacturar» no sirve. Hacelo a mano: '
                .'la nota de crédito por lo que le falta en «Otra nota de crédito para este CCF» y el CCF nuevo con «Duplicar».',
        ]);

        $this->assertSame(2, Dte::count());
    }

    /**
     * Otra nota de X que estaba rechazada y Hacienda termina aceptando después de refacturar:
     * la de la refacturación, hecha por lo que faltaba, ya no lo deja en $0.00.
     */
    public function test_si_entre_medio_aparece_otra_nota_la_de_la_refacturacion_no_se_emite(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $parcial = $this->parcialDescontada($x, '10.00');
        $otra = $this->notaDe($x, '5.00', aceptada: false);
        app(DteGeneracionService::class)->generar($otra);
        Dte::withoutEvents(fn () => $otra->refresh()->forceFill(['estado' => EstadoDte::Rechazado->value])->save());
        $this->refacturar($x)->assertSessionHasNoErrors();
        [, $z] = $this->parDe($x, [$parcial, $otra]);
        $this->aceptar($otra->refresh());

        try {
            app(DteGeneracionService::class)->generar($z->refresh());
            $this->fail('Con otra nota que ya descuenta, la de la refacturación anularía de más.');
        } catch (GeneracionException $e) {
            $this->assertSame('La '.app(Refacturacion::class)->nombre($otra).' ($5.65) ya descuenta del '.app(Refacturacion::class)->nombre($x)
                .' desde que se refacturó: esta nota ya no lo deja en $0.00. Borrala y volvé a tocar «Refacturar» en la ficha de ese CCF.', $e->getMessage());
        }

        $this->assertSame(EstadoDte::Borrador, $z->fresh()->estado);
    }

    /**
     * De punta a punta con la parcial descontada: el CCF viejo, presentado con su AC01; la
     * parcial, una devolución con su propia AC04. Cuando Hacienda acepta los dos, el AC01 pasa
     * al CCF nuevo: esa AC04 ya tiene su nota, descontada, y se queda con el viejo. La parcial
     * no cambia en Cobros ni vuelve a un PPQ, y el PPQ nuevo lleva solo el CCF nuevo.
     */
    public function test_con_una_devolucion_parcial_descontada_el_albaran_pasa_al_ccf_nuevo(): void
    {
        [$x, , $ac01] = $this->presentadoConAlbaran();
        $parcial = $this->parcialDescontada($x, '10.00');
        Dte::withoutEvents(fn () => $parcial->forceFill(['tipo_nota_credito' => TipoNotaCredito::DevolucionProducto->value])->save());
        PpqAlbaran::create(['numero_albaran' => 'AC04/0917/00/7001', 'tipo_codigo' => 'AC04', 'fecha_albaran' => $x->fecha_emision,
            'monto_albaran' => '11.30', 'sala_codigo' => '0917', 'numero_orden_compra' => $x->numero_orden_compra, 'dte_id' => $x->id]);
        DteAlbaran::create(['dte_id' => $parcial->id, 'numero_canonico' => 'AC04/0917/00/7001', 'tipo_codigo' => 'AC04', 'numero' => '7001']);
        $docParcial = CobroDocumento::where('dte_id', $parcial->id)->sole();
        $quien = $this->usuario();

        $this->refacturar($x, [], $quien)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x, [$parcial]);
        $this->aceptarAlEmitir($y);
        $this->aceptarAlEmitir($z);

        $this->assertAlbaranPasado($x, $y, $z, $ac01, $quien);
        $this->assertSame('0.00', app(SaldoMontoCcf::class)->saldo($x->fresh()));
        $this->assertSame([EstadoPagoCobro::Pagado, '11.30'], [$docParcial->fresh()->pago_estado, (string) $docParcial->fresh()->monto_pagado]);
        $this->assertSame(0, PpqItem::where('dte_id', $parcial->id)->count());
        $this->assertNotContains($parcial->id, app(NcPosterioresLotePpq::class)->sueltasDelCliente($this->cliente)->pluck('id')->all());
        $nuevo = app(CrearPpqDesdeSeguimiento::class)->crear($this->cliente, [$this->cobroDeDte($y)->id]);
        $this->assertSame([$y->id], $nuevo->items()->pluck('dte_id')->all());
    }

    /** Una AC04 del CCF viejo que no es de una parcial ya descontada sigue frenando el paso del albarán. */
    public function test_con_una_ac04_que_no_es_de_la_parcial_descontada_el_albaran_no_pasa(): void
    {
        [$x, $docX, $ac01] = $this->presentadoConAlbaran();
        $parcial = $this->parcialDescontada($x, '10.00');
        PpqAlbaran::create(['numero_albaran' => 'AC04/0917/00/7002', 'tipo_codigo' => 'AC04', 'fecha_albaran' => $x->fecha_emision,
            'monto_albaran' => '5.00', 'sala_codigo' => '0917', 'numero_orden_compra' => $x->numero_orden_compra, 'dte_id' => $x->id]);
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x, [$parcial]);

        $this->aceptarAlEmitir($y);
        $this->aceptarAlEmitir($z);

        $this->assertNadaSeMovio($x, $docX, $ac01, 'devoluciones (AC04)');
    }

    /**
     * La confirmación dice por cuánto sale la nota (lo que falta), nombra la parcial ya
     * descontada, explica por qué no es la resta exacta ($181.33 − $11.30 = $170.03: la nota
     * retiene $1.52 sobre su propia base) y que el CCF nuevo sigue por la venta entera.
     */
    public function test_con_una_parcial_descontada_la_confirmacion_dice_lo_que_falta_y_la_nombra(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $parcial = $this->parcialDescontada($x, '10.00');

        $this->actingAs($this->usuario())->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('action="'.route('facturacion.refacturar', $x).'"', false)
            ->assertSee('Anula lo que le falta a este CCF con una nota de crédito y hace el CCF nuevo por la venta entera, con fecha de hoy.')
            ->assertSee('Queda en borrador una nota de crédito por $170.13, lo que le falta para quedar en $0.00.')
            ->assertSee('No es la resta exacta ($181.33 − $11.30 = $170.03): la nota calcula su IVA y su retención sobre su propio monto, y el redondeo cambia unos centavos.')
            ->assertSee('La '.app(Refacturacion::class)->nombre($parcial).' ($11.30) ya la descontó el cliente: queda como está.')
            ->assertSee('El CCF nuevo, por la venta entera ($181.33), queda en borrador con fecha de hoy, o se usa el que elegiste.')
            ->assertDontSee('una nota de crédito por $181.33');
    }

    /** La ficha de la nota de la refacturación nombra la parcial con la que deja al CCF viejo en $0.00. */
    public function test_con_una_parcial_descontada_la_ficha_de_la_nota_la_nombra(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $parcial = $this->parcialDescontada($x, '10.00');
        $this->refacturar($x)->assertSessionHasNoErrors();
        [, $z] = $this->parDe($x, [$parcial]);

        $this->actingAs($this->usuario())->get(route('facturacion.show', $z))->assertOk()
            ->assertSee('Deja al CCF viejo en $0.00 junto con la '.app(Refacturacion::class)->nombre($parcial).' ($11.30), que el cliente ya descontó.');
    }

    /** Con una parcial que el cliente todavía no descontó, la ficha dice por qué no se puede y no ofrece el botón. */
    public function test_con_una_parcial_sin_descontar_la_ficha_dice_por_que_y_no_ofrece_refacturar(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $parcial = $this->notaDe($x, '10.00');
        $this->cobroDe($parcial);

        $this->actingAs($this->usuario())->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('La '.app(Refacturacion::class)->nombre($parcial).' ($11.30) de este CCF todavía no la descontó el cliente en Cobros')
            ->assertDontSee('action="'.route('facturacion.refacturar', $x).'"', false);
    }

    /**
     * La nota por lo que falta ya estaba hecha a mano ($151.90 gravado: IVA $19.75, retención
     * $1.52, $170.13): se ofrece «Usar la nota que ya hiciste» y se refactura con ella.
     */
    public function test_usar_la_nota_que_ya_hiciste_por_lo_que_falta_despues_de_la_parcial(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $parcial = $this->parcialDescontada($x, '10.00');
        $hecha = $this->notaDe($x, '151.90');
        $this->assertSame('170.13', (string) $hecha->total_pagar);
        $nombre = fn (Dte $d) => app(Refacturacion::class)->nombre($d);
        $this->assertSame([$hecha->id], app(Refacturacion::class)->ncCandidatas($x)->pluck('id')->all());

        $html = $this->actingAs($this->usuario())->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('Usar la nota que ya hiciste ('.$nombre($hecha).' · ')
            ->assertSee('Junto con la '.$nombre($parcial).', que el cliente ya descontó, deja este CCF en $0.00: no se hace otra.')
            ->assertSee('Lo anula la nota que ya hiciste ('.$nombre($hecha).', $170.13), que lo deja en $0.00 junto con la '.$nombre($parcial)
                .' ($11.30), que el cliente ya descontó.')
            ->getContent();
        $this->assertMatchesRegularExpression('/name="nc_existente" value="'.$hecha->id.'"\s+checked/', $html);

        $this->refacturar($x, ['nc_existente' => (string) $hecha->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Listo. Quedó el borrador del CCF nuevo; la '.$nombre($hecha).' ya es la nota que deja el CCF '
                .$x->correlativoCorto().' en $0.00 junto con la '.$nombre($parcial).', que el cliente ya descontó. Emitilo desde su ficha.');

        // No se hizo otra nota: solo la parcial y la ya hecha.
        $this->assertSame(2, Dte::where('tipo_dte', TipoDte::NotaCredito->value)->count());
        $this->assertSame($hecha->id, $this->anotacion($x, Refacturacion::REFACTURADO)->properties['nc_id']);
        $this->assertSame([$parcial->id], $this->anotacion($x, Refacturacion::REFACTURADO)->properties['notas_previas']);
    }

    /** Si la parcial cae (se invalida) después de refacturar, la nota hecha contando con ella ya no se emite. */
    public function test_si_la_parcial_ya_no_vale_la_nota_de_la_refacturacion_no_se_emite(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $parcial = $this->parcialDescontada($x, '10.00');
        $this->refacturar($x)->assertSessionHasNoErrors();
        [, $z] = $this->parDe($x, [$parcial]);
        Dte::withoutEvents(fn () => $parcial->refresh()->forceFill([
            'estado' => EstadoDte::Invalidado->value, 'sello_invalidacion' => '2026SELLOINVALIDACION'.Str::upper(Str::random(20)),
        ])->save());

        try {
            app(DteGeneracionService::class)->generar($z->refresh());
            $this->fail('Sin la parcial, la nota por lo que faltaba deja saldo.');
        } catch (GeneracionException $e) {
            $this->assertSame('La '.app(Refacturacion::class)->nombre($parcial).', con la que se contó al refacturar el '.app(Refacturacion::class)->nombre($x)
                .', ya no vale: esta nota, hecha por lo que le faltaba, ya no lo deja en $0.00. Borrala y volvé a tocar «Refacturar» en la ficha de ese CCF.',
                $e->getMessage());
        }
    }

    // ─────────── Con parciales: el redondeo, los pagos de Cobros y los avisos ───────────

    /**
     * El IVA de lo que falta redondea para arriba. X: gravado neto $200.00, IVA $26.00,
     * retención $2.00, total $226.00. La parcial: $5.50 con IVA $0.72 (0.715). Lo que falta
     * sería $194.50 con IVA $25.28, pero el 13 % de $194.50 da $25.29 y la nota pasaría el
     * saldo. Va por $194.49 (IVA $25.28, total $219.77, retención $1.94, a pagar $217.83) y el
     * CCF queda con $0.01 que el redondeo del IVA no deja anular.
     */
    public function test_si_el_iva_de_lo_que_falta_redondea_para_arriba_la_nota_va_un_centavo_abajo(): void
    {
        $x = $this->ccfDelMesPasado([['210.53', 1]]);
        $this->assertSame(['200.00', '26.00', '2.00', '226.00'],
            [(string) $x->baseGravadaNeta(), (string) $x->iva, (string) $x->iva_retenido, (string) $x->monto_total_operacion]);
        $this->cobroDe($x);
        $parcial = $this->parcialDescontada($x, '5.50');
        $this->assertSame(['0.72', '6.22'], [(string) $parcial->iva, (string) $parcial->total_pagar]);

        $this->actingAs($this->usuario())->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('action="'.route('facturacion.refacturar', $x).'"', false)
            ->assertSee('Queda en borrador una nota de crédito por $217.83, lo que le falta. El CCF queda en $0.01, que el redondeo del IVA no deja anular.');
        $this->refacturar($x)->assertSessionHasNoErrors();

        [, $z] = $this->parDe($x, [$parcial]);
        $this->assertSame(['194.49', '25.28', '219.77', '1.94', '217.83'], [(string) $z->baseGravadaNeta(), (string) $z->iva,
            (string) $z->monto_total_operacion, (string) $z->iva_retenido, (string) $z->total_pagar]);
        app(DteGeneracionService::class)->generar($z);
        $this->assertSame(EstadoDte::Generado, $z->fresh()->estado);
        $this->assertSame('0.01', app(SaldoMontoCcf::class)->saldo($x->fresh()));
    }

    /**
     * El IVA de lo que falta redondea para abajo, con el 5 % del perfil en la nota. La parcial:
     * $7.00 − $0.35 = $6.65, IVA $0.86 (0.8645). Lo que falta es $155.25 con IVA $21.05 − $0.86
     * = $20.19, pero el 13 % de $155.25 da $20.18. La nota va por $155.25 ($163.42 − $8.17),
     * IVA $20.18, total $175.43, retención $1.55, a pagar $173.88, y el CCF queda con el
     * centavo de IVA.
     */
    public function test_si_el_iva_de_lo_que_falta_redondea_para_abajo_la_nota_va_por_el_gravado_entero(): void
    {
        $this->perfilParaOtro(OrigenDescuentoNc::Ccf);
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $parcial = $this->parcialDescontada($x, '7.00');
        $this->assertSame(['6.65', '0.86', '7.51'], [(string) $parcial->baseGravadaNeta(), (string) $parcial->iva, (string) $parcial->total_pagar]);

        $this->refacturar($x)->assertSessionHasNoErrors();

        [, $z] = $this->parDe($x, [$parcial]);
        $this->assertSame(['163.42', '8.17'], [(string) $z->total_gravado, (string) $z->descuento_gravado]);
        $this->assertSame(['155.25', '20.18', '175.43', '1.55', '173.88'], [(string) $z->baseGravadaNeta(), (string) $z->iva,
            (string) $z->monto_total_operacion, (string) $z->iva_retenido, (string) $z->total_pagar]);
        app(DteGeneracionService::class)->generar($z);
        $this->assertSame('0.01', app(SaldoMontoCcf::class)->saldo($x->fresh()));
    }

    /**
     * La parcial y lo que falta pasan los $100 y las dos retenciones redondean para arriba: el
     * CCF retuvo $2.01 sobre $201.20, la parcial $1.01 sobre $100.70 y lo que falta ($100.50)
     * retendría $1.01, más de lo que le queda al CCF ($1.00). La nota exacta no cabe: la ficha
     * lo dice sin ofrecer el botón y manda a consultarlo, no a hacer una nota a mano.
     */
    public function test_si_las_retenciones_de_la_parcial_y_de_lo_que_falta_no_caben_lo_dice_sin_ofrecer_otro_camino(): void
    {
        $x = $this->ccfDelMesPasado([['211.79', 1]]);
        $this->assertSame(['201.20', '2.01'], [(string) $x->baseGravadaNeta(), (string) $x->iva_retenido]);
        $this->cobroDe($x);
        $parcial = $this->parcialDescontada($x, '100.70');
        $this->assertSame('1.01', (string) $parcial->iva_retenido);
        $mensaje = 'No se puede refacturar este CCF: la nota por lo que le falta retendría $1.01 de IVA, y al CCF solo le quedan $1.00 '
            .'de retención después de la '.app(Refacturacion::class)->nombre($parcial).'. Es por el redondeo de la retención de cada nota, y así la nota no cabe en el CCF. '
            .'Consultalo con la contadora antes de hacer nada a mano.';

        $this->actingAs($this->usuario())->get(route('facturacion.show', $x))->assertOk()
            ->assertSee($mensaje)
            ->assertDontSee('action="'.route('facturacion.refacturar', $x).'"', false);
        $this->refacturar($x)->assertSessionHasErrors(['refacturar' => $mensaje]);

        $this->assertSame(2, Dte::count());
    }

    /** La regla es «pagada» en Cobros: con un faltante o una diferencia no se sabe cuánto descontó el cliente. */
    public function test_una_parcial_con_faltante_o_diferencia_en_cobros_no_cuenta_como_descontada(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $parcial = $this->notaDe($x, '10.00');
        $doc = $this->cobroDe($parcial);
        $pago = CobroEvento::create(['cobro_documento_id' => $doc->id, 'tipo' => TipoEventoCobro::Pago->value, 'origen' => 'txt',
            'monto' => '5.00', 'fecha' => today(), 'evidencia_nombre' => 'pagos-de-prueba.txt']);
        $doc->recalcularPago();
        $this->assertSame(EstadoPagoCobro::Parcial, $doc->refresh()->pago_estado);
        $nombre = app(Refacturacion::class)->nombre($parcial);

        $this->refacturar($x)->assertSessionHasErrors(['refacturar' => 'La '.$nombre.' ($11.30) de este CCF figura en Cobros como «Faltante», '
            .'con $5.00 cobrados: no se sabe si el cliente la descontó entera. Resolvelo en Cobros y volvé a tocar «Refacturar».']);

        $pago->update(['monto' => '20.00']);
        $doc->recalcularPago();
        $this->assertSame(EstadoPagoCobro::Diferencia, $doc->refresh()->pago_estado);
        $this->refacturar($x)->assertSessionHasErrors(['refacturar' => 'La '.$nombre.' ($11.30) de este CCF figura en Cobros como «Diferencia», '
            .'con $20.00 cobrados: no se sabe si el cliente la descontó entera. Resolvelo en Cobros y volvé a tocar «Refacturar».']);

        $this->assertSame(2, Dte::count());
    }

    /** Una nota que todavía está en camino a Hacienda no se espera en el TXT: se espera a Hacienda. */
    public function test_una_nota_en_camino_a_hacienda_pide_esperar_a_que_la_acepte(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $nota = $this->notaDe($x, '10.00', aceptada: false);
        app(DteGeneracionService::class)->generar($nota);

        $this->refacturar($x)->assertSessionHasErrors(['refacturar' => 'La '.app(Refacturacion::class)->nombre($nota->refresh())
            .' de este CCF todavía está en camino a Hacienda. Esperá a que la acepte y volvé a tocar «Refacturar».']);
    }

    /**
     * La nota que se hizo a mano para anularlo no cuadra con lo que falta ($170.12 en vez de
     * $170.13): no es una parcial que vaya a llegar en el TXT. La ficha y el servidor dicen
     * cuánto tendría que ser y qué hacer.
     */
    public function test_una_nota_a_mano_que_no_cuadra_con_lo_que_falta_dice_cuanto_tendria_que_ser(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $parcial = $this->parcialDescontada($x, '10.00');
        $hecha = $this->notaDe($x, '151.89');
        $this->cobroDe($hecha);
        $this->assertSame('170.12', (string) $hecha->total_pagar);
        $nombre = fn (Dte $d) => app(Refacturacion::class)->nombre($d);
        $mensaje = 'La '.$nombre($hecha).' ($170.12) no cuadra con lo que le falta a este CCF: tendría que ser por $170.13, junto con la '
            .$nombre($parcial).', que el cliente ya descontó. Así no lo deja en $0.00: invalidala y volvé a tocar «Refacturar», que hace la nota exacta.';

        $this->actingAs($this->usuario())->get(route('facturacion.show', $x))->assertOk()
            ->assertSee($mensaje)
            ->assertDontSee('action="'.route('facturacion.refacturar', $x).'"', false);
        $this->refacturar($x)->assertSessionHasErrors(['refacturar' => $mensaje]);
    }

    /**
     * La nota hecha a mano por lo que falta ya tiene un pago en revisión: si es bueno, el
     * cliente la descontó y no puede ser la que anula (el CCF nuevo va por la venta entera). No
     * se ofrece ni se acepta; tampoco cuando ese pago ya se aplicó.
     */
    public function test_la_nota_ya_hecha_con_un_pago_en_cobros_no_sirve_para_anular(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $this->parcialDescontada($x, '10.00');
        $hecha = $this->notaDe($x, '151.90');
        $doc = $this->cobroDe($hecha);
        $pago = CobroEvento::create(['cobro_documento_id' => $doc->id, 'tipo' => TipoEventoCobro::Pago->value, 'origen' => 'txt',
            'estado' => EstadoEventoCobro::EnRevision->value, 'monto' => '170.13', 'fecha' => today(), 'evidencia_nombre' => 'pagos-de-prueba.txt']);
        $nombre = app(Refacturacion::class)->nombre($hecha);

        $this->assertSame([], app(Refacturacion::class)->ncCandidatas($x)->all());
        $this->refacturar($x, ['nc_existente' => (string) $hecha->id])->assertSessionHasErrors(['nc_existente' => 'La '.$nombre
            .' tiene un pago en revisión en Cobros: si el cliente la descontó, no puede ser la nota que anula el CCF, porque el CCF nuevo va por la venta entera. '
            .'Decidí ese pago primero.']);

        $pago->update(['estado' => EstadoEventoCobro::Aplicado->value]);
        $doc->recalcularPago();
        $this->assertSame([], app(Refacturacion::class)->ncCandidatas($x)->all());
        $this->refacturar($x, ['nc_existente' => (string) $hecha->id])->assertSessionHasErrors(['nc_existente' => 'El cliente ya descontó la '.$nombre
            .' en Cobros: no puede ser la nota que anula el CCF, porque el CCF nuevo va por la venta entera y se le descontaría dos veces.']);

        $this->assertNull(app(Refacturacion::class)->deDocumento($x->fresh()));
    }

    /** Al revés: la hecha a mano ya está descontada y la parcial, más vieja, no. La parcial no pasa a ser la que anula. */
    public function test_una_parcial_mas_vieja_sin_descontar_no_pasa_a_ser_la_nota_que_anula(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $parcial = $this->notaDe($x, '10.00');
        $this->cobroDe($parcial);
        $this->parcialDescontada($x, '151.90');

        $this->assertSame([], app(Refacturacion::class)->ncCandidatas($x)->all());
        $this->refacturar($x, ['nc_existente' => (string) $parcial->id])->assertSessionHasErrors('nc_existente');

        $this->assertNull(app(Refacturacion::class)->deDocumento($x->fresh()));
    }

    /** Dos parciales descontadas que ya lo dejan en $0.00: no hay nada que anular ni una nota por $0.00 que ofrecer. */
    public function test_con_las_parciales_descontadas_que_ya_lo_dejan_en_cero_no_hay_nada_que_refacturar(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $p1 = $this->parcialDescontada($x, '100.00');
        $p2 = $this->parcialDescontada($x, '61.90');
        $this->assertSame('0.00', app(SaldoMontoCcf::class)->saldo($x->fresh()));
        $nombre = fn (Dte $d) => app(Refacturacion::class)->nombre($d);
        $mensaje = 'Este CCF ya quedó en $0.00 con la '.$nombre($p1).' y la '.$nombre($p2).', que el cliente ya descontó: no queda nada por anular ni por refacturar.';

        $this->actingAs($this->usuario())->get(route('facturacion.show', $x))->assertOk()
            ->assertSee($mensaje)
            ->assertDontSee('una nota de crédito por $0.00')
            ->assertDontSee('action="'.route('facturacion.refacturar', $x).'"', false);
        $this->refacturar($x)->assertSessionHasErrors(['refacturar' => $mensaje]);
    }

    /** Con dos parciales, el concepto las nombra en plural; con cinco, el texto se acorta para caber en la columna (255). */
    public function test_el_concepto_nombra_las_parciales_en_plural_y_con_muchas_cabe_en_la_columna(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $p1 = $this->parcialDescontada($x, '3.00');
        $p2 = $this->parcialDescontada($x, '4.00');
        $this->refacturar($x)->assertSessionHasNoErrors();
        [, $z] = $this->parDe($x, [$p1, $p2]);
        $this->assertSame('Anulación del saldo del CCF '.$x->numero_control.', después de las NC '.$p1->numero_control.' y '.$p2->numero_control
            .': se refactura en un CCF nuevo', $z->motivo);
        $this->assertSame($z->motivo, $z->lineas()->sole()->descripcion);

        $otro = $this->ccfDelMesPasado();
        $this->cobroDe($otro);
        $parciales = array_map(fn (string $monto) => $this->parcialDescontada($otro, $monto), ['3.00', '4.00', '5.00', '6.00', '7.00']);
        $this->refacturar($otro)->assertSessionHasNoErrors();
        $z2 = Dte::where('tipo_dte', TipoDte::NotaCredito->value)->where('dte_relacionado_id', $otro->id)
            ->whereKeyNot(array_map(fn (Dte $nc) => $nc->id, $parciales))->sole();
        $descripcion = (string) $z2->lineas()->sole()->descripcion;
        $this->assertLessThanOrEqual(255, mb_strlen($descripcion));
        $this->assertSame('Anulación del saldo del CCF '.$otro->numero_control.', después de 5 notas de crédito ya descontadas: se refactura en un CCF nuevo', $descripcion);
    }

    /**
     * Si el pago de la parcial se deshace en Cobros después de refacturar, la nota no se
     * genera, ni ya generada se firma, ni ya firmada se transmite. El mensaje dice qué hacer, una
     * sola vez.
     */
    public function test_si_la_parcial_deja_de_estar_descontada_la_nota_no_se_genera_ni_se_firma_ni_se_transmite(): void
    {
        $this->habilitar();
        Http::fake();
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $parcial = $this->parcialDescontada($x, '10.00');
        $doc = CobroDocumento::where('dte_id', $parcial->id)->sole();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [, $z] = $this->parDe($x, [$parcial]);
        $esperado = 'Esta nota no se emite todavía: la '.app(Refacturacion::class)->nombre($parcial).' ($11.30) de este CCF todavía no la descontó '
            .'el cliente en Cobros. Esperá a que llegue su pago en el TXT y volvé a emitir esta nota.';

        $this->pagoDeLaParcial($doc, EstadoEventoCobro::Descartado);
        try {
            app(DteGeneracionService::class)->generar($z->refresh());
            $this->fail('Sin la parcial descontada, la nota no se genera.');
        } catch (GeneracionException $e) {
            $this->assertSame($esperado, $e->getMessage());
        }

        $this->pagoDeLaParcial($doc, EstadoEventoCobro::Aplicado);
        app(DteGeneracionService::class)->generar($z->refresh());
        $this->pagoDeLaParcial($doc, EstadoEventoCobro::Descartado);
        try {
            app(DteFirmaService::class)->firmar($z->refresh());
            $this->fail('Sin la parcial descontada, la nota no se firma.');
        } catch (DteFirmaException $e) {
            $this->assertSame($esperado, $e->getMessage());
        }

        $this->pagoDeLaParcial($doc, EstadoEventoCobro::Aplicado);
        app(DteFirmaService::class)->firmar($z->refresh());
        $this->assertSame(EstadoDte::Firmado, $z->fresh()->estado);
        $this->pagoDeLaParcial($doc, EstadoEventoCobro::Descartado);
        try {
            app(DteTransmisionService::class)->transmitir($z->refresh());
            $this->fail('Sin la parcial descontada, la nota no se transmite.');
        } catch (DteTransmisionException $e) {
            $this->assertSame($esperado, $e->getMessage());
        }

        $this->assertSame(EstadoDte::Firmado, $z->fresh()->estado);
        Http::assertNothingSent();
    }

    /** En contingencia tampoco: la nota firmada no entra en el lote que va a Hacienda hasta que la parcial vuelva a estar descontada. */
    public function test_en_contingencia_la_nota_no_entra_en_el_lote_si_la_parcial_dejo_de_estar_descontada(): void
    {
        config(['dte.contingencia.enabled' => true, 'dte.firma.mock' => false]);
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $parcial = $this->parcialDescontada($x, '10.00');
        $doc = CobroDocumento::where('dte_id', $parcial->id)->sole();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [, $z] = $this->parDe($x, [$parcial]);
        app(DteGeneracionService::class)->generar($z->refresh());
        $contingencia = Contingencia::create(['tipo' => 3, 'origen' => 'manual', 'inicio' => now()->subHours(3),
            'cese' => now()->subHours(2), 'estado' => 'informada']);
        $evento = $contingencia->eventos()->create(['parte' => 1, 'codigo_generacion' => strtoupper((string) Str::uuid()),
            'estado' => 'recibido', 'sello_recibido' => 'SELLO-EVENTO-DE-PRUEBA',
            'fecha_transmision' => now()->subHour(), 'fecha_procesamiento' => now()->subHour()]);
        Storage::disk('local')->put('dte/firmados/prueba-'.$z->id.'.jws', 'FIRMA.DE.PRUEBA.'.$z->id);
        Dte::whereKey($z->id)->update(['estado' => EstadoDte::Firmado->value, 'json_firmado_path' => 'dte/firmados/prueba-'.$z->id.'.jws',
            'contingencia_id' => $contingencia->id, 'contingencia_evento_id' => $evento->id]);
        $this->pagoDeLaParcial($doc, EstadoEventoCobro::Descartado);

        app(LoteDteService::class)->preparar($evento);
        $this->assertNull($z->fresh()->lote_dte_id);

        $this->pagoDeLaParcial($doc, EstadoEventoCobro::Aplicado);
        app(LoteDteService::class)->preparar($evento);
        $this->assertNotNull($z->fresh()->lote_dte_id);
    }

    /**
     * De punta a punta con el centavo del redondeo y un cliente que no retiene: en Cobros el
     * CCF viejo da $226.00 − $6.22 − $219.77 = $0.01, y aun así el albarán pasa al CCF nuevo, el
     * viejo no queda por cobrar y la parcial sigue como descontada, fuera de «no aplica».
     */
    public function test_con_el_centavo_del_redondeo_el_albaran_pasa_igual_y_el_viejo_no_queda_por_cobrar(): void
    {
        $this->cliente->forceFill(['es_agente_retencion' => false])->save();
        [$x, $docX, $ac01] = $this->presentadoConAlbaran(lineas: [['210.53', 1]]);
        $this->assertSame(['200.00', '0.00', '226.00'], [(string) $x->baseGravadaNeta(), (string) $x->iva_retenido, (string) $x->total_pagar]);
        $parcial = $this->parcialDescontada($x, '5.50');
        $docParcial = CobroDocumento::where('dte_id', $parcial->id)->sole();
        $quien = $this->usuario();

        $this->refacturar($x, [], $quien)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x, [$parcial]);
        $this->assertSame('219.77', (string) $z->total_pagar);
        $this->aceptarAlEmitir($y);
        $this->aceptarAlEmitir($z);

        $this->assertAlbaranPasado($x, $y, $z, $ac01, $quien);
        $this->assertSame('0.01', app(SaldoMontoCcf::class)->saldo($x->fresh()));
        $this->assertSame('0.00', $docX->fresh()->saldo());
        $this->assertContains($docX->id, CobroDocumento::idsSaldadosConNc($this->cliente->id));
        $this->assertSame([EstadoPagoCobro::Pagado, '6.22'], [$docParcial->fresh()->pago_estado, (string) $docParcial->fresh()->monto_pagado]);
        $motivos = app(NoAplicaCobro::class)->motivosPorDte($this->cliente);
        $this->assertSame('Anulado con nota de crédito (saldo 0)', $motivos[$x->id] ?? null);
        $this->assertArrayNotHasKey($parcial->id, $motivos);
    }

    // ─────────── El albarán pasa al CCF nuevo cuando Hacienda acepta los dos ───────────

    public function test_al_aceptarse_la_nota_con_el_ccf_nuevo_ya_aceptado_el_albaran_pasa_al_nuevo(): void
    {
        [$x, $docX, $ac01] = $this->presentadoConAlbaran();
        $quien = $this->usuario();
        $this->refacturar($x, [], $quien)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);

        $this->aceptarAlEmitir($y);
        // Con la nota todavía en borrador no se mueve nada.
        $this->assertSame($ac01->id, $docX->fresh()->ppq_albaran_id);
        $this->assertSame(0, $this->completadas($x));

        $this->aceptarAlEmitir($z);

        $this->assertAlbaranPasado($x, $y, $z, $ac01, $quien);
    }

    public function test_al_aceptarse_el_ccf_nuevo_con_la_nota_ya_aceptada_el_albaran_pasa_al_nuevo(): void
    {
        [$x, , $ac01] = $this->presentadoConAlbaran();
        $quien = $this->usuario();
        $this->refacturar($x, [], $quien)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);

        $this->aceptarAlEmitir($z);
        $this->assertSame(0, $this->completadas($x));
        $this->aceptarAlEmitir($y);

        $this->assertAlbaranPasado($x, $y, $z, $ac01, $quien);
    }

    public function test_con_el_ccf_nuevo_y_la_nota_ya_aceptados_el_albaran_pasa_en_el_mismo_toque(): void
    {
        [$x, , $ac01] = $this->presentadoConAlbaran();
        $quien = $this->usuario();
        $y = $this->aceptarAlEmitir($this->borradores->duplicarCcf($x, $quien));
        $nc = $this->notaDe($x, '161.90');

        $this->refacturar($x, ['ccf_nuevo' => (string) $y->id, 'nc_existente' => (string) $nc->id], $quien)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Listo. Quedó anotado: el '.app(Refacturacion::class)->nombre($y).' refactura al CCF '
                .$x->correlativoCorto().' y la '.app(Refacturacion::class)->nombre($nc).' lo anula. El albarán pasó al CCF nuevo.');

        $this->assertAlbaranPasado($x, $y, $nc, $ac01, $quien);
    }

    public function test_si_el_paso_del_albaran_falla_la_aceptacion_queda(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y] = $this->parDe($x);
        app(DteGeneracionService::class)->generar($y);
        $this->mock(Refacturacion::class, fn ($mock) => $mock->shouldReceive('alAceptarse')->once()->andThrow(new \RuntimeException('Fallo simulado')));

        DB::transaction(fn () => $y->refresh()->forceFill([
            'estado' => EstadoDte::Aceptado->value, 'sello_recepcion' => '2026SELLOREAL'.Str::upper(Str::random(27)),
            'respuesta_mh' => ['estado' => 'PROCESADO'], 'fecha_procesamiento_mh' => now(),
        ])->save());

        $this->assertSame(EstadoDte::Aceptado, $y->fresh()->estado);
    }

    public function test_completarla_otra_vez_no_duplica_nada(): void
    {
        [$x, $docX] = $this->presentadoConAlbaran();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);
        $this->aceptarAlEmitir($y);
        $this->aceptarAlEmitir($z);
        $docY = $this->cobroDeDte($y);

        $refacturacion = app(Refacturacion::class);
        $this->assertNull($refacturacion->completar($x->fresh(), $this->usuario()));
        $refacturacion->alAceptarse($z->fresh());
        $refacturacion->alAceptarse($y->fresh());

        $this->assertSame(1, $this->completadas($x));
        $this->assertSame(1, $docX->eventos()->count());
        $this->assertSame(1, $docY->eventos()->count());
        $this->assertSame(2, Activity::where('log_name', 'cobros_vinculacion')->count());
    }

    public function test_sin_albaran_en_cobros_toma_el_que_guardo_su_renglon_del_ppq(): void
    {
        [$x, $docX, $ac01] = $this->presentadoConAlbaran(albaranEnCobros: false);
        $quien = $this->usuario();
        $this->refacturar($x, [], $quien)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);

        $this->aceptarAlEmitir($y);
        $this->aceptarAlEmitir($z);

        $docY = $this->cobroDeDte($y);
        $this->assertSame($ac01->id, $docY->ppq_albaran_id);
        $this->assertSame($quien->id, $docY->vinculado_por);
        // X no tenía nada que soltar: no le queda evento de vinculación.
        $this->assertSame(0, $docX->eventos()->count());
        $this->assertSame($ac01->id, $this->anotacion($x, Refacturacion::COMPLETADA)->properties['albaran_id']);
    }

    public function test_si_el_ccf_viejo_no_tenia_albaran_queda_completa_igual(): void
    {
        $this->conCobros();
        $x = $this->ccfDelMesPasado();
        $this->cobroDe($x);
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);

        $this->aceptarAlEmitir($y);
        $this->aceptarAlEmitir($z);

        $this->assertNull($this->anotacion($x, Refacturacion::COMPLETADA)->properties['albaran_id']);
        $this->assertNull($this->cobroDeDte($y)->ppq_albaran_id);
    }

    public function test_con_el_ccf_nuevo_ya_presentado_no_se_mueve_nada_y_dice_por_que(): void
    {
        [$x, $docX, $ac01] = $this->presentadoConAlbaran();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);
        $this->aceptarAlEmitir($y);
        $this->cobroDeDte($y)->forceFill(['presentacion_estado' => EstadoPresentacionCobro::Presentada->value])->save();

        $this->aceptarAlEmitir($z);

        $this->assertNadaSeMovio($x, $docX, $ac01, 'ya está en una solicitud o tiene pagos');
    }

    public function test_con_el_ccf_nuevo_con_un_pago_no_se_mueve_nada(): void
    {
        [$x, $docX, $ac01] = $this->presentadoConAlbaran();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);
        $this->aceptarAlEmitir($y);
        $this->cobroDeDte($y)->forceFill(['monto_pagado' => '50.00', 'pago_estado' => EstadoPagoCobro::Parcial->value])->save();

        $this->aceptarAlEmitir($z);

        $this->assertNadaSeMovio($x, $docX, $ac01, 'ya está en una solicitud o tiene pagos');
    }

    public function test_con_una_devolucion_ac04_del_ccf_viejo_no_se_mueve_nada(): void
    {
        [$x, $docX, $ac01] = $this->presentadoConAlbaran();
        PpqAlbaran::create(['numero_albaran' => 'AC04/0917/00/7001', 'tipo_codigo' => 'AC04', 'fecha_albaran' => $x->fecha_emision,
            'monto_albaran' => '5.00', 'sala_codigo' => '0917', 'numero_orden_compra' => $x->numero_orden_compra, 'dte_id' => $x->id]);
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);

        $this->aceptarAlEmitir($y);
        $this->aceptarAlEmitir($z);

        $this->assertNadaSeMovio($x, $docX, $ac01, 'devoluciones (AC04)');
    }

    public function test_si_otro_documento_ya_tiene_el_albaran_no_se_mueve_nada(): void
    {
        [$x, $docX, $ac01] = $this->presentadoConAlbaran(albaranEnCobros: false);
        $tercero = CobroDocumento::create(['cliente_id' => $this->cliente->id, 'origen' => OrigenCobroDocumento::Externo->value,
            'tipo_dte' => '03', 'numero_control' => 'DTE-03-M001P001-000000000009999', 'fecha_emision' => today(), 'monto' => '181.33',
            'ppq_albaran_id' => $ac01->id]);
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);

        $this->aceptarAlEmitir($y);
        $this->aceptarAlEmitir($z);

        $this->assertSame($ac01->id, $tercero->fresh()->ppq_albaran_id);
        $this->assertNadaSeMovio($x, $docX, null, 'ya está vinculado a');
    }

    public function test_reintentar_con_el_boton_lo_completa_cuando_se_resolvio_lo_que_faltaba(): void
    {
        [$x, $docX, $ac01] = $this->presentadoConAlbaran();
        $quien = $this->usuario();
        $this->refacturar($x, [], $quien)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);
        $this->aceptarAlEmitir($y);
        $docY = $this->cobroDeDte($y);
        $docY->forceFill(['presentacion_estado' => EstadoPresentacionCobro::Preparada->value])->save();
        $this->aceptarAlEmitir($z);

        $this->actingAs($quien)->post(route('facturacion.refacturar.completar', $x))
            ->assertRedirect(route('facturacion.show', $x))->assertSessionHasErrors('refacturar');
        $this->assertSame($ac01->id, $docX->fresh()->ppq_albaran_id);

        $docY->forceFill(['presentacion_estado' => EstadoPresentacionCobro::SinPresentar->value])->save();
        $this->actingAs($quien)->post(route('facturacion.refacturar.completar', $x))
            ->assertRedirect(route('facturacion.show', $x))->assertSessionHas('status', 'Listo. El albarán pasó al CCF nuevo.');

        $this->assertAlbaranPasado($x, $y, $z, $ac01, $quien);
    }

    public function test_lo_que_llego_del_pedido_pasa_al_ccf_nuevo(): void
    {
        [$x] = $this->presentadoConAlbaran();
        $quien = $this->usuario();
        $envio = $this->envioFacturadoEn($x);
        $this->refacturar($x, [], $quien)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);
        // Mientras no se complete, lo que llegó sigue facturado en X.
        $this->aceptarAlEmitir($y);
        $this->assertSame($x->id, $envio->fresh()->dte_id);

        $this->aceptarAlEmitir($z);

        $this->assertSame($y->id, $envio->fresh()->dte_id);
        $this->assertTrue($envio->fresh()->estaFacturado());
        $log = Activity::where('description', FacturarPedido::PASO_AL_QUE_CORRIGE)->sole();
        $this->assertSame($x->id, $log->properties['dte_anterior']);
        $this->assertSame('refacturación', $log->properties['como']);
        $this->assertSame($quien->id, $log->causer_id);
    }

    // ─────────── Después del paso, nada lo pisa ───────────

    public function test_la_sincronizacion_de_cobros_no_le_devuelve_el_albaran_al_ccf_viejo_ni_lo_deja_en_revisar(): void
    {
        [$x, $docX, $ac01, , $y] = $this->refacturadoCompleto();
        $motivo = $docX->fresh()->vinculacion_motivo;
        config(['cobros.vinculacion.automatica' => true]);

        $this->artisan('cobros:sincronizar', ['--cliente' => $this->cliente->id, '--vincular' => true, '--aplicar' => true])
            ->assertExitCode(0);

        $docX->refresh();
        $this->assertNull($docX->ppq_albaran_id);
        $this->assertSame(EstadoVinculacionAlbaran::SinAlbaran, $docX->vinculacion_estado);
        $this->assertSame($motivo, $docX->vinculacion_motivo);
        $this->assertSame($ac01->id, $this->cobroDeDte($y)->ppq_albaran_id);
    }

    public function test_el_ccf_viejo_no_se_vuelve_a_vincular_ni_a_mano(): void
    {
        [$x, $docX, , , $y] = $this->refacturadoCompleto();
        $otro = PpqAlbaran::create(['numero_albaran' => 'AC01/0917/00/9140', 'tipo_codigo' => 'AC01', 'fecha_albaran' => $x->fecha_emision,
            'monto_albaran' => $x->total_pagar, 'sala_codigo' => '0917', 'numero_orden_compra' => $x->numero_orden_compra]);
        $vinculador = app(VinculadorAlbaranes::class);

        $veredicto = $vinculador->auditar($docX->fresh());
        $this->assertSame(EstadoVinculacionAlbaran::SinAlbaran, $veredicto['estado']);
        $this->assertSame('Se refacturó en el CCF '.$y->correlativoCorto().': su albarán pasó a ese CCF.', $veredicto['motivo']);

        try {
            $vinculador->vincularAMano($docX->fresh(), $otro, $this->usuario(), 'Prueba');
            $this->fail('El CCF refacturado ya no lleva albarán.');
        } catch (ValidationException $e) {
            $this->assertSame('El CCF se refacturó en el CCF '.$y->correlativoCorto().': vinculá el albarán al CCF '.$y->correlativoCorto().'.',
                $e->errors()['ppq_albaran_id'][0]);
        }
        $this->assertNull($docX->fresh()->ppq_albaran_id);
    }

    /** Sin albarán al refacturar: cuando llega el AC01, el CCF nuevo lo toma solo por su OC. */
    public function test_el_ccf_viejo_no_le_compite_al_nuevo_por_la_orden_de_compra(): void
    {
        $this->conCobros();
        $x = $this->ccfDelMesPasado();
        $docX = $this->cobroDe($x);
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);
        $this->aceptarAlEmitir($y);
        $this->aceptarAlEmitir($z);
        $ac01 = PpqAlbaran::create(['numero_albaran' => 'AC01/0917/00/9131', 'tipo_codigo' => 'AC01', 'fecha_albaran' => $x->fecha_emision,
            'monto_albaran' => $x->total_pagar, 'sala_codigo' => '0917', 'numero_orden_compra' => $x->numero_orden_compra]);
        config(['cobros.vinculacion.automatica' => true]);

        $this->artisan('cobros:sincronizar', ['--cliente' => $this->cliente->id, '--vincular' => true, '--aplicar' => true])
            ->assertExitCode(0);

        $docY = $this->cobroDeDte($y);
        $this->assertSame(EstadoVinculacionAlbaran::Vinculado, $docY->vinculacion_estado, (string) $docY->vinculacion_motivo);
        $this->assertSame($ac01->id, $docY->ppq_albaran_id);
        $this->assertNull($docX->fresh()->ppq_albaran_id);
    }

    public function test_la_nota_que_anula_no_entra_sola_a_ningun_ppq(): void
    {
        [$x, , , $loteViejo] = $this->presentadoConAlbaran();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);
        // Alguien mete a X en un PPQ que todavía se arma, después de refacturarlo.
        $abierto = $this->loteCon($x);
        $this->aceptarAlEmitir($y);
        $this->aceptarAlEmitir($z);

        $lotes = app(NcPosterioresLotePpq::class);
        // Ni al aceptarse, ni como «NC nueva» del PPQ abierto, ni suelta para el próximo.
        $this->assertSame(0, PpqItem::where('dte_id', $z->id)->count());
        $this->assertSame([], $lotes->notas($abierto)->pluck('id')->all());
        $this->assertSame(0, $lotes->agregar($abierto));
        $this->assertNotContains($z->id, $lotes->sueltasDelCliente($this->cliente)->pluck('id')->all());
        $this->assertSame(1, $loteViejo->items()->count());

        // Armar el PPQ desde Cobros lleva al CCF nuevo, sin la nota.
        $nuevo = app(CrearPpqDesdeSeguimiento::class)->crear($this->cliente, [$this->cobroDeDte($y)->id]);
        $this->assertSame([$y->id], $nuevo->items()->pluck('dte_id')->all());

        // Si el cliente la pide, se agrega a mano como cualquier otra. (El emisor de prueba
        // emite en el ambiente de pruebas, que PPQ no acepta: la nota pasa a producción.)
        $this->assertNull($lotes->motivo($z->fresh()));
        Dte::withoutEvents(fn () => $z->forceFill(['ambiente' => '01'])->save());
        $this->actingAs($this->usuario())->post(route('ppq.lotes.items.store', $abierto), ['dte_id' => $z->id, 'sin_albaran' => 1])
            ->assertSessionMissing('error');
        $this->assertSame(1, $abierto->items()->where('dte_id', $z->id)->count());
    }

    public function test_el_ccf_nuevo_no_sale_como_posible_duplicado_y_se_puede_seleccionar(): void
    {
        [, , , , $y] = $this->refacturadoCompleto();
        $docY = $this->cobroDeDte($y);
        $elegibilidad = app(ElegibilidadPpqSeguimiento::class);

        $this->assertNull($elegibilidad->avisos(collect([$docY->id]))[$docY->id]['duplicado']);
        $this->assertTrue($elegibilidad->listos(CobroDocumento::whereKey($docY->id))->has($docY->id));
    }

    public function test_en_rutas_el_albaran_no_queda_como_vinculo_contradictorio(): void
    {
        [, , $ac01, , $y] = $this->refacturadoCompleto();

        $resolucion = app(AlbaranLocalizador::class)->paraUno($y->id, $y->numero_orden_compra);

        $this->assertNotSame(ResolucionAlbaran::VINCULO_CONTRADICTORIO, $resolucion->estado);
        $this->assertTrue($resolucion->estaVinculado());
        $this->assertSame($ac01->id, $resolucion->albaran?->id);
    }

    public function test_el_ppq_nuevo_con_el_ccf_nuevo_sale_en_el_quedan_con_su_ac01(): void
    {
        [, , , , $y] = $this->refacturadoCompleto();
        $lote = app(CrearPpqDesdeSeguimiento::class)->crear($this->cliente, [$this->cobroDeDte($y)->id]);

        $ruta = app(QuedanCallejaExporter::class)->generar($lote->fresh());
        $hoja = IOFactory::load($ruta)->getActiveSheet();
        @unlink($ruta);

        $this->assertSame(['0917', '9131', 'AC01'], [$hoja->getCell('A2')->getValue(), $hoja->getCell('B2')->getValue(), $hoja->getCell('E2')->getValue()]);
        $this->assertNull($hoja->getCell('A3')->getValue());
    }

    // ─────────── La pantalla: la sección «Refacturar» y los avisos de la ficha ───────────

    public function test_la_seccion_refacturar_sale_solo_con_los_dos_permisos(): void
    {
        $x = $this->ccfDelMesPasado();
        $accion = 'action="'.route('facturacion.refacturar', $x).'"';

        $this->actingAs($this->usuario())->get(route('facturacion.show', $x))->assertOk()
            ->assertSee($accion, false)
            ->assertSee('Anula este CCF con una nota de crédito del mismo monto y lo vuelve a hacer con fecha de hoy');
        // Sin ppq.gestionar ve la tarjeta de reversión, pero no «Refacturar».
        $this->actingAs($this->usuarioCon(['dte.ver', 'dte.gestionar']))->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('Revertir con nota de crédito')
            ->assertDontSee($accion, false);
    }

    public function test_hacer_el_ccf_nuevo_ahora_viene_elegido_y_los_candidatos_salen_con_numero_fecha_y_monto(): void
    {
        $x = $this->ccfDelMesPasado();
        $aceptado = $this->ccfNuevoAceptado($x);
        $borrador = $this->borradores->duplicarCcf($x, $this->usuario());

        $html = $this->actingAs($this->usuario())->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('Hacer el CCF nuevo ahora')
            ->assertSee('CCF '.$aceptado->correlativoCorto().' · '.now()->format('d/m/Y').' · $181.33')
            ->assertSee('CCF borrador #'.$borrador->id.' · '.now()->format('d/m/Y').' · $181.33')
            // Sello de hoy: todavía se puede invalidar con reemplazo, y se avisa.
            ->assertSee('Este CCF todavía se puede invalidar con reemplazo: es lo correcto')
            ->assertSee('No se emite nada en este paso')
            ->getContent();

        $this->assertMatchesRegularExpression('/name="ccf_nuevo" value="duplicar"\s+checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="ccf_nuevo" value="'.$aceptado->id.'"\s+checked/', $html);
        $this->assertStringNotContainsString('name="nc_existente"', $html);

        // Con el plazo vencido ya no hay nada que avisar.
        Dte::withoutEvents(fn () => $x->forceFill(['fecha_procesamiento_mh' => now()->subMonths(2)])->save());
        $this->actingAs($this->usuario())->get(route('facturacion.show', $x))->assertOk()
            ->assertDontSee('todavía se puede invalidar con reemplazo');
    }

    public function test_si_ya_hay_una_nota_que_lo_deja_en_cero_se_ofrece_usarla(): void
    {
        $x = $this->ccfDelMesPasado();
        $nc = $this->notaDe($x, '161.90');

        $html = $this->actingAs($this->usuario())->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('Usar la nota que ya hiciste ('.app(Refacturacion::class)->nombre($nc).' · ')
            ->getContent();

        $this->assertMatchesRegularExpression('/name="nc_existente" value="'.$nc->id.'"\s+checked/', $html);
        // Con esa nota vigente el CCF ya no se puede invalidar, aunque el plazo siga abierto:
        // no se aconseja invalidar con reemplazo.
        $this->assertStringNotContainsString('todavía se puede invalidar con reemplazo', $html);
    }

    public function test_los_errores_salen_debajo_de_su_campo_y_lo_elegido_se_conserva(): void
    {
        $x = $this->ccfDelMesPasado();
        $y = $this->ccfNuevoAceptado($x);

        $html = $this->followingRedirects()->actingAs($this->usuario())->from(route('facturacion.show', $x))
            ->post(route('facturacion.refacturar', $x), ['ccf_nuevo' => (string) $y->id, 'motivo_refacturacion' => 'mal'])
            ->assertOk()
            ->assertSeeInOrder(['id="refacturar-motivo"', 'El motivo tiene que decir algo'], false)
            ->assertSee('value="mal"', false)
            ->getContent();
        $this->assertMatchesRegularExpression('/name="ccf_nuevo" value="'.$y->id.'"\s+checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="ccf_nuevo" value="duplicar"\s+checked/', $html);
        // El error no se repite debajo del motivo de las otras tarjetas de la ficha.
        $this->assertSame(1, substr_count($html, 'El motivo tiene que decir algo'));

        $this->followingRedirects()->actingAs($this->usuario())->from(route('facturacion.show', $x))
            ->post(route('facturacion.refacturar', $x), ['ccf_nuevo' => '999999', 'motivo_refacturacion' => 'El cliente no pudo registrarlo.'])
            ->assertOk()
            ->assertSeeInOrder(['Hacer el CCF nuevo ahora', 'Elegí uno de los CCF de la lista', 'id="refacturar-motivo"'], false);
    }

    public function test_el_aviso_sale_en_el_viejo_el_nuevo_y_la_nota_con_sus_enlaces(): void
    {
        $x = $this->ccfDelMesPasado();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);
        $nombre = fn (Dte $d) => app(Refacturacion::class)->nombre($d);
        $enlace = fn (Dte $d) => '<a href="'.route('facturacion.show', $d).'"';
        // Un borrador se abre donde se genera: su pantalla de edición, no la ficha.
        $enlaceBorrador = fn (Dte $d) => '<a href="'.route('facturacion.edit', $d).'"';

        // En el viejo: con quién se refacturó y que falta emitir los dos; el formulario ya no está.
        $this->actingAs($this->usuario())->get(route('facturacion.show', $x))->assertOk()
            ->assertSeeText('Refacturado en el '.$nombre($y).' con la '.$nombre($z).'.')
            ->assertSee($enlaceBorrador($y), false)->assertSee($enlaceBorrador($z), false)
            ->assertDontSee($enlace($y), false)->assertDontSee($enlace($z), false)
            ->assertSee('Falta emitir')
            ->assertSeeText('está en borrador, abrilo y emitilo.')
            ->assertDontSee('action="'.route('facturacion.refacturar', $x).'"', false)
            ->assertDontSee('Pasar el albarán al CCF nuevo');

        $this->actingAs($this->usuario())->get(route('facturacion.show', $y))->assertOk()
            ->assertSeeText('Refactura al '.$nombre($x).'.')
            ->assertSee($enlace($x), false);

        $this->actingAs($this->usuario())->get(route('facturacion.show', $z))->assertOk()
            ->assertSeeText('Anula al '.$nombre($x).' (refacturado en el '.$nombre($y).').')
            ->assertSee($enlace($x), false)->assertSee($enlaceBorrador($y), false);
    }

    public function test_si_el_albaran_no_pudo_pasar_la_ficha_dice_por_que_y_ofrece_reintentarlo(): void
    {
        [$x] = $this->presentadoConAlbaran();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);
        $this->aceptarAlEmitir($y);
        $this->cobroDeDte($y)->forceFill(['presentacion_estado' => EstadoPresentacionCobro::Presentada->value])->save();
        $this->aceptarAlEmitir($z);

        $html = $this->actingAs($this->usuario())->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('ya está en una solicitud o tiene pagos')
            ->assertSee('action="'.route('facturacion.refacturar.completar', $x).'"', false)
            ->assertSee('Pasar el albarán al CCF nuevo')
            ->assertDontSee('Falta emitir')
            ->getContent();

        // No falló: falta un paso. Caja ámbar de espera, que se anuncia como estado y no como alerta.
        $this->assertMatchesRegularExpression('/<div class="[^"]*bg-amber-50[^"]*" role="status">\s*<p><strong>Refacturado en el/', $html);
    }

    /** Quien no tiene el botón (sin «Gestionar PPQ») no lee que lo toque: lee a quién pedírselo. */
    public function test_sin_el_boton_de_pasar_el_albaran_la_ficha_dice_a_quien_pedirselo(): void
    {
        [$x] = $this->presentadoConAlbaran();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);
        $this->aceptarAlEmitir($y);
        $this->cobroDeDte($y)->delete();
        $this->aceptarAlEmitir($z);

        $this->actingAs($this->usuarioCon(['dte.ver', 'dte.gestionar']))->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('todavía no está en Cobros')
            ->assertDontSee('action="'.route('facturacion.refacturar.completar', $x).'"', false)
            ->assertDontSee('tocá «Pasar el albarán al CCF nuevo»')
            ->assertSee('Ese botón lo tiene quien gestiona los PPQ: pedile que lo pase.');
    }

    public function test_completa_la_ficha_lo_dice_sin_boton(): void
    {
        [$x, , , , $y, $z] = $this->refacturadoCompleto();
        $nombre = fn (Dte $d) => app(Refacturacion::class)->nombre($d);

        $this->actingAs($this->usuario())->get(route('facturacion.show', $x))->assertOk()
            ->assertSeeText('Refacturado en el '.$nombre($y).' con la '.$nombre($z).'.')
            ->assertSee('La refacturación quedó completa')
            ->assertDontSee('action="'.route('facturacion.refacturar.completar', $x).'"', false)
            ->assertDontSee('Falta emitir');
    }

    /**
     * La nota se invalida después de completar y se refactura otra vez con el mismo CCF nuevo:
     * la ficha no dice «completa» con la nota nueva en borrador, y al aceptarse esa nota queda
     * completa otra vez aunque el CCF nuevo ya esté presentado (el albarán ya estaba en él).
     */
    public function test_rehecha_con_el_mismo_ccf_nuevo_y_otra_nota_no_dice_completa_hasta_aceptar_la_nota(): void
    {
        [$x, , $ac01, , $y, $z] = $this->refacturadoCompleto();
        DB::transaction(fn () => $z->refresh()->forceFill([
            'estado' => EstadoDte::Invalidado->value, 'sello_invalidacion' => '2026SELLOINVALIDACION'.Str::upper(Str::random(20)),
        ])->save());

        $this->refacturar($x, ['ccf_nuevo' => (string) $y->id])->assertSessionHasNoErrors();
        $z2 = Dte::where('tipo_dte', TipoDte::NotaCredito->value)->whereKeyNot($z->id)->sole();
        $this->actingAs($this->usuario())->get(route('facturacion.show', $x))->assertOk()
            ->assertDontSee('La refacturación quedó completa')
            ->assertSee('Falta emitir la nota de crédito');

        $this->cobroDeDte($y)->forceFill(['presentacion_estado' => EstadoPresentacionCobro::Presentada->value])->save();
        $this->aceptarAlEmitir($z2);

        $this->assertSame(2, $this->completadas($x));
        $this->assertSame($ac01->id, $this->cobroDeDte($y)->ppq_albaran_id);
        $this->actingAs($this->usuario())->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('La refacturación quedó completa');
    }

    /** Una copia ya anulada con su propia nota no vale por la venta: no se ofrece ni se acepta. */
    public function test_un_ccf_anulado_con_una_nota_no_puede_ser_el_ccf_nuevo(): void
    {
        $x = $this->ccfDelMesPasado();
        $copia = $this->ccfNuevoAceptado($x);
        $this->notaDe($copia, '161.90');

        $this->assertSame([], app(Refacturacion::class)->candidatos($x)->pluck('id')->all());
        $this->refacturar($x, ['ccf_nuevo' => (string) $copia->id])->assertSessionHasErrors('ccf_nuevo');

        $this->assertNull(app(Refacturacion::class)->deDocumento($x->fresh()));
    }

    /** Si al CCF nuevo le hacen una nota después de elegirlo, el albarán no pasa: ya no vale por toda la venta. */
    public function test_con_una_nota_en_el_ccf_nuevo_el_albaran_no_pasa(): void
    {
        [$x, $docX, $ac01] = $this->presentadoConAlbaran();
        $y = $this->ccfNuevoAceptado($x);
        $this->cobroDe($y);
        $this->refacturar($x, ['ccf_nuevo' => (string) $y->id])->assertSessionHasNoErrors();
        [, $z] = $this->parDe($x);
        $this->notaDe($y, '10.00');

        $this->aceptarAlEmitir($z);

        $this->assertNadaSeMovio($x, $docX, $ac01, 'tiene notas de crédito');
    }

    /**
     * Completa, y después se invalidan el CCF nuevo y la nota: el CCF viejo vuelve a valer
     * solo, así que vuelve a llevar su albarán (la sincronización se lo da) y nada lo trata
     * como refacturado.
     */
    public function test_con_el_ccf_nuevo_y_la_nota_invalidados_el_viejo_vuelve_a_llevar_su_albaran(): void
    {
        [$x, $docX, $ac01, , $y, $z] = $this->refacturadoCompleto();
        foreach ([$y, $z] as $doc) {
            DB::transaction(fn () => $doc->refresh()->forceFill([
                'estado' => EstadoDte::Invalidado->value, 'sello_invalidacion' => '2026SELLOINVALIDACION'.Str::upper(Str::random(20)),
            ])->save());
        }
        config(['cobros.vinculacion.automatica' => true]);

        $this->artisan('cobros:sincronizar', ['--cliente' => $this->cliente->id, '--vincular' => true, '--aplicar' => true])
            ->assertExitCode(0);

        $this->assertNull(app(Refacturacion::class)->refacturadoEn($x->id));
        $this->assertStringNotContainsString('Se refacturó', (string) app(VinculadorAlbaranes::class)->auditar($docX->fresh())['motivo']);
        $this->assertSame($ac01->id, $docX->fresh()->ppq_albaran_id);
    }

    /** Un cliente sin Cobros: no hay albarán que pasar, y ni la ficha ni los mensajes dicen que pasó. */
    public function test_sin_cobros_no_dice_que_el_albaran_paso(): void
    {
        $x = $this->ccfDelMesPasado();
        $y = $this->ccfNuevoAceptado($x);
        $nc = $this->notaDe($x, '161.90');
        $this->actingAs($this->usuario())->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('Usar la nota que ya hiciste')
            ->assertDontSee('albarán de entrega pasa solo');

        $this->refacturar($x, ['ccf_nuevo' => (string) $y->id, 'nc_existente' => (string) $nc->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn (string $status) => ! str_contains($status, 'El albarán pasó')
                && str_contains($status, 'Este CCF no tenía albarán en Cobros: no había nada que pasar.'));

        $this->actingAs($this->usuario())->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('La refacturación quedó completa')
            ->assertSee('no tenía albarán en Cobros')
            ->assertDontSee('el que va en el PPQ es el CCF nuevo');
        $this->actingAs($this->usuario())->post(route('facturacion.refacturar.completar', $x))
            ->assertSessionHas('status', 'Listo. La refacturación quedó completa: este CCF no tenía albarán en Cobros, así que no había nada que pasar.');
    }

    private function usuarioCon(array $permisos): User
    {
        return User::factory()->create()->givePermissionTo($permisos);
    }

    /** El cliente lleva Cobros: perfil activo y alta al aceptarse, como en producción. */
    private function conCobros(): void
    {
        config()->set('cobros.alta.automatica', true);
        ClientePerfilDocumento::create([
            'cliente_id' => $this->cliente->id, 'activo' => true, 'codigo_proveedor' => '000123',
            'formato_export' => 'carga_masiva_nc_v1', 'exige_albaran_en_nc' => false, 'tolerancia_albaran' => 0,
        ]);
        app(PerfilDocumentoResolver::class)->olvidar();
    }

    /**
     * El CCF del mes pasado como lo deja el día a día: en Cobros con su AC01 y presentado en
     * un PPQ que ya no admite cambios.
     *
     * @return array{0: Dte, 1: CobroDocumento, 2: PpqAlbaran, 3: PpqLote}
     */
    private function presentadoConAlbaran(bool $albaranEnCobros = true, ?array $lineas = null): array
    {
        $this->conCobros();
        $x = $lineas === null ? $this->ccfDelMesPasado() : $this->ccfDelMesPasado($lineas);
        $ac01 = PpqAlbaran::create([
            'numero_albaran' => 'AC01/0917/00/9131', 'tipo_codigo' => 'AC01', 'fecha_albaran' => $x->fecha_emision,
            'monto_albaran' => $x->total_pagar, 'sala_codigo' => '0917', 'numero_orden_compra' => $x->numero_orden_compra,
        ]);
        $docX = $this->cobroDe($x);
        $docX->forceFill([
            'ppq_albaran_id' => $albaranEnCobros ? $ac01->id : null,
            'vinculacion_estado' => ($albaranEnCobros ? EstadoVinculacionAlbaran::Vinculado : EstadoVinculacionAlbaran::SinAlbaran)->value,
            'presentacion_estado' => EstadoPresentacionCobro::Presentada->value,
        ])->save();
        $lote = PpqLote::create(['referencia' => 'PPQ del mes pasado', 'fecha' => $x->fecha_emision, 'estado' => 'enviado', 'cliente_id' => $x->cliente_id]);
        $lote->forceFill(['created_at' => $x->fecha_emision])->save();
        $lote->items()->create([
            'dte_id' => $x->id, 'origen' => 'local', 'tipo_dte' => '03', 'numero_control' => $x->numero_control,
            'fecha_documento' => $x->fecha_emision, 'monto_dte' => $x->total_pagar, 'numero_orden_compra' => $x->numero_orden_compra,
            'ppq_albaran_id' => $ac01->id, 'monto_albaran' => $ac01->monto_albaran, 'sin_albaran' => false,
        ]);

        return [$x, $docX->refresh(), $ac01, $lote];
    }

    /**
     * Refacturado de punta a punta: X presentado con su AC01, Y y Z emitidos y aceptados, y el
     * albarán ya en Y.
     *
     * @return array{0: Dte, 1: CobroDocumento, 2: PpqAlbaran, 3: PpqLote, 4: Dte, 5: Dte}
     */
    private function refacturadoCompleto(): array
    {
        [$x, $docX, $ac01, $lote] = $this->presentadoConAlbaran();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);
        $this->aceptarAlEmitir($y);
        $this->aceptarAlEmitir($z);
        $this->assertSame($ac01->id, $this->cobroDeDte($y)->ppq_albaran_id);

        return [$x, $docX, $ac01, $lote, $y, $z];
    }

    /** Se emite y Hacienda lo acepta de verdad, con todo lo que cuelga de la aceptación. */
    private function aceptarAlEmitir(Dte $dte): Dte
    {
        app(DteGeneracionService::class)->generar($dte->refresh());
        $dte->refresh();
        DB::transaction(fn () => $dte->forceFill([
            'estado' => EstadoDte::Aceptado->value, 'sello_recepcion' => '2026SELLOREAL'.Str::upper(Str::random(27)),
            'respuesta_mh' => ['estado' => 'PROCESADO'], 'fecha_procesamiento_mh' => now(),
        ])->save());

        return $dte->refresh();
    }

    private function completadas(Dte $x): int
    {
        return Activity::where('log_name', CopiaDeAceptadoTardio::BITACORA)->where('description', Refacturacion::COMPLETADA)
            ->where('subject_type', $x->getMorphClass())->where('subject_id', $x->id)->count();
    }

    private function cobroDeDte(Dte $dte): CobroDocumento
    {
        return CobroDocumento::where('dte_id', $dte->id)->where('tipo_dte', '03')->sole();
    }

    /** El CCF viejo conserva su albarán, no queda completa y el botón de reintentar dice por qué. */
    private function assertNadaSeMovio(Dte $x, CobroDocumento $docX, ?PpqAlbaran $ac01, string $motivo): void
    {
        $this->assertSame($ac01?->id, $docX->fresh()->ppq_albaran_id);
        $this->assertSame(0, $docX->eventos()->count());
        $this->assertSame(0, $this->completadas($x));
        $this->assertStringContainsString($motivo, (string) app(Refacturacion::class)->completar($x->fresh(), $this->usuario()));
        $this->assertSame(0, Activity::where('log_name', 'cobros_vinculacion')->count());
    }

    /** Un envío de la fábrica facturado en ese CCF, como lo deja «Facturar» el pedido. */
    private function envioFacturadoEn(Dte $dte): PedidoSalaEnvio
    {
        $pedido = PedidoSala::create([
            'cliente_sucursal_id' => $this->sala->id, 'registrado_por' => $this->usuario()->id,
            'fecha' => $dte->fecha_emision, 'estado' => EstadoPedidoSala::Enviado,
        ]);

        return $pedido->envios()->create([
            'numero' => 1, 'clave' => (string) Str::uuid(), 'fecha' => $dte->fecha_emision, 'registrado_por' => $pedido->registrado_por, 'dte_id' => $dte->id,
        ]);
    }

    /** X quedó sin albarán y con el motivo; Y, con el AC01 a mano de quien refacturó; todo con rastro. */
    private function assertAlbaranPasado(Dte $x, Dte $y, Dte $z, PpqAlbaran $ac01, User $quien): void
    {
        $docX = $this->cobroDeDte($x);
        $this->assertNull($docX->ppq_albaran_id);
        $this->assertSame(EstadoVinculacionAlbaran::SinAlbaran, $docX->vinculacion_estado);
        $this->assertSame('Albarán pasado al CCF '.$y->correlativoCorto().': se refacturó con la NC '.$z->correlativoCorto().'.', $docX->vinculacion_motivo);
        $eventoX = $docX->eventos()->where('tipo', TipoEventoCobro::Vinculacion->value)->sole();
        $this->assertSame($quien->id, $eventoX->user_id);
        $this->assertSame($ac01->id, $eventoX->datos['albaran_anterior_id']);
        $this->assertSame(1, Activity::where('log_name', 'cobros_vinculacion')->whereMorphedTo('subject', $docX)->count());

        $docY = $this->cobroDeDte($y);
        $this->assertSame($ac01->id, $docY->ppq_albaran_id);
        $this->assertSame(EstadoVinculacionAlbaran::Vinculado, $docY->vinculacion_estado);
        $this->assertSame($quien->id, $docY->vinculado_por);
        $this->assertStringContainsString('Refactura del CCF '.$x->correlativoCorto().' (NC '.$z->correlativoCorto().')', $docY->vinculacion_motivo);
        $this->assertSame(1, $docY->eventos()->where('tipo', TipoEventoCobro::Vinculacion->value)->count());
        $this->assertSame(1, Activity::where('log_name', 'cobros_vinculacion')->whereMorphedTo('subject', $docY)->count());

        $this->assertSame($ac01->id, $this->anotacion($x, Refacturacion::COMPLETADA)->properties['albaran_id']);
        $this->assertNull(app(Refacturacion::class)->completar($x->fresh()));
    }

    /** El CCF nuevo de X, ya emitido y aceptado. */
    private function ccfNuevoAceptado(Dte $x): Dte
    {
        $y = $this->borradores->duplicarCcf($x, $this->usuario());
        app(DteGeneracionService::class)->generar($y);

        return $this->aceptar($y->refresh());
    }

    /** Una nota «otro» de X por un concepto gravado; aceptada de verdad, o en borrador. */
    private function notaDe(Dte $x, string $monto, bool $aceptada = true): Dte
    {
        $nc = $this->borradores->crearNotaCredito($x, ['tipo' => TipoNotaCredito::Otro->value, 'motivo' => 'Nota de prueba']);
        $this->borradores->agregarConceptoNotaCredito($nc, ['descripcion' => 'Ajuste de prueba', 'monto' => $monto]);
        if (! $aceptada) {
            return $nc->refresh();
        }
        app(DteGeneracionService::class)->generar($nc->refresh());

        return $this->aceptar($nc->refresh());
    }

    /** El documento de Cobros del CCF o de la nota, sin pagos, como lo deja el alta. */
    private function cobroDe(Dte $dte): CobroDocumento
    {
        return CobroDocumento::create([
            'cliente_id' => $dte->cliente_id, 'origen' => OrigenCobroDocumento::Dte->value, 'dte_id' => $dte->id,
            'tipo_dte' => $dte->tipo_dte->value, 'numero_control' => $dte->numero_control, 'fecha_emision' => $dte->fecha_emision, 'monto' => $dte->total_pagar,
        ]);
    }

    /**
     * Una nota parcial de X, aceptada, en Cobros, y que el cliente ya descontó: el TXT de pagos
     * la trajo en su línea y Cobros la dejó pagada, como en producción.
     */
    private function parcialDescontada(Dte $x, string $monto): Dte
    {
        $nc = $this->notaDe($x, $monto);
        $doc = $this->cobroDe($nc);
        CobroEvento::create(['cobro_documento_id' => $doc->id, 'tipo' => TipoEventoCobro::Pago->value, 'origen' => 'txt',
            'monto' => $doc->monto, 'fecha' => today(), 'evidencia_nombre' => 'pagos-de-prueba.txt']);
        $doc->recalcularPago();
        $this->assertSame(EstadoPagoCobro::Pagado, $doc->refresh()->pago_estado);

        return $nc;
    }

    /** Los pagos de la parcial pasan a este estado y Cobros la recalcula, como al aplicar o descartar un pago del TXT. */
    private function pagoDeLaParcial(CobroDocumento $doc, EstadoEventoCobro $estado): void
    {
        CobroEvento::where('cobro_documento_id', $doc->id)->where('tipo', TipoEventoCobro::Pago->value)->update(['estado' => $estado->value]);
        $doc->fresh()->recalcularPago();
        $this->assertSame($estado === EstadoEventoCobro::Aplicado ? EstadoPagoCobro::Pagado : EstadoPagoCobro::Pendiente, $doc->fresh()->pago_estado);
    }

    /** Un PPQ que todavía se arma, con este documento adentro. */
    private function loteCon(Dte $dte): PpqLote
    {
        $lote = PpqLote::create(['referencia' => 'PPQ de prueba', 'fecha' => today(), 'estado' => 'borrador', 'cliente_id' => $dte->cliente_id]);
        $lote->items()->create([
            'dte_id' => $dte->id, 'origen' => 'local', 'tipo_dte' => $dte->tipo_dte->value, 'numero_control' => $dte->numero_control,
            'fecha_documento' => $dte->fecha_emision, 'monto_dte' => $dte->total_pagar, 'sin_albaran' => true,
        ]);

        return $lote;
    }

    private function perfilParaOtro(OrigenDescuentoNc $origen, ?string $tasa = null): void
    {
        $perfil = ClientePerfilDocumento::create([
            'cliente_id' => $this->cliente->id, 'activo' => true, 'codigo_proveedor' => '000123',
            'formato_export' => 'carga_masiva_nc_v1', 'exige_albaran_en_nc' => false, 'tolerancia_albaran' => 0,
        ]);
        ClientePerfilTipoNc::create([
            'cliente_perfil_documento_id' => $perfil->id, 'tipo_nota_credito' => TipoNotaCredito::Otro->value,
            'codigo_externo' => 'AC09', 'etiqueta_externa' => 'Otro', 'descuento_origen' => $origen->value, 'descuento_tasa' => $tasa,
        ]);
        app(PerfilDocumentoResolver::class)->olvidar();
    }
}

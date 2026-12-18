<?php

namespace Tests\Feature\Dte;

use App\Enums\Cobros\EstadoEventoCobro;
use App\Enums\Cobros\EstadoPagoCobro;
use App\Enums\Cobros\OrigenCobroDocumento;
use App\Enums\Cobros\TipoEventoCobro;
use App\Enums\EstadoDte;
use App\Enums\OrigenDescuentoNc;
use App\Enums\TipoDte;
use App\Enums\TipoImpuesto;
use App\Enums\TipoNotaCredito;
use App\Exceptions\Dte\GeneracionException;
use App\Models\Cliente;
use App\Models\ClientePerfilDocumento;
use App\Models\ClientePerfilTipoNc;
use App\Models\ClienteSucursal;
use App\Models\Cobros\CobroDocumento;
use App\Models\Cobros\CobroEvento;
use App\Models\Dte;
use App\Models\PpqLote;
use App\Models\Producto;
use App\Models\User;
use App\Services\Dte\CopiaDeAceptadoTardio;
use App\Services\Dte\DteGeneracionService;
use App\Services\Dte\PerfilDocumentoResolver;
use App\Services\Dte\Refacturacion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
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
            'numero_orden_compra' => 'OC-REF-1',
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
                'motivo' => 'El cliente no pudo registrar el CCF del mes pasado.',
            ]);
    }

    /** @return array{0: Dte, 1: Dte} el CCF nuevo y la nota que dejó la refacturación de X */
    private function parDe(Dte $ccf): array
    {
        $y = Dte::where('tipo_dte', TipoDte::CreditoFiscal->value)->whereKeyNot($ccf->id)->sole();
        $z = Dte::where('tipo_dte', TipoDte::NotaCredito->value)->sole();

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

        $this->assertStringContainsString('no lo dejan en $0.00', session('errors')->first('refacturar'));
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

    public function test_sin_motivo_o_con_uno_muy_corto_no_se_hace(): void
    {
        $x = $this->ccfDelMesPasado();

        $this->refacturar($x, ['motivo' => ''])->assertSessionHasErrors('motivo');
        $this->refacturar($x, ['motivo' => 'mal'])->assertSessionHasErrors('motivo');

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

    private function usuarioCon(array $permisos): User
    {
        return User::factory()->create()->givePermissionTo($permisos);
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

    private function cobroDe(Dte $ccf): CobroDocumento
    {
        return CobroDocumento::create([
            'cliente_id' => $ccf->cliente_id, 'origen' => OrigenCobroDocumento::Dte->value, 'dte_id' => $ccf->id,
            'tipo_dte' => '03', 'numero_control' => $ccf->numero_control, 'fecha_emision' => $ccf->fecha_emision, 'monto' => $ccf->total_pagar,
        ]);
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

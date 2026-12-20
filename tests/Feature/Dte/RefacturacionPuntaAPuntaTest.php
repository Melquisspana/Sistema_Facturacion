<?php

namespace Tests\Feature\Dte;

use App\Enums\Cobros\EstadoEventoCobro;
use App\Enums\Cobros\EstadoPagoCobro;
use App\Enums\Cobros\EstadoPresentacionCobro;
use App\Enums\Cobros\EstadoVinculacionAlbaran;
use App\Enums\Cobros\OrigenCobroDocumento;
use App\Enums\Cobros\TipoEventoCobro;
use App\Enums\EstadoDte;
use App\Enums\OrigenDescuentoNc;
use App\Enums\TipoDte;
use App\Enums\TipoImpuesto;
use App\Enums\TipoNotaCredito;
use App\Models\Cliente;
use App\Models\ClientePerfilDocumento;
use App\Models\ClientePerfilTipoNc;
use App\Models\ClienteSucursal;
use App\Models\Cobros\CobroDocumento;
use App\Models\Cobros\CobroEvento;
use App\Models\Dte;
use App\Models\PpqAlbaran;
use App\Models\PpqItem;
use App\Models\PpqLote;
use App\Models\Producto;
use App\Models\User;
use App\Services\Cobros\ElegibilidadPpqSeguimiento;
use App\Services\Cobros\EstadoCobroDesdeInicio;
use App\Services\Dte\DteBorradorService;
use App\Services\Dte\PerfilDocumentoResolver;
use App\Services\Dte\Refacturacion;
use App\Services\Dte\SaldoMontoCcf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\DocumentosParaEmitir;
use Tests\TestCase;

/**
 * «REFACTURAR», DE PUNTA A PUNTA, COMO LO USA LA PERSONA.
 *
 * Todo por las pantallas: el CCF del mes pasado se emite, entra solo a Cobros, toma su AC01
 * con la sincronización y viaja en un PPQ ya presentado. Hoy se toca «Refacturar», se emiten
 * desde su ficha el CCF nuevo y la nota (Hacienda simulada, con sello real), el albarán pasa
 * solo al CCF nuevo y el PPQ nuevo se arma desde Cobros y baja su quedan. Después, los
 * intentos de romperlo que el sistema frena. Nada sale a la red. Datos ficticios.
 */
class RefacturacionPuntaAPuntaTest extends TestCase
{
    use DocumentosParaEmitir;
    use RefreshDatabase;

    private Carbon $hoy;

    private Cliente $cliente;

    private ClienteSucursal $sala;

    private User $gestor;

    protected function setUp(): void
    {
        parent::setUp();
        // El DTE toma la fecha de El Salvador (UTC-6): a mediodía UTC es el mismo día.
        $this->hoy = now()->setTime(12, 0);
        $this->travelTo($this->hoy);
        $this->prepararEmisor();
        $this->habilitar();
        config()->set('cobros.alta.automatica', true);
        config()->set('cobros.vinculacion.automatica', true);

        // 5 % al CCF, retención del 1 % y un perfil que le pasa ese mismo 5 % a la nota «otro».
        $this->cliente = Cliente::factory()->contribuyente()->create([
            'nombre' => 'Cliente de prueba', 'descuento_global_default' => 5, 'es_agente_retencion' => true,
        ]);
        $this->sala = ClienteSucursal::factory()->create(['cliente_id' => $this->cliente->id, 'nombre' => 'Sala de prueba Norte']);
        $perfil = ClientePerfilDocumento::create([
            'cliente_id' => $this->cliente->id, 'activo' => true, 'codigo_proveedor' => '000123',
            'formato_export' => 'carga_masiva_nc_v1', 'exige_albaran_en_nc' => false, 'tolerancia_albaran' => 0,
        ]);
        ClientePerfilTipoNc::create([
            'cliente_perfil_documento_id' => $perfil->id, 'tipo_nota_credito' => TipoNotaCredito::Otro->value,
            'codigo_externo' => 'AC09', 'etiqueta_externa' => 'Otro', 'descuento_origen' => OrigenDescuentoNc::Ccf->value,
        ]);
        app(PerfilDocumentoResolver::class)->olvidar();

        $this->gestor = $this->usuario();
    }

    // ─────────── El recorrido completo ───────────

    public function test_refacturar_de_punta_a_punta_deja_el_ccf_nuevo_con_el_ac01_en_el_quedan(): void
    {
        [$x, $docX, $ac01, $loteViejo] = $this->ccfPresentadoDelMesPasado();
        $this->assertSame('181.33', (string) $x->total_pagar);

        // La ficha del CCF viejo ofrece «Refacturar», con «Hacer el CCF nuevo ahora» marcado.
        $this->actingAs($this->gestor)->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('action="'.route('facturacion.refacturar', $x).'"', false)
            ->assertSee('Hacer el CCF nuevo ahora');

        $this->refacturar($x)
            ->assertRedirect(route('facturacion.show', $x))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Listo. Quedaron dos borradores: el CCF nuevo y la nota de crédito por $181.33 que deja el CCF '
                .$x->correlativoCorto().' en $0.00. Emitilos desde su ficha.');

        [$y, $z] = $this->parDe($x);
        $this->assertSame(EstadoDte::Borrador, $y->estado);
        $this->assertSame(EstadoDte::Borrador, $z->estado);
        $this->assertSame($this->hoy->toDateString(), $y->fecha_emision->toDateString());
        $this->assertSame([], app(Refacturacion::class)->diferencias($z, $x));
        $this->assertSame('5.00', (string) $z->descuento_porcentaje_aplicado);
        $this->assertSame('181.33', (string) $z->total_pagar);
        $this->actingAs($this->gestor)->get(route('facturacion.show', $x))->assertOk()
            ->assertSeeText('Refacturado en el '.$this->nombre($y).' con la '.$this->nombre($z).'.')
            ->assertSee('Falta emitir');

        // Se emiten desde su ficha; Hacienda acepta los dos.
        $this->emitir($y);
        $this->assertSame($ac01->id, $docX->fresh()->ppq_albaran_id, 'Con la nota en borrador no se mueve nada.');
        $this->emitir($z);

        $docX->refresh();
        $docY = $this->cobroDe($y);
        $this->assertNull($docX->ppq_albaran_id);
        $this->assertSame(EstadoVinculacionAlbaran::SinAlbaran, $docX->vinculacion_estado);
        $this->assertSame('Albarán pasado al CCF '.$y->correlativoCorto().': se refacturó con la NC '.$z->correlativoCorto().'.', $docX->vinculacion_motivo);
        $this->assertSame($ac01->id, $docY->ppq_albaran_id);
        $this->assertSame(EstadoVinculacionAlbaran::Vinculado, $docY->vinculacion_estado);
        $this->assertSame($this->gestor->id, $docY->vinculado_por);
        $this->assertSame('0.00', app(SaldoMontoCcf::class)->saldo($x->fresh()));
        $this->assertSame(0, PpqItem::where('dte_id', $z->id)->count(), 'La nota que anula no entra sola a ningún PPQ.');
        $this->assertSame(1, $loteViejo->items()->count());
        $this->actingAs($this->gestor)->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('La refacturación quedó completa');

        // Desde Cobros se arma el PPQ con el CCF nuevo: sin la nota y sin avisos.
        $this->actingAs($this->gestor)->post(route('cobros.ppq.crear', $this->cliente), ['documentos' => [$docY->id]])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn ($status) => ! str_contains($status, 'posibles duplicados'));
        $lote = PpqLote::whereKeyNot($loteViejo->id)->sole();
        $this->assertSame([$y->id], $lote->items()->pluck('dte_id')->all());

        // Y su quedan sale con la fila AC01 del CCF nuevo, sola.
        $hoja = $this->quedan($lote);
        $this->assertSame(['0917', '9131', 'AC01'], [$hoja->getCell('A2')->getValue(), $hoja->getCell('B2')->getValue(), $hoja->getCell('E2')->getValue()]);
        $this->assertNull($hoja->getCell('A3')->getValue());
    }

    /** El CCF nuevo ya lo había hecho con «Duplicar» y emitido: se elige y solo queda la nota. */
    public function test_con_el_ccf_nuevo_ya_emitido_se_elige_y_solo_queda_la_nota(): void
    {
        [$x, $docX, $ac01] = $this->ccfPresentadoDelMesPasado();
        $this->actingAs($this->gestor)->post(route('facturacion.duplicar', $x))->assertSessionMissing('error');
        $y = Dte::where('tipo_dte', TipoDte::CreditoFiscal->value)->whereKeyNot($x->id)->sole();
        $this->emitir($y);

        $this->actingAs($this->gestor)->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('CCF '.$y->correlativoCorto().' · '.$this->hoy->format('d/m/Y').' · $181.33');
        $this->refacturar($x, ['ccf_nuevo' => (string) $y->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Listo. Quedó el borrador de la nota de crédito por $181.33 que deja el CCF '
                .$x->correlativoCorto().' en $0.00. Emitila desde su ficha.');

        [$elegido, $z] = $this->parDe($x);
        $this->assertTrue($elegido->is($y));
        $this->assertSame(2, Dte::where('tipo_dte', TipoDte::CreditoFiscal->value)->count());
        $this->assertSame('Anulación total del CCF '.$x->numero_control.': se refacturó en el CCF '.$y->numero_control, $z->motivo);

        $this->emitir($z);

        $this->assertSame($ac01->id, $this->cobroDe($y)->ppq_albaran_id);
        $this->assertNull($docX->fresh()->ppq_albaran_id);
        $this->assertSame('0.00', app(SaldoMontoCcf::class)->saldo($x->fresh()));
    }

    /** La nota «otro» por el total ya estaba hecha a mano y aceptada: se elige y solo queda el CCF nuevo. */
    public function test_con_la_nota_ya_hecha_se_elige_y_solo_queda_el_ccf_nuevo(): void
    {
        [$x, $docX, $ac01, $loteViejo] = $this->ccfPresentadoDelMesPasado();
        $nc = $this->notaAMano($x, '170.42');
        $this->assertSame('181.33', (string) $nc->total_pagar);

        $this->actingAs($this->gestor)->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('Usar la nota que ya hiciste ('.$this->nombre($nc).' · ');
        $this->refacturar($x, ['nc_existente' => (string) $nc->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Listo. Quedó el borrador del CCF nuevo; la '.$this->nombre($nc)
                .' ya es la nota que deja el CCF '.$x->correlativoCorto().' en $0.00. Emitilo desde su ficha.');

        [$y, $elegida] = $this->parDe($x);
        $this->assertTrue($elegida->is($nc));
        $this->assertSame(1, Dte::where('tipo_dte', TipoDte::NotaCredito->value)->count());

        $this->emitir($y);

        $docY = $this->cobroDe($y);
        $this->assertSame($ac01->id, $docY->ppq_albaran_id);
        $this->assertNull($docX->fresh()->ppq_albaran_id);
        // La nota ya hecha tampoco entra sola al PPQ nuevo.
        $this->actingAs($this->gestor)->post(route('cobros.ppq.crear', $this->cliente), ['documentos' => [$docY->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame([$y->id], PpqLote::whereKeyNot($loteViejo->id)->sole()->items()->pluck('dte_id')->all());
    }

    /**
     * El CCF del mes pasado ($181.33) tiene una nota parcial «otro» de $10.00 con el 5 % ($10.74)
     * que el cliente ya descontó con el TXT de pagos, y el CCF nuevo ya se hizo con «Duplicar» y
     * se emitió. «Refacturar» deja la nota por lo que falta: neto $152.40, IVA $19.81, total
     * $172.21, retención $1.52 por su propia base, a pagar $170.69. El albarán pasa al CCF
     * nuevo, que sigue por la venta entera, y la parcial no cambia ni vuelve a ningún PPQ.
     */
    public function test_con_una_parcial_ya_descontada_la_nota_va_por_lo_que_falta_y_el_albaran_pasa_al_nuevo(): void
    {
        [$x, $docX, $ac01, $loteViejo] = $this->ccfPresentadoDelMesPasado();
        $parcial = $this->notaAMano($x, '10.00');
        $this->assertSame('10.74', (string) $parcial->total_pagar);
        $docParcial = CobroDocumento::where('dte_id', $parcial->id)->where('tipo_dte', '05')->sole();
        CobroEvento::create(['cobro_documento_id' => $docParcial->id, 'tipo' => TipoEventoCobro::Pago->value, 'origen' => 'txt',
            'estado' => EstadoEventoCobro::Aplicado->value, 'monto' => '10.74', 'fecha' => today(), 'evidencia_nombre' => 'pagos-de-prueba.txt']);
        $docParcial->recalcularPago();
        $this->assertSame(EstadoPagoCobro::Pagado, $docParcial->fresh()->pago_estado);

        $this->actingAs($this->gestor)->post(route('facturacion.duplicar', $x))->assertSessionMissing('error');
        $y = $this->emitir(Dte::where('tipo_dte', TipoDte::CreditoFiscal->value)->whereKeyNot($x->id)->sole());

        $this->actingAs($this->gestor)->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('CCF '.$y->correlativoCorto().' · '.$this->hoy->format('d/m/Y').' · $181.33')
            ->assertSee('Queda en borrador una nota de crédito por $170.69, lo que le falta para quedar en $0.00.')
            ->assertSee('La '.$this->nombre($parcial).' ($10.74) ya la descontó el cliente: queda como está.');
        $this->refacturar($x, ['ccf_nuevo' => (string) $y->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Listo. Quedó el borrador de la nota de crédito por $170.69 que deja el CCF '.$x->correlativoCorto()
                .' en $0.00 junto con la '.$this->nombre($parcial).', que el cliente ya descontó. Emitila desde su ficha.');

        [$elegido, $z] = $this->parDe($x);
        $this->assertTrue($elegido->is($y));
        $this->assertSame(['152.40', '19.81', '172.21', '1.52', '170.69'], [(string) $z->baseGravadaNeta(), (string) $z->iva,
            (string) $z->monto_total_operacion, (string) $z->iva_retenido, (string) $z->total_pagar]);
        $this->emitir($z);

        $docY = $this->cobroDe($y);
        $this->assertNull($docX->fresh()->ppq_albaran_id);
        $this->assertSame($ac01->id, $docY->ppq_albaran_id);
        $this->assertSame('181.33', (string) $docY->monto);
        $this->assertSame('0.00', app(SaldoMontoCcf::class)->saldo($x->fresh()));
        $this->assertSame([EstadoPagoCobro::Pagado, '10.74'], [$docParcial->fresh()->pago_estado, (string) $docParcial->fresh()->monto_pagado]);
        $this->actingAs($this->gestor)->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('La refacturación quedó completa');

        // En Cobros el viejo ya no tiene nada por cobrar, y la parcial sigue contando como
        // descontada: no pasa a «no aplica» en la puesta al día.
        $this->assertSame('0.00', $docX->fresh()->saldo());
        $this->actingAs($this->gestor)->get(route('cobros.documentos.show', $docX))->assertOk()
            ->assertSee('<dt class="text-gray-500">Saldo</dt><dd class="font-mono font-semibold">$0.00</dd>', false);
        $estado = app(EstadoCobroDesdeInicio::class)->generar($this->cliente);
        $this->assertSame('descontada', collect($estado['nc'])->first(fn (array $fila) => $fila['nc']->is($parcial))['estado'] ?? null);
        $this->assertNotContains($parcial->numero_control, collect($estado['no_aplican'])->pluck('numero')->all());

        // El PPQ nuevo desde Cobros lleva solo el CCF nuevo: ni la parcial ni la nota que anula.
        $this->actingAs($this->gestor)->post(route('cobros.ppq.crear', $this->cliente), ['documentos' => [$docY->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame([$y->id], PpqLote::whereKeyNot($loteViejo->id)->sole()->items()->pluck('dte_id')->all());
        $this->assertSame(0, PpqItem::whereIn('dte_id', [$parcial->id, $z->id])->count());
    }

    // ─────────── Lo que se intentó para romperlo, y el sistema frenó ───────────

    /**
     * La nota se genera con la parcial descontada y, antes de «Firmar y transmitir», el pago de
     * la parcial se descarta en Cobros: la nota no sale a Hacienda, el albarán se queda en el
     * viejo y la parcial no queda como si el CCF ya estuviera anulado.
     */
    public function test_si_el_pago_de_la_parcial_se_descarta_entre_generar_y_transmitir_la_nota_no_sale(): void
    {
        [$x, $docX, $ac01] = $this->ccfPresentadoDelMesPasado();
        $parcial = $this->notaAMano($x, '6.00');
        $docParcial = $this->pagarPorTxt($parcial);
        $this->actingAs($this->gestor)->post(route('facturacion.duplicar', $x))->assertSessionMissing('error');
        $y = $this->emitir(Dte::where('tipo_dte', TipoDte::CreditoFiscal->value)->whereKeyNot($x->id)->sole());
        $this->refacturar($x, ['ccf_nuevo' => (string) $y->id])->assertSessionHasNoErrors();
        [, $z] = $this->parDe($x);
        $this->generar($z)->assertSessionHasNoErrors();
        $this->assertSame(EstadoDte::Generado, $z->fresh()->estado);

        $this->revertirPago($docParcial);
        $this->haciendaAcepta($z->refresh());
        $this->actingAs($this->gestor)->post(route('facturacion.firmar-transmitir', $z))
            ->assertSessionHas('error', fn (string $error) => str_contains($error, 'todavía no la descontó el cliente en Cobros'));

        $this->assertFalse($z->refresh()->aceptadoRealmentePorMh());
        $this->assertSame($ac01->id, $docX->fresh()->ppq_albaran_id);
        $this->assertNotSame($ac01->id, $this->cobroDe($y)->ppq_albaran_id);
    }

    /** Otra nota del CCF viejo que Hacienda acepta con la de la refacturación ya generada: esa ya no se transmite. */
    public function test_otra_nota_aceptada_entre_generar_y_transmitir_frena_la_de_la_refacturacion(): void
    {
        [$x] = $this->ccfPresentadoDelMesPasado();
        $this->pagarPorTxt($this->notaAMano($x, '6.00'));
        // Una nota que salió rechazada antes de refacturar: no pesa.
        $this->actingAs($this->gestor)->from(route('facturacion.show', $x))
            ->post(route('facturacion.nota-credito.store', $x), ['tipo' => TipoNotaCredito::Otro->value, 'motivo' => 'Otra nota'])
            ->assertSessionHasNoErrors();
        $otra = Dte::where('tipo_dte', TipoDte::NotaCredito->value)->latest('id')->firstOrFail();
        $this->actingAs($this->gestor)->from(route('facturacion.edit', $otra))
            ->post(route('facturacion.conceptos.store', $otra), ['descripcion' => 'Ajuste', 'monto' => '3.00'])->assertSessionHasNoErrors();
        $this->rechazar($otra);
        $this->refacturar($x)->assertSessionHasNoErrors();
        [, $z] = $this->parDe($x);
        $this->generar($z)->assertSessionHasNoErrors();
        // Hacienda termina aceptando la rechazada.
        Dte::withoutEvents(fn () => $otra->refresh()->forceFill(['estado' => EstadoDte::Aceptado->value,
            'sello_recepcion' => '2026SELLOPRUEBA'.Str::upper(Str::random(25)), 'fecha_procesamiento_mh' => now()])->save());

        $this->haciendaAcepta($z->refresh());
        $this->actingAs($this->gestor)->post(route('facturacion.firmar-transmitir', $z))
            ->assertSessionHas('error', fn (string $error) => str_contains($error, 'La '.$this->nombre($otra).' ($')
                && str_contains($error, 'ya descuenta del '.$this->nombre($x)));

        $this->assertFalse($z->refresh()->aceptadoRealmentePorMh());
    }

    public function test_dos_toques_seguidos_dejan_un_solo_par(): void
    {
        [$x] = $this->ccfPresentadoDelMesPasado();

        $this->refacturar($x)->assertSessionHasNoErrors();
        $this->refacturar($x)->assertSessionHasErrors('refacturar');

        $this->assertStringContainsString('ya se está refacturando', session('errors')->first('refacturar'));
        $this->assertSame(2, Dte::where('tipo_dte', TipoDte::CreditoFiscal->value)->count());
        $this->assertSame(1, Dte::where('tipo_dte', TipoDte::NotaCredito->value)->count());
    }

    public function test_un_ccf_de_otro_cliente_elegido_por_id_se_rechaza(): void
    {
        [$x] = $this->ccfPresentadoDelMesPasado();
        [$otro, $salaOtro] = $this->otroCliente();
        $ajeno = $this->emitir($this->ccf($otro, $salaOtro));
        $this->assertSame((string) $x->total_pagar, (string) $ajeno->total_pagar);
        // Una copia de X que alguien pasó a otro cliente tampoco sirve.
        $copia = $this->borradores->duplicarCcf($x, $this->gestor);
        $copia->forceFill(['cliente_id' => $otro->id, 'cliente_sucursal_id' => $salaOtro->id])->save();

        $this->refacturar($x, ['ccf_nuevo' => (string) $ajeno->id])
            ->assertSessionHasErrors(['ccf_nuevo' => 'Elegí uno de los CCF de la lista, o «Hacer el CCF nuevo ahora».']);
        $this->refacturar($x, ['ccf_nuevo' => (string) $copia->id])->assertSessionHasErrors('ccf_nuevo');
        $this->assertStringContainsString('no es del mismo cliente', session('errors')->first('ccf_nuevo'));
        // Ni el mismo CCF viejo, ni la nota de otro CCF.
        $this->refacturar($x, ['ccf_nuevo' => (string) $x->id])->assertSessionHasErrors('ccf_nuevo');
        $otraNota = $this->notaAMano($this->emitir($this->ccf()), '170.42');
        $this->refacturar($x, ['nc_existente' => (string) $otraNota->id])->assertSessionHasErrors('nc_existente');

        $this->assertNull(app(Refacturacion::class)->deDocumento($x->fresh()));
        $this->assertSame(1, Dte::where('tipo_dte', TipoDte::NotaCredito->value)->count());
    }

    public function test_una_nota_editada_desde_su_ficha_ya_no_se_genera(): void
    {
        [$x] = $this->ccfPresentadoDelMesPasado();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [, $z] = $this->parDe($x);

        // Un concepto de más ni siquiera entra: pasaría del saldo de X.
        $this->actingAs($this->gestor)->from(route('facturacion.edit', $z))
            ->post(route('facturacion.conceptos.store', $z), ['descripcion' => 'Concepto de más', 'monto' => '10.00'])
            ->assertSessionHasErrors();
        $this->assertSame(1, $z->lineas()->count());

        // Uno de menos entra, pero no se genera: quedaría saldo en X.
        $this->actingAs($this->gestor)->delete(route('facturacion.lineas.destroy', [$z, $z->lineas()->sole()]));
        $this->actingAs($this->gestor)->from(route('facturacion.edit', $z))
            ->post(route('facturacion.conceptos.store', $z), ['descripcion' => 'Otro monto', 'monto' => '20.00'])
            ->assertSessionHasNoErrors();
        $this->assertSame('20.00', number_format((float) $z->lineas()->sole()->precio_unitario, 2));
        $this->generar($z)->assertSessionHasErrors('generar');
        $this->assertStringContainsString('ya no lo deja en $0.00', session('errors')->first('generar'));
        $this->assertSame(EstadoDte::Borrador, $z->fresh()->estado);
    }

    /** Hacienda acepta la nota antes que el CCF nuevo, con la sincronización de por medio. */
    public function test_la_nota_aceptada_antes_que_el_ccf_nuevo_igual_pasa_el_albaran(): void
    {
        [$x, $docX, $ac01] = $this->ccfPresentadoDelMesPasado();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);

        $this->emitir($z);
        $this->sincronizar();
        $this->assertSame($ac01->id, $docX->fresh()->ppq_albaran_id);
        $this->actingAs($this->gestor)->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('Falta emitir el CCF nuevo');

        $this->emitir($y);

        $this->assertSame($ac01->id, $this->cobroDe($y)->ppq_albaran_id);
        $this->assertNull($docX->fresh()->ppq_albaran_id);
    }

    /** El CCF nuevo entra a Cobros y la sincronización corre antes de que se acepte la nota. */
    public function test_la_sincronizacion_entre_el_ccf_nuevo_y_la_nota_no_estorba(): void
    {
        [$x, $docX, $ac01] = $this->ccfPresentadoDelMesPasado();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);

        $this->emitir($y);
        $this->sincronizar();
        $this->assertSame($ac01->id, $docX->fresh()->ppq_albaran_id);
        $this->assertNull($this->cobroDe($y)->ppq_albaran_id);

        $this->emitir($z);

        $this->assertSame($ac01->id, $this->cobroDe($y)->ppq_albaran_id);
        $this->assertNull($docX->fresh()->ppq_albaran_id);
    }

    /** El CCF nuevo se invalida antes de que se acepte la nota: no se mueve nada y se rehace. */
    public function test_con_el_ccf_nuevo_invalidado_no_se_mueve_nada_y_se_vuelve_a_refacturar_con_la_misma_nota(): void
    {
        [$x, $docX, $ac01] = $this->ccfPresentadoDelMesPasado();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);
        $this->emitir($y);
        $this->invalidar($y);

        $this->emitir($z);

        $this->assertSame($ac01->id, $docX->fresh()->ppq_albaran_id);
        $this->actingAs($this->gestor)->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('pero ya no sigue')
            ->assertSee('Usar la nota que ya hiciste ('.$this->nombre($z).' · ');

        $this->refacturar($x, ['nc_existente' => (string) $z->id])->assertSessionHasNoErrors();
        [$y2, $misma] = $this->parDe($x);
        $this->assertTrue($misma->is($z));
        $this->assertFalse($y2->is($y));
        $this->emitir($y2);

        $this->assertSame($ac01->id, $this->cobroDe($y2)->ppq_albaran_id);
        $this->assertNull($docX->fresh()->ppq_albaran_id);
    }

    public function test_con_un_pago_en_cobros_no_se_refactura(): void
    {
        [$x, $docX] = $this->ccfPresentadoDelMesPasado();
        $docX->forceFill(['monto_pagado' => '50.00', 'pago_estado' => EstadoPagoCobro::Parcial->value])->save();

        $this->refacturar($x)->assertSessionHasErrors('refacturar');

        $this->assertStringContainsString('ya tiene un pago registrado', session('errors')->first('refacturar'));
        $this->assertSame(1, Dte::count());
    }

    public function test_con_el_ccf_viejo_en_un_ppq_que_todavia_se_arma_pide_sacarlo_y_despues_deja(): void
    {
        [$x, , , $lote] = $this->ccfDelMesPasado('armandose');

        $this->refacturar($x)->assertSessionHasErrors('refacturar');
        $this->assertStringContainsString('sacalo primero del PPQ #'.$lote->id, session('errors')->first('refacturar'));
        $this->assertSame(1, Dte::count());

        $this->actingAs($this->gestor)->delete(route('ppq.lotes.items.destroy', [$lote, $lote->items()->sole()]))
            ->assertSessionMissing('error');
        $this->refacturar($x)->assertSessionHasNoErrors();
    }

    public function test_con_un_tercero_con_el_ac01_no_se_mueve_nada_y_el_boton_lo_completa_al_liberarlo(): void
    {
        [$x, $docX, $ac01] = $this->ccfPresentadoDelMesPasado();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);
        $tercero = CobroDocumento::create(['cliente_id' => $this->cliente->id, 'origen' => OrigenCobroDocumento::Externo->value,
            'tipo_dte' => '03', 'numero_control' => 'DTE-03-M001P001-000000000009999', 'fecha_emision' => today(), 'monto' => '181.33',
            'ppq_albaran_id' => $ac01->id]);

        $this->emitir($y);
        $this->emitir($z);

        $this->assertSame($ac01->id, $docX->fresh()->ppq_albaran_id);
        $this->assertNull($this->cobroDe($y)->ppq_albaran_id);
        $this->actingAs($this->gestor)->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('ya está vinculado a')
            ->assertSee('Pasar el albarán al CCF nuevo');

        $tercero->forceFill(['ppq_albaran_id' => null])->save();
        $this->actingAs($this->gestor)->post(route('facturacion.refacturar.completar', $x))
            ->assertSessionHas('status', 'Listo. El albarán pasó al CCF nuevo.');
        $this->assertSame($ac01->id, $this->cobroDe($y)->ppq_albaran_id);
    }

    public function test_despues_del_paso_ni_la_sincronizacion_ni_la_vinculacion_de_cobros_se_lo_devuelven_al_viejo(): void
    {
        [$x, $docX, $ac01] = $this->ccfPresentadoDelMesPasado();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);
        $this->emitir($y);
        $this->emitir($z);

        $this->sincronizar();
        $this->actingAs($this->gestor)->post(route('cobros.vinculacion.aplicar', $this->cliente), ['aplicar' => 1])
            ->assertSessionHasNoErrors();

        $this->assertNull($docX->fresh()->ppq_albaran_id);
        $this->assertSame(EstadoVinculacionAlbaran::SinAlbaran, $docX->fresh()->vinculacion_estado);
        $this->assertSame($ac01->id, $this->cobroDe($y)->ppq_albaran_id);
        // Ni se vuelve a refacturar ni a duplicar.
        $this->refacturar($x)->assertSessionHasErrors('refacturar');
        $this->actingAs($this->gestor)->from(route('facturacion.show', $x))->post(route('facturacion.duplicar', $x))
            ->assertSessionHas('error');
        $this->assertSame(2, Dte::where('tipo_dte', TipoDte::CreditoFiscal->value)->count());
    }

    /**
     * A quien refacturó le quitan `ppq.gestionar` a mitad: el paso automático igual se hace en
     * su nombre (lo autorizó al refacturar), pero ya no ve el formulario ni el botón de reintentar.
     */
    public function test_sin_ppq_gestionar_a_mitad_ya_no_tiene_el_boton_y_el_paso_automatico_sigue(): void
    {
        [$x, $docX, $ac01] = $this->ccfPresentadoDelMesPasado();
        $quien = User::factory()->create()->givePermissionTo(['dte.ver', 'dte.gestionar', 'ppq.ver', 'ppq.gestionar']);
        $this->refacturar($x, [], $quien)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);

        $quien->revokePermissionTo('ppq.gestionar');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($quien->fresh())->post(route('facturacion.refacturar.completar', $x))->assertForbidden();
        $this->refacturar($x, [], $quien->fresh())->assertForbidden();

        $this->emitir($y);
        $this->emitir($z);

        $this->assertSame($ac01->id, $this->cobroDe($y)->ppq_albaran_id);
        $this->assertSame($quien->id, $this->cobroDe($y)->vinculado_por);
        $this->assertNull($docX->fresh()->ppq_albaran_id);
    }

    public function test_con_la_nota_borrada_se_vuelve_a_refacturar_eligiendo_el_ccf_nuevo_ya_aceptado(): void
    {
        [$x, $docX, $ac01] = $this->ccfPresentadoDelMesPasado();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);
        $this->emitir($y);
        $this->actingAs($this->gestor)->delete(route('facturacion.destroy', $z))->assertSessionMissing('error');

        $this->refacturar($x, ['ccf_nuevo' => (string) $y->id])->assertSessionHasNoErrors();
        [$mismo, $z2] = $this->parDe($x);
        $this->assertTrue($mismo->is($y));
        $this->emitir($z2);

        $this->assertSame($ac01->id, $this->cobroDe($y)->ppq_albaran_id);
        $this->assertNull($docX->fresh()->ppq_albaran_id);
    }

    /** El CCF nuevo se invalida cuando el albarán ya pasó: se rehace con la misma nota y el AC01 llega al otro. */
    public function test_con_el_ccf_nuevo_invalidado_despues_de_completar_se_rehace_y_el_albaran_pasa_al_otro(): void
    {
        [$x, $docX, $ac01] = $this->ccfPresentadoDelMesPasado();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);
        $this->emitir($y);
        $this->emitir($z);
        $this->assertSame($ac01->id, $this->cobroDe($y)->ppq_albaran_id);

        $this->invalidar($y);
        $this->sincronizar();
        $this->refacturar($x, ['nc_existente' => (string) $z->id])->assertSessionHasNoErrors();
        [$y2] = $this->parDe($x);
        $this->emitir($y2);

        $this->assertSame($ac01->id, $this->cobroDe($y2)->ppq_albaran_id);
        $this->assertNull($docX->fresh()->ppq_albaran_id);
    }

    /**
     * Hacienda rechaza la nota con el CCF nuevo ya aceptado: la refacturación «ya no sigue»,
     * pero el CCF nuevo vale. Volver a refacturar no hace otro CCF nuevo (ni con «Duplicar»):
     * la ficha ofrece solo el que ya existe y el servidor no acepta otro.
     */
    public function test_con_la_nota_rechazada_volver_a_refacturar_no_hace_otro_ccf_nuevo_si_el_primero_vale(): void
    {
        [$x, $docX, $ac01] = $this->ccfPresentadoDelMesPasado();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);
        $this->emitir($y);
        $this->rechazar($z);

        $this->actingAs($this->gestor)->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('pero ya no sigue')
            ->assertSee('value="'.$y->id.'" checked', false)
            ->assertDontSee('Hacer el CCF nuevo ahora');
        $this->refacturar($x)->assertSessionHasErrors('ccf_nuevo');
        $this->assertStringContainsString('El CCF nuevo ya existe: es el '.$this->nombre($y), session('errors')->first('ccf_nuevo'));
        $otro = $this->emitir($this->ccf());
        $this->refacturar($x, ['ccf_nuevo' => (string) $otro->id])->assertSessionHasErrors('ccf_nuevo');
        $this->actingAs($this->gestor)->from(route('facturacion.show', $x))->post(route('facturacion.duplicar', $x))
            ->assertSessionHas('error');
        $this->assertSame(3, Dte::where('tipo_dte', TipoDte::CreditoFiscal->value)->count());

        // Eligiendo el que ya existe, sale bien: otra nota y el albarán al CCF nuevo.
        $this->refacturar($x, ['ccf_nuevo' => (string) $y->id])->assertSessionHasNoErrors();
        [$mismo, $z2] = $this->parDe($x);
        $this->assertTrue($mismo->is($y));
        $this->emitir($z2);
        $this->assertSame($ac01->id, $this->cobroDe($y)->ppq_albaran_id);
        $this->assertNull($docX->fresh()->ppq_albaran_id);
    }

    /**
     * Un CCF nuevo de una refacturación anterior que vuelve a quedar en borrador cuando ya hay
     * otro (acá se restaura desde la base, como lo haría un arreglo a mano): no se genera, ni
     * su nota tampoco. La venta ya está en el CCF nuevo de la refacturación que sigue.
     */
    public function test_el_ccf_nuevo_y_la_nota_de_una_refacturacion_anterior_no_se_emiten(): void
    {
        [$x] = $this->ccfPresentadoDelMesPasado();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);
        $this->actingAs($this->gestor)->delete(route('facturacion.destroy', $z))->assertSessionMissing('error');
        $this->actingAs($this->gestor)->delete(route('facturacion.destroy', $y))->assertSessionMissing('error');
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y2, $z2] = $this->parDe($x);
        $this->assertFalse($y2->is($y));

        Dte::withTrashed()->whereKey([$y->id, $z->id])->get()->each->restore();

        $this->generar($y)->assertSessionHasErrors('generar');
        $this->assertStringContainsString('ya no es el CCF nuevo de la refacturación del CCF '.$x->correlativoCorto(), session('errors')->first('generar'));
        $this->generar($z)->assertSessionHasErrors('generar');
        $this->assertSame(EstadoDte::Borrador, $y->fresh()->estado);
        $this->assertSame(EstadoDte::Borrador, $z->fresh()->estado);
        // Los de la refacturación que sigue, sí.
        $this->generar($y2)->assertSessionHasNoErrors();
        $this->generar($z2)->assertSessionHasNoErrors();
    }

    /**
     * Mientras se refactura, el CCF viejo no entra a un PPQ: ni desde Cobros (ni con
     * «Seleccionar todas las pendientes»), ni agregándolo a mano en el PPQ. Si igual llega a
     * uno que todavía se arma, el albarán no pasa al CCF nuevo hasta sacarlo.
     */
    public function test_el_ccf_viejo_no_entra_a_un_ppq_mientras_se_refactura(): void
    {
        [$x, $docX, $ac01, $lote] = $this->ccfDelMesPasado('armandose');
        $this->actingAs($this->gestor)->delete(route('ppq.lotes.items.destroy', [$lote, $lote->items()->sole()]))
            ->assertSessionMissing('error');
        $this->refacturar($x)->assertSessionHasNoErrors();
        [$y, $z] = $this->parDe($x);

        $this->assertSame([], app(ElegibilidadPpqSeguimiento::class)->listos(CobroDocumento::whereKey($docX->id))->keys()->all());
        $this->actingAs($this->gestor)->post(route('cobros.ppq.crear', $this->cliente), ['documentos' => [$docX->id]])
            ->assertSessionHasErrors('documentos');
        $this->assertStringContainsString('se refacturó', session('errors')->first('documentos'));
        // A mano en el PPQ (que solo acepta documentos de producción: X pasa a ese ambiente).
        Dte::withoutEvents(fn () => $x->forceFill(['ambiente' => '01'])->save());
        $this->actingAs($this->gestor)->from(route('ppq.lotes.show', $lote))
            ->post(route('ppq.lotes.items.store', $lote), ['dte_id' => $x->id, 'ppq_albaran_id' => $ac01->id])
            ->assertSessionHas('error', 'Ese CCF se refacturó en el '.$this->nombre($y).': el que va al PPQ es el CCF nuevo. No se agregó al lote.');
        Dte::withoutEvents(fn () => $x->forceFill(['ambiente' => '00'])->save());
        $this->assertSame(0, PpqItem::where('dte_id', $x->id)->count());

        // Llegó igual a un PPQ que se arma (por otra vía): el albarán espera a que lo saquen.
        $item = $lote->items()->create(['dte_id' => $x->id, 'origen' => 'local', 'tipo_dte' => '03', 'numero_control' => $x->numero_control,
            'fecha_documento' => $x->fecha_emision, 'monto_dte' => $x->total_pagar, 'ppq_albaran_id' => $ac01->id, 'sin_albaran' => false]);
        $this->emitir($y);
        $this->emitir($z);
        $this->assertSame($ac01->id, $docX->fresh()->ppq_albaran_id);
        $this->actingAs($this->gestor)->get(route('facturacion.show', $x))->assertOk()
            ->assertSee('sacalo del PPQ #'.$lote->id);

        $item->delete();
        $this->actingAs($this->gestor)->post(route('facturacion.refacturar.completar', $x))->assertSessionHasNoErrors();
        $this->assertSame($ac01->id, $this->cobroDe($y)->ppq_albaran_id);
    }

    /** El pago del CCF viejo llega a Cobros después de tocar «Refacturar»: la nota que lo anula ya no se emite. */
    public function test_un_pago_que_llega_despues_de_refacturar_frena_la_nota(): void
    {
        [$x, $docX] = $this->ccfPresentadoDelMesPasado();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [, $z] = $this->parDe($x);
        CobroEvento::create(['cobro_documento_id' => $docX->id, 'tipo' => TipoEventoCobro::Pago->value, 'origen' => 'txt',
            'estado' => EstadoEventoCobro::Aplicado->value, 'monto' => '181.33', 'fecha' => today(), 'evidencia_nombre' => 'pago-de-prueba.txt']);
        $docX->fresh()->recalcularPago();

        $this->generar($z)->assertSessionHasErrors('generar');

        $this->assertStringContainsString('ya tiene un pago registrado en Cobros', session('errors')->first('generar'));
        $this->assertSame(EstadoDte::Borrador, $z->fresh()->estado);
    }

    /**
     * Con la refacturación en curso no se hace otra nota para el CCF viejo, ni «Revertir CCF
     * completo» ni «Otra nota»: la ficha no las ofrece y el servidor no las crea.
     */
    public function test_con_la_refacturacion_en_curso_no_se_hace_otra_nota_por_el_total(): void
    {
        [$x] = $this->ccfPresentadoDelMesPasado();
        $this->refacturar($x)->assertSessionHasNoErrors();
        [, $z] = $this->parDe($x);

        $this->actingAs($this->gestor)->get(route('facturacion.show', $x))->assertOk()
            ->assertDontSee('action="'.route('facturacion.nota-credito.revertir', $x).'"', false)
            ->assertDontSee('action="'.route('facturacion.nota-credito.store', $x).'"', false)
            ->assertSee('Mientras se refactura, este CCF no lleva otras notas de crédito');
        $this->actingAs($this->gestor)->from(route('facturacion.show', $x))
            ->post(route('facturacion.nota-credito.revertir', $x))->assertSessionHasErrors('dte_relacionado_id');
        $this->assertStringContainsString('se está refacturando con la '.$this->nombre($z), session('errors')->first('dte_relacionado_id'));
        $this->actingAs($this->gestor)->from(route('facturacion.show', $x))
            ->post(route('facturacion.nota-credito.store', $x), ['tipo' => TipoNotaCredito::Otro->value, 'motivo' => 'Otra nota'])
            ->assertSessionHasErrors('dte_relacionado_id');
        $this->assertSame([$z->id], Dte::where('tipo_dte', TipoDte::NotaCredito->value)->pluck('id')->all());

        // Tampoco se le cuelga una avería que se guardó sin CCF.
        $averia = app(DteBorradorService::class)->crearNotaCredito(null, ['tipo' => TipoNotaCredito::Averia->value,
            'cliente_id' => $this->cliente->id, 'cliente_sucursal_id' => $this->sala->id, 'motivo' => 'Producto dañado sin CCF todavía'], $this->gestor);
        $this->actingAs($this->gestor)->from(route('facturacion.show', $averia))
            ->post(route('facturacion.nota-credito.vincular-ccf', $averia), ['dte_relacionado_id' => $x->id])
            ->assertSessionHasErrors('dte_relacionado_id');
        $this->assertNull($averia->refresh()->dte_relacionado_id);
    }

    // ─────────── Helpers: el recorrido por pantalla ───────────

    /** El TXT de pagos trae la línea de la nota y Cobros la deja pagada. */
    private function pagarPorTxt(Dte $nc): CobroDocumento
    {
        $doc = CobroDocumento::where('dte_id', $nc->id)->where('tipo_dte', '05')->sole();
        CobroEvento::create(['cobro_documento_id' => $doc->id, 'tipo' => TipoEventoCobro::Pago->value, 'origen' => 'txt',
            'estado' => EstadoEventoCobro::Aplicado->value, 'monto' => $doc->monto, 'fecha' => today(), 'evidencia_nombre' => 'pagos-de-prueba.txt']);
        $doc->recalcularPago();
        $this->assertSame(EstadoPagoCobro::Pagado, $doc->fresh()->pago_estado);

        return $doc->fresh();
    }

    /** Se decide que ese pago no corresponde: queda descartado y la nota vuelve a pendiente. */
    private function revertirPago(CobroDocumento $doc): void
    {
        CobroEvento::where('cobro_documento_id', $doc->id)->where('tipo', TipoEventoCobro::Pago->value)
            ->update(['estado' => EstadoEventoCobro::Descartado->value]);
        $doc->fresh()->recalcularPago();
        $this->assertSame(EstadoPagoCobro::Pendiente, $doc->fresh()->pago_estado);
    }

    /** «Generar» y «Firmar y transmitir» desde la ficha; Hacienda lo rechaza. */
    private function rechazar(Dte $dte): void
    {
        $this->generar($dte)->assertSessionHasNoErrors();
        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['estado' => 'RECHAZADO', 'descripcionMsg' => 'Rechazo de prueba', 'observaciones' => []], 400)]);
        $this->actingAs($this->gestor)->post(route('facturacion.firmar-transmitir', $dte));
        $this->assertSame(EstadoDte::Rechazado, $dte->fresh()->estado);
    }

    /** @return array{0: Dte, 1: CobroDocumento, 2: PpqAlbaran, 3: PpqLote} */
    private function ccfPresentadoDelMesPasado(): array
    {
        return $this->ccfDelMesPasado('presentado');
    }

    /**
     * El CCF del mes pasado como lo deja el día a día, todo por pantalla: emitido y aceptado,
     * en Cobros por el alta automática, con su AC01 tomado por la sincronización y en un PPQ
     * armado desde Cobros: 'presentado', o 'armandose' (el PPQ todavía admite cambios).
     *
     * @return array{0: Dte, 1: CobroDocumento, 2: PpqAlbaran, 3: PpqLote}
     */
    private function ccfDelMesPasado(string $ppq): array
    {
        $this->travelTo($this->hoy->copy()->subMonth());
        $x = $this->ccf();
        $this->emitir($x);
        $docX = $this->cobroDe($x);

        // El AC01 llega por correo y la sincronización lo vincula solo, por la orden de compra.
        $ac01 = PpqAlbaran::create([
            'numero_albaran' => 'AC01/0917/00/9131', 'tipo_codigo' => 'AC01', 'fecha_albaran' => $x->fecha_emision,
            'monto_albaran' => $x->total_pagar, 'sala_codigo' => '0917', 'numero_orden_compra' => $x->numero_orden_compra,
        ]);
        $this->sincronizar();
        $this->assertSame($ac01->id, $docX->fresh()->ppq_albaran_id, (string) $docX->fresh()->vinculacion_motivo);

        $this->actingAs($this->gestor)->post(route('cobros.ppq.crear', $this->cliente), ['documentos' => [$docX->id]])
            ->assertSessionHasNoErrors();
        $lote = PpqLote::sole();
        if ($ppq === 'presentado') {
            $this->actingAs($this->gestor)->post(route('ppq.lotes.marcar-presentado', $lote), ['fecha' => today()->toDateString()])
                ->assertSessionHasNoErrors();
            $this->assertSame(EstadoPresentacionCobro::Presentada, $docX->fresh()->presentacion_estado);
        }

        $this->travelTo($this->hoy);

        return [$x->fresh(), $docX->fresh(), $ac01, $lote->fresh()];
    }

    private function sincronizar(): void
    {
        $this->artisan('cobros:sincronizar', ['--cliente' => $this->cliente->id, '--vincular' => true, '--aplicar' => true])->assertExitCode(0);
    }

    /** Hacienda acepta la invalidación del documento. */
    private function invalidar(Dte $dte): void
    {
        DB::transaction(fn () => $dte->refresh()->forceFill([
            'estado' => EstadoDte::Invalidado->value, 'sello_invalidacion' => '2026SELLOINVALIDACION'.Str::upper(Str::random(20)),
        ])->save());
    }

    /** Una nota «otro» de X por un concepto gravado, hecha y emitida desde la ficha. */
    private function notaAMano(Dte $x, string $monto): Dte
    {
        $this->actingAs($this->gestor)->from(route('facturacion.show', $x))
            ->post(route('facturacion.nota-credito.store', $x), ['tipo' => TipoNotaCredito::Otro->value, 'motivo' => 'Nota hecha a mano'])
            ->assertSessionHasNoErrors();
        $nc = Dte::where('tipo_dte', TipoDte::NotaCredito->value)->where('dte_relacionado_id', $x->id)->latest('id')->firstOrFail();
        $this->actingAs($this->gestor)->from(route('facturacion.edit', $nc))
            ->post(route('facturacion.conceptos.store', $nc), ['descripcion' => 'Ajuste hecho a mano', 'monto' => $monto])
            ->assertSessionHasNoErrors();

        return $this->emitir($nc);
    }

    /** @return array{0: Cliente, 1: ClienteSucursal} */
    private function otroCliente(): array
    {
        $otro = Cliente::factory()->contribuyente()->create([
            'nombre' => 'Otro cliente de prueba', 'descuento_global_default' => 5, 'es_agente_retencion' => true,
        ]);

        return [$otro, ClienteSucursal::factory()->create(['cliente_id' => $otro->id, 'nombre' => 'Sala de prueba Sur'])];
    }

    private function generar(Dte $dte): TestResponse
    {
        return $this->actingAs($this->gestor)->from(route('facturacion.show', $dte))
            ->post(route('facturacion.generar', $dte), ['confirmar_avisos_nc' => 1, 'confirmar_avisos_oc' => 1]);
    }

    /** Un CCF en borrador: 3 × $37.37 y 7 × $8.33 gravados, con el 5 % y la retención del cliente. */
    private function ccf(?Cliente $cliente = null, ?ClienteSucursal $sala = null): Dte
    {
        $dte = $this->borradores->crearBorrador([
            'tipo_dte' => TipoDte::CreditoFiscal,
            'cliente_id' => ($cliente ?? $this->cliente)->id,
            'cliente_sucursal_id' => ($sala ?? $this->sala)->id,
            'establecimiento_id' => $this->estab->id,
            'punto_venta_id' => $this->pv->id,
            'numero_orden_compra' => '26110917009131',
        ]);
        foreach ([['37.37', 3], ['8.33', 7]] as [$precio, $cantidad]) {
            $producto = Producto::factory()->create(['precio_unitario' => $precio, 'tipo_impuesto' => TipoImpuesto::Gravado->value]);
            $this->borradores->agregarLineaDesdeProducto($dte, $producto, cantidad: $cantidad);
        }

        return $dte->refresh();
    }

    /** «Generar» y «Firmar y transmitir» desde la ficha; Hacienda lo acepta con sello real. */
    private function emitir(Dte $dte): Dte
    {
        $this->generar($dte)->assertSessionHasNoErrors();
        $this->haciendaAcepta($dte->refresh());
        $this->actingAs($this->gestor)->post(route('facturacion.firmar-transmitir', $dte))
            ->assertRedirect(route('facturacion.show', $dte))
            ->assertSessionMissing('error');

        $this->assertTrue($dte->refresh()->aceptadoRealmentePorMh(), 'Hacienda tenía que aceptarlo de verdad.');

        return $dte;
    }

    private function haciendaAcepta(Dte $dte): void
    {
        Http::swap(new Factory);
        Http::fake(['*' => Http::response([
            'estado' => 'PROCESADO', 'descripcionMsg' => 'RECIBIDO', 'codigoGeneracion' => $dte->codigo_generacion,
            'selloRecibido' => '2026SELLOPRUEBA'.Str::upper(Str::random(25)), 'fhProcesamiento' => now()->format('d/m/Y H:i:s'),
        ], 200)]);
    }

    private function refacturar(Dte $ccf, array $datos = [], ?User $quien = null): TestResponse
    {
        return $this->actingAs($quien ?? $this->gestor)->from(route('facturacion.show', $ccf))
            ->post(route('facturacion.refacturar', $ccf), $datos + [
                'ccf_nuevo' => 'duplicar',
                'motivo_refacturacion' => 'El cliente no pudo registrar el CCF del mes pasado.',
            ]);
    }

    /** @return array{0: Dte, 1: Dte} el CCF nuevo y la nota de la refacturación vigente de X */
    private function parDe(Dte $x): array
    {
        $r = app(Refacturacion::class)->deDocumento($x->fresh());
        $this->assertNotNull($r, 'X tenía que quedar refacturado.');

        return [$r['ccf_nuevo'], $r['nc']];
    }

    private function cobroDe(Dte $dte): CobroDocumento
    {
        return CobroDocumento::where('dte_id', $dte->id)->where('tipo_dte', '03')->sole();
    }

    private function nombre(Dte $dte): string
    {
        return app(Refacturacion::class)->nombre($dte->fresh());
    }

    /** El archivo de quedan del PPQ, como lo baja la pantalla. */
    private function quedan(PpqLote $lote): Worksheet
    {
        $respuesta = $this->actingAs($this->gestor)->get(route('ppq.lotes.quedan', $lote))->assertOk();
        $ruta = $respuesta->baseResponse->getFile()->getPathname();
        $hoja = IOFactory::load($ruta)->getActiveSheet();
        @unlink($ruta);

        return $hoja;
    }
}

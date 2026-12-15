<?php

namespace Tests\Feature\Ppq;

use App\Enums\Cobros\EstadoEventoCobro;
use App\Enums\Cobros\EstadoPagoCobro;
use App\Enums\Cobros\EstadoVinculacionAlbaran;
use App\Enums\Cobros\OrigenCobroDocumento;
use App\Enums\EstadoPpq;
use App\Enums\PermisoSistema;
use App\Enums\RolSistema;
use App\Enums\TipoNotaCredito;
use App\Models\Cliente;
use App\Models\ClientePerfilDocumento;
use App\Models\Cobros\CobroDocumento;
use App\Models\Cobros\CobroEvento;
use App\Models\Dte;
use App\Models\PpqAlbaran;
use App\Models\PpqLote;
use App\Models\User;
use App\Services\Cobros\CrearPpqDesdeSeguimiento;
use App\Services\Cobros\EstadoCobroDesdeInicio;
use App\Services\Dte\PerfilDocumentoResolver;
use App\Services\Ppq\NcPosterioresLotePpq;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\PreparaEmisorDte;
use Tests\Concerns\RevisaYAplicaTxt;
use Tests\TestCase;

/**
 * Una NC que el cliente ya descontó no vuelve sola a un PPQ (Melqui, 14/12/2026). El caso
 * real: dos NC pagadas por el TXT volvieron a entrar en un PPQ nuevo al elegir otra vez su
 * CCF, después de borrar el lote donde estaban; el portal las rechazó porque ya estaban en un
 * quedan, y si no las frenaba se descontaban dos veces. Datos inventados.
 */
class PpqNcConPagoNoVuelveTest extends TestCase
{
    use PreparaEmisorDte;
    use RefreshDatabase;
    use RevisaYAplicaTxt;

    private Cliente $cliente;

    private $estab = null;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake((string) config('dte.storage.disk', 'local'));

        foreach (PermisoSistema::todos() as $permiso) {
            Permission::findOrCreate($permiso, 'web');
        }
        foreach (RolSistema::cases() as $rol) {
            Role::findOrCreate($rol->value, 'web')->syncPermissions(PermisoSistema::paraRol($rol));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->cliente = $this->clienteDePrueba();
    }

    private function clienteDePrueba(): Cliente
    {
        $cliente = Cliente::factory()->contribuyente()->create(['nombre' => 'Cliente de prueba']);
        ClientePerfilDocumento::create(['cliente_id' => $cliente->id, 'activo' => true, 'codigo_proveedor' => '000123',
            'formato_export' => 'carga_masiva_nc_v1', 'exige_albaran_en_nc' => false, 'tolerancia_albaran' => 0]);
        app(PerfilDocumentoResolver::class)->olvidar();

        return $cliente;
    }

    private function dte(string $tipo, array $extra = []): Dte
    {
        $this->estab ??= $this->crearEmisorDte()['estab'];
        $this->n++;

        return Dte::create($extra + [
            'establecimiento_id' => $this->estab->id, 'tipo_dte' => $tipo, 'estado' => 'aceptado', 'ambiente' => '01',
            'cliente_id' => $this->cliente->id,
            'numero_control' => 'DTE-'.$tipo.'-M001P002-'.str_pad((string) (700 + $this->n), 15, '0', STR_PAD_LEFT),
            'codigo_generacion' => strtoupper(Str::uuid()->toString()),
            'sello_recepcion' => '2026SELLOPRUEBA'.Str::random(8), 'fecha_procesamiento_mh' => now(),
            'fecha_emision' => '2026-09-10', 'hora_emision' => '08:00:00', 'total_pagar' => '100.00',
            'numero_orden_compra' => '2609001700'.str_pad((string) $this->n, 4, '0', STR_PAD_LEFT),
        ]);
    }

    private function ccf(): CobroDocumento
    {
        $dte = $this->dte('03');
        $doc = CobroDocumento::create([
            'cliente_id' => $this->cliente->id, 'origen' => OrigenCobroDocumento::Dte->value, 'dte_id' => $dte->id,
            'tipo_dte' => '03', 'numero_control' => $dte->numero_control, 'fecha_emision' => '2026-09-10', 'monto' => '100.00',
        ]);
        $albaran = PpqAlbaran::create(['numero_albaran' => 'AC01/0017/00/'.(6000 + $doc->id), 'tipo_codigo' => 'AC01',
            'fecha_albaran' => '2026-09-05', 'monto_albaran' => '100.00', 'sala_codigo' => '0017',
            'numero_orden_compra' => $dte->numero_orden_compra]);
        $doc->forceFill(['ppq_albaran_id' => $albaran->id, 'vinculacion_estado' => EstadoVinculacionAlbaran::Vinculado->value])->save();

        return $doc;
    }

    /** La NC del CCF con su documento en Cobros, todavía sin pago. */
    private function nc(CobroDocumento $ccf, string $monto = '11.27', array $extra = []): array
    {
        $nc = $this->dte('05', $extra + ['dte_relacionado_id' => $ccf->dte_id, 'total_pagar' => $monto]);
        $doc = CobroDocumento::create([
            'cliente_id' => $this->cliente->id, 'origen' => OrigenCobroDocumento::Dte->value, 'dte_id' => $nc->id,
            'tipo_dte' => '05', 'numero_control' => $nc->numero_control, 'fecha_emision' => '2026-09-10', 'monto' => $monto,
        ]);

        return [$nc, $doc];
    }

    /** Como en producción: el TXT descontó la NC en su propia línea y Cobros la deja pagada. */
    private function pagarPorTxt(CobroDocumento $doc): void
    {
        CobroEvento::create(['cobro_documento_id' => $doc->id, 'tipo' => 'pago', 'origen' => 'txt',
            'monto' => $doc->monto, 'fecha' => '2026-12-04', 'evidencia_nombre' => 'pagos-de-prueba.txt']);
        $doc->recalcularPago();
        $this->assertSame(EstadoPagoCobro::Pagado, $doc->refresh()->pago_estado);
    }

    private function usuario(): User
    {
        return User::factory()->create()->assignRole(RolSistema::Administrador->value);
    }

    private function crearPpq(User $usuario, CobroDocumento ...$docs): PpqLote
    {
        $this->actingAs($usuario)->from(route('cobros.index', ['cliente_id' => $this->cliente->id]))
            ->post(route('cobros.ppq.crear', $this->cliente), ['documentos' => array_map(fn ($d) => $d->id, $docs)])
            ->assertSessionHasNoErrors();

        return PpqLote::latest('id')->firstOrFail();
    }

    public function test_al_armar_desde_seguimiento_la_nc_con_pago_registrado_no_entra(): void
    {
        $ccf = $this->ccf();
        [$nc, $ncDoc] = $this->nc($ccf);
        $this->pagarPorTxt($ncDoc);
        // Otra, con su documento en Cobros sin el DTE vinculado: se reconoce por número y ejercicio.
        $porNumero = $this->dte('05', ['dte_relacionado_id' => $ccf->dte_id, 'total_pagar' => '6.76']);
        $porNumeroDoc = CobroDocumento::create([
            'cliente_id' => $this->cliente->id, 'origen' => OrigenCobroDocumento::Gmail->value, 'dte_id' => null, 'tipo_dte' => '05',
            'numero_control' => str_replace('-', '', $porNumero->numero_control), 'fecha_emision' => '2026-09-10', 'monto' => '6.76',
        ]);
        $this->pagarPorTxt($porNumeroDoc);

        $lote = $this->crearPpq($this->usuario(), $ccf);

        $this->assertSame([$ccf->dte_id], $lote->items()->pluck('dte_id')->all(), 'Solo el CCF: las NC ya se descontaron.');
        $this->assertSame(0, $lote->items()->whereIn('dte_id', [$nc->id, $porNumero->id])->count());
    }

    public function test_al_armar_desde_seguimiento_la_nc_con_pago_pendiente_o_sin_documento_entra_como_hoy(): void
    {
        $ccf = $this->ccf();
        [$pendiente] = $this->nc($ccf);
        $sinDocumento = $this->dte('05', ['dte_relacionado_id' => $ccf->dte_id, 'total_pagar' => '2.00']);

        $lote = $this->crearPpq($this->usuario(), $ccf);

        $this->assertEqualsCanonicalizing([$ccf->dte_id, $pendiente->id, $sinDocumento->id], $lote->items()->pluck('dte_id')->all());
    }

    public function test_la_nc_suelta_del_cliente_ya_pagada_no_entra(): void
    {
        // Los dos CCF viajaron en un PPQ que el cliente ya recibió; después se aceptaron sus NC.
        $a = $this->ccf();
        $b = $this->ccf();
        app(CrearPpqDesdeSeguimiento::class)->crear($this->cliente, [$a->id, $b->id]);
        $a->refresh()->update(['presentacion_estado' => 'recibida']);
        $b->refresh()->update(['presentacion_estado' => 'recibida']);
        $this->travel(1)->minutes();
        [$pagada, $pagadaDoc] = $this->nc($a);
        $this->pagarPorTxt($pagadaDoc);
        [$pendiente] = $this->nc($b, '6.76');
        $usuario = $this->usuario();

        $this->assertSame([$pendiente->id], app(NcPosterioresLotePpq::class)->sueltasDelCliente($this->cliente)->pluck('id')->all());
        $this->actingAs($usuario)->get(route('cobros.index', ['cliente_id' => $this->cliente->id]))->assertOk()
            ->assertSee('ncPosteriores: 1', false)->assertDontSee($pagada->numero_control);
        $nuevo = $this->crearPpq($usuario, $this->ccf());
        $this->assertSame(0, $nuevo->items()->where('dte_id', $pagada->id)->count());
        $this->assertSame(1, $nuevo->items()->where('dte_id', $pendiente->id)->count());
    }

    public function test_la_nc_que_el_txt_devolvio_por_no_descontada_sigue_entrando(): void
    {
        $usuario = $this->usuario();
        $ccf = $this->ccf();
        [$nc, $ncDoc] = $this->nc($ccf, '3.39', ['tipo_nota_credito' => TipoNotaCredito::DevolucionProducto->value]);
        $lote = $this->crearPpq($usuario, $ccf);
        $ccf->refresh()->update(['presentacion_estado' => 'recibida']);
        $lote->update(['estado' => EstadoPpq::Enviado->value]);
        // El TXT paga el CCF completo: la NC no se descontó.
        $txt = "CODIGO_PROVEEDOR;NOMBRE;TIPO_DOCUMENTO;NUMERO_DOCUMENTO;FECHA_DOCUMENTO;VALOR\n"
            .'000123;TITULAR DE EJEMPLO;CF;'.str_replace('-', '', $ccf->numero_control).";10-SEP-26;100.00\n";
        $archivo = $this->actingAs($usuario)->revisarYAplicarTxt($this->cliente, [
            'archivo' => UploadedFile::fake()->createWithContent('pagos.txt', $txt),
        ])->assertOk()->viewData('archivos')[0];
        $this->actingAs($usuario)->post(route('cobros.pagos.reenviar', $this->cliente), [
            'hash' => $archivo['informe']['hash'], 'items' => [$lote->items()->where('dte_id', $nc->id)->sole()->id],
        ])->assertSessionHasNoErrors();
        $this->assertSame(EstadoPagoCobro::Pendiente, $ncDoc->refresh()->pago_estado);

        $nuevo = $this->crearPpq($usuario, $this->ccf());

        $this->assertSame(1, $nuevo->items()->where('dte_id', $nc->id)->count(), 'No se descontó: va en el próximo PPQ.');
    }

    public function test_completar_un_lote_editable_no_agrega_nc_posteriores_ya_pagadas(): void
    {
        $usuario = $this->usuario();
        $ccf = $this->ccf();
        $lote = $this->crearPpq($usuario, $ccf);
        [$pagada, $pagadaDoc] = $this->nc($ccf);
        $this->pagarPorTxt($pagadaDoc);

        $servicio = app(NcPosterioresLotePpq::class);
        $this->assertCount(0, $servicio->notas($lote));
        $this->actingAs($usuario)->get(route('ppq.lotes.show', $lote))->assertOk()->assertDontSeeText('Agregar NC nuevas');
        $this->post(route('ppq.lotes.agregar-nc', $lote))->assertSessionHas('status', 'Se agregaron 0 NC al PPQ.');

        // Ni al aceptarse en Hacienda con el pago ya registrado.
        $nueva = $this->dte('05', ['estado' => 'borrador', 'dte_relacionado_id' => $ccf->dte_id, 'total_pagar' => '6.76']);
        $nuevaDoc = CobroDocumento::create([
            'cliente_id' => $this->cliente->id, 'origen' => OrigenCobroDocumento::Dte->value, 'dte_id' => $nueva->id,
            'tipo_dte' => '05', 'numero_control' => $nueva->numero_control, 'fecha_emision' => '2026-09-10', 'monto' => '6.76',
        ]);
        $this->pagarPorTxt($nuevaDoc);
        DB::transaction(fn () => $nueva->update(['estado' => 'aceptado']));

        $this->assertSame(0, $lote->items()->whereIn('dte_id', [$pagada->id, $nueva->id])->count());
    }

    /**
     * El caso de las NC que entraron en un PPQ antes del arreglo: el portal las rechazó y el TXT
     * de ese PPQ llega sin su línea. Ya están pagadas: la pantalla no dice que «no se
     * descontaron» y «Dejar listos» no las manda al siguiente PPQ.
     */
    public function test_el_txt_no_ofrece_devolver_una_nc_que_ya_tiene_pago_registrado(): void
    {
        $usuario = $this->usuario();
        $ccf = $this->ccf();
        [$nc, $ncDoc] = $this->nc($ccf);
        $lote = $this->crearPpq($usuario, $ccf);   // entró con el pago todavía pendiente
        $this->pagarPorTxt($ncDoc);
        $ccf->refresh()->update(['presentacion_estado' => 'recibida']);
        $lote->update(['estado' => EstadoPpq::Enviado->value]);
        $txt = "CODIGO_PROVEEDOR;NOMBRE;TIPO_DOCUMENTO;NUMERO_DOCUMENTO;FECHA_DOCUMENTO;VALOR\n"
            .'000123;TITULAR DE EJEMPLO;CF;'.str_replace('-', '', $ccf->numero_control).";10-SEP-26;100.00\n";

        $respuesta = $this->actingAs($usuario)->revisarYAplicarTxt($this->cliente, [
            'archivo' => UploadedFile::fake()->createWithContent('pagos.txt', $txt),
        ])->assertOk();

        $archivo = $respuesta->viewData('archivos')[0];
        $itemNc = $lote->items()->where('dte_id', $nc->id)->sole();
        $this->assertSame([], $archivo['pendientes']['nc_no_descontadas']);
        $this->assertSame([$itemNc->id], collect($archivo['pendientes']['no_aplican'])->pluck('item.id')->all());
        $respuesta->assertSeeText('Calleja ya la descontó');
        $this->actingAs($usuario)->post(route('cobros.pagos.reenviar', $this->cliente), [
            'hash' => $archivo['informe']['hash'], 'items' => [$itemNc->id],
        ])->assertSessionHasErrors('items');
        $this->assertSame(1, $lote->items()->where('dte_id', $nc->id)->count(), 'La NC no sale del lote.');
        $this->assertFalse(CobroEvento::where('referencia_linea', 'like', 'txt-%-nc-%')->exists(), 'Sin «va en el siguiente PPQ».');
    }

    /** Con «Seleccionar todas las pendientes»: las lecturas del armado no crecen con los CCF. */
    public function test_armar_con_mas_ccf_no_suma_lecturas_por_cada_ccf(): void
    {
        $lecturas = function (int $cuantos): int {
            $this->cliente = $this->clienteDePrueba();
            $ids = [];
            for ($i = 0; $i < $cuantos; $i++) {
                $ccf = $this->ccf();
                $this->nc($ccf);
                $ids[] = $ccf->id;
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $lote = app(CrearPpqDesdeSeguimiento::class)->crear($this->cliente, $ids);
            DB::disableQueryLog();
            $this->assertSame($cuantos * 2, $lote->items()->count(), 'Cada CCF con su NC.');

            return collect(DB::getQueryLog())->filter(fn (array $q) => str_starts_with(strtolower(ltrim($q['query'])), 'select'))->count();
        };

        $lecturas(1);   // con otro PPQ ya armado antes, como en el uso real
        $this->assertSame($lecturas(2), $lecturas(6));
    }

    /**
     * Formato NETO: el TXT pagó el CCF menos su NC en una sola línea. Aunque ese lote se borre
     * después, la NC ya se descontó y no vuelve con su CCF en otro lote.
     */
    public function test_la_nc_que_el_txt_neto_ya_desconto_no_vuelve_aunque_se_borre_el_lote(): void
    {
        [$ccf, $nc] = $this->ncDescontadaEnNetoDeLoteBorrado($this->usuario());
        $otro = $this->loteAMano('Otro de prueba');
        $otro->items()->create(['dte_id' => $ccf->dte_id, 'origen' => 'local', 'numero_control' => $ccf->numero_control,
            'tipo_dte' => '03', 'fecha_documento' => '2026-09-10', 'sin_albaran' => true, 'monto_dte' => '100.00']);

        $this->assertCount(0, app(NcPosterioresLotePpq::class)->notas($otro));
        $this->assertSame(0, app(NcPosterioresLotePpq::class)->agregar($otro));
        $this->assertSame(0, $otro->items()->where('dte_id', $nc->id)->count());
    }

    /** El TXT neto pagó el CCF menos su NC y después se borró ese lote: sus renglones quedan. */
    private function ncDescontadaEnNetoDeLoteBorrado(User $usuario): array
    {
        $ccf = $this->ccf();
        $nc = $this->dte('05', ['dte_relacionado_id' => $ccf->dte_id, 'total_pagar' => '3.39',
            'tipo_nota_credito' => TipoNotaCredito::DevolucionProducto->value]);
        $lote = $this->crearPpq($usuario, $ccf);
        $ccf->refresh()->update(['presentacion_estado' => 'recibida']);
        $lote->update(['estado' => EstadoPpq::Enviado->value]);
        $txt = "CODIGO_PROVEEDOR;NOMBRE;TIPO_DOCUMENTO;NUMERO_DOCUMENTO;FECHA_DOCUMENTO;VALOR\n"
            .'000123;TITULAR DE EJEMPLO;CF;'.str_replace('-', '', $ccf->numero_control).";10-SEP-26;96.61\n";
        $this->actingAs($usuario)->revisarYAplicarTxt($this->cliente, [
            'archivo' => UploadedFile::fake()->createWithContent('pagos.txt', $txt),
        ])->assertOk();
        $this->assertSame(EstadoPagoCobro::Pagado, $ccf->refresh()->pago_estado);
        $lote->delete();   // como un lote viejo borrado: sus renglones quedan

        return [$ccf, $nc];
    }

    /** Un PPQ armado a mano, para agregarle documentos desde la búsqueda. */
    private function loteAMano(string $referencia = 'Lote de prueba'): PpqLote
    {
        return PpqLote::create(['referencia' => $referencia, 'fecha' => today(), 'estado' => 'borrador', 'cliente_id' => $this->cliente->id]);
    }

    /** Lo que manda el botón de la búsqueda: un DTE local (`dte_id`) o un correo (`origen` gmail). */
    private function agregarAMano(User $usuario, PpqLote $lote, array $datos): TestResponse
    {
        return $this->actingAs($usuario)->from(route('ppq.index'))->post(route('ppq.lotes.items.store', $lote), $datos)
            ->assertRedirect(route('ppq.index'));
    }

    /** Un segundo TXT trajo el mismo pago: queda en revisión y todavía no cuenta. */
    private function pagoEnRevision(CobroDocumento $doc): void
    {
        CobroEvento::create(['cobro_documento_id' => $doc->id, 'tipo' => 'pago', 'origen' => 'txt',
            'estado' => EstadoEventoCobro::EnRevision->value, 'monto' => $doc->monto, 'fecha' => '2026-12-04',
            'evidencia_nombre' => 'otro-de-prueba.txt']);
        $doc->recalcularPago();
        $this->assertSame(EstadoPagoCobro::Pendiente, $doc->refresh()->pago_estado);
    }

    /** Una NC del sistema anterior: sin DTE local, solo su documento en Cobros. */
    private function ncSinDteLocal(string $numero, string $monto): CobroDocumento
    {
        return CobroDocumento::create(['cliente_id' => $this->cliente->id, 'origen' => OrigenCobroDocumento::Gmail->value,
            'dte_id' => null, 'tipo_dte' => '05', 'numero_control' => $numero, 'fecha_emision' => '2026-09-10', 'monto' => $monto]);
    }

    /**
     * La NC y su CCF viajaron como renglones de Gmail, sin `dte_id`, y el TXT neto pagó el CCF
     * menos la NC. La NC no trae línea propia y su documento en Cobros sigue pendiente, pero ya
     * se descontó: el TXT no la da por no descontada y no vuelve a entrar por ninguna vía.
     */
    public function test_la_nc_que_viajo_por_gmail_y_el_txt_neto_desconto_no_vuelve_a_entrar(): void
    {
        $usuario = $this->usuario();
        $ccf = $this->ccf();
        [$nc, $ncDoc] = $this->nc($ccf, '3.39', ['tipo_nota_credito' => TipoNotaCredito::DevolucionProducto->value]);
        $lote = $this->loteAMano('Lote de prueba por correo');
        foreach ([[$ccf->numero_control, '03', '100.00'], [$nc->numero_control, '05', '3.39']] as [$numero, $tipo, $monto]) {
            $this->agregarAMano($usuario, $lote, ['origen' => 'gmail', 'numero_control' => str_replace('-', '', $numero),
                'tipo_dte' => $tipo, 'fecha_documento' => '2026-09-10', 'monto_dte' => $monto, 'sin_albaran' => '1'])
                ->assertSessionHas('status');
        }
        $this->assertSame(0, $lote->items()->whereNotNull('dte_id')->count(), 'Los dos sin DTE vinculado, como los de Gmail.');
        $ccf->refresh()->update(['presentacion_estado' => 'recibida']);
        $lote->update(['estado' => EstadoPpq::Enviado->value]);
        $txt = "CODIGO_PROVEEDOR;NOMBRE;TIPO_DOCUMENTO;NUMERO_DOCUMENTO;FECHA_DOCUMENTO;VALOR\n"
            .'000123;TITULAR DE EJEMPLO;CF;'.str_replace('-', '', $ccf->numero_control).";10-SEP-26;96.61\n";

        $archivo = $this->actingAs($usuario)->revisarYAplicarTxt($this->cliente, [
            'archivo' => UploadedFile::fake()->createWithContent('pagos.txt', $txt),
        ])->assertOk()->viewData('archivos')[0];

        $this->assertSame(EstadoPagoCobro::Pendiente, $ncDoc->refresh()->pago_estado, 'Sin línea propia en el TXT.');
        $this->assertSame([], $archivo['pendientes']['nc_no_descontadas'], 'El TXT no la da por no descontada.');
        $this->assertSame('descontada', collect(app(EstadoCobroDesdeInicio::class)->generar($this->cliente)['nc'])
            ->firstWhere(fn ($fila) => $fila['nc']->id === $nc->id)['estado'], 'Ni el Excel «desde inicio».');
        $otro = $this->loteAMano('Otro de prueba');
        $mensaje = 'Esa nota de crédito ya la descontó Calleja en un pago: no se puede presentar otra vez.';
        $this->agregarAMano($usuario, $otro, ['origen' => 'gmail', 'numero_control' => $nc->numero_control, 'tipo_dte' => '05',
            'fecha_documento' => '2026-09-10', 'monto_dte' => '3.39', 'sin_albaran' => '1'])->assertSessionHas('error', $mensaje);
        $this->agregarAMano($usuario, $otro, ['dte_id' => $nc->id, 'sin_albaran' => '1'])->assertSessionHas('error', $mensaje);
        $this->assertSame(0, $otro->items()->count());
        $otro->items()->create(['dte_id' => $ccf->dte_id, 'origen' => 'local', 'numero_control' => $ccf->numero_control,
            'tipo_dte' => '03', 'fecha_documento' => '2026-09-10', 'sin_albaran' => true, 'monto_dte' => '100.00']);
        $this->assertCount(0, app(NcPosterioresLotePpq::class)->notas($otro), 'Ni como NC nueva del lote.');
    }

    /** La búsqueda hace la misma pregunta que el alta: no ofrece un botón que el servidor rechaza. */
    public function test_la_busqueda_no_ofrece_agregar_una_nc_ya_descontada_o_con_pago_en_revision(): void
    {
        $usuario = $this->usuario();
        [$pagada, $pagadaDoc] = $this->nc($this->ccf());
        $this->pagarPorTxt($pagadaDoc);
        [$enRevision, $enRevisionDoc] = $this->nc($this->ccf(), '6.76');
        $this->pagoEnRevision($enRevisionDoc);
        [$pendiente] = $this->nc($this->ccf(), '2.00');
        $this->loteAMano();
        $buscar = fn (Dte $nc) => $this->actingAs($usuario)->get(route('ppq.index', ['q' => $nc->numero_control, 'tipo' => '05']))
            ->assertOk()->assertSee($nc->numero_control, false);

        $buscar($pagada)->assertSeeText('No disponible para PPQ')
            ->assertSeeText('Esta nota de crédito ya la descontó Calleja en un pago: no se puede presentar otra vez.')
            ->assertDontSeeText('Agregar NC al PPQ (resta)');
        $buscar($enRevision)->assertSeeText('No disponible para PPQ')
            ->assertSeeText('Esta nota de crédito tiene un pago en revisión: hay que decidir ese pago en Cobros primero.')
            ->assertDontSeeText('Agregar NC al PPQ (resta)');
        $buscar($pendiente)->assertDontSeeText('No disponible para PPQ')->assertSeeText('Agregar NC al PPQ (resta)');
    }

    public function test_agregar_a_mano_una_nc_ya_pagada_se_rechaza_sin_escribir_nada(): void
    {
        $usuario = $this->usuario();
        [$nc, $ncDoc] = $this->nc($this->ccf());
        $this->pagarPorTxt($ncDoc);
        $lote = $this->loteAMano();

        $this->agregarAMano($usuario, $lote, ['dte_id' => $nc->id, 'numero_albaran' => 'AC02/0017/00/9001',
            'fecha_albaran' => '2026-09-05', 'monto_albaran' => '11.27'])
            ->assertSessionHas('error', 'Esa nota de crédito ya la descontó Calleja en un pago: no se puede presentar otra vez.');

        $this->assertSame(0, $lote->items()->count());
        $this->assertSame(0, PpqAlbaran::where('numero_albaran', 'AC02/0017/00/9001')->count(), 'Ni el albarán: se rechaza antes de escribir.');
    }

    public function test_agregar_a_mano_una_nc_descontada_en_el_neto_de_un_lote_borrado_se_rechaza(): void
    {
        $usuario = $this->usuario();
        [, $nc] = $this->ncDescontadaEnNetoDeLoteBorrado($usuario);
        $lote = $this->loteAMano('Otro de prueba');
        $mensaje = 'Esa nota de crédito ya la descontó Calleja en un pago: no se puede presentar otra vez.';

        $this->agregarAMano($usuario, $lote, ['dte_id' => $nc->id, 'sin_albaran' => '1'])->assertSessionHas('error', $mensaje);
        // Su número, como si llegara por correo: es la misma NC.
        $this->agregarAMano($usuario, $lote, ['origen' => 'gmail', 'numero_control' => str_replace('-', '', $nc->numero_control),
            'tipo_dte' => '05', 'fecha_documento' => '2026-09-10', 'monto_dte' => '3.39', 'sin_albaran' => '1'])
            ->assertSessionHas('error', $mensaje);

        $this->assertSame(0, $lote->items()->count());
    }

    public function test_por_gmail_una_nc_ya_pagada_se_rechaza_sin_escribir_nada(): void
    {
        $usuario = $this->usuario();
        $this->pagarPorTxt($this->ncSinDteLocal('DTE05M001P001000000000000321', '4.52'));
        $lote = $this->loteAMano();

        $this->agregarAMano($usuario, $lote, ['origen' => 'gmail', 'numero_control' => 'DTE-05-M001P001-000000000000321',
            'tipo_dte' => '05', 'fecha_documento' => '2026-09-10', 'monto_dte' => '4.52',
            'numero_albaran' => 'AC02/0017/00/9002', 'monto_albaran' => '4.52'])
            ->assertSessionHas('error', 'Esa nota de crédito ya la descontó Calleja en un pago: no se puede presentar otra vez.');

        $this->assertSame(0, $lote->items()->count());
        $this->assertSame(0, PpqAlbaran::where('numero_albaran', 'AC02/0017/00/9002')->count());
    }

    public function test_una_nc_con_pago_en_revision_no_se_ofrece_ni_se_agrega_a_mano(): void
    {
        $usuario = $this->usuario();
        $ccf = $this->ccf();
        [$nc, $ncDoc] = $this->nc($ccf);
        $this->pagoEnRevision($ncDoc);
        $this->pagoEnRevision($this->ncSinDteLocal('DTE05M001P001000000000000322', '2.10'));
        $mensaje = 'Esa nota de crédito tiene un pago en revisión: hay que decidir ese pago en Cobros primero.';

        $lote = $this->crearPpq($usuario, $ccf);
        $this->assertSame([$ccf->dte_id], $lote->items()->pluck('dte_id')->all(), 'Al armar desde Cobros no entra.');
        $this->assertCount(0, app(NcPosterioresLotePpq::class)->notas($lote), 'Ni como NC nueva del lote.');

        $this->agregarAMano($usuario, $lote, ['dte_id' => $nc->id, 'sin_albaran' => '1'])->assertSessionHas('error', $mensaje);
        $this->agregarAMano($usuario, $lote, ['origen' => 'gmail', 'numero_control' => 'DTE-05-M001P001-000000000000322',
            'tipo_dte' => '05', 'fecha_documento' => '2026-09-10', 'monto_dte' => '2.10', 'sin_albaran' => '1'])
            ->assertSessionHas('error', $mensaje);

        $this->assertSame(1, $lote->items()->count());
    }

    public function test_una_nc_pendiente_sigue_entrando_a_mano_y_por_gmail(): void
    {
        $usuario = $this->usuario();
        [$nc] = $this->nc($this->ccf());
        $this->ncSinDteLocal('DTE05M001P001000000000000323', '1.50');
        $lote = $this->loteAMano();

        $this->agregarAMano($usuario, $lote, ['dte_id' => $nc->id, 'numero_albaran' => 'AC02/0017/00/9003',
            'fecha_albaran' => '2026-09-05', 'monto_albaran' => '11.27'])
            ->assertSessionHas('status', 'NC (resta) agregado al lote.');
        $this->agregarAMano($usuario, $lote, ['origen' => 'gmail', 'numero_control' => 'DTE-05-M001P001-000000000000323',
            'tipo_dte' => '05', 'fecha_documento' => '2026-09-10', 'monto_dte' => '1.50', 'sin_albaran' => '1'])
            ->assertSessionHas('status', 'NC (resta) agregado al PPQ sin albarán.');

        $this->assertSame(2, $lote->items()->where('tipo_dte', '05')->count());
        $this->assertSame(1, PpqAlbaran::where('numero_albaran', 'AC02/0017/00/9003')->count());
    }

    /** La regla de los CCF no cambia: a mano entran como antes, con pago o con un pago en revisión. */
    public function test_un_ccf_con_pago_o_en_revision_se_agrega_a_mano_como_antes(): void
    {
        $usuario = $this->usuario();
        $pagado = $this->ccf();
        $this->pagarPorTxt($pagado);
        $enRevision = $this->ccf();
        $this->pagoEnRevision($enRevision);
        $lote = $this->loteAMano();

        $this->agregarAMano($usuario, $lote, ['dte_id' => $pagado->dte_id, 'sin_albaran' => '1'])
            ->assertSessionHas('status', 'CCF agregado al lote sin albarán.');
        $this->agregarAMano($usuario, $lote, ['origen' => 'gmail', 'numero_control' => $enRevision->numero_control,
            'tipo_dte' => '03', 'fecha_documento' => '2026-09-10', 'monto_dte' => '100.00', 'sin_albaran' => '1'])
            ->assertSessionHas('status', 'CCF agregado al PPQ sin albarán.');

        $this->assertSame(2, $lote->items()->where('tipo_dte', '03')->count());
    }
}

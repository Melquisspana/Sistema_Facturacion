<?php

namespace Tests\Feature\Ppq;

use App\Enums\Cobros\EstadoEventoCobro;
use App\Enums\Cobros\EstadoPresentacionCobro;
use App\Enums\Cobros\EstadoVinculacionAlbaran;
use App\Enums\Cobros\OrigenCobroDocumento;
use App\Enums\Cobros\TipoEventoCobro;
use App\Enums\EstadoPpq;
use App\Enums\RolSistema;
use App\Models\Cliente;
use App\Models\ClientePerfilDocumento;
use App\Models\Cobros\CobroDocumento;
use App\Models\Cobros\CobroEvento;
use App\Models\Dte;
use App\Models\DteAlbaran;
use App\Models\NcExportacion;
use App\Models\NcExportacionItem;
use App\Models\PpqAlbaran;
use App\Models\PpqConciliacion;
use App\Models\PpqLote;
use App\Models\User;
use App\Services\Dte\PerfilDocumentoResolver;
use App\Services\Ppq\EstadoRealLotePpq;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\PreparaEmisorDte;
use Tests\TestCase;

/**
 * «Eliminar lote» en cualquier momento, menos con pagos o con el TXT de pagos subido
 * (Melqui, 14/12/2026). El caso real: el cliente rechazó un PPQ ya presentado, con su reporte
 * del caso cargado; al eliminarlo, todos sus documentos vuelven a «por presentar» para armar
 * otro, el registro del caso queda anulado (no se borra) y el archivo de NC no se repite.
 * Datos inventados.
 */
class PpqEliminarLotePresentadoTest extends TestCase
{
    use PreparaEmisorDte;
    use RefreshDatabase;

    private const MOTIVO = 'El cliente rechazó el PPQ; se presenta uno nuevo completo';

    private Cliente $cliente;

    private $estab = null;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake((string) config('dte.storage.disk', 'local'));

        $this->cliente = Cliente::factory()->contribuyente()->create(['nombre' => 'Cliente de prueba']);
        ClientePerfilDocumento::create(['cliente_id' => $this->cliente->id, 'activo' => true, 'codigo_proveedor' => '000123',
            'formato_export' => 'carga_masiva_nc_v1', 'exige_albaran_en_nc' => false, 'tolerancia_albaran' => 0]);
        app(PerfilDocumentoResolver::class)->olvidar();
        config(['ppq.cliente_default_id' => (string) $this->cliente->id]);
    }

    private function usuario(RolSistema $rol = RolSistema::Facturacion): User
    {
        return User::factory()->create()->assignRole($rol->value);
    }

    private function dte(string $tipo, array $extra = []): Dte
    {
        $this->estab ??= $this->crearEmisorDte()['estab'];
        $this->n++;

        return Dte::create($extra + [
            'establecimiento_id' => $this->estab->id, 'tipo_dte' => $tipo, 'estado' => 'aceptado', 'ambiente' => '01',
            'cliente_id' => $this->cliente->id,
            'numero_control' => 'DTE-'.$tipo.'-M001P002-'.str_pad((string) (900 + $this->n), 15, '0', STR_PAD_LEFT),
            'codigo_generacion' => strtoupper(Str::uuid()->toString()),
            'sello_recepcion' => '2026SELLOPRUEBA'.Str::random(8), 'fecha_procesamiento_mh' => now(),
            'fecha_emision' => '2026-09-10', 'hora_emision' => '08:00:00', 'total_pagar' => '100.00',
            'numero_orden_compra' => '2609001900'.str_pad((string) $this->n, 4, '0', STR_PAD_LEFT),
        ]);
    }

    private function ccf(): CobroDocumento
    {
        $dte = $this->dte('03');
        $doc = CobroDocumento::create([
            'cliente_id' => $this->cliente->id, 'origen' => OrigenCobroDocumento::Dte->value, 'dte_id' => $dte->id,
            'tipo_dte' => '03', 'numero_control' => $dte->numero_control, 'fecha_emision' => '2026-09-10', 'monto' => '100.00',
        ]);
        $albaran = PpqAlbaran::create(['numero_albaran' => 'AC01/0017/00/'.(8000 + $doc->id), 'tipo_codigo' => 'AC01',
            'fecha_albaran' => '2026-09-05', 'monto_albaran' => '100.00', 'sala_codigo' => '0017',
            'numero_orden_compra' => $dte->numero_orden_compra]);
        $doc->forceFill(['ppq_albaran_id' => $albaran->id, 'vinculacion_estado' => EstadoVinculacionAlbaran::Vinculado->value])->save();

        return $doc;
    }

    /** La NC del CCF, con su albarán y su documento en Cobros. */
    private function nc(CobroDocumento $ccf): array
    {
        $nc = $this->dte('05', ['dte_relacionado_id' => $ccf->dte_id, 'total_pagar' => '12.34']);
        DteAlbaran::create(['dte_id' => $nc->id, 'numero_canonico' => 'AC04/0017/00/'.(4000 + $this->n), 'tipo_codigo' => 'AC04',
            'sala_codigo' => '0017', 'numero' => (string) (4000 + $this->n), 'fecha' => '2026-09-01', 'total' => '12.34']);
        $doc = CobroDocumento::create([
            'cliente_id' => $this->cliente->id, 'origen' => OrigenCobroDocumento::Dte->value, 'dte_id' => $nc->id,
            'tipo_dte' => '05', 'numero_control' => $nc->numero_control, 'fecha_emision' => '2026-09-10', 'monto' => '12.34',
        ]);

        return [$nc, $doc];
    }

    private function crearPpq(User $usuario, CobroDocumento ...$docs)
    {
        return $this->actingAs($usuario)->from(route('cobros.index', ['cliente_id' => $this->cliente->id]))
            ->post(route('cobros.ppq.crear', $this->cliente), ['documentos' => array_map(fn ($d) => $d->id, $docs)]);
    }

    private function cargarNcAlPortal(User $usuario, PpqLote $lote): void
    {
        $this->actingAs($usuario)->post(route('ppq.lotes.archivo-nc', $lote))->assertOk();
        $formato = NcExportacion::latest('id')->firstOrFail();
        $this->actingAs($usuario)->post(route('ppq.nc-exportaciones.presentar', $formato), ['presentada_en' => today()->toDateString()])
            ->assertSessionHas('status');
    }

    /** El reporte del caso como lo da el portal: «CASO n» en A1 y una fila por documento registrado. */
    private function reporteCaso(string $caso, CobroDocumento ...$registrados): UploadedFile
    {
        $libro = new Spreadsheet;
        $hoja = $libro->getActiveSheet();
        $hoja->setCellValue('A1', "CASO {$caso} \nTitular de Ejemplo (000123)");
        $hoja->fromArray(['SALA', 'NUMERO ALBARAN', 'TIPO', 'AÑO', 'MES', 'FECHA', 'MONTO', 'CODIGO', 'DTE', 'MONTO DOC', 'ESTADO', 'PLAZO'], null, 'A2');
        foreach (array_values($registrados) as $i => $doc) {
            $hoja->fromArray(['0017', '5131', 'AC01', '26', '09', '10/09/2026', '1', 'X', str_replace('-', '', $doc->numero_control), '1', 'REGISTRADO', 'CREDITO'], null, 'A'.($i + 3));
        }
        $ruta = tempnam(sys_get_temp_dir(), 'caso').'.xls';
        (new Xls($libro))->save($ruta);

        return new UploadedFile($ruta, 'caso.xls', null, null, true);
    }

    private function cargarReporte(User $usuario, PpqLote $lote, string $caso, CobroDocumento ...$registrados)
    {
        return $this->actingAs($usuario)->from(route('ppq.lotes.show', $lote))
            ->post(route('ppq.lotes.reporte-caso', $lote), ['reporte' => $this->reporteCaso($caso, ...$registrados)]);
    }

    private function eliminar(User $usuario, PpqLote $lote, ?string $motivo = self::MOTIVO)
    {
        return $this->actingAs($usuario)->from(route('ppq.lotes.show', $lote))
            ->delete(route('ppq.lotes.destroy', $lote), $motivo === null ? [] : ['motivo' => $motivo]);
    }

    /**
     * Como en la oficina: PPQ armado desde Cobros con a, b, c y la NC de a; el archivo de NC
     * cargado al portal; el reporte del caso 25459 registra a, b y la NC, y devuelve c.
     */
    private function escenario(): array
    {
        $oficina = $this->usuario();
        $a = $this->ccf();
        $b = $this->ccf();
        $c = $this->ccf();
        [$ncDte, $ncDoc] = $this->nc($a);
        $this->crearPpq($oficina, $a, $b, $c)->assertSessionHasNoErrors();
        $lote = PpqLote::sole();
        $this->cargarNcAlPortal($oficina, $lote);
        $this->travel(1)->seconds();
        $this->cargarReporte($oficina, $lote, '25459', $a, $b, $ncDoc)->assertSessionHasNoErrors();
        $this->assertSame(EstadoPresentacionCobro::Recibida, $a->fresh()->presentacion_estado);
        $this->assertSame(EstadoPresentacionCobro::SinPresentar, $c->fresh()->presentacion_estado);
        $this->assertSame(3, $lote->items()->count(), 'quedan a, b y la NC; c salió por el caso');

        return [$oficina, $lote->fresh(), $a, $b, $c, $ncDte, $ncDoc];
    }

    /** Nada cambió: el lote sigue, los documentos siguen recibidos y el caso sigue vigente. */
    private function assertNadaCambio(PpqLote $lote, CobroDocumento ...$recibidos): void
    {
        $this->assertNotSoftDeleted($lote);
        foreach ($recibidos as $doc) {
            $this->assertSame(EstadoPresentacionCobro::Recibida, $doc->fresh()->presentacion_estado);
            $this->assertSame(0, $doc->eventos()->where('referencia_linea', "ppq-{$lote->id}-borrado")->count());
        }
        $this->assertSame(0, CobroEvento::where('estado', EstadoEventoCobro::Descartado->value)->count());
        $this->assertFalse(Activity::where('description', 'ppq.lote_eliminado')->exists());
    }

    public function test_eliminar_un_ppq_presentado_devuelve_todo_a_por_presentar_y_se_arma_otro_sin_repetir_el_archivo_de_nc(): void
    {
        $this->travelTo(now()->startOfDay()->setTime(9, 0));
        $diaDelCaso = today()->toDateString();
        [$oficina, $lote, $a, $b, $c, $ncDte, $ncDoc] = $this->escenario();
        $exportadas = NcExportacionItem::count();
        $formatos = NcExportacion::count();
        $cargaAlPortal = NcExportacion::sole()->presentada_en;
        $eventosAntes = CobroEvento::count();
        $cAntes = $c->fresh();

        $this->eliminar($oficina, $lote)->assertSessionHasNoErrors()->assertRedirect(route('ppq.lotes.index'))
            ->assertSessionHas('status', fn ($mensaje) => str_contains($mensaje, '2 CCF y 1 NC volvieron a por presentar')
                && str_contains($mensaje, 'caso 25459'));

        $this->assertSoftDeleted($lote);
        foreach ([$a, $b, $ncDoc] as $doc) {
            $doc = $doc->fresh();
            $this->assertSame(EstadoPresentacionCobro::SinPresentar, $doc->presentacion_estado);
            $recibido = $doc->eventos()->where('tipo', TipoEventoCobro::Recibido->value)->where('referencia_linea', 'caso-25459')->sole();
            $this->assertSame(EstadoEventoCobro::Descartado, $recibido->estado, 'el registro del caso queda anulado, no se borra');
            $this->assertSame($oficina->id, (int) $recibido->resuelto_por);
            $this->assertNotNull($recibido->resuelto_en);
            $this->assertStringContainsString(self::MOTIVO, (string) $recibido->estado_motivo);
            $nota = $doc->eventos()->where('tipo', TipoEventoCobro::Nota->value)->where('referencia_linea', "ppq-{$lote->id}-borrado")->sole();
            $this->assertStringContainsString(self::MOTIVO, $nota->detalle);
            $this->assertSame(self::MOTIVO, $nota->datos['motivo']);
            $this->assertSame('25459', $nota->datos['caso']);
        }
        $this->assertSame($eventosAntes + 3, CobroEvento::count(), 'solo se agregan las tres notas; ningún evento se borra');

        // Lo que ya había salido por el caso no se toca.
        $cDespues = $c->fresh();
        $this->assertSame(EstadoPresentacionCobro::SinPresentar, $cDespues->presentacion_estado);
        $this->assertEquals($cAntes->updated_at, $cDespues->updated_at);
        $this->assertSame(0, $c->eventos()->where('referencia_linea', "ppq-{$lote->id}-borrado")->count());
        $this->assertSame(1, $c->eventos()->where('referencia_linea', 'caso-25459-fuera')->count());

        // El archivo de NC no se toca: las NC siguen exportadas y su carga al portal, igual.
        $this->assertSame($exportadas, NcExportacionItem::count());
        $this->assertEquals($cargaAlPortal, NcExportacion::sole()->presentada_en);

        $lotePapelera = PpqLote::withTrashed()->find($lote->id);
        $this->assertStringContainsString(self::MOTIVO, $lotePapelera->observaciones);
        $actividad = Activity::where('description', 'ppq.lote_eliminado')->sole();
        $this->assertSame($oficina->id, (int) $actividad->causer_id);
        $this->assertSame(self::MOTIVO, $actividad->properties['motivo']);
        $this->assertSame(['25459'], $actividad->properties['casos']);
        $this->assertCount(3, $actividad->properties['eventos_descartados']);

        // Días después se arma el PPQ nuevo desde Cobros: entran los tres y la NC sola, el
        // archivo de NC no se repite y la fecha del lote nuevo no es la del caso anulado.
        $this->travel(5)->days();
        $this->crearPpq($oficina, $a, $b, $c)->assertSessionHasNoErrors();
        $nuevo = PpqLote::latest('id')->firstOrFail();
        $this->assertNotSame($lote->id, $nuevo->id);
        $this->assertSame(3, $nuevo->items()->where('tipo_dte', '03')->count());
        $this->assertSame(1, $nuevo->items()->where('tipo_dte', '05')->where('dte_id', $ncDte->id)->count());
        $this->actingAs($oficina)->post(route('ppq.lotes.archivo-nc', $nuevo))->assertOk();
        $this->assertSame($formatos, NcExportacion::count());
        $this->assertSame($exportadas, NcExportacionItem::count());

        $this->actingAs($oficina)->post(route('ppq.lotes.marcar-presentado', $nuevo), ['fecha' => today()->toDateString()])
            ->assertSessionHas('status');
        $fecha = app(EstadoRealLotePpq::class)->calcular(collect([$nuevo->fresh()]))[$nuevo->id]['fecha'];
        $this->assertNotSame($diaDelCaso, $fecha->toDateString());
        $this->assertSame(today()->toDateString(), $fecha->toDateString());
    }

    public function test_un_ppq_presentado_sin_motivo_no_se_elimina_y_nada_cambia(): void
    {
        [$oficina, $lote, $a, $b, , , $ncDoc] = $this->escenario();

        $this->eliminar($oficina, $lote, null)->assertRedirect(route('ppq.lotes.show', $lote))->assertSessionHasErrors('motivo');
        $this->eliminar($oficina, $lote, 'no')->assertSessionHasErrors('motivo');
        $this->eliminar($oficina, $lote, str_repeat('x', 501))->assertSessionHasErrors('motivo');

        $this->assertNadaCambio($lote, $a, $b, $ncDoc);
    }

    public function test_con_pagos_con_el_txt_subido_o_con_otro_recibido_no_se_elimina_y_nada_cambia(): void
    {
        [$oficina, $lote, $a, $b] = $this->escenario();

        foreach (['parcial', 'diferencia', 'pagado'] as $pago) {
            $a->fresh()->forceFill(['pago_estado' => $pago])->save();
            $this->eliminar($oficina, $lote)->assertRedirect(route('ppq.lotes.show', $lote))
                ->assertSessionHas('error', fn ($m) => str_starts_with($m, 'Este PPQ ya no se elimina:') && str_contains($m, 'pago'));
        }
        $a->fresh()->forceFill(['pago_estado' => 'pendiente'])->save();
        $this->assertNadaCambio($lote, $a, $b);

        $lote->update(['estado' => EstadoPpq::Pagado]);
        $this->eliminar($oficina, $lote)->assertSessionHas('error', 'Este PPQ ya no se elimina: ya tiene pagos registrados.');
        $lote->update(['estado' => EstadoPpq::Enviado]);

        // El TXT de pagos subido: la corrida guardada, o un renglón con cobro.
        $corrida = PpqConciliacion::create(['ppq_lote_id' => $lote->id, 'origen' => 'txt', 'archivo_nombre' => 'pagos.txt',
            'archivo_hash' => hash('sha256', 'pagos de prueba'), 'archivo_path' => 'ppq/conciliaciones/prueba.txt']);
        $this->eliminar($oficina, $lote)->assertSessionHas('error', 'Este PPQ ya no se elimina: ya se le subió un TXT de pagos.');
        PpqConciliacion::whereKey($corrida->id)->delete();
        $item = $lote->items()->where('dte_id', $b->dte_id)->sole();
        $item->update(['conciliacion_estado' => 'pagado', 'monto_pagado' => '100.00', 'fecha_pago' => '2026-09-20', 'conciliado_en' => now()]);
        $this->eliminar($oficina, $lote)->assertSessionHas('error', 'Este PPQ ya no se elimina: ya se le subió un TXT de pagos.');
        $item->update(['conciliacion_estado' => 'pendiente', 'monto_pagado' => null, 'fecha_pago' => null, 'conciliado_en' => null]);

        // Otra constancia de recibido que no es de este lote (el acuse de un quedan de Cobros).
        CobroEvento::create(['cobro_documento_id' => $b->id, 'tipo' => 'recibido', 'origen' => 'manual',
            'referencia_linea' => 'ref-PRUEBA-1', 'fecha' => today(), 'datos' => []]);
        $this->eliminar($oficina, $lote)->assertSessionHas('error', fn ($m) => str_contains($m, 'ref-PRUEBA-1'));

        $this->assertNadaCambio($lote, $a, $b);
    }

    /** Quien solo consulta PPQ (Contabilidad, Jefatura) no lo elimina: 403 y nada cambia. */
    public function test_sin_permiso_de_gestionar_ppq_da_403_y_nada_cambia(): void
    {
        [, $lote, $a, $b] = $this->escenario();

        foreach ([RolSistema::Contabilidad, RolSistema::Jefatura] as $rol) {
            $this->eliminar($this->usuario($rol), $lote)->assertForbidden();
        }

        $this->assertNadaCambio($lote, $a, $b);
    }

    /** Doble clic en «Sí, eliminar»: el segundo da 404 y no cambia nada más. */
    public function test_doble_clic_elimina_una_sola_vez(): void
    {
        [$oficina, $lote, $a] = $this->escenario();

        $this->eliminar($oficina, $lote)->assertRedirect(route('ppq.lotes.index'));
        $eventos = CobroEvento::count();
        $this->eliminar($oficina, $lote)->assertNotFound();

        $this->assertSame($eventos, CobroEvento::count());
        $this->assertSame(1, Activity::where('description', 'ppq.lote_eliminado')->count());
        $this->assertSame(1, $a->fresh()->eventos()->where('referencia_linea', "ppq-{$lote->id}-borrado")->count());
    }

    /** La ficha usa la misma regla: en un presentado, el botón con su diálogo; con pagos, el porqué. */
    public function test_la_ficha_ofrece_eliminar_con_motivo_y_explica_el_freno(): void
    {
        [$oficina, $lote, $a] = $this->escenario();

        $this->actingAs($oficina)->get(route('ppq.lotes.show', $lote))->assertOk()
            ->assertSee('Eliminar lote')
            ->assertSee('name="motivo"', false)
            ->assertSee('2 CCF y 1 NC vuelven a «por presentar»', false)
            ->assertSee('El registro del caso 25459 queda anulado', false)
            ->assertSee('El archivo de NC no se repite', false);
        $this->actingAs($this->usuario(RolSistema::Contabilidad))->get(route('ppq.lotes.show', $lote))->assertOk()
            ->assertDontSee('Eliminar lote')->assertDontSee('name="motivo"', false);

        $a->fresh()->forceFill(['pago_estado' => 'pagado'])->save();
        $this->actingAs($oficina)->get(route('ppq.lotes.show', $lote))->assertOk()
            ->assertDontSee('Eliminar lote')->assertDontSee('name="motivo"', false)
            ->assertSee('Este PPQ ya no se elimina: ya tiene pagos registrados.');
    }
}

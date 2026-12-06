<?php

namespace Tests\Feature\Cobros;

use App\Enums\Cobros\EstadoPagoCobro;
use App\Enums\Cobros\EstadoPresentacionCobro;
use App\Enums\Cobros\EstadoVinculacionAlbaran;
use App\Enums\Cobros\OrigenCobroDocumento;
use App\Enums\EstadoPpq;
use App\Enums\PermisoSistema;
use App\Enums\RolSistema;
use App\Enums\TipoNotaCredito;
use App\Models\Cliente;
use App\Models\ClientePerfilDocumento;
use App\Models\Cobros\CobroDocumento;
use App\Models\Dte;
use App\Models\PpqAlbaran;
use App\Models\PpqLote;
use App\Models\User;
use App\Services\Cobros\CrearPpqDesdeSeguimiento;
use App\Services\Cobros\EstadoCobroDesdeInicio;
use App\Services\Dte\PerfilDocumentoResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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
 * El cliente manda el TXT de pagos en dos formatos: la línea CF por el total con la NC en su
 * propia línea, o una sola línea CF NETA (el CCF menos sus NC). Con el formato neto la NC no
 * trae línea, pero ya se descontó: no puede salir como «no descontada» ni volver al próximo
 * PPQ, porque el cliente la descontaría dos veces (D7 del escaneo de Cobros y PPQ, 01/12/2026).
 *
 * Caso del escaneo: CCF de $100.00 y su NC de devolución de $3.39, aceptada, los dos en el
 * lote; el TXT trae una sola línea CF por $96.61.
 */
class CobrosNcDescontadaEnPagoNetoTest extends TestCase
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

        $this->cliente = Cliente::factory()->contribuyente()->create(['nombre' => 'Cliente de prueba']);
        ClientePerfilDocumento::create(['cliente_id' => $this->cliente->id, 'activo' => true, 'codigo_proveedor' => '000123',
            'formato_export' => 'carga_masiva_nc_v1', 'exige_albaran_en_nc' => false, 'tolerancia_albaran' => 0]);
        app(PerfilDocumentoResolver::class)->olvidar();
    }

    private function dte(string $tipo, array $extra = []): Dte
    {
        $this->estab ??= $this->crearEmisorDte()['estab'];
        $this->n++;

        return Dte::create($extra + [
            'establecimiento_id' => $this->estab->id, 'tipo_dte' => $tipo, 'estado' => 'aceptado', 'ambiente' => '01',
            'cliente_id' => $this->cliente->id,
            'numero_control' => 'DTE-'.$tipo.'-M001P002-'.str_pad((string) $this->n, 15, '0', STR_PAD_LEFT),
            'codigo_generacion' => strtoupper(Str::uuid()->toString()),
            'sello_recepcion' => '2026SELLOREAL'.Str::random(8), 'fecha_procesamiento_mh' => now(),
            'fecha_emision' => '2026-09-10', 'hora_emision' => '08:00:00', 'total_pagar' => '100.00',
        ]);
    }

    /** CCF de $100.00 con su NC de devolución de $3.39 aceptada, los dos en un PPQ presentado. */
    private function escenario(): array
    {
        $dte = $this->dte('03');
        $ccf = CobroDocumento::create([
            'cliente_id' => $this->cliente->id, 'origen' => OrigenCobroDocumento::Dte->value, 'dte_id' => $dte->id,
            'tipo_dte' => '03', 'numero_control' => $dte->numero_control, 'fecha_emision' => '2026-09-10', 'monto' => '100.00',
        ]);
        $albaran = PpqAlbaran::create(['numero_albaran' => 'AC01/0917/00/9001', 'tipo_codigo' => 'AC01',
            'fecha_albaran' => '2026-09-05', 'monto_albaran' => '100.00', 'sala_codigo' => '0917',
            'numero_orden_compra' => '26090917000001']);
        $ccf->forceFill(['ppq_albaran_id' => $albaran->id, 'vinculacion_estado' => EstadoVinculacionAlbaran::Vinculado->value])->save();
        $nc = $this->dte('05', ['dte_relacionado_id' => $dte->id, 'total_pagar' => '3.39',
            'tipo_nota_credito' => TipoNotaCredito::DevolucionProducto->value]);

        $lote = app(CrearPpqDesdeSeguimiento::class)->crear($this->cliente, [$ccf->id]);
        $ccf->refresh()->update(['presentacion_estado' => EstadoPresentacionCobro::Recibida->value]);
        $lote->update(['estado' => EstadoPpq::Enviado->value]);
        $this->assertSame(1, $lote->items()->where('dte_id', $nc->id)->count(), 'La NC va en el mismo lote que su CCF.');

        return compact('ccf', 'nc', 'lote');
    }

    private function txt(CobroDocumento $ccf, string $valor): string
    {
        return "CODIGO_PROVEEDOR;NOMBRE;TIPO_DOCUMENTO;NUMERO_DOCUMENTO;FECHA_DOCUMENTO;VALOR\n"
            .'000123;TITULAR DE EJEMPLO;CF;'.str_replace('-', '', $ccf->numero_control).";10-SEP-26;{$valor}\n";
    }

    private function usuario(): User
    {
        return User::factory()->create()->assignRole(RolSistema::Administrador->value);
    }

    private function subir(string $txt, User $usuario): TestResponse
    {
        return $this->actingAs($usuario)->revisarYAplicarTxt($this->cliente, [
            'archivo' => UploadedFile::fake()->createWithContent('pagos.txt', $txt),
        ])->assertOk();
    }

    private function estadoEnExcel(Dte $nc): string
    {
        return collect(app(EstadoCobroDesdeInicio::class)->generar($this->cliente)['nc'])
            ->firstWhere(fn ($fila) => $fila['nc']->id === $nc->id)['estado'];
    }

    private function dejarListo(PpqLote $lote, Dte $nc, string $hash, User $usuario): TestResponse
    {
        return $this->actingAs($usuario)->post(route('cobros.pagos.reenviar', $this->cliente), [
            'hash' => $hash, 'items' => [$lote->items()->where('dte_id', $nc->id)->sole()->id],
        ]);
    }

    public function test_con_el_pago_neto_la_nc_ya_esta_descontada_en_la_lista_en_dejar_listos_y_en_el_excel(): void
    {
        $e = $this->escenario();
        $usuario = $this->usuario();

        $archivo = $this->subir($this->txt($e['ccf'], '96.61'), $usuario)->viewData('archivos')[0];

        $this->assertSame(EstadoPagoCobro::Pagado, $e['ccf']->refresh()->pago_estado);
        $this->assertSame([], $archivo['pendientes']['nc_no_descontadas'], 'La NC ya vino descontada en la línea neta.');
        $this->dejarListo($e['lote'], $e['nc'], $archivo['informe']['hash'], $usuario)
            ->assertSessionHasErrors('items');
        $this->assertSame(1, $e['lote']->items()->where('dte_id', $e['nc']->id)->count(), 'La NC no sale del lote.');
        $this->assertFalse($e['ccf']->eventos()->where('referencia_linea', 'like', 'txt-%-nc-%')->exists());
        $this->assertSame('descontada', $this->estadoEnExcel($e['nc']));
    }

    public function test_con_el_pago_por_el_ccf_completo_la_nc_sigue_pendiente(): void
    {
        $e = $this->escenario();
        $usuario = $this->usuario();

        $archivo = $this->subir($this->txt($e['ccf'], '100.00'), $usuario)->viewData('archivos')[0];

        $itemNc = $e['lote']->items()->where('dte_id', $e['nc']->id)->sole();
        $this->assertSame([$itemNc->id], collect($archivo['pendientes']['nc_no_descontadas'])->pluck('item.id')->all());
        $this->assertSame('no_descontada', $this->estadoEnExcel($e['nc']));
        $this->dejarListo($e['lote'], $e['nc'], $archivo['informe']['hash'], $usuario)
            ->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame(0, $e['lote']->items()->where('dte_id', $e['nc']->id)->count(), 'Va en el próximo PPQ.');
    }

    public function test_un_pago_que_no_cuadra_ni_con_el_neto_ni_con_el_total_deja_la_nc_como_hoy(): void
    {
        $e = $this->escenario();

        $archivo = $this->subir($this->txt($e['ccf'], '98.00'), $this->usuario())->viewData('archivos')[0];

        $this->assertCount(1, $archivo['pendientes']['nc_no_descontadas']);
        $this->assertSame('no_descontada', $this->estadoEnExcel($e['nc']));
    }
}

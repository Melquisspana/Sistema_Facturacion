<?php

namespace Tests\Feature\Cobros;

use App\Enums\Cobros\EstadoEventoCobro;
use App\Enums\Cobros\EstadoPagoCobro;
use App\Enums\Cobros\EstadoPresentacionCobro;
use App\Enums\Cobros\EstadoVinculacionAlbaran;
use App\Enums\Cobros\OrigenCobroDocumento;
use App\Enums\Cobros\TipoEventoCobro;
use App\Enums\EstadoPpq;
use App\Enums\PermisoSistema;
use App\Enums\RolSistema;
use App\Models\Cliente;
use App\Models\ClientePerfilDocumento;
use App\Models\Cobros\CobroAjuste;
use App\Models\Cobros\CobroDocumento;
use App\Models\Cobros\CobroEvento;
use App\Models\Dte;
use App\Models\PpqAlbaran;
use App\Models\PpqConciliacion;
use App\Models\PpqLote;
use App\Models\User;
use App\Services\Cobros\CrearPpqDesdeSeguimiento;
use App\Services\DocumentosRecibidos\Contracts\MailboxClient;
use App\Services\Dte\PerfilDocumentoResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\PreparaEmisorDte;
use Tests\Concerns\RevisaYAplicaTxt;
use Tests\Support\BuzonFalso;
use Tests\TestCase;

/**
 * El TXT de pagos subido en la ficha de un lote PPQ también queda registrado en Cobros, igual
 * que si se subiera desde Cobros. Antes solo conciliaba el lote: Cobros seguía con el CCF
 * «Pendiente de pago» y el lector de correos, al ver el mismo archivo ya conciliado en PPQ, lo
 * daba por «Ya aplicado» y nunca lo ofrecía (D9 del escaneo de Cobros y PPQ, 01/12/2026).
 *
 * Los dos caminos piden el mismo permiso (`ppq.gestionar`), así que se aplica directo.
 */
class CobrosTxtSubidoEnElLoteTest extends TestCase
{
    use PreparaEmisorDte;
    use RefreshDatabase;
    use RevisaYAplicaTxt;

    private const REMITENTE = 'pagos@cliente.example';

    private const NOMBRE_CORREO = '000123_20261020090000.txt';

    private Cliente $cliente;

    private BuzonFalso $buzon;

    private $estab = null;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake((string) config('dte.storage.disk', 'local'));
        config(['cobros.txt_correo.remitente' => self::REMITENTE]);
        $this->travelTo('2026-10-25 10:00:00');

        foreach (PermisoSistema::todos() as $permiso) {
            Permission::findOrCreate($permiso, 'web');
        }
        foreach (RolSistema::cases() as $rol) {
            Role::findOrCreate($rol->value, 'web')->syncPermissions(PermisoSistema::paraRol($rol));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->cliente = $this->clienteDeCobros();
        $this->buzon = new BuzonFalso;
        $this->app->instance(MailboxClient::class, $this->buzon);
    }

    private function clienteDeCobros(bool $conSeguimiento = true): Cliente
    {
        $cliente = Cliente::factory()->contribuyente()->create(['nombre' => 'Cliente de prueba']);
        if ($conSeguimiento) {
            ClientePerfilDocumento::create(['cliente_id' => $cliente->id, 'activo' => true, 'codigo_proveedor' => '000123',
                'formato_export' => 'carga_masiva_nc_v1', 'exige_albaran_en_nc' => false, 'tolerancia_albaran' => 0]);
            app(PerfilDocumentoResolver::class)->olvidar();
        }

        return $cliente;
    }

    private function ccf(Cliente $cliente): CobroDocumento
    {
        $this->estab ??= $this->crearEmisorDte()['estab'];
        $this->n++;
        $dte = Dte::create([
            'establecimiento_id' => $this->estab->id, 'tipo_dte' => '03', 'estado' => 'aceptado', 'ambiente' => '01',
            'cliente_id' => $cliente->id,
            'numero_control' => 'DTE-03-M001P002-'.str_pad((string) $this->n, 15, '0', STR_PAD_LEFT),
            'codigo_generacion' => strtoupper(Str::uuid()->toString()),
            'sello_recepcion' => '2026SELLOREAL'.Str::random(8), 'fecha_procesamiento_mh' => now(),
            'fecha_emision' => '2026-09-10', 'hora_emision' => '08:00:00', 'total_pagar' => '100.00',
        ]);

        $doc = CobroDocumento::create([
            'cliente_id' => $cliente->id, 'origen' => OrigenCobroDocumento::Dte->value, 'dte_id' => $dte->id,
            'tipo_dte' => '03', 'numero_control' => $dte->numero_control, 'fecha_emision' => '2026-09-10', 'monto' => '100.00',
        ]);
        $albaran = PpqAlbaran::create(['numero_albaran' => 'AC01/0917/00/'.(5000 + $doc->id), 'tipo_codigo' => 'AC01',
            'fecha_albaran' => '2026-09-05', 'monto_albaran' => '100.00', 'sala_codigo' => '0917',
            'numero_orden_compra' => '2609091700'.str_pad((string) $doc->id, 4, '0', STR_PAD_LEFT)]);
        $doc->forceFill(['ppq_albaran_id' => $albaran->id, 'vinculacion_estado' => EstadoVinculacionAlbaran::Vinculado->value])->save();

        return $doc;
    }

    /** Un CCF de $100.00 en un PPQ presentado, y el TXT que lo paga completo. */
    private function escenario(): array
    {
        $ccf = $this->ccf($this->cliente);
        $lote = app(CrearPpqDesdeSeguimiento::class)->crear($this->cliente, [$ccf->id]);
        $ccf->refresh()->update(['presentacion_estado' => EstadoPresentacionCobro::Recibida->value]);
        $lote->update(['estado' => EstadoPpq::Enviado->value]);

        return [$ccf, $lote, $this->txt($ccf)];
    }

    private function txt(CobroDocumento $ccf, string $extra = ''): string
    {
        return "CODIGO_PROVEEDOR;NOMBRE;TIPO_DOCUMENTO;NUMERO_DOCUMENTO;FECHA_DOCUMENTO;VALOR\n"
            .'000123;TITULAR DE EJEMPLO;CF;'.str_replace('-', '', $ccf->numero_control).";10-SEP-26;100.00\n".$extra;
    }

    private function usuario(): User
    {
        return User::factory()->create()->assignRole(RolSistema::Facturacion->value);
    }

    private function subirEnElLote(PpqLote $lote, string $txt, User $usuario): TestResponse
    {
        return $this->actingAs($usuario)->post(route('ppq.lotes.conciliar', $lote), [
            'archivo' => UploadedFile::fake()->createWithContent('pagos.txt', $txt),
        ]);
    }

    private function pagos(CobroDocumento $ccf)
    {
        return $ccf->eventos()->where('tipo', TipoEventoCobro::Pago->value)->get();
    }

    public function test_el_txt_subido_en_la_ficha_del_lote_queda_registrado_en_cobros_con_su_constancia(): void
    {
        [$ccf, $lote, $txt] = $this->escenario();
        $usuario = $this->usuario();

        $this->subirEnElLote($lote, $txt, $usuario)->assertOk()->assertViewIs('ppq.lotes.conciliacion');

        $this->assertSame(EstadoPpq::Pagado, $lote->refresh()->estado);
        $this->assertSame(EstadoPagoCobro::Pagado, $ccf->refresh()->pago_estado, 'Cobros registra el pago del TXT del lote.');
        $this->assertSame('100.00', $ccf->monto_pagado);
        // La misma constancia que deja el TXT subido desde Cobros: quién, qué archivo, qué línea.
        $pago = $this->pagos($ccf)->sole();
        $this->assertSame(EstadoEventoCobro::Aplicado, $pago->estado);
        $this->assertSame('txt', $pago->origen);
        $this->assertSame(hash('sha256', $txt), $pago->evidencia_hash);
        $this->assertSame('pagos.txt', $pago->evidencia_nombre);
        $this->assertSame($usuario->id, $pago->user_id);
        $this->assertSame($usuario->id, PpqConciliacion::sole()->user_id);
        $this->assertTrue(Activity::where('log_name', 'ppq_conciliacion')->where('subject_id', $lote->id)->exists());
    }

    public function test_el_mismo_txt_que_llega_despues_por_correo_o_desde_cobros_no_duplica_el_pago(): void
    {
        [$ccf, $lote, $txt] = $this->escenario();
        $usuario = $this->usuario();
        $this->subirEnElLote($lote, $txt, $usuario)->assertOk();
        $this->assertCount(1, $this->pagos($ccf));

        // Por correo: ya está aplicado en Cobros de verdad, así que no se vuelve a ofrecer.
        $this->buzon->conTxt(10, '2026-10-20 09:00', self::REMITENTE, self::NOMBRE_CORREO, $txt);
        $correo = $this->actingAs($usuario)->post(route('cobros.pagos.correo', $this->cliente))->assertOk();
        $this->assertSame('ya_aplicado', collect($correo->viewData('correo'))->firstWhere('nombre', self::NOMBRE_CORREO)['estado']);
        $this->assertSame([], $correo->viewData('archivos'));

        // Desde Cobros, y otra vez en el lote: ni otro pago ni otra conciliación.
        $this->actingAs($usuario)->revisarYAplicarTxt($this->cliente, [
            'archivo' => UploadedFile::fake()->createWithContent('pagos.txt', $txt),
        ])->assertOk();
        $this->subirEnElLote($lote, $txt, $usuario)->assertRedirect(route('ppq.lotes.show', $lote))->assertSessionHas('status');

        $this->assertCount(1, $this->pagos($ccf));
        $this->assertSame('100.00', $ccf->refresh()->monto_pagado);
        $this->assertSame(EstadoPagoCobro::Pagado, $ccf->pago_estado);
        $this->assertSame(1, PpqConciliacion::count());
    }

    /** Un cliente sin seguimiento de Cobros no se puede cargar desde Cobros: el lote se concilia y Cobros no se toca. */
    public function test_el_lote_de_un_cliente_sin_seguimiento_de_cobros_solo_se_concilia(): void
    {
        $cliente = $this->clienteDeCobros(conSeguimiento: false);
        $ccf = $this->ccf($cliente);
        $lote = PpqLote::create(['referencia' => 'PPQ de prueba', 'fecha' => '2026-09-15', 'estado' => 'enviado', 'cliente_id' => $cliente->id]);
        $lote->items()->create(['origen' => 'local', 'dte_id' => $ccf->dte_id, 'numero_control' => $ccf->numero_control,
            'tipo_dte' => '03', 'monto_dte' => '100.00', 'sin_albaran' => true]);

        $this->subirEnElLote($lote, $this->txt($ccf, "000123;TITULAR DE EJEMPLO;QD;PPQ/33762;;-1.50\n"), $this->usuario())->assertOk();

        $this->assertSame(EstadoPpq::Pagado, $lote->refresh()->estado);
        $this->assertSame(0, CobroEvento::count());
        $this->assertSame(0, CobroAjuste::count());
    }

    public function test_subir_el_txt_en_el_lote_exige_permiso_de_gestion_y_no_registra_nada(): void
    {
        [$ccf, $lote, $txt] = $this->escenario();
        $lector = User::factory()->create();
        $lector->givePermissionTo('ppq.ver');

        $this->subirEnElLote($lote, $txt, $lector)->assertForbidden();

        $this->assertSame(0, PpqConciliacion::count());
        $this->assertCount(0, $this->pagos($ccf));
        $this->assertSame(EstadoPagoCobro::Pendiente, $ccf->refresh()->pago_estado);
    }
}

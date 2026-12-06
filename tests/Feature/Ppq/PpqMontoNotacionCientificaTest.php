<?php

namespace Tests\Feature\Ppq;

use App\Models\Cliente;
use App\Models\Dte;
use App\Models\Establecimiento;
use App\Models\PpqAlbaran;
use App\Models\PpqItem;
use App\Models\PpqLote;
use App\Models\PpqSala;
use App\Models\User;
use App\Support\Sala;
use Database\Seeders\DatosInicialesNegritaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Los montos que se agregan a un PPQ no aceptan notación científica («1e-5000»).
 *
 * `numeric` la acepta. Desde Laravel 12.74, leer un atributo con cast `decimal:2` que trae
 * un exponente enorme lanza MathException: el alta terminaba en un error 500 y podía dejar
 * el albarán guardado sin su renglón. Con Laravel 12.71 ese valor se guardaba como 0.00 sin
 * aviso. Ahora se rechaza en la validación, como cualquier monto mal escrito.
 */
class PpqMontoNotacionCientificaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['administrador', 'facturacion'] as $rol) {
            Role::findOrCreate($rol, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Sala::olvidarCache();
        PpqSala::olvidarCache();
        $this->seed(DatosInicialesNegritaSeeder::class);
    }

    private function usuario(): User
    {
        return User::factory()->create()->assignRole('facturacion');
    }

    private function lote(): PpqLote
    {
        return PpqLote::create(['referencia' => 'PPQ', 'fecha' => now(), 'estado' => 'borrador']);
    }

    /** CCF local cobrable (producción, aceptado por Hacienda). */
    private function ccf(string $numeroControl): Dte
    {
        return Dte::create([
            'establecimiento_id' => Establecimiento::firstOrFail()->id,
            'tipo_dte' => '03',
            'estado' => 'aceptado',
            'ambiente' => '01',
            'cliente_id' => Cliente::where('nombre', 'like', '%Calleja%')->firstOrFail()->id,
            'numero_control' => $numeroControl,
            'codigo_generacion' => strtoupper(Str::uuid()->toString()),
            'sello_recepcion' => '2026SELLOREAL'.Str::random(8),
            'fecha_procesamiento_mh' => now(),
            'numero_orden_compra' => '260600232003816',
            'fecha_emision' => now(),
            'hora_emision' => now()->format('H:i:s'),
            'total_pagar' => 113.58,
        ]);
    }

    /** @return array<string, array{string, string}> */
    public static function montosConExponente(): array
    {
        return [
            'monto del documento, exponente negativo' => ['monto_dte', '1e-5000'],
            'monto del documento, exponente positivo' => ['monto_dte', '1E5000'],
            'monto del albarán, exponente negativo' => ['monto_albaran', '1e-5000'],
        ];
    }

    #[DataProvider('montosConExponente')]
    public function test_desde_gmail_un_monto_con_exponente_se_rechaza_sin_guardar_nada(string $campo, string $valor): void
    {
        $lote = $this->lote();
        $datos = [
            'origen' => 'gmail',
            'numero_control' => 'DTE-03-M001P002-000000000000990',
            'tipo_dte' => '03',
            'monto_dte' => '113.58',
            'numero_albaran' => 'AC01/0232/00/9001',
            'monto_albaran' => '113.58',
        ];
        $datos[$campo] = $valor;

        $this->actingAs($this->usuario())
            ->from(route('ppq.index'))
            ->post(route('ppq.lotes.items.store', $lote), $datos)
            ->assertRedirect(route('ppq.index'))
            ->assertSessionHasErrors([$campo => 'El campo '.str_replace('_', ' ', $campo).' tiene que ser un número común, sin la letra e (por ejemplo, 1500.25).']);

        $this->assertSame(0, PpqItem::count());
        $this->assertSame(0, PpqAlbaran::count());
    }

    /**
     * Por JSON, 1e400 llega como número infinito (INF): sin la e escrita y fuera de cualquier
     * cuenta. Antes se guardaba «INF» y leer el monto del renglón lanzaba MathException.
     */
    public function test_desde_gmail_un_monto_json_infinito_se_rechaza_sin_guardar_nada(): void
    {
        $cuerpo = str_replace('"__MONTO__"', '1e400', json_encode([
            'origen' => 'gmail',
            'numero_control' => 'DTE-03-M001P002-000000000000993',
            'tipo_dte' => '03',
            'monto_dte' => '__MONTO__',
            'sin_albaran' => '1',
        ], JSON_THROW_ON_ERROR));

        $this->actingAs($this->usuario())
            ->call('POST', route('ppq.lotes.items.store', $this->lote()), server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ], content: $cuerpo)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['monto_dte' => 'El campo monto dte tiene que ser un número común, sin la letra e (por ejemplo, 1500.25).']);

        $this->assertSame(0, PpqItem::count());
    }

    public function test_en_la_via_local_un_monto_de_albaran_con_exponente_se_rechaza_sin_guardar_nada(): void
    {
        $ccf = $this->ccf('DTE-03-M001P002-000000000000991');

        $this->actingAs($this->usuario())
            ->from(route('ppq.index'))
            ->post(route('ppq.lotes.items.store', $this->lote()), [
                'dte_id' => $ccf->id,
                'numero_albaran' => 'AC01/0232/00/9002',
                'fecha_albaran' => now()->format('d/m/Y'),
                'monto_albaran' => '1e-5000',
            ])
            ->assertRedirect(route('ppq.index'))
            ->assertSessionHasErrors('monto_albaran');

        $this->assertSame(0, PpqItem::count());
        $this->assertSame(0, PpqAlbaran::count());
    }

    /** El control: un monto normal, con o sin decimales, sigue entrando por Gmail. */
    public function test_desde_gmail_un_monto_normal_entra(): void
    {
        $lote = $this->lote();

        $this->actingAs($this->usuario())
            ->from(route('ppq.index'))
            ->post(route('ppq.lotes.items.store', $lote), [
                'origen' => 'gmail',
                'numero_control' => 'DTE-03-M001P002-000000000000992',
                'tipo_dte' => '03',
                'monto_dte' => '113.58',
                'sin_albaran' => '1',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, PpqItem::where('ppq_lote_id', $lote->id)->count());
        $this->assertSame('113.58', (string) PpqItem::firstOrFail()->monto_dte);
    }
}

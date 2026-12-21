<?php

namespace Tests\Feature\Clientes;

use App\Http\Requests\Clientes\ClienteRequest;
use App\Models\ActividadEconomica;
use App\Models\Departamento;
use App\Models\Municipio;
use App\Models\Pais;
use App\Models\User;
use Database\Seeders\CatalogosMhSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Redirector;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ClienteRequestTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogosMhSeeder::class);
        // Estas pruebas verifican las REGLAS de validación; se resuelven con un admin
        // (que tiene clientes.gestionar) para pasar la autorización del Form Request.
        $this->admin = User::factory()->create()->assignRole('administrador');
    }

    /** Ejecuta el Form Request y devuelve los errores (vacío si pasó). */
    private function validar(array $data): array
    {
        $request = ClienteRequest::create('/clientes', 'POST', $data);
        $request->setContainer($this->app);
        $request->setRedirector($this->app->make(Redirector::class));
        $request->setUserResolver(fn () => $this->admin);

        try {
            $request->validateResolved();

            return [];
        } catch (ValidationException $e) {
            return $e->errors();
        }
    }

    /** Ejecuta el Form Request y devuelve lo validado (falla la prueba si no pasó). */
    private function validado(array $data): array
    {
        $request = ClienteRequest::create('/clientes', 'POST', $data);
        $request->setContainer($this->app);
        $request->setRedirector($this->app->make(Redirector::class));
        $request->setUserResolver(fn () => $this->admin);
        $request->validateResolved();

        return $request->validated();
    }

    private function baseNacional(): array
    {
        $sansal = Departamento::where('codigo', '06')->firstOrFail();
        $muni = Municipio::where('departamento_id', $sansal->id)->where('nombre', 'San Salvador')->firstOrFail();
        $sv = Pais::where('codigo', 'SV')->firstOrFail();

        return [
            'nombre' => 'Juan Prueba',
            'pais_id' => $sv->id,
            'departamento_id' => $sansal->id,
            'municipio_id' => $muni->id,
            'activo' => '1',
        ];
    }

    public function test_consumidor_final_valido_pasa(): void
    {
        $data = array_merge($this->baseNacional(), [
            'tipo_cliente' => 'consumidor_final',
            'tipo_documento' => '13', // DUI
            'num_documento' => '00000000-0', // DUI con dígito verificador válido
        ]);

        $this->assertSame([], $this->validar($data));
    }

    public function test_consumidor_final_no_requiere_nrc(): void
    {
        $data = array_merge($this->baseNacional(), ['tipo_cliente' => 'consumidor_final']);

        $this->assertArrayNotHasKey('nrc', $this->validar($data));
    }

    public function test_consumidor_final_no_requiere_departamento_ni_municipio(): void
    {
        // La Factura 01 no valida ubicación del receptor: el alta puede ser mínima.
        $data = $this->baseNacional();
        unset($data['departamento_id'], $data['municipio_id']);
        $data['tipo_cliente'] = 'consumidor_final';

        $this->assertSame([], $this->validar($data));
    }

    public function test_consumidor_final_con_municipio_de_otro_departamento_falla(): void
    {
        // Opcional no quiere decir incoherente: si se indica, debe cuadrar.
        $laPaz = Departamento::where('codigo', '08')->firstOrFail();
        $data = array_merge($this->baseNacional(), [
            'tipo_cliente' => 'consumidor_final',
            'departamento_id' => $laPaz->id,
            'municipio_id' => Municipio::where('nombre', 'San Salvador')->firstOrFail()->id,
        ]);

        $this->assertArrayHasKey('municipio_id', $this->validar($data));
    }

    /** Base de contribuyente válido (sin la ubicación, que se agrega por caso). */
    private function baseContribuyente(): array
    {
        return array_merge($this->baseNacional(), [
            'tipo_cliente' => 'contribuyente',
            'tipo_persona' => 'juridica',
            'tipo_documento' => '36',
            'num_documento' => '0614-010101-101-1',
            'nrc' => '123456-7',
            'actividad_economica_id' => ActividadEconomica::firstOrFail()->id,
        ]);
    }

    public function test_contribuyente_marcado_sin_salas_requiere_departamento_y_municipio(): void
    {
        $data = array_merge($this->baseContribuyente(), ['sin_salas' => '1']);
        unset($data['departamento_id'], $data['municipio_id']);

        $errores = $this->validar($data);

        $this->assertArrayHasKey('departamento_id', $errores);
        $this->assertArrayHasKey('municipio_id', $errores);
    }

    public function test_contribuyente_que_tendra_salas_no_requiere_ubicacion(): void
    {
        // Sin marcar "sin salas": la ubicación se cargará en la sala.
        $data = $this->baseContribuyente();
        unset($data['departamento_id'], $data['municipio_id']);

        $this->assertSame([], $this->validar($data));
    }

    public function test_sin_salas_no_afecta_al_consumidor_final(): void
    {
        $data = array_merge($this->baseNacional(), ['tipo_cliente' => 'consumidor_final', 'sin_salas' => '1']);
        unset($data['departamento_id'], $data['municipio_id']);

        $this->assertSame([], $this->validar($data));
    }

    public function test_condicion_operacion_default_acepta_cat016_y_rechaza_el_resto(): void
    {
        $base = array_merge($this->baseNacional(), ['tipo_cliente' => 'consumidor_final']);

        $this->assertSame([], $this->validar(array_merge($base, ['condicion_operacion_default' => '2'])));
        $this->assertArrayHasKey(
            'condicion_operacion_default',
            $this->validar(array_merge($base, ['condicion_operacion_default' => '9']))
        );
    }

    public function test_contribuyente_requiere_nrc_nit_y_actividad(): void
    {
        $data = array_merge($this->baseNacional(), ['tipo_cliente' => 'contribuyente']);

        $errores = $this->validar($data);

        $this->assertArrayHasKey('nrc', $errores);
        $this->assertArrayHasKey('tipo_documento', $errores);
        $this->assertArrayHasKey('actividad_economica_id', $errores);
    }

    /**
     * Hacienda exige el NRC solo con dígitos (2 a 8): «123456-7» lo rechazó con
     * «#/receptor/nrc no cumple el formato». El guion y los espacios se quitan solos.
     */
    public function test_nrc_con_guion_o_espacios_se_guarda_solo_con_digitos(): void
    {
        foreach (['123456-7', ' 123 456-7 '] as $escrito) {
            $datos = $this->validado(array_merge($this->baseContribuyente(), ['nrc' => $escrito]));

            $this->assertSame('1234567', $datos['nrc'], "NRC escrito «{$escrito}»");
        }
    }

    /**
     * Copiado de un PDF o de Word, el guion llega como raya o como signo menos. El mensaje
     * promete que el guion se quita solo: también estos.
     */
    public function test_nrc_con_guion_tipografico_tambien_se_guarda_solo_con_digitos(): void
    {
        // Raya corta (U+2013), guion que no corta (U+2011), signo menos (U+2212) y guion (U+2010).
        foreach (["123456\u{2013}7", "123456\u{2011}7", "123456\u{2212}7", "123456\u{2010}7"] as $escrito) {
            $datos = $this->validado(array_merge($this->baseContribuyente(), ['nrc' => $escrito]));

            $this->assertSame('1234567', $datos['nrc'], 'NRC escrito «'.$escrito.'»');
        }
    }

    public function test_nrc_fuera_del_formato_de_hacienda_se_rechaza(): void
    {
        // 9 dígitos, 1 dígito y letras: el MH los rechazaría.
        foreach (['123456789', '12345678-9', '1', '12AB34'] as $escrito) {
            $errores = $this->validar(array_merge($this->baseContribuyente(), ['nrc' => $escrito]));

            $this->assertArrayHasKey('nrc', $errores, "NRC escrito «{$escrito}»");
            $this->assertSame(
                'El NRC lleva solo números, de 2 a 8. Si lo escribís con guion, se quita solo.',
                $errores['nrc'][0],
            );
        }
    }

    public function test_contribuyente_con_nrc_de_solo_guion_sigue_exigiendo_nrc(): void
    {
        $errores = $this->validar(array_merge($this->baseContribuyente(), ['nrc' => ' - ']));

        $this->assertSame(['El NRC es obligatorio para un cliente contribuyente.'], $errores['nrc'] ?? null);
    }

    public function test_contribuyente_completo_valido_pasa(): void
    {
        $actividad = ActividadEconomica::firstOrFail();
        $data = array_merge($this->baseNacional(), [
            'tipo_cliente' => 'contribuyente',
            'tipo_persona' => 'juridica',
            'tipo_documento' => '36', // NIT
            'num_documento' => '0614-010101-101-1',
            'nrc' => '123456-7',
            'actividad_economica_id' => $actividad->id,
            'nombre' => 'Distribuidora La Negrita, S.A. de C.V.',
        ]);

        $this->assertSame([], $this->validar($data));
    }

    public function test_nacional_exige_pais_el_salvador(): void
    {
        $usa = Pais::where('codigo', 'US')->firstOrFail();
        $data = array_merge($this->baseNacional(), [
            'tipo_cliente' => 'consumidor_final',
            'pais_id' => $usa->id, // país extranjero en cliente nacional
        ]);

        $this->assertArrayHasKey('pais_id', $this->validar($data));
    }

    public function test_municipio_de_otro_departamento_falla(): void
    {
        $laPaz = Departamento::where('codigo', '08')->firstOrFail();
        $olocuilta = Municipio::where('nombre', 'Olocuilta')->firstOrFail(); // pertenece a La Paz

        $data = array_merge($this->baseNacional(), [
            'tipo_cliente' => 'consumidor_final',
            'departamento_id' => $laPaz->id,
            'municipio_id' => Municipio::where('nombre', 'San Salvador')->firstOrFail()->id, // de otro depto
        ]);

        $this->assertArrayHasKey('municipio_id', $this->validar($data));
        $this->assertArrayNotHasKey('municipio_id', $this->validar(array_merge($data, ['municipio_id' => $olocuilta->id])));
    }

    public function test_dui_invalido_falla(): void
    {
        $data = array_merge($this->baseNacional(), [
            'tipo_cliente' => 'consumidor_final',
            'tipo_documento' => '13',
            'num_documento' => '00000000-5', // dígito verificador incorrecto
        ]);

        $this->assertArrayHasKey('num_documento', $this->validar($data));
    }

    public function test_nit_con_formato_invalido_falla(): void
    {
        $actividad = ActividadEconomica::firstOrFail();
        $data = array_merge($this->baseNacional(), [
            'tipo_cliente' => 'contribuyente',
            'tipo_documento' => '36',
            'num_documento' => '123', // formato NIT inválido
            'nrc' => '123456-7',
            'actividad_economica_id' => $actividad->id,
        ]);

        $this->assertArrayHasKey('num_documento', $this->validar($data));
    }

    public function test_exportacion_valida_pasa(): void
    {
        $usa = Pais::where('codigo', 'US')->firstOrFail();
        $data = [
            'tipo_cliente' => 'exportacion',
            'tipo_persona' => 'juridica',
            'tipo_documento' => '03', // Pasaporte
            'num_documento' => 'P1234567',
            'nombre' => 'Sweet Imports LLC',
            'pais_id' => $usa->id,
            // El esquema FEX exige descActividad del receptor (CAT-019).
            'actividad_economica_id' => ActividadEconomica::firstOrFail()->id,
            'direccion' => '123 Main St, Miami, FL',
            'activo' => '1',
        ];

        $this->assertSame([], $this->validar($data));
    }

    public function test_exportacion_requiere_actividad_economica(): void
    {
        $usa = Pais::where('codigo', 'US')->firstOrFail();
        $data = [
            'tipo_cliente' => 'exportacion',
            'tipo_persona' => 'juridica',
            'tipo_documento' => '03',
            'num_documento' => 'P1234567',
            'nombre' => 'Sweet Imports LLC',
            'pais_id' => $usa->id,
            'direccion' => '123 Main St, Miami, FL',
            'activo' => '1',
            // sin actividad_economica_id
        ];

        $this->assertArrayHasKey('actividad_economica_id', $this->validar($data));
    }

    public function test_consumidor_final_no_requiere_actividad_economica(): void
    {
        // La nueva obligatoriedad de actividad para exportación NO debe afectar a los
        // clientes nacionales (consumidor final): siguen pudiendo guardarse sin actividad.
        $data = array_merge($this->baseNacional(), ['tipo_cliente' => 'consumidor_final']);

        $this->assertArrayNotHasKey('actividad_economica_id', $this->validar($data));
    }

    public function test_exportacion_sin_direccion_falla(): void
    {
        $usa = Pais::where('codigo', 'US')->firstOrFail();
        $data = [
            'tipo_cliente' => 'exportacion',
            'tipo_persona' => 'juridica',
            'tipo_documento' => '03',
            'num_documento' => 'P1234567',
            'nombre' => 'Sweet Imports LLC',
            'pais_id' => $usa->id,
            'activo' => '1',
        ];

        $this->assertArrayHasKey('direccion', $this->validar($data));
    }

    public function test_exportacion_no_acepta_pais_el_salvador(): void
    {
        $sv = Pais::where('codigo', 'SV')->firstOrFail();
        $data = [
            'tipo_cliente' => 'exportacion',
            'tipo_persona' => 'juridica',
            'tipo_documento' => '03',
            'num_documento' => 'P1234567',
            'nombre' => 'Sweet Imports LLC',
            'pais_id' => $sv->id, // El Salvador no es válido para exportación
            'direccion' => 'Dir',
            'activo' => '1',
        ];

        $this->assertArrayHasKey('pais_id', $this->validar($data));
    }

    public function test_tipo_cliente_invalido_falla(): void
    {
        $data = array_merge($this->baseNacional(), ['tipo_cliente' => 'inexistente']);

        $this->assertArrayHasKey('tipo_cliente', $this->validar($data));
    }
}

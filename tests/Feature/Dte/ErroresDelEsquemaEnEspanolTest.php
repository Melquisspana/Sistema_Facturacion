<?php

namespace Tests\Feature\Dte;

use App\Enums\TipoDte;
use App\Exceptions\Dte\DteJsonInvalidoException;
use App\Models\ClienteSucursal;
use App\Services\Dte\DteJsonService;
use App\Services\Dte\DteSchemaValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\DocumentosParaEmitir;
use Tests\TestCase;

/**
 * Lo que frena el esquema de Hacienda se lee en español: qué dato es, cuánto debe medir, cuánto
 * mide y dónde se corrige. Cada caso es un documento bien hecho (los de tests/Fixtures/dte) con
 * un solo dato mal. No cambia qué se acepta ni qué se frena.
 */
class ErroresDelEsquemaEnEspanolTest extends TestCase
{
    use DocumentosParaEmitir;
    use RefreshDatabase;

    private const CLIENTE = ' Se corrige en la ficha del cliente.';

    private const SALA = ' Se corrige en la sala de entrega o, si el documento no tiene sala, en la ficha del cliente.';

    // El contacto es distinto: con la sala elegida, si no tiene correo o teléfono viaja el del cliente.
    private const CONTACTO = ' Se corrige en la sala de entrega o, si no hay sala o ahí está vacío, en la ficha del cliente.';

    private const EMPRESA = ' Se corrige en Configuración › Empresa emisora.';

    private const PRODUCTO = ' Se corrige en Productos; después quitá la línea del documento y volvé a agregarla.';

    /** @return array<string, array{0: string, 1: string, 2: mixed, 3: string}> */
    public static function datosMal(): array
    {
        $largo = fn (int $letras) => str_repeat('ñ', $letras);

        return [
            'dirección de 201' => ['03', 'receptor.direccion.complemento', $largo(201),
                'La dirección de la sala o del cliente debe tener hasta 200 caracteres y tiene 201.'.self::SALA],
            'dirección de 201 en exportación' => ['11', 'receptor.complemento', $largo(201),
                'La dirección de la sala o del cliente debe tener hasta 200 caracteres y tiene 201.'.self::SALA],
            'dirección vacía' => ['01', 'receptor.direccion.complemento', '',
                'Falta la dirección de la sala o del cliente.'.self::SALA],
            'nombre del cliente de 251' => ['03', 'receptor.nombre', $largo(251),
                'El nombre del cliente debe tener hasta 250 caracteres y tiene 251.'.self::CLIENTE],
            'nombre comercial de 151' => ['05-v3', 'receptor.nombreComercial', $largo(151),
                'El nombre de la sala o el nombre comercial del cliente debe tener hasta 150 caracteres y tiene 151.'.self::SALA],
            'correo de 110' => ['05-v4', 'receptor.correo', $largo(110),
                'El correo de la sala o del cliente debe tener hasta 100 caracteres y tiene 110.'.self::CONTACTO],
            'correo de 5' => ['01', 'receptor.correo', 'a@b.c',
                'El correo de la sala o del cliente debe tener 6 caracteres o más y tiene 5.'.self::CONTACTO],
            'teléfono de 7' => ['03', 'receptor.telefono', '2222222',
                'El teléfono de la sala o del cliente debe tener 8 caracteres o más y tiene 7.'.self::CONTACTO],
            'documento de 25' => ['11', 'receptor.numDocumento', $largo(25),
                'El número de documento del cliente debe tener hasta 20 caracteres y tiene 25.'.self::CLIENTE],
            'NRC de 9' => ['03', 'receptor.nrc', '123456789',
                'El NRC del cliente debe tener hasta 8 caracteres y tiene 9.'.self::CLIENTE],
            'actividad fuera de la lista' => ['03', 'receptor.descActividad', '',
                'La actividad económica del cliente no está en la lista de Hacienda: elegí otra.'.self::CLIENTE],
            'actividad de la empresa fuera de la lista' => ['11', 'emisor.descActividad', '',
                'La actividad económica de la empresa no está en la lista de Hacienda: elegí otra.'.self::EMPRESA],
            'NIT de la empresa de 17' => ['01', 'emisor.nit', '06140101010011234',
                'El NIT de la empresa debe tener hasta 14 caracteres y tiene 17.'.self::EMPRESA],
            'razón social de 251' => ['03', 'emisor.nombre', $largo(251),
                'La razón social de la empresa debe tener hasta 250 caracteres y tiene 251.'.self::EMPRESA],
            'teléfono de la empresa vacío' => ['03', 'emisor.telefono', null,
                'Falta el teléfono de la empresa.'.self::EMPRESA],
            'teléfono de la empresa de 4' => ['01', 'emisor.telefono', '2200',
                'El teléfono de la empresa debe tener 8 caracteres o más y tiene 4.'.self::EMPRESA],
            'correo de la empresa vacío' => ['05-v4', 'emisor.correo', '',
                'Falta el correo de la empresa.'.self::EMPRESA],
            'dirección de la empresa vacía' => ['03', 'emisor.direccion.complemento', '',
                'Falta la dirección de la empresa.'.self::EMPRESA],
            'código del producto de 31' => ['03', 'cuerpoDocumento.0.codigo', $largo(31),
                'El código interno del producto de la línea 1 (Producto de prueba) debe tener hasta 25 caracteres y tiene 31.'.self::PRODUCTO],
            'unidad fuera de la lista' => ['01', 'cuerpoDocumento.0.uniMedida', 0,
                'La unidad de medida del producto de la línea 1 (Producto de prueba) no está en la lista de Hacienda: elegí otra.'.self::PRODUCTO],
        ];
    }

    #[DataProvider('datosMal')]
    public function test_cada_dato_mal_dice_que_es_cuanto_mide_y_donde_se_corrige(string $documento, string $campo, mixed $valor, string $mensaje): void
    {
        $this->assertSame([$mensaje], $this->errores($documento, $campo, $valor));
    }

    /** Lo que no está en la lista sale igual que antes, con el dato y el texto de la librería. */
    public function test_un_error_que_no_esta_en_la_lista_conserva_su_texto_original(): void
    {
        $this->assertSame(['/resumen/totalPagar: Number must be greater than or equal to 0'], $this->errores('03', 'resumen.totalPagar', -1));
        $this->assertSame(['/receptor/telefono: The data (integer) must match the type: string, null'], $this->errores('03', 'receptor.telefono', 22223333));
    }

    /** La invalidación y el aviso de contingencia usan el mismo validador y el mismo texto. */
    public function test_la_invalidacion_y_la_contingencia_dicen_lo_mismo_de_la_empresa(): void
    {
        $codigo = 'A0000000-0000-4000-8000-000000000001';
        $empresa = ['nit' => '06140000000901', 'nombre' => 'Empresa de prueba', 'telefono' => '', 'correo' => 'empresa@example.com',
            'codEstableMH' => 'M001', 'codPuntoVentaMH' => 'P001'];
        $validador = app(DteSchemaValidator::class);

        $this->assertSame([
            'Falta el teléfono de la empresa.'.self::EMPRESA,
            'El teléfono del cliente debe tener 8 caracteres o más y tiene 7.'.self::CLIENTE,
        ], $validador->validarInvalidacion([
            'identificacion' => ['version' => 3, 'ambiente' => '00', 'codigoGeneracion' => $codigo, 'fecEmi' => '2026-12-15', 'horEmi' => '10:30:00', 'fusion' => null],
            'emisor' => $empresa + ['codEstable' => null, 'codPuntoVenta' => null],
            'documento' => ['tipoDte' => '01', 'codigoGeneracion' => $codigo, 'selloRecibido' => str_repeat('A', 40), 'numeroControl' => 'DTE-01-M001P001-000000000000001',
                'fecEmi' => '2026-12-15', 'codigoGeneracionR' => null, 'tipoDocumento' => null, 'numDocumento' => null, 'nombre' => 'Cliente de prueba',
                'telefono' => '2222222', 'correo' => null],
            'motivo' => ['tipoAnulacion' => 2, 'motivoAnulacion' => null, 'nombreResponsable' => 'Responsable de prueba', 'tipDocResponsable' => '13',
                'numDocResponsable' => '01234567-8', 'nombreSolicita' => 'Cliente de prueba', 'tipDocSolicita' => '13', 'numDocSolicita' => '01234567-8'],
        ])['errores']);

        $this->assertSame(['Falta el teléfono de la empresa.'.self::EMPRESA], $validador->validarContingencia([
            'identificacion' => ['version' => 4, 'ambiente' => '00', 'codigoGeneracion' => $codigo, 'fTransmision' => '2026-12-15', 'hTransmision' => '10:30:00'],
            'emisor' => $empresa + ['nombreResponsable' => 'Responsable de prueba', 'tipoDocResponsable' => '13', 'numeroDocResponsable' => '01234567-8', 'tipoEstablecimiento' => '02'],
            'detalleDTE' => [['noItem' => 1, 'tipoDoc' => '03', 'codigoGeneracion' => $codigo]],
            'motivo' => ['fInicio' => '2026-12-15', 'fFin' => '2026-12-15', 'hInicio' => '08:00:00', 'hFin' => '09:00:00', 'tipoContingencia' => 3, 'motivoContingencia' => null],
        ])['errores']);
    }

    /** De punta a punta: la persona que toca «Generar» lee el aviso sin inglés ni palabras técnicas. */
    public function test_generar_con_una_direccion_larga_avisa_en_espanol_y_no_gasta_numero(): void
    {
        $this->prepararEmisor();
        $dte = $this->borrador();
        $dte->cliente->update(['direccion' => str_repeat('ñ', 201)]);

        $this->actingAs($this->usuario())->from(route('facturacion.edit', $dte))
            ->post(route('facturacion.generar', $dte))
            ->assertSessionHasErrors(['generar' => 'El documento no se generó porque Hacienda lo rechazaría: '
                .'La dirección de la sala o del cliente debe tener hasta 200 caracteres y tiene 201.'.self::SALA
                .' Corregí los datos e intentá de nuevo.']);

        $this->assertTrue($dte->refresh()->esEditable());
        $this->assertNull($dte->numero_control);
    }

    /** El correo malo es el del cliente y la sala no tiene: el aviso no manda solo a la sala. */
    public function test_con_la_sala_sin_correo_el_aviso_nombra_tambien_la_ficha_del_cliente(): void
    {
        $this->prepararEmisor();
        $dte = $this->borrador();
        $dte->cliente->update(['correo' => str_repeat('a', 60).'@'.str_repeat('b', 45).'.com']);
        $sala = ClienteSucursal::factory()->create(['cliente_id' => $dte->cliente_id, 'correo' => null]);
        $dte->update(['cliente_sucursal_id' => $sala->id]);

        $this->actingAs($this->usuario())->from(route('facturacion.edit', $dte))
            ->post(route('facturacion.generar', $dte))
            ->assertSessionHasErrors(['generar' => 'El documento no se generó porque Hacienda lo rechazaría: '
                .'El correo de la sala o del cliente debe tener hasta 100 caracteres y tiene 110.'.self::CONTACTO
                .' Corregí los datos e intentá de nuevo.']);
    }

    /** El texto de la librería no trae punto: sin él, el inglés y la instrucción se leían como una sola frase. */
    public function test_un_error_sin_traducir_queda_separado_de_la_instruccion(): void
    {
        $this->prepararEmisor();
        $dte = $this->borrador();
        $this->partialMock(DteJsonService::class)->shouldReceive('generar')->once()
            ->andThrow(new DteJsonInvalidoException(['/resumen/totalPagar: Number must be greater than or equal to 0']));

        $this->actingAs($this->usuario())->from(route('facturacion.edit', $dte))
            ->post(route('facturacion.generar', $dte))
            ->assertSessionHasErrors(['generar' => 'El documento no se generó porque Hacienda lo rechazaría: '
                .'/resumen/totalPagar: Number must be greater than or equal to 0. Corregí los datos e intentá de nuevo.']);
    }

    /** @return array<int, string> */
    private function errores(string $documento, string $campo, mixed $valor): array
    {
        $json = json_decode((string) file_get_contents(base_path('tests/Fixtures/dte/normal-'.$documento.'.json')), true);
        data_set($json, $campo, $valor);

        return app(DteSchemaValidator::class)->validar($json, TipoDte::from(substr($documento, 0, 2)))['errores'];
    }
}

<?php

namespace Tests\Feature\Dte;

use App\Enums\EstadoDte;
use App\Enums\TipoDte;
use App\Enums\TipoImpuesto;
use App\Exceptions\Dte\DteNoMapeableException;
use App\Models\ActividadEconomica;
use App\Models\CatalogoMh;
use App\Models\Cliente;
use App\Models\ClienteSucursal;
use App\Models\Correlativo;
use App\Models\Departamento;
use App\Models\Distrito;
use App\Models\Dte;
use App\Models\Empresa;
use App\Models\Establecimiento;
use App\Models\Municipio;
use App\Models\Pais;
use App\Models\Producto;
use App\Models\PuntoVenta;
use App\Models\UnidadMedida;
use App\Services\Dte\DteBorradorService;
use App\Services\Dte\DteGeneracionService;
use App\Services\Dte\MapeadorDteSalida;
use App\Services\Dte\Serializadores\SerializadorNotaCreditoMh;
use App\Services\Importacion\ImportadorSalas;
use App\Support\Ubicacion\UbicacionCoherenteFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\PreparaEmisorDte;
use Tests\TestCase;

class MapeadorDteSalidaTest extends TestCase
{
    use PreparaEmisorDte;
    use RefreshDatabase;

    private DteBorradorService $borradores;

    private DteGeneracionService $generacion;

    private MapeadorDteSalida $mapeador;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalogosDte(); // incluye catalogos_mh (CAT-014...) que exige el serializador
        $this->borradores = app(DteBorradorService::class);
        $this->generacion = app(DteGeneracionService::class);
        $this->mapeador = app(MapeadorDteSalida::class);
    }

    private function emisor(): array
    {
        $actividad = ActividadEconomica::first();
        // Ubicación COHERENTE del emisor: el trío departamento → municipio 2024 → distrito
        // debe encajar (CCF v4, Factura v2 y FEX v3 llevan `emisor.direccion.distrito`).
        // Elegir cada nivel por separado producía pares imposibles que el MH rechaza.
        $ubicacion = UbicacionCoherenteFactory::tercia();
        $depto = Departamento::findOrFail($ubicacion['departamento_id']);
        $muni = Municipio::findOrFail($ubicacion['municipio_id']);
        $distrito = Distrito::findOrFail($ubicacion['distrito_id']);

        $empresa = Empresa::create([
            'razon_social' => 'Dulces La Negrita', 'nombre_comercial' => 'La Negrita',
            // Sin guiones: el schema de la Factura 01 limita el NIT del emisor a 14 chars.
            'nit' => '06140000000000', 'nrc' => '111111-1',
            'actividad_economica_id' => $actividad->id,
            ...$ubicacion,
            'direccion' => 'Calle Principal', 'telefono' => '2200-0000', 'correo' => 'fact@negrita.sv',
            'ambiente' => '00', 'activo' => true,
        ]);
        $estab = Establecimiento::create([
            'empresa_id' => $empresa->id, 'codigo' => 'M001', 'nombre' => 'Casa Matriz',
            'tipo_establecimiento' => '01', 'activo' => true,
        ]);
        $pv = PuntoVenta::create(['establecimiento_id' => $estab->id, 'codigo' => 'P001', 'nombre' => 'Caja 1', 'activo' => true]);
        foreach (['01', '03', '05', '11'] as $t) {
            Correlativo::create(['tipo_dte' => $t, 'establecimiento_id' => $estab->id, 'punto_venta_id' => $pv->id, 'ambiente' => '00', 'ultimo_numero' => 0, 'activo' => true]);
        }

        return compact('empresa', 'estab', 'pv', 'actividad', 'depto', 'muni', 'distrito');
    }

    private function clienteContribuyente(array $emisor, array $override = []): Cliente
    {
        return Cliente::factory()->contribuyente()->create(array_merge([
            'actividad_economica_id' => $emisor['actividad']->id,
            // Mismo trío coherente que el emisor.
            'departamento_id' => $emisor['depto']->id,
            'municipio_id' => $emisor['muni']->id,
            'distrito_id' => $emisor['distrito']->id,
        ], $override));
    }

    /**
     * Otro municipio 2024 del mismo departamento, con su propio distrito: sirve para
     * comprobar que el receptor usa la ubicación de la SALA y no la del cliente, sin
     * inventar un par municipio/distrito incompatible.
     *
     * @return array{municipio: Municipio, distrito: Distrito}
     */
    private function otraUbicacionDelDepartamento(array $emisor): array
    {
        $distrito = Distrito::where('departamento_id', $emisor['depto']->id)
            ->whereNotNull('municipio_codigo')
            ->where('municipio_codigo', '!=', $emisor['distrito']->municipio_codigo)
            ->whereExists(fn ($q) => $q->from('municipios')
                ->whereColumn('municipios.departamento_id', 'distritos.departamento_id')
                ->whereColumn('municipios.codigo', 'distritos.municipio_codigo'))
            ->orderBy('id')
            ->firstOrFail();

        return [
            'municipio' => UbicacionCoherenteFactory::municipioDe($distrito),
            'distrito' => $distrito,
        ];
    }

    private function producto(string $nombre = 'Dulce de leche'): Producto
    {
        $unidad = UnidadMedida::whereNotNull('codigo')->first();

        return Producto::factory()->create([
            'nombre' => $nombre, 'codigo' => 'DUL-1', 'unidad_medida_id' => $unidad->id,
            'precio_unitario' => 10, 'tipo_impuesto' => TipoImpuesto::Gravado->value,
        ]);
    }

    private function generarBorrador(TipoDte $tipo, array $emisor, ?Cliente $cliente, array $extra = [], ?Producto $producto = null): Dte
    {
        $base = [
            'tipo_dte' => $tipo,
            'cliente_id' => $cliente,
            'establecimiento_id' => $emisor['estab']->id,
            'punto_venta_id' => $emisor['pv']->id,
        ];
        if ($tipo === TipoDte::FacturaExportacion) {
            $base += [
                'tipo_item_expor' => 1,
                'recinto_fiscal' => '01',
                'tipo_regimen' => 'EX-1',
                'regimen' => '1000.000',
                'cod_incoterms' => '09',
            ];
        }
        $dte = $this->borradores->crearBorrador(array_merge($base, $extra));
        $this->borradores->agregarLineaDesdeProducto($dte, $producto ?? $this->producto(), cantidad: 10);
        $this->generacion->generar($dte);

        return $dte->refresh();
    }

    /** Un documento generado de cada tipo de {@see documentosConNrc}. */
    private function documento(string $caso, array $emisor, array $datosCliente = []): Dte
    {
        $contribuyente = fn () => $this->clienteContribuyente($emisor, ['nombre' => 'Cliente de prueba', ...$datosCliente]);

        return match ($caso) {
            'ccf' => $this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $contribuyente()),
            'factura' => $this->generarBorrador(TipoDte::Factura, $emisor, $contribuyente()),
            'fex' => $this->generarBorrador(TipoDte::FacturaExportacion, $emisor, Cliente::factory()->exportacion()->create([
                'pais_id' => Pais::where('codigo', '!=', 'SV')->value('id'), ...$datosCliente,
            ])),
            'nc3', 'nc4' => $this->revertida($this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $contribuyente()), $caso === 'nc4' ? 4 : 3),
        };
    }

    /** La nota de crédito de «Revertir CCF completo», generada en la versión pedida. */
    private function revertida(Dte $ccf, int $version): Dte
    {
        $nc = $this->borradores->revertirCcfCompleto($this->aceptarCcf($ccf));
        config(['dte.json.versiones.05' => $version]);
        $this->generacion->generar($nc);

        return $nc->refresh();
    }

    /** El JSON oficial que quedó guardado al generar. */
    private function jsonDe(Dte $dte): array
    {
        return json_decode((string) Storage::disk((string) config('dte.storage.disk', 'local'))->get($dte->json_generado_path), true);
    }

    public function test_mapea_ccf_generado_completo(): void
    {
        $emisor = $this->emisor();
        $cliente = $this->clienteContribuyente($emisor, ['nombre' => 'Calleja S.A. de C.V.']);
        $ccf = $this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $cliente);

        $salida = $this->mapeador->mapear($ccf);

        $this->assertSame(4, $salida->identificacion->version); // CCF v4 (config dte.json.versiones)
        $this->assertSame('03', $salida->identificacion->tipoDte);
        $this->assertSame('06140000000000', $salida->emisor->nit);
        $this->assertSame('M001', $salida->emisor->codigoEstablecimiento);
        $this->assertSame('P001', $salida->emisor->codigoPuntoVenta);
        $this->assertSame('Calleja S.A. de C.V.', $salida->receptor->nombre);
        $this->assertCount(1, $salida->lineas);
        $this->assertSame('100.00', $salida->resumen->totalGravado);
        $this->assertSame('113.00', $salida->resumen->totalPagar);
        $this->assertSame('CIENTO TRECE 00/100 DÓLARES', $salida->resumen->totalLetras);
    }

    /**
     * Hacienda rechazó un CCF con «#/receptor/nrc no cumple el formato»: el cliente estaba
     * guardado como «123456-7». El NRC viaja solo con dígitos aunque el cliente o la
     * empresa lo tengan guardado con guion (clientes cargados antes de este arreglo).
     */
    public function test_nrc_del_receptor_y_del_emisor_viajan_sin_guion(): void
    {
        $emisor = $this->emisor(); // empresa con NRC «111111-1»
        $cliente = $this->clienteContribuyente($emisor); // fábrica: NRC «123456-7»
        $this->assertSame('123456-7', $cliente->nrc, 'El caso requiere un cliente guardado con guion.');
        $ccf = $this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $cliente);

        $salida = $this->mapeador->mapear($ccf);

        $this->assertSame('1234567', $salida->receptor->nrc);
        $this->assertSame('1111111', $salida->emisor->nrc);
    }

    /** @return array<string, array{0: string}> */
    public static function documentosConNrc(): array
    {
        return [
            'crédito fiscal' => ['ccf'],
            'factura con cliente' => ['factura'],
            'nota de crédito v3' => ['nc3'],
            'nota de crédito v4' => ['nc4'],
            'exportación' => ['fex'],
        ];
    }

    /**
     * El JSON oficial que se guarda (y se firma y transmite) lleva el NRC como lo exige el
     * esquema del MH: solo dígitos, de 2 a 8. Las copias locales del esquema no traen ese
     * patrón, por eso se comprueba acá con el JSON generado de cada tipo.
     */
    #[DataProvider('documentosConNrc')]
    public function test_json_oficial_lleva_el_nrc_solo_con_digitos(string $caso): void
    {
        Storage::fake((string) config('dte.storage.disk', 'local'));
        $emisor = $this->emisor(); // empresa con NRC «111111-1»
        $dte = $this->documento($caso, $emisor); // cliente con NRC «123456-7»

        $json = $this->jsonDe($dte);

        if (in_array($caso, ['nc3', 'nc4'], true)) {
            $this->assertSame($caso === 'nc4' ? 4 : 3, $json['identificacion']['version']);
        }
        $this->assertMatchesRegularExpression('/^[0-9]{2,8}$/', (string) $json['emisor']['nrc']);
        $this->assertSame('1111111', $json['emisor']['nrc']);
        if ($caso === 'fex') {
            // El receptor de exportación no lleva NRC.
            $this->assertArrayNotHasKey('nrc', $json['receptor']);
        } else {
            $this->assertMatchesRegularExpression('/^[0-9]{2,8}$/', (string) $json['receptor']['nrc']);
            $this->assertSame('1234567', $json['receptor']['nrc']);
        }
    }

    /**
     * El MH pide el NIT solo con números y el campo de Configuración › Empresa emisora muestra
     * de ejemplo uno con guiones: guardado así, la Factura no se generaba y los demás tipos
     * salían con guiones. En la empresa se conserva como la persona lo escribió.
     */
    #[DataProvider('documentosConNrc')]
    public function test_json_oficial_lleva_el_nit_de_la_empresa_sin_guiones(string $caso): void
    {
        Storage::fake((string) config('dte.storage.disk', 'local'));
        $emisor = $this->emisor();
        $emisor['empresa']->update(['nit' => '0614-010101-001-1']);

        $this->assertSame('06140101010011', $this->jsonDe($this->documento($caso, $emisor))['emisor']['nit']);
        $this->assertSame('0614-010101-001-1', $emisor['empresa']->fresh()->nit);
    }

    public function test_receptor_usa_el_municipio_fiscal_de_la_sala_no_el_del_cliente(): void
    {
        // Demuestra que el municipio del receptor en el JSON sale del municipio fiscal
        // (CAT-013) de la SALA — el campo que se conserva en el formulario —, no del
        // municipio del cliente.
        $emisor = $this->emisor();
        $depto = $emisor['depto'];
        $muniCliente = $emisor['muni'];

        // Otro municipio 2024 del mismo departamento, CON su propio distrito: la ubicación
        // de la sala tiene que ser coherente, así que se toma un par real del catálogo en
        // lugar de forzar un código inventado.
        ['municipio' => $muniSala, 'distrito' => $distritoSala] = $this->otraUbicacionDelDepartamento($emisor);
        $this->assertNotSame($muniCliente->codigo, $muniSala->codigo, 'El caso requiere dos municipios distintos.');

        $cliente = $this->clienteContribuyente($emisor); // municipio_id = muniCliente
        $sala = ClienteSucursal::factory()->create([
            'cliente_id' => $cliente->id,
            'nombre' => 'Sala Con Municipio Propio',
            'departamento_id' => $depto->id,
            'municipio_id' => $muniSala->id,
            'distrito_id' => $distritoSala->id,
        ]);

        $ccf = $this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $cliente, ['cliente_sucursal_id' => $sala->id]);
        $salida = $this->mapeador->mapear($ccf);

        $this->assertSame($muniSala->codigo, $salida->receptor->municipio);
        $this->assertSame($distritoSala->codigo, $salida->receptor->distrito);
        $this->assertNotSame($muniCliente->codigo, $salida->receptor->municipio);
    }

    /**
     * El cliente que solo llenó «Complemento de dirección» (el formulario lo admite) manda ese
     * texto. Con dirección, viaja la dirección, como siempre.
     */
    public function test_cliente_sin_sala_que_solo_lleno_el_complemento_manda_ese_texto(): void
    {
        Storage::fake((string) config('dte.storage.disk', 'local'));
        $emisor = $this->emisor();
        $solo = ['direccion' => null, 'complemento_direccion' => 'Bodega 3, contiguo al parque de prueba'];

        $ccf = $this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $this->clienteContribuyente($emisor, $solo));
        $fex = $this->generarBorrador(TipoDte::FacturaExportacion, $emisor, Cliente::factory()->exportacion()->create($solo), producto: $ccf->lineas->first()->producto);

        $this->assertSame($solo['complemento_direccion'], $this->jsonDe($ccf)['receptor']['direccion']['complemento']);
        $this->assertSame($solo['complemento_direccion'], $this->jsonDe($fex)['receptor']['complemento']);

        $ccf->cliente->update(['direccion' => 'Calle de prueba 1']);
        $this->assertSame('Calle de prueba 1', $this->mapeador->mapear($ccf->fresh())->receptor->direccion);
    }

    /** Un complemento de más de 200 letras hoy sale con «—»: pasarlo entero frenaría el documento. */
    public function test_el_complemento_usado_como_direccion_entra_en_las_200_letras_del_esquema(): void
    {
        $emisor = $this->emisor();
        $cliente = $this->clienteContribuyente($emisor, ['direccion' => '', 'complemento_direccion' => str_repeat('ñ', 255)]);

        $salida = $this->mapeador->mapear($this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $cliente));

        $this->assertSame(str_repeat('ñ', 200), $salida->receptor->direccion);
    }

    /** La sala se toma como unidad completa: sin dirección propia no se le pone la del cliente. */
    public function test_sala_sin_direccion_no_toma_la_del_cliente_y_el_ccf_sale_con_raya(): void
    {
        Storage::fake((string) config('dte.storage.disk', 'local'));
        $emisor = $this->emisor();
        $cliente = $this->clienteContribuyente($emisor, ['direccion' => 'Calle de la oficina de prueba', 'complemento_direccion' => 'Local 5']);
        $sala = ClienteSucursal::factory()->create(['cliente_id' => $cliente->id, 'direccion' => null]);

        $ccf = $this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $cliente, ['cliente_sucursal_id' => $sala->id]);

        $this->assertSame('—', $this->jsonDe($ccf)['receptor']['direccion']['complemento']);
    }

    /** De punta a punta: la sala que entró por el archivo con la celda «Dirección» vacía factura. */
    public function test_sala_importada_con_la_direccion_vacia_genera_su_ccf(): void
    {
        Storage::fake((string) config('dte.storage.disk', 'local'));
        $emisor = $this->emisor();
        $cliente = $this->clienteContribuyente($emisor);
        $csv = tempnam(sys_get_temp_dir(), 'salas');
        file_put_contents($csv, "No.,Nombre comercial,Dirección,Distrito,Municipio,Departamento\n"
            ."1,Sala importada de prueba,,{$emisor['distrito']->nombre},{$emisor['muni']->nombre},{$emisor['depto']->nombre}\n");

        try {
            app(ImportadorSalas::class)->importar($cliente, $csv);
        } finally {
            @unlink($csv);
        }
        $sala = $cliente->sucursales()->sole();
        $this->assertTrue(blank($sala->direccion));
        $ccf = $this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $cliente, ['cliente_sucursal_id' => $sala->id]);

        $this->assertSame(EstadoDte::Generado, $ccf->estado);
        $receptor = $this->jsonDe($ccf)['receptor'];
        $this->assertSame('Sala importada de prueba', $receptor['nombreComercial']);
        $this->assertSame('—', $receptor['direccion']['complemento']);
    }

    public function test_receptor_usa_contacto_de_la_sala_cuando_lo_tiene(): void
    {
        $emisor = $this->emisor();
        $cliente = $this->clienteContribuyente($emisor, ['telefono' => '2100-1111', 'correo' => 'cliente@x.sv']);
        $sala = ClienteSucursal::factory()->create([
            'cliente_id' => $cliente->id,
            'departamento_id' => $emisor['depto']->id,
            'municipio_id' => $emisor['muni']->id,
            'telefono' => '2500-9999',
            'correo' => 'sala@x.sv',
        ]);

        $ccf = $this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $cliente, ['cliente_sucursal_id' => $sala->id]);
        $salida = $this->mapeador->mapear($ccf);

        $this->assertSame('2500-9999', $salida->receptor->telefono);
        $this->assertSame('sala@x.sv', $salida->receptor->correo);
    }

    public function test_receptor_usa_contacto_del_cliente_si_la_sala_no_lo_tiene(): void
    {
        $emisor = $this->emisor();
        $cliente = $this->clienteContribuyente($emisor, ['telefono' => '2100-1111', 'correo' => 'cliente@x.sv']);
        // Sala con contacto vacío (cadena vacía y null): no debe reemplazar al del cliente.
        $sala = ClienteSucursal::factory()->create([
            'cliente_id' => $cliente->id,
            'departamento_id' => $emisor['depto']->id,
            'municipio_id' => $emisor['muni']->id,
            'telefono' => '',
            'correo' => null,
        ]);

        $ccf = $this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $cliente, ['cliente_sucursal_id' => $sala->id]);
        $salida = $this->mapeador->mapear($ccf);

        $this->assertSame('2100-1111', $salida->receptor->telefono);
        $this->assertSame('cliente@x.sv', $salida->receptor->correo);
    }

    /** @return array<string, array{0: ?string, 1: ?string, 2: ?string}> */
    public static function telefonos(): array
    {
        return [
            'sala sin número, cliente completo' => ['s/n', '21001111', '21001111'],
            'sala con siete, cliente completo' => ['2222222', '2100-1111', '2100-1111'],
            'los dos cortos' => ['s/n', '2222222', null],
            'sala vacía y cliente corto' => [null, '2222222', null],
            'sala con ocho justos' => ['25009999', '2100-1111', '25009999'],
            'sala corta y cliente sin teléfono' => ['2222222', null, null],
        ];
    }

    /**
     * El esquema pide de 8 a 30 caracteres o null en el teléfono del receptor. Uno más corto
     * frenaba el documento: se usa el del cliente y, si tampoco llega, no se manda.
     */
    #[DataProvider('telefonos')]
    public function test_un_telefono_de_menos_de_ocho_caracteres_no_viaja(?string $deLaSala, ?string $delCliente, ?string $esperado): void
    {
        Storage::fake((string) config('dte.storage.disk', 'local'));
        $emisor = $this->emisor();
        $cliente = $this->clienteContribuyente($emisor, ['telefono' => $delCliente]);
        $sala = ClienteSucursal::factory()->create(['cliente_id' => $cliente->id, 'telefono' => $deLaSala]);

        $ccf = $this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $cliente, ['cliente_sucursal_id' => $sala->id]);

        $this->assertSame($esperado, $this->jsonDe($ccf)['receptor']['telefono']);
    }

    /** El teléfono puede ir null en todos los tipos, así que ninguno se traba por uno corto. */
    #[DataProvider('documentosConNrc')]
    public function test_un_telefono_corto_del_cliente_no_traba_ningun_tipo(string $caso): void
    {
        Storage::fake((string) config('dte.storage.disk', 'local'));
        $emisor = $this->emisor();

        $this->assertNull($this->jsonDe($this->documento($caso, $emisor, ['telefono' => '2222222']))['receptor']['telefono']);
    }

    public function test_nota_credito_aplica_la_misma_regla_de_contacto_de_sala(): void
    {
        $emisor = $this->emisor();
        $cliente = $this->clienteContribuyente($emisor, ['telefono' => '2100-1111', 'correo' => 'cliente@x.sv']);
        $sala = ClienteSucursal::factory()->create([
            'cliente_id' => $cliente->id,
            'departamento_id' => $emisor['depto']->id,
            'municipio_id' => $emisor['muni']->id,
            'telefono' => '2500-9999',
            'correo' => 'sala@x.sv',
        ]);

        $ccf = $this->aceptarCcf($this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $cliente, ['cliente_sucursal_id' => $sala->id]));
        $nc = $this->borradores->crearNotaCredito($ccf);
        $this->borradores->acreditarLinea($nc, $ccf->lineas()->first(), cantidad: 4);
        $this->generacion->generar($nc);

        $salida = $this->mapeador->mapear($nc->refresh());

        $this->assertSame('2500-9999', $salida->receptor->telefono);
        $this->assertSame('sala@x.sv', $salida->receptor->correo);
    }

    public function test_receptor_sin_sala_conserva_el_contacto_del_cliente(): void
    {
        $emisor = $this->emisor();
        $cliente = $this->clienteContribuyente($emisor, ['telefono' => '2100-1111', 'correo' => 'cliente@x.sv']);

        $ccf = $this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $cliente); // sin sala

        $salida = $this->mapeador->mapear($ccf);

        $this->assertSame('2100-1111', $salida->receptor->telefono);
        $this->assertSame('cliente@x.sv', $salida->receptor->correo);
    }

    public function test_exportacion_conserva_el_contacto_del_cliente(): void
    {
        // La FEX nunca tiene sala: el contacto sale del cliente, igual que antes.
        $emisor = $this->emisor();
        $pais = Pais::where('codigo', '!=', 'SV')->first();
        $cliente = Cliente::factory()->exportacion()->create([
            'pais_id' => $pais->id,
            'telefono' => '2100-2222',
            'correo' => 'expo@cliente.sv',
        ]);
        $fex = $this->generarBorrador(TipoDte::FacturaExportacion, $emisor, $cliente);

        $salida = $this->mapeador->mapear($fex);

        $this->assertSame('2100-2222', $salida->receptor->telefono);
        $this->assertSame('expo@cliente.sv', $salida->receptor->correo);
    }

    public function test_mapea_factura_01_sin_receptor(): void
    {
        $emisor = $this->emisor();
        $factura = $this->generarBorrador(TipoDte::Factura, $emisor, null);

        $salida = $this->mapeador->mapear($factura);

        $this->assertSame('01', $salida->identificacion->tipoDte);
        $this->assertNull($salida->receptor);
    }

    public function test_mapea_exportacion_con_receptor_extranjero_flete_y_seguro(): void
    {
        $emisor = $this->emisor();
        $pais = Pais::where('codigo', '!=', 'SV')->first();
        $cliente = Cliente::factory()->exportacion()->create(['pais_id' => $pais->id]);
        $fex = $this->generarBorrador(TipoDte::FacturaExportacion, $emisor, $cliente, ['flete' => 5, 'seguro' => 2]);

        $salida = $this->mapeador->mapear($fex);

        $this->assertSame('11', $salida->identificacion->tipoDte);
        $this->assertSame($pais->codigo, $salida->receptor->pais);
        $this->assertSame('5.00', $salida->resumen->flete);
        $this->assertSame('2.00', $salida->resumen->seguro);
        $this->assertSame('100.00', $salida->resumen->totalExportacion);
        $this->assertSame('100.00', $salida->lineas[0]->ventaExportacion);
        $this->assertSame('0.00', $salida->resumen->iva); // exportación: IVA 0
        $this->assertSame(1, $salida->emisor->tipoItemExpor);
        $this->assertSame('01', $salida->emisor->recintoFiscal);
        $this->assertSame('EX-1', $salida->emisor->tipoRegimen);
        $this->assertSame('1000.000', $salida->emisor->regimen);
        $this->assertSame('09', $salida->resumen->codIncoterms);
        $this->assertSame('FOB-Libre a bordo', $salida->resumen->descIncoterms);
    }

    public function test_mapea_nota_credito_con_documento_relacionado(): void
    {
        $emisor = $this->emisor();
        $cliente = $this->clienteContribuyente($emisor);
        // La NC exige un CCF ACEPTADO por Hacienda (con codigoGeneracion oficial).
        $ccf = $this->aceptarCcf($this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $cliente));

        $nc = $this->borradores->crearNotaCredito($ccf);
        $this->borradores->acreditarLinea($nc, $ccf->lineas()->first(), cantidad: 4);
        $this->generacion->generar($nc);

        $salida = $this->mapeador->mapear($nc->refresh());

        $this->assertCount(1, $salida->documentoRelacionado);
        $this->assertSame('03', $salida->documentoRelacionado[0]->tipoDocumento);
        $this->assertSame(2, $salida->documentoRelacionado[0]->tipoGeneracion);
        // El relacionado referencia el codigoGeneracion OFICIAL del CCF aceptado.
        $this->assertSame($ccf->codigo_generacion, $salida->documentoRelacionado[0]->numeroDocumento);
    }

    public function test_nota_credito_averia_con_productos_manuales_genera_json_v3_valido(): void
    {
        config(['dte.json.versiones.05' => 3]);
        // El serializador valida la unidad contra CAT-014 (no contra la tabla UnidadMedida).
        CatalogoMh::firstOrCreate(['cat' => '014', 'codigo' => '59'], ['valor' => 'Unidad']);
        $emisor = $this->emisor();
        $cliente = $this->clienteContribuyente($emisor);
        // CCF realmente aceptado por el MH (aceptarCcf setea sello real + fecha_procesamiento_mh).
        $ccf = $this->aceptarCcf($this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $cliente)); // gravado 100

        $nc = $this->borradores->crearNotaCredito($ccf, ['tipo' => 'averia']);
        // Producto MANUAL que NO está en el CCF (avería lo permite); total dentro del saldo.
        $unidad = UnidadMedida::whereNotNull('codigo')->first();
        $manual = Producto::factory()->create([
            'nombre' => 'Producto avería libre', 'codigo' => 'AVE-9', 'unidad_medida_id' => $unidad->id,
            'precio_unitario' => 2, 'tipo_impuesto' => TipoImpuesto::Gravado->value,
        ]);
        $this->borradores->agregarProductoNotaCreditoAveria($nc, $manual, 3); // 2 × 3 = 6 ≤ 100
        $this->generacion->generar($nc->refresh());

        // JSON oficial serializado (estructura v3).
        $oficial = app(SerializadorNotaCreditoMh::class)->serializar($this->mapeador->mapear($nc->refresh()));

        // Estructura v3.
        $this->assertSame(3, $oficial['identificacion']['version']);
        $this->assertSame(1, $oficial['resumen']['condicionOperacion']);
        $this->assertArrayNotHasKey('totalIva', $oficial['resumen']);
        $this->assertArrayNotHasKey('totalIva', $oficial['cuerpoDocumento'][0]);
        // IVA solo en resumen.tributos[20].
        $this->assertSame('20', $oficial['resumen']['tributos'][0]['codigo']);
        $this->assertSame(round(6 * 0.13, 2), $oficial['resumen']['tributos'][0]['valor']); // 0.78
        // documentoRelacionado y cuerpoDocumento[].numeroDocumento usan el codigoGeneracion del CCF real.
        $this->assertSame($ccf->codigo_generacion, $oficial['documentoRelacionado'][0]['numeroDocumento']);
        $this->assertSame($ccf->codigo_generacion, $oficial['cuerpoDocumento'][0]['numeroDocumento']);
        // La línea de avería es el producto manual (no estaba en el CCF).
        $this->assertSame('AVE-9', $oficial['cuerpoDocumento'][0]['codigo']);
    }

    public function test_usa_snapshots_de_linea_no_producto_actual(): void
    {
        $emisor = $this->emisor();
        $cliente = $this->clienteContribuyente($emisor);
        $producto = $this->producto('Original');
        $ccf = $this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $cliente, producto: $producto);

        // El producto cambia DESPUÉS de generar.
        $producto->update(['nombre' => 'Cambiado', 'precio_unitario' => 999]);

        $salida = $this->mapeador->mapear($ccf->refresh());

        $this->assertSame('Original', $salida->lineas[0]->descripcion);   // snapshot
        $this->assertSame('10.000000', $salida->lineas[0]->precioUnitario); // snapshot
    }

    public function test_agrega_apendice_de_orden_de_compra(): void
    {
        $emisor = $this->emisor();
        $cliente = $this->clienteContribuyente($emisor, ['requiere_orden_compra' => true, 'etiqueta_orden_compra' => 'Orden Selectos']);
        $ccf = $this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $cliente, ['numero_orden_compra' => 'OC-9']);

        $salida = $this->mapeador->mapear($ccf);

        $this->assertCount(1, $salida->apendice);
        $this->assertSame('ordenCompra', $salida->apendice[0]->campo);
        $this->assertSame('Orden Selectos', $salida->apendice[0]->etiqueta);
        $this->assertSame('OC-9', $salida->apendice[0]->valor);
    }

    /**
     * La nota de crédito exige una etiqueta de 3 letras o más y el CCF no: con «OC» el CCF
     * salía y la nota se trababa semanas después.
     */
    public function test_etiqueta_de_orden_de_compra_de_menos_de_tres_letras_viaja_como_orden_de_compra(): void
    {
        Storage::fake((string) config('dte.storage.disk', 'local'));
        $emisor = $this->emisor();
        $producto = $this->producto();

        foreach (['OC' => 'Orden de compra', 'Orden' => 'Orden'] as $guardada => $esperada) {
            foreach ([3, 4] as $version) {
                $cliente = $this->clienteContribuyente($emisor, ['etiqueta_orden_compra' => $guardada]);
                $ccf = $this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $cliente, ['numero_orden_compra' => 'OC-9'], $producto);
                $nc = $this->revertida($ccf, $version);

                foreach ([$ccf, $nc] as $dte) {
                    $this->assertSame([['campo' => 'ordenCompra', 'etiqueta' => $esperada, 'valor' => 'OC-9']], $this->jsonDe($dte)['apendice']);
                }
            }
        }
    }

    /** El esquema admite 25 letras en el código del producto; el sistema, 50. */
    public function test_codigo_de_producto_largo_viaja_recortado_y_en_el_sistema_sigue_completo(): void
    {
        Storage::fake((string) config('dte.storage.disk', 'local'));
        $emisor = $this->emisor();
        $producto = $this->producto();
        $producto->update(['codigo' => 'PIÑA-LECHE-CAJA-24X100G-EXPORTA']); // 31 letras

        $ccf = $this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $this->clienteContribuyente($emisor), producto: $producto);

        $this->assertSame('PIÑA-LECHE-CAJA-24X100G-E', $this->jsonDe($ccf)['cuerpoDocumento'][0]['codigo']);
        $this->assertSame('PIÑA-LECHE-CAJA-24X100G-EXPORTA', $ccf->lineas()->first()->codigo);
    }

    public function test_no_asigna_codigo_generacion_ni_numero_control_si_estan_vacios(): void
    {
        $emisor = $this->emisor();
        $ccf = $this->generarBorrador(TipoDte::CreditoFiscal, $emisor, $this->clienteContribuyente($emisor));

        // La generación ahora asigna numeración oficial (JSON atómico); para probar que el
        // MAPEADOR no la inventa, se vacía explícitamente (documento viejo sin numeración).
        $ccf->numero_control = null;
        $ccf->codigo_generacion = null;
        $ccf->saveQuietly();

        $salida = $this->mapeador->mapear($ccf->refresh());

        $this->assertNull($salida->identificacion->codigoGeneracion);
        $this->assertNull($salida->identificacion->numeroControl);
    }

    public function test_falla_si_validacion_detecta_problemas(): void
    {
        $emisor = $this->emisor();
        // Borrador (no generado) → la validación previa falla.
        $ccf = $this->borradores->crearBorrador([
            'tipo_dte' => TipoDte::CreditoFiscal,
            'cliente_id' => $this->clienteContribuyente($emisor),
            'establecimiento_id' => $emisor['estab']->id,
            'punto_venta_id' => $emisor['pv']->id,
        ]);

        $this->expectException(DteNoMapeableException::class);
        $this->mapeador->mapear($ccf);
    }
}

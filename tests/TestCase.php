<?php

namespace Tests;

use App\Enums\EstadoDte;
use App\Models\Configuracion;
use App\Models\Distrito;
use App\Models\Dte;
use App\Models\Empresa;
use App\Models\Municipio;
use App\Services\Alertas\ComprobadorConexion;
use App\Services\Dte\DteStateMachine;
use App\Support\Correo\CandadoCorreoReal;
use App\Support\Sala;
use App\Support\Ubicacion\UbicacionCoherenteFactory;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\ConexionFalsa;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        // Bota la aplicación PRIMERO (si aún no existe) para tener la configuración
        // RESUELTA disponible. Una config cacheada puede diferir de phpunit.xml —fue
        // exactamente lo que ocurrió: una caché vieja hizo que PHPUnit usara MySQL/
        // dulces_negrita y RefreshDatabase vació la base de desarrollo—. Botar la app
        // aquí carga esa misma config (incluida la cacheada) para poder revisarla.
        if (! $this->app) {
            $this->refreshApplication();
        }

        // CANDADO DURO: corre ANTES de parent::setUp(), que es donde RefreshDatabase
        // dispara `migrate:fresh`. Si la suite no apunta a SQLite :memory: en entorno
        // testing, aborta SIN tocar ninguna base.
        $this->abortarSiLaBaseDeDatosNoEsSegura();

        parent::setUp();

        $this->bloquearHttpReal();

        // La prueba de conexión de los avisos sale a internet: en la suite contesta «hay
        // internet» sin preguntar a nadie. Las pruebas de la red caída ponen su propia
        // ConexionFalsa.
        $this->app->instance(ComprobadorConexion::class, new ConexionFalsa);

        // La caché de `Configuracion` es una propiedad STATIC: vive en el proceso de
        // PHPUnit, no en la aplicación. `RefreshDatabase` borra la FILA entre pruebas
        // pero no la estática, así que una clave escrita por un test seguía
        // resolviéndose en el siguiente —de otra clase, incluso de otra carpeta— como
        // un valor fantasma que ya no está en ninguna base.
        //
        // No es hipotético: `PreflightEmisionProduccionTest` deja
        // `produccion.ultimo_ccf_externo` en '1093' y `PreparacionProduccionTest`, que
        // afirma que esa clave está SIN configurar, fallaba al correr la suite entera y
        // pasaba en aislado. Un fallo que solo aparece según el orden de ejecución es
        // el que enseña a ignorar el rojo.
        //
        // Se limpia acá, para TODA la suite, en vez de en cada setUp que se acuerde:
        // olvidar hacerlo no da un error, da un test que miente.
        Configuracion::olvidarCache();

        // Los nombres de sala también quedan en una estática: el que creó una prueba para un
        // código se le aparecía a la siguiente que usa el mismo.
        Sala::olvidarCache();

        // Siembra roles/permisos (RolesSeeder) para toda prueba con base fresca, igual
        // que en producción. Sin esto, como la autorización pasó a basarse en permisos
        // (User::can), los roles sueltos de cada setUp no tendrían permisos y todo daría
        // 403 (incluido el admin).
        if (in_array(RefreshDatabase::class, class_uses_recursive(static::class), true)) {
            $this->seed(RolesSeeder::class);
        }

        $this->completarDistritoDelEmisorEnPruebas();
    }

    /**
     * CANDADO DE RED DE LA SUITE. Ninguna prueba puede hacer una petición HTTP real.
     *
     * `Http::preventStrayRequests()` hace que cualquier request que NO tenga un
     * `Http::fake()` que la cubra lance una excepción en vez de salir a la red. Se
     * aplica acá, para TODA la suite, en vez de en los tests que se acuerden: hasta
     * ahora estaba en tres archivos sueltos y el resto dependía de que cada test
     * recordara mockear. Un olvido no daba error, daba una prueba que hablaba de
     * verdad con Hacienda, con el firmador o con Cloudflare según qué .env tuviera
     * la máquina — y en CI, según qué red.
     *
     * Es compatible con lo que ya existe: los tests que llaman a `Http::fake()`
     * siguen igual (fake gana), y los que ya llamaban a `preventStrayRequests()`
     * simplemente lo repiten sin efecto. Un test que necesite una respuesta concreta
     * la declara con `Http::fake([...])`, como siempre.
     *
     * Lo que NO hace: no bloquea sockets ni clientes que no pasen por el facade
     * `Http`. Hoy todo el tráfico saliente del proyecto usa ese facade (no hay cURL
     * ni Guzzle directo), así que cubre la superficie completa.
     */
    protected function bloquearHttpReal(): void
    {
        Http::preventStrayRequests();
    }

    /**
     * Completa el DISTRITO de la empresa emisora creada en pruebas.
     *
     * Por qué existe: el CCF (v4), la Factura (v2) y la FEX (v3) llevan
     * `emisor.direccion.distrito`, y desde que la validación previa exige ese campo (para
     * no enviar `distrito: ""`, que Hacienda rechaza) todo emisor debe tener uno coherente
     * con su municipio. Decenas de pruebas construyen su emisor con el mismo bloque
     * copiado que solo fija departamento y municipio; en vez de repetir el arreglo en cada
     * archivo, se completa acá una sola vez.
     *
     * Es deliberadamente conservador:
     *  - No toca una empresa SIN departamento: esos casos prueban justamente la ausencia
     *    de ubicación y deben seguir fallando la validación.
     *  - No toca una empresa que ya trae distrito.
     *  - Respeta el municipio elegido si existe un distrito suyo; solo lo realinea cuando
     *    ese municipio no tiene ningún distrito (catálogo incompleto para ese caso).
     *
     * Solo aplica en la suite: no hay ningún equivalente en producción.
     */
    protected function completarDistritoDelEmisorEnPruebas(): void
    {
        // Se registra en CADA setUp a propósito: la aplicación se rebota por prueba y con
        // ella el dispatcher de eventos de Eloquent, así que un listener registrado una
        // sola vez solo viviría en la primera prueba del proceso.
        Empresa::created(function (Empresa $empresa) {
            if (blank($empresa->departamento_id) || filled($empresa->distrito_id)) {
                return;
            }

            $municipio = $empresa->municipio_id ? Municipio::find($empresa->municipio_id) : null;

            $distrito = $municipio && filled($municipio->codigo)
                ? Distrito::where('departamento_id', $empresa->departamento_id)
                    ->where('municipio_codigo', $municipio->codigo)->orderBy('id')->first()
                : null;

            if (! $distrito) {
                $tercia = UbicacionCoherenteFactory::tercia((int) $empresa->departamento_id);
                if (blank($tercia['distrito_id'])) {
                    return; // catálogo sin distritos vinculados: no se inventa nada
                }
                $empresa->municipio_id = $tercia['municipio_id'];
                $distrito = Distrito::find($tercia['distrito_id']);
            }

            $empresa->distrito_id = $distrito->id;
            $empresa->saveQuietly();
        });
    }

    /**
     * CANDADO DE SEGURIDAD DE LA SUITE. Se ejecuta en {@see setUp()} ANTES de
     * `parent::setUp()` (y por tanto ANTES de que RefreshDatabase ejecute
     * `migrate:fresh`). Si la configuración RESUELTA de base de datos no es la de
     * pruebas (SQLite :memory: en entorno testing), lanza una excepción y NO se toca
     * ninguna base. Nace de un incidente real: una caché de configuración vieja hizo
     * que la suite usara MySQL/dulces_negrita y RefreshDatabase vació la base local.
     */
    protected function abortarSiLaBaseDeDatosNoEsSegura(): void
    {
        $config = $this->app->make('config');
        $conexionPorDefecto = (string) $config->get('database.default');

        $motivo = self::motivoBaseDeDatosInsegura(
            esEntornoTesting: $this->app->environment('testing'),
            conexionPorDefecto: $conexionPorDefecto,
            sqliteDatabase: $config->get('database.connections.sqlite.database'),
            driverConexionActiva: (string) $config->get("database.connections.{$conexionPorDefecto}.driver"),
            nombreBaseActiva: (string) $config->get("database.connections.{$conexionPorDefecto}.database"),
            mysqlEfimeraDeCi: self::mysqlEfimeraDeCiSolicitada(),
            hostBaseActiva: (string) $config->get("database.connections.{$conexionPorDefecto}.host"),
            urlBaseActiva: (string) $config->get("database.connections.{$conexionPorDefecto}.url"),
        );

        if ($motivo === null) {
            return;
        }

        $mensaje = 'PRUEBAS BLOQUEADAS: la suite no está usando SQLite :memory:. Se evitó tocar una base real. ('.$motivo.')';

        // Ruidoso en STDERR además de la excepción, por si algún runner captura el throw.
        fwrite(STDERR, PHP_EOL.$mensaje.PHP_EOL);

        throw new \RuntimeException($mensaje);
    }

    /**
     * ¿Pidió el entorno la ÚNICA excepción al candado: la MySQL efímera de la CI?
     *
     * Existe porque SQLite no hace cumplir el largo de un VARCHAR ni bloquea filas con
     * lockForUpdate, y producción corre en MySQL: hay errores que solo aparecen ahí. La
     * CI levanta un contenedor MySQL que vive minutos y no guarda nada, y es el único
     * sitio donde la suite puede usar otra base.
     *
     * Hacen falta las DOS señales del proceso: `GITHUB_ACTIONS=true`, que pone el
     * runner de GitHub, y la bandera explícita `PRUEBAS_MYSQL_EFIMERA=1`, que solo pone
     * el job de MySQL del workflow. Ninguna de las dos está en una máquina de
     * desarrollo, así que el incidente original —una caché de configuración apuntando a
     * MySQL— sigue bloqueado. Y aun con las dos, {@see motivoMysqlEfimeraInsegura()}
     * exige que la base sea exactamente `testing` en un host local.
     */
    public static function mysqlEfimeraDeCiSolicitada(): bool
    {
        return getenv('GITHUB_ACTIONS') === 'true' && getenv('PRUEBAS_MYSQL_EFIMERA') === '1';
    }

    /**
     * Lógica PURA del candado (sin botar la app, testeable de forma aislada). Devuelve
     * `null` si la configuración de base es segura para pruebas, o un motivo si NO lo es.
     * Aborta ante CUALQUIERA de las condiciones peligrosas.
     *
     * Con `$mysqlEfimeraDeCi` no se relaja nada por defecto: se cambia la pregunta.
     * En vez de «¿es SQLite :memory:?» se exige que sea la MySQL desechable de la CI y
     * ninguna otra.
     */
    public static function motivoBaseDeDatosInsegura(
        bool $esEntornoTesting,
        string $conexionPorDefecto,
        mixed $sqliteDatabase,
        string $driverConexionActiva,
        string $nombreBaseActiva,
        bool $mysqlEfimeraDeCi = false,
        string $hostBaseActiva = '',
        string $urlBaseActiva = '',
    ): ?string {
        if (! $esEntornoTesting) {
            return 'el entorno activo no es testing';
        }

        if ($mysqlEfimeraDeCi) {
            return self::motivoMysqlEfimeraInsegura($conexionPorDefecto, $driverConexionActiva, $nombreBaseActiva, $hostBaseActiva, $urlBaseActiva);
        }

        if ($conexionPorDefecto !== 'sqlite') {
            return "la conexión por defecto es '{$conexionPorDefecto}', no sqlite";
        }

        if ($sqliteDatabase !== ':memory:') {
            return 'la base sqlite no es :memory:';
        }

        if (strtolower($driverConexionActiva) === 'mysql') {
            return 'la conexión activa usa el driver mysql';
        }

        if (str_contains(strtolower($nombreBaseActiva), 'dulces_negrita')) {
            return "el nombre de base contiene 'dulces_negrita'";
        }

        return null;
    }

    /**
     * La MySQL de la CI solo pasa si es EXACTAMENTE la del contenedor del workflow: una
     * base llamada `testing` en el propio runner. Cualquier otro nombre o host (una base
     * de desarrollo, un servidor remoto) se bloquea aunque la CI haya pedido la
     * excepción.
     *
     * La URL de conexión tiene que estar VACÍA: Laravel la aplica por encima de host y
     * database al conectar, así que con una URL puesta lo que aquí se revisa no sería la
     * base que RefreshDatabase termina vaciando.
     */
    private static function motivoMysqlEfimeraInsegura(
        string $conexionPorDefecto,
        string $driverConexionActiva,
        string $nombreBaseActiva,
        string $hostBaseActiva,
        string $urlBaseActiva,
    ): ?string {
        if ($conexionPorDefecto !== 'mysql' || strtolower($driverConexionActiva) !== 'mysql') {
            return 'se pidió la MySQL efímera de la CI pero la conexión activa no es mysql';
        }

        if ($urlBaseActiva !== '') {
            return 'la MySQL efímera de la CI no admite una URL de conexión (DB_URL), que pisaría host y base';
        }

        if ($nombreBaseActiva !== 'testing') {
            return "la MySQL efímera de la CI debe llamarse 'testing', no '{$nombreBaseActiva}'";
        }

        if (! in_array($hostBaseActiva, ['127.0.0.1', 'localhost'], true)) {
            return "la MySQL efímera de la CI debe estar en el runner, no en '{$hostBaseActiva}'";
        }

        return null;
    }

    /**
     * Credenciales FICTICIAS del ambiente de pruebas del Ministerio de Hacienda.
     *
     * POR QUÉ EXISTE. Varios tests de transmisión e invalidación mockean toda la
     * red con `Http::fake()` pero morían antes de llegar a ella, porque
     * `DteTransmisionAuthService` aborta —con razón— cuando no hay credenciales de
     * apitest. El resultado era una suite que se ponía roja en las máquinas sin
     * DTE_TEST_USER/DTE_TEST_PASSWORD en el .env: quince fallos que no señalaban
     * ninguna regresión y que enseñaban a ignorar el rojo.
     *
     * Estas credenciales NO abren ninguna puerta: son texto inventado, la red
     * sigue mockeada y phpunit.xml mantiene apagados firma, transmisión y
     * producción. Lo único que hacen es dejar que el test llegue a la parte que
     * quiere probar.
     *
     * Si algún día hiciera falta un test que hable de verdad con apitest, ese sí
     * tendría que exigir credenciales reales y saltarse cuando falten — pero
     * entonces sería un test de integración, no de la suite.
     */
    protected function credencialesApitestFicticias(): void
    {
        config([
            'dte.transmision.usuario_testing' => 'usuario-apitest-de-prueba',
            'dte.transmision.password_testing' => 'password-apitest-de-prueba',
        ]);
    }

    /**
     * Declara que ESTE test simula PRODUCCIÓN a efectos del CORREO: el candado
     * {@see CandadoCorreoReal} solo permite envío real cuando el
     * entorno es `production`, así que sin esto todo envío queda 'simulado'.
     *
     * Sustituye el candado en el contenedor en vez de cambiar el entorno REAL de la app:
     * con `app()->environment('production')` los comandos de base de datos (seeders,
     * migraciones) pedirían confirmación interactiva y la suite quedaría inutilizable.
     * Que `permiteEnvioReal()` lea de verdad el entorno se prueba aparte, en
     * CandadoCorreoRealTest.
     *
     * El correo nunca sale de verdad: los tests usan Mail::fake().
     */
    protected function simularProduccionCorreo(): void
    {
        config(['mail.default' => 'smtp']); // transporte real configurado

        $this->app->instance(CandadoCorreoReal::class, new class extends CandadoCorreoReal
        {
            public function permiteEnvioReal(): bool
            {
                return true;
            }

            public function entorno(): string
            {
                return 'production';
            }
        });
    }

    /**
     * Deja un CCF ACEPTADO REALMENTE por Hacienda (numeración oficial, sello real y
     * fecha_procesamiento_mh), como exige la regla de negocio para crear notas de crédito
     * (Dte::aceptadoRealmentePorMh()). NO usa sello mock: representa una aceptación real del MH.
     */
    protected function aceptarCcf(Dte $ccf): Dte
    {
        if ($ccf->estado === EstadoDte::Borrador) {
            app(DteStateMachine::class)->transicionar($ccf, EstadoDte::Generado);
        }

        $ccf->numero_control = $ccf->numero_control ?: ('DTE-03-M001P001-'.str_pad((string) $ccf->id, 15, '0', STR_PAD_LEFT));
        $ccf->codigo_generacion = $ccf->codigo_generacion ?: strtoupper((string) Str::uuid());
        $ccf->sello_recepcion = '2026'.strtoupper(Str::random(36)); // sello realista (no mock)
        $ccf->fecha_procesamiento_mh = now();
        $ccf->estado = EstadoDte::Aceptado;
        $ccf->save();

        return $ccf->refresh();
    }

    /**
     * Salta el test fuera de SQLite: para los que describen la suite en memoria
     * (triggers, `sqlite_master`, el `FOR UPDATE` descartado). El job «PHPUnit (MySQL
     * estricto)» corre la misma suite y ahí esas afirmaciones no aplican.
     */
    protected function soloEnSqlite(string $motivo): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Solo en SQLite: '.$motivo.'.');
        }
    }

    /**
     * Llamar después de cambiar el esquema (Schema::drop, `down()`/`up()` de una
     * migración) dentro de un test con RefreshDatabase.
     *
     * En MySQL todo DDL confirma por su cuenta la transacción abierta, pero Laravel
     * sigue contándola: el siguiente `DB::transaction()` de la aplicación abre un
     * SAVEPOINT que no existe y, si falla, el rollback revienta con «SAVEPOINT trans2
     * does not exist» en vez de mostrar el error real. Se baja el contador a cero
     * para que la aplicación abra transacciones de verdad, como en producción.
     * Al terminar, RefreshDatabase ve que no hay transacción y vuelve a migrar
     * antes del test siguiente. En SQLite el DDL es transaccional y no se toca nada.
     */
    protected function realinearTransaccionTrasDdl(): void
    {
        $conexion = DB::connection();

        if ($conexion->getDriverName() !== 'mysql' || $conexion->getPdo()->inTransaction()) {
            return;
        }

        while ($conexion->transactionLevel() > 0) {
            $conexion->rollBack();
        }
    }
}

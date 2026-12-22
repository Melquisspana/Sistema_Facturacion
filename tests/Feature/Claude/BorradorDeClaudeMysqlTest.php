<?php

namespace Tests\Feature\Claude;

use App\Models\Dte;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\PreparaPedidoDeClaude;
use Tests\TestCase;

/**
 * El mismo pedido dos veces A LA VEZ (el celular reintenta mientras el primero sigue
 * corriendo) deja un solo borrador. Lo garantiza el candado de la fila del cliente, que
 * SQLite ignora: esta prueba solo corre en el job «PHPUnit (MySQL estricto)».
 *
 * Mismo molde que CorrelativoAnualMysqlTest: dos conexiones reales con datos CONFIRMADOS, sin
 * RefreshDatabase, y la base recién migrada al empezar y al terminar.
 *  1. la conexión B deja el borrador y tiene su transacción ABIERTA;
 *  2. la principal manda el mismo pedido: queda esperando el candado y no crea nada;
 *  3. B confirma; ahora la principal devuelve el que ya estaba.
 */
class BorradorDeClaudeMysqlTest extends TestCase
{
    use PreparaPedidoDeClaude;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('El bloqueo de fila solo se puede probar en MySQL (job «PHPUnit (MySQL estricto)»).');
        }
        Artisan::call('migrate:fresh');
        $this->prepararVenta();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        if ($this->app && DB::connection()->getDriverName() === 'mysql') {
            DB::purge('mysql_concurrente');
            // Deja la base como la encontraría RefreshDatabase: recién migrada, sin datos de prueba.
            Artisan::call('migrate:fresh');
        }
        parent::tearDown();
    }

    public function test_el_mismo_pedido_en_dos_conexiones_deja_un_solo_borrador(): void
    {
        config(['database.connections.mysql_concurrente' => config('database.connections.mysql')]);
        $principal = DB::getDefaultConnection();

        // 1. Conexión B: deja el borrador y no confirma (el candado sigue tomado).
        DB::setDefaultConnection('mysql_concurrente');
        DB::connection('mysql_concurrente')->beginTransaction();
        $primero = $this->dejar();
        DB::setDefaultConnection($principal);
        $this->assertSame('hecho', $primero['estado'], $primero['texto']);

        // 2. La principal espera el candado del cliente; al vencer la espera no queda nada.
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        $mientras = $this->dejar();
        $this->assertSame('falta', $mientras['estado'], 'El segundo pedido no esperó el candado del cliente.');
        $this->assertSame(['sistema'], array_column($mientras['preguntas'], 'campo'));
        $this->assertSame(0, Dte::count());

        // 3. B confirma: el mismo pedido devuelve el que ya estaba.
        DB::connection('mysql_concurrente')->commit();
        $segundo = $this->dejar();
        $this->assertSame('ya_estaba', $segundo['estado'], $segundo['texto']);
        $this->assertSame($primero['enlace'], $segundo['enlace']);
        $this->assertSame(1, Dte::count());
    }
}

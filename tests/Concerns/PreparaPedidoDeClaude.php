<?php

namespace Tests\Concerns;

use App\Enums\EstadoDte;
use App\Models\Cliente;
use App\Models\ClienteSucursal;
use App\Models\Dte;
use App\Models\Empresa;
use App\Models\Establecimiento;
use App\Models\Producto;
use App\Models\PuntoVenta;
use App\Services\Dte\BorradorDeClaude;
use Illuminate\Support\Carbon;

/**
 * Lo que hace falta para que Claude deje un borrador: el emisor, un cliente con su sala y dos
 * productos. Todo inventado.
 */
trait PreparaPedidoDeClaude
{
    use PreparaEmisorDte;

    /** @var array{estab: Establecimiento, pv: PuntoVenta, empresa: Empresa} */
    protected array $emisor;

    protected Cliente $cliente;

    protected ClienteSucursal $sala;

    protected Producto $leche;

    protected Producto $coco;

    protected function prepararVenta(): void
    {
        // Las órdenes de compra llevan el año y el mes: la fecha queda fija.
        Carbon::setTestNow('2026-12-21 09:00:00');
        $this->seedCatalogosDte();
        $this->emisor = $this->crearEmisorDte();
        $this->cliente = $this->clienteDePrueba(['nombre' => 'Súper Ejemplo, S.A. de C.V.', 'num_documento' => '0614-010101-101-1', 'nrc' => '123456-7']);
        $this->sala = $this->salaDePrueba(['nombre' => 'Centro', 'codigo' => '0960']);
        $this->leche = Producto::factory()->create(['codigo' => 'DL-01', 'codigo_barra' => '7400000000017', 'nombre' => 'Dulce de leche', 'precio_unitario' => 1.05]);
        $this->coco = Producto::factory()->create(['codigo' => 'CO-01', 'nombre' => 'Coco 100 g', 'precio_unitario' => 0.95]);
    }

    /** @param  array<string, mixed>  $datos */
    protected function clienteDePrueba(array $datos): Cliente
    {
        return Cliente::factory()->contribuyente()->create($datos + ['correo' => 'cliente@cliente.example.com']);
    }

    /** @param  array<string, mixed>  $datos */
    protected function salaDePrueba(array $datos, ?Cliente $cliente = null): ClienteSucursal
    {
        return ClienteSucursal::factory()->create($datos + ['cliente_id' => ($cliente ?? $this->cliente)->id])->refresh();
    }

    /**
     * Un pedido que se puede dejar tal cual, con lo que se le quiera cambiar encima.
     *
     * @param  array<string, mixed>  $cambios
     * @return array<string, mixed>
     */
    protected function pedidoDeClaude(array $cambios = []): array
    {
        return array_replace([
            'mensaje' => 'haceme un CCF para súper ejemplo centro, 24 de leche y 12 de coco',
            'cliente' => 'súper ejemplo',
            'sala' => 'centro',
            'productos' => [
                ['producto' => 'dulce de leche', 'cantidad' => 24],
                ['producto' => 'coco', 'cantidad' => 12],
            ],
        ], $cambios);
    }

    /**
     * @param  array<string, mixed>  $cambios
     * @return array{estado: string, texto: string, enlace: ?string, preguntas: list<array{campo: string, pregunta: string, opciones: list<array{valor: string, texto: string}>}>}
     */
    protected function dejar(array $cambios = []): array
    {
        return app(BorradorDeClaude::class)->dejar($this->pedidoDeClaude($cambios));
    }

    /** Cambia el estado (y lo que se quiera) de un documento sin pasar por la emisión. */
    protected function poner(Dte $dte, EstadoDte $estado, array $datos = []): Dte
    {
        Dte::withoutEvents(fn () => $dte->forceFill($datos + ['estado' => $estado->value])->save());

        return $dte->refresh();
    }
}

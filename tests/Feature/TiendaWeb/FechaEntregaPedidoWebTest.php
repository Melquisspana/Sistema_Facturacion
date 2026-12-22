<?php

namespace Tests\Feature\TiendaWeb;

use App\Enums\EstadoPedidoWeb;
use App\Models\Dte;
use App\Models\PedidoSala;
use App\Models\PedidoWeb;
use App\Models\Ruta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\PreparaEmisorDte;
use Tests\TestCase;

/**
 * La fecha tope de los pedidos web por ruta (21/12/2026): el día del pago en El Salvador más
 * 10 días corridos. Se calcula en el momento; lo vencido sin entregar es lo mismo en el
 * modelo ({@see PedidoWeb::entregaVencida()}) y en «Requieren atención». Datos inventados.
 */
class FechaEntregaPedidoWebTest extends TestCase
{
    use PreparaEmisorDte;
    use RefreshDatabase;

    /** Por ruta, con zona, pagado y sin nada más que pida atención. */
    private function pedido(string $pagado, array $extra = [], array $sala = []): PedidoWeb
    {
        $n = PedidoWeb::count() + 1;
        $pedido = PedidoSala::create($sala + [
            'origen' => 'web', 'ruta_id' => Ruta::firstOrCreate(['nombre' => 'Zona Inventada'])->id,
            'fecha' => '2026-11-15', 'estado' => 'registrado',
        ]);

        return PedidoWeb::create($extra + [
            'pedido_sala_id' => $pedido->id, 'web_id' => $n, 'codigo' => 'LN-TEST-0000-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'idioma' => 'es', 'pagado_en' => Carbon::parse($pagado)->setTimezone(config('app.timezone')),
            'alerta' => '', 'total_centavos' => 345, 'moneda' => 'USD',
            'cliente_nombre' => 'Compradora Inventada', 'cliente_correo' => 'compradora@example.test', 'cliente_telefono' => '70000000',
            'entrega_tipo' => 'ruta', 'cajitas_detalle' => [], 'lineas' => [], 'pasarela' => 'prueba',
            'estado' => EstadoPedidoWeb::Facturado,
        ])->refresh();
    }

    private function facturaInvalidada(): Dte
    {
        $this->seedCatalogosDte();

        return Dte::withoutEvents(fn () => Dte::create([
            'tipo_dte' => '01', 'estado' => 'invalidado', 'ambiente' => '00',
            'establecimiento_id' => $this->crearEmisorDte()['estab']->id, 'fecha_emision' => '2026-11-15', 'hora_emision' => '09:00:00',
        ]));
    }

    private function requierenAtencion(): array
    {
        return PedidoWeb::query()->requiereAtencion()->orderBy('id')->pluck('id')->all();
    }

    public function test_el_tope_es_el_dia_del_pago_en_el_salvador_mas_diez_dias_corridos(): void
    {
        $this->travelTo(Carbon::parse('2026-11-16 09:00', 'America/El_Salvador'));

        // Las 23:30 del 15/11 en El Salvador ya son el 16/11 en UTC: cuenta el día de acá.
        $this->assertSame('2026-11-25', $this->pedido('2026-11-16T05:30:00Z')->entregaHasta());
        // El 22/11/2026 es domingo: no se corre.
        $this->assertSame('2026-11-22', $this->pedido('2026-11-12T18:00:00Z')->entregaHasta());
        // Pasa de mes y de año.
        $this->assertSame('2027-01-04', $this->pedido('2026-12-25T18:00:00Z')->entregaHasta());
    }

    public function test_el_que_recoge_y_el_que_no_tiene_zona_no_llevan_fecha(): void
    {
        $this->travelTo(Carbon::parse('2026-11-16 09:00', 'America/El_Salvador'));
        $recoger = $this->pedido('2026-11-16T14:00:00Z', ['entrega_tipo' => 'recoger'], ['ruta_id' => null]);
        $porAsignar = $this->pedido('2026-11-16T14:00:00Z', sala: ['ruta_id' => null]);

        foreach ([$recoger, $porAsignar] as $web) {
            $this->assertNull($web->entregaHasta());
            $this->assertNull($web->entregaEstimada());
        }

        // Con zona, la fecha sale sola y sigue contando desde el pago.
        $porAsignar->pedidoSala->update(['ruta_id' => Ruta::create(['nombre' => 'Otra Zona Inventada'])->id]);
        $this->assertSame('2026-11-26', $porAsignar->refresh()->entregaHasta());
        $this->assertSame('2026-11-26', $porAsignar->entregaEstimada());
    }

    public function test_a_la_pagina_no_se_le_manda_una_fecha_que_ya_paso(): void
    {
        $web = $this->pedido('2026-11-16T05:30:00Z');

        $this->travelTo(Carbon::parse('2026-11-25 23:59:59', 'America/El_Salvador'));
        $this->assertSame('2026-11-25', $web->entregaEstimada());

        $this->travel(1)->seconds();
        $this->assertNull($web->entregaEstimada());
        $this->assertSame('2026-11-25', $web->entregaHasta(), 'El vendedor y la oficina la siguen viendo.');
    }

    public function test_entregado_anulado_o_con_la_factura_invalidada_no_llevan_fecha_ni_avisan(): void
    {
        $terminados = [
            $this->pedido('2026-11-15T18:00:00Z', ['entregado_en' => '2026-11-20 10:00:00']),
            $this->pedido('2026-11-15T18:00:00Z', sala: ['estado' => 'anulado']),
            $this->pedido('2026-11-15T18:00:00Z', ['dte_id' => $this->facturaInvalidada()->id]),
            $this->pedido('2026-11-15T18:00:00Z', ['entrega_tipo' => 'recoger'], ['ruta_id' => null]),
        ];

        foreach (['2026-11-18', '2026-11-26', '2027-06-01'] as $dia) {
            $this->travelTo(Carbon::parse($dia.' 09:00', 'America/El_Salvador'));
            foreach ($terminados as $web) {
                $this->assertNull($web->entregaHasta());
                $this->assertNull($web->entregaEstimada());
                $this->assertFalse($web->entregaVencida());
            }
            $this->assertSame([], $this->requierenAtencion());
        }
    }

    /** Pago, ahora y si ya se pasó. Los días se cuentan en El Salvador (UTC−6). */
    public static function bordes(): array
    {
        $casos = [
            'primer segundo del día, el último día' => ['2026-11-15T06:00:00Z', '2026-11-26T05:59:59Z', false],
            'primer segundo del día, al otro día' => ['2026-11-15T06:00:00Z', '2026-11-26T06:00:00Z', true],
            'último segundo del día, el último día' => ['2026-11-16T05:59:59Z', '2026-11-26T05:59:59Z', false],
            'último segundo del día, al otro día' => ['2026-11-16T05:59:59Z', '2026-11-26T06:00:00Z', true],
            'pagó un segundo después, todavía no' => ['2026-11-16T06:00:00Z', '2026-11-26T06:00:00Z', false],
            'el mismo día del pago' => ['2026-11-16T05:59:59Z', '2026-11-16T05:59:59Z', false],
        ];
        $salida = [];
        foreach (['America/El_Salvador', 'UTC'] as $zona) {
            foreach ($casos as $nombre => $caso) {
                $salida[$nombre.' ('.$zona.')'] = [$zona, ...$caso];
            }
        }

        return $salida;
    }

    #[DataProvider('bordes')]
    public function test_vencido_es_lo_mismo_en_el_pedido_y_en_requieren_atencion(string $zona, string $pagado, string $ahora, bool $vencido): void
    {
        $anterior = date_default_timezone_get();
        try {
            // Como arranca Laravel con esa zona: guarda y lee las fechas en ella.
            config(['app.timezone' => $zona]);
            date_default_timezone_set($zona);
            $this->travelTo(Carbon::parse($ahora));
            $web = $this->pedido($pagado);

            $this->assertSame($vencido, $web->entregaVencida());
            $this->assertSame($vencido ? [$web->id] : [], $this->requierenAtencion());
        } finally {
            date_default_timezone_set($anterior);
        }
    }

    /**
     * La página le dice a cualquiera «10 días como máximo» y pasado eso muestra el atraso,
     * aunque el pedido no tenga zona: la oficina se entera igual, sin inventarle una fecha.
     */
    public function test_sin_zona_y_pasados_los_diez_dias_la_oficina_se_entera(): void
    {
        $web = $this->pedido('2026-11-15T18:00:00Z', sala: ['ruta_id' => null]);

        $this->travelTo(Carbon::parse('2026-11-26 00:00', 'America/El_Salvador'));

        $this->assertNull($web->entregaHasta());
        $this->assertTrue($web->entregaVencida());
        $this->assertSame([$web->id], $this->requierenAtencion());
    }

    /** El que nunca llegó a la fábrica ya está arriba por «Para revisar»; no se repite el motivo. */
    public function test_sin_pedido_de_fabrica_no_cuenta_como_vencido(): void
    {
        $web = $this->pedido('2026-11-15T18:00:00Z', ['pedido_sala_id' => null]);
        $this->travelTo(Carbon::parse('2026-12-20 09:00', 'America/El_Salvador'));

        $this->assertNull($web->entregaHasta());
        $this->assertFalse($web->entregaVencida());
        $this->assertSame([], $this->requierenAtencion());
    }
}

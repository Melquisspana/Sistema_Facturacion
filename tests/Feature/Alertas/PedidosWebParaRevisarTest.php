<?php

namespace Tests\Feature\Alertas;

use App\Enums\EstadoPedidoWeb;
use App\Models\PedidoSala;
use App\Models\PedidoWeb;
use App\Models\User;
use App\Services\Alertas\Avisador;
use App\Services\Alertas\Detectores\PedidosWebParaRevisar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** El aviso de pedidos web que no se facturaron solos (ADR 0011). Datos inventados. */
class PedidosWebParaRevisarTest extends TestCase
{
    use RefreshDatabase;

    private function pedido(int $n, EstadoPedidoWeb $estado, array $extra = []): PedidoWeb
    {
        return PedidoWeb::create($extra + [
            'web_id' => $n, 'codigo' => 'LN-TEST-0000-000'.$n, 'idioma' => 'es', 'pagado_en' => now(),
            'alerta' => '', 'total_centavos' => 345, 'moneda' => 'USD',
            'cliente_nombre' => 'Cliente Secreto', 'cliente_correo' => 'secreto@example.test', 'cliente_telefono' => '70000000',
            'entrega_tipo' => 'recoger', 'cajitas_detalle' => [], 'lineas' => [], 'pasarela' => 'prueba',
            'estado' => $estado, 'motivo_revision' => $estado === EstadoPedidoWeb::ParaRevisar ? 'Motivo inventado' : null,
        ]);
    }

    public function test_cuenta_los_pedidos_para_revisar_sin_datos_del_cliente(): void
    {
        $this->travelTo(Carbon::parse('2026-11-16 09:00', 'America/El_Salvador'));
        $detector = app(PedidosWebParaRevisar::class);
        $this->assertTrue($detector->aplica());
        $this->pedido(1, EstadoPedidoWeb::Importado);
        $this->assertNull($detector->revisar(), 'Sin pedidos para revisar, todo bien.');

        $this->pedido(2, EstadoPedidoWeb::ParaRevisar);
        $this->travel(5)->minutes();
        $this->pedido(3, EstadoPedidoWeb::ParaRevisar);
        $this->pedido(4, EstadoPedidoWeb::Facturado);

        $h = $detector->revisar();

        $this->assertSame(2, $h->conteo);
        $this->assertSame('2 pedidos web requieren atención', $h->titulo);
        $this->assertStringContainsString('LN-TEST-0000-0002', $h->detalle);
        $this->assertStringContainsString('LN-TEST-0000-0003', $h->detalle);
        $this->assertStringContainsString('lista de pedidos web', $h->queHacer);
        $this->assertStringContainsString('motivo y las alertas', $h->queHacer);
        $this->assertSame('2026-11-16 09:00', $h->desde->format('Y-m-d H:i'), 'Desde el más viejo.');
        $texto = $h->titulo.$h->detalle.$h->queHacer;
        $this->assertStringNotContainsString('Secreto', $texto);
        $this->assertStringNotContainsString('secreto@example.test', $texto);
        $this->assertStringNotContainsString('Motivo inventado', $texto, 'El motivo queda en el pedido, no en el correo.');
        $this->assertStringNotContainsString('$', $texto, 'Sin montos.');

        $this->assertNotNull(
            collect(app(Avisador::class)->detectores())->first(fn ($d) => $d instanceof PedidosWebParaRevisar),
            'Está entre los detectores que corre alertas:revisar.',
        );
    }

    public function test_una_factura_que_sigue_facturando_mas_de_media_hora_tambien_avisa(): void
    {
        $this->travelTo(Carbon::parse('2026-11-16 09:00', 'America/El_Salvador'));
        $detector = app(PedidosWebParaRevisar::class);
        $this->pedido(1, EstadoPedidoWeb::Facturando);

        $this->travel(PedidosWebParaRevisar::MINUTOS_TRABADO - 1)->minutes();
        $this->assertNull($detector->revisar(), 'Recién empezada todavía no está trabada.');

        $this->travel(2)->minutes();
        $h = $detector->revisar();
        $this->assertSame(1, $h->conteo);
        $this->assertStringContainsString('LN-TEST-0000-0001', $h->detalle);
    }

    public function test_un_pedido_pagado_que_sigue_sin_factura_pasada_media_hora_avisa_y_el_boton_abre_la_lista(): void
    {
        $this->travelTo(Carbon::parse('2026-11-16 09:00', 'America/El_Salvador'));
        $detector = app(PedidosWebParaRevisar::class);
        $this->pedido(1, EstadoPedidoWeb::Importado);

        $this->travel(29)->minutes();
        $this->assertNull($detector->revisar(), 'Recién importado: la factura todavía puede salir.');

        $this->travel(2)->minutes();
        $h = $detector->revisar();
        $this->assertSame(1, $h->conteo);
        $this->assertSame('Pedidos: LN-TEST-0000-0001.', $h->detalle);
        $this->assertSame('facturacion.pedidos-web.index', $h->enlace);
    }

    public function test_un_pedido_viejo_al_que_se_le_acaba_de_dar_reintentar_no_avisa(): void
    {
        $this->travelTo(Carbon::parse('2026-11-16 09:00', 'America/El_Salvador'));
        $pedido = $this->pedido(1, EstadoPedidoWeb::ParaRevisar);
        $this->travel(2)->days();
        $usuario = User::factory()->create(['activo' => true]);
        $usuario->givePermissionTo(['dte.ver', 'dte.gestionar']);

        $this->actingAs($usuario)->post(route('facturacion.pedidos-web.reintentar', $pedido))->assertRedirect();

        $this->assertSame(EstadoPedidoWeb::Importado, $pedido->refresh()->estado);
        $this->assertNull(app(PedidosWebParaRevisar::class)->revisar(), 'Reintentar mueve el pedido: no abre un aviso falso.');
    }

    public function test_un_pedido_por_ruta_que_paso_su_fecha_sin_entregarse_avisa_y_entregado_se_normaliza(): void
    {
        $this->travelTo(Carbon::parse('2026-11-16 09:00', 'America/El_Salvador'));
        $detector = app(PedidosWebParaRevisar::class);
        $ruta = fn (int $n) => $this->pedido($n, EstadoPedidoWeb::Facturado, ['entrega_tipo' => 'ruta',
            'pedido_sala_id' => PedidoSala::create(['origen' => 'web', 'fecha' => '2026-11-16', 'estado' => 'registrado'])->id]);
        $atrasado = $ruta(1);
        $entregado = $ruta(2);
        $entregado->update(['entregado_en' => now()->addDays(3)]);
        $this->pedido(3, EstadoPedidoWeb::Facturado); // Recoge en fábrica: no tiene fecha tope.

        $this->travelTo(Carbon::parse('2026-11-26 23:59', 'America/El_Salvador'));
        $this->assertNull($detector->revisar(), 'El último día todavía está a tiempo.');

        $this->travel(1)->minutes();
        $h = $detector->revisar();
        $this->assertSame(1, $h->conteo);
        $this->assertSame('Pedidos: LN-TEST-0000-0001.', $h->detalle);
        $this->assertSame('En la lista de pedidos web, revisá el motivo y las alertas de cada uno. '
            .'El que dice «Se pasó la fecha» ya pasó su fecha de entrega: hay que entregarlo.', $h->queHacer);
        $this->assertStringNotContainsString('Secreto', $h->titulo.$h->detalle.$h->queHacer);

        $atrasado->update(['entregado_en' => now()]);
        $this->assertNull($detector->revisar(), 'Entregado, el aviso se cierra solo.');
    }

    /** El correo y el Inicio dicen desde cuándo está atrasado, no cuándo se movió por última vez. */
    public function test_el_vencido_avisa_desde_el_dia_siguiente_a_su_fecha_tope(): void
    {
        $this->travelTo(Carbon::parse('2026-11-16 09:00', 'America/El_Salvador'));
        $detector = app(PedidosWebParaRevisar::class);
        $ruta = fn (int $n) => $this->pedido($n, EstadoPedidoWeb::Facturado, ['entrega_tipo' => 'ruta',
            'pedido_sala_id' => PedidoSala::create(['origen' => 'web', 'fecha' => '2026-11-16', 'estado' => 'registrado'])->id]);
        $ruta(1);
        $this->travel(2)->days();
        $ruta(2); // Pagado el 18/11: se atrasa dos días después que el primero.

        // Tope el 26/11: está atrasado desde que empezó el 27, aunque se revise días después.
        $this->travelTo(Carbon::parse('2026-11-30 15:20', 'America/El_Salvador'));
        $h = $detector->revisar();
        $this->assertSame(2, $h->conteo);
        $this->assertSame('2026-11-27 00:00', $h->desde->format('Y-m-d H:i'));

        // Con otro motivo además de la fecha, cuenta su último movimiento, como siempre.
        $this->travelTo(Carbon::parse('2026-11-20 10:00', 'America/El_Salvador'));
        $this->pedido(3, EstadoPedidoWeb::ParaRevisar);
        $this->travelTo(Carbon::parse('2026-11-30 15:20', 'America/El_Salvador'));
        $this->assertSame('2026-11-20 10:00', $detector->revisar()->desde->format('Y-m-d H:i'));
    }
}

<?php

namespace Tests\Feature\Dte;

use App\Models\Contingencia;
use App\Models\ContingenciaEvento;
use App\Models\Dte;
use App\Models\User;
use App\Services\Dte\ContingenciaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\PreparaEmisorDte;
use Tests\TestCase;

/**
 * La franja de contingencia de arriba de las pantallas sale solo cuando hay algo que hacer
 * (14/12/2026, la noche que se prendió el interruptor en producción: el dueño la veía en
 * todas las pantallas y pidió «quitame eso»). Activar y el enlace a «Pendientes de envío»
 * pasaron a la pantalla de pendientes, que se abre desde «Contingencia» en Facturación.
 */
class AvisoContingenciaTest extends TestCase
{
    use PreparaEmisorDte, RefreshDatabase;

    private array $emisor;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-14 10:00:00', 'America/El_Salvador'));
        config(['dte.contingencia.enabled' => true]);
        Queue::fake();
        $this->seedCatalogosDte();
        $this->emisor = $this->crearEmisorDte();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function administrador(): User
    {
        return User::factory()->create()->assignRole('administrador');
    }

    private function franja(): string
    {
        return trim((string) $this->view('components.aviso-contingencia'));
    }

    private function documento(?Contingencia $contingencia = null, ?ContingenciaEvento $parte = null, bool $conSello = false): Dte
    {
        $emision = $contingencia?->inicio ?? now('America/El_Salvador')->subMinutes(30);

        return Dte::create(['tipo_dte' => '01', 'ambiente' => '00',
            'estado' => $conSello ? 'aceptado' : 'firmado', 'sello_recepcion' => $conSello ? 'SELLO-INVENTADO' : null,
            'fecha_emision' => $emision->toDateString(), 'hora_emision' => $emision->format('H:i:s'),
            'establecimiento_id' => $this->emisor['estab']->id, 'punto_venta_id' => $this->emisor['pv']->id,
            'contingencia_id' => $contingencia?->id, 'contingencia_evento_id' => $parte?->id]);
    }

    /** Terminada hace un momento, con un documento sin sello y sin el aviso a Hacienda. */
    private function terminadaConAvisoPorEnviar(): Contingencia
    {
        $contingencia = app(ContingenciaService::class)->activar(1, null, 'manual', null);
        $this->documento($contingencia);
        Carbon::setTestNow(now()->addHour());
        app(ContingenciaService::class)->terminar(null);

        return $contingencia->refresh();
    }

    private function parte(Contingencia $contingencia, string $estado, int $numero = 1): ContingenciaEvento
    {
        return $contingencia->eventos()->create(['parte' => $numero, 'estado' => $estado,
            'codigo_generacion' => sprintf('00000000-0000-4000-8000-%012d', $contingencia->id * 10 + $numero),
            'fecha_transmision' => $estado === 'recibido' ? now() : null,
            'sello_recibido' => $estado === 'recibido' ? 'SELLO-INVENTADO' : null]);
    }

    public function test_sin_nada_pendiente_una_pantalla_comun_no_muestra_nada_de_contingencia(): void
    {
        $this->actingAs($this->administrador());

        $this->assertSame('', $this->franja());
        $this->get(route('facturacion.index'))->assertOk()
            ->assertDontSee('Activar modo contingencia')
            ->assertDontSee('Pendientes de envío')
            ->assertDontSee(route('facturacion.contingencia.activar'), false)
            // La puerta a la pantalla de contingencia queda en la cabecera de Facturación.
            ->assertSee(route('facturacion.contingencia.pendientes'), false);
    }

    public function test_una_informada_sin_nada_pendiente_no_sale(): void
    {
        $contingencia = $this->terminadaConAvisoPorEnviar();
        $parte = $this->parte($contingencia, 'recibido');
        Dte::whereKey($contingencia->dtes()->value('id'))->update(['contingencia_evento_id' => $parte->id,
            'estado' => 'aceptado', 'sello_recepcion' => 'SELLO-INVENTADO']);
        $contingencia->update(['estado' => 'informada']);
        $this->actingAs($this->administrador());

        $this->assertSame('', $this->franja());
    }

    /**
     * Sin documentos que informar no hay aviso que mandar: «Enviar aviso» contesta que no
     * quedan documentos y la contingencia se queda cerrada. Antes su caja quedaba para siempre.
     */
    public function test_una_terminada_sin_documentos_no_sale(): void
    {
        app(ContingenciaService::class)->activar(1, null, 'manual', null);
        app(ContingenciaService::class)->terminar(null);
        $this->actingAs($this->administrador());

        $this->assertSame('', $this->franja());
    }

    public function test_una_cerrada_con_el_aviso_por_enviar_sale_una_vez_con_su_enlace(): void
    {
        $contingencia = $this->terminadaConAvisoPorEnviar();
        $this->actingAs($this->administrador());

        $franja = $this->franja();
        $this->assertSame(1, substr_count($franja, route('facturacion.contingencia.show', $contingencia)));
        $this->assertStringContainsString('Contingencia del 14/12/2026 10:00 al 14/12/2026 11:00', $franja);
        $this->assertStringContainsString('falta enviar el aviso a Hacienda', $franja);
        $this->assertStringContainsString('Plazo: 15/12/2026 11:00', $franja);
        $this->assertStringContainsString('Revisar', $franja);
        $this->assertStringNotContainsString('Por vencer', $franja);
        $this->assertStringNotContainsString('Activar modo contingencia', $franja);
        $this->assertStringNotContainsString('Pendientes de envío', $franja);

        $this->get(route('facturacion.index'))->assertOk()
            ->assertSee('falta enviar el aviso a Hacienda');
    }

    public function test_el_plazo_por_vencer_y_el_vencido_se_notan(): void
    {
        $contingencia = $this->terminadaConAvisoPorEnviar();
        $this->actingAs($this->administrador());

        Carbon::setTestNow($contingencia->cese->copy()->addHours(18)->addSecond());
        $this->assertStringContainsString('Por vencer: quedan menos de 6 horas.', $this->franja());
        Carbon::setTestNow($contingencia->cese->copy()->addHours(24)->addSecond());
        $this->assertStringContainsString('Vencido: gestioná una prórroga ante el MH.', $this->franja());
    }

    /**
     * Dos partes: la 1 recibida, con documentos sin sello y 72 h para mandarlos; la 2
     * rechazada, con 24 h que ya pasaron. La contingencia sigue cerrada y los lotes de la 1
     * se pueden enviar: el plazo vencido de la 2 no puede tapar el de la 1, que está por vencer.
     */
    public function test_un_plazo_vencido_no_tapa_el_de_otra_parte_que_todavia_corre(): void
    {
        $contingencia = $this->terminadaConAvisoPorEnviar();
        Carbon::setTestNow(Carbon::parse('2026-12-14 12:00:00', 'America/El_Salvador'));
        $recibida = $this->parte($contingencia, 'recibido');
        Dte::whereKey($contingencia->dtes()->value('id'))->update(['contingencia_evento_id' => $recibida->id]);
        $rechazada = $this->parte($contingencia, 'rechazado', 2);
        $rechazada->update(['rechazado_en' => now()]);
        $this->documento($contingencia, $rechazada);
        $this->assertSame('cerrada', $contingencia->refresh()->estado);
        $this->actingAs($this->administrador());

        Carbon::setTestNow(Carbon::parse('2026-12-17 07:00:00', 'America/El_Salvador'));
        $franja = $this->franja();
        $this->assertStringContainsString('Plazo: 17/12/2026 12:00.', $franja);
        $this->assertStringContainsString('Por vencer: quedan menos de 6 horas.', $franja);
        // El vencido se sigue diciendo.
        $this->assertStringContainsString('Plazo: 15/12/2026 12:00.', $franja);
        $this->assertStringContainsString('Vencido: gestioná una prórroga ante el MH.', $franja);
    }

    /**
     * Duró tres días o más: el Informe Técnico va al MH antes del aviso. Antes salía en la
     * caja de cada terminada; ahora va en su línea mientras el aviso siga por enviar.
     */
    public function test_una_terminada_de_tres_dias_pide_el_informe_tecnico(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 08:00:00', 'America/El_Salvador'));
        $larga = app(ContingenciaService::class)->activar(1, null, 'manual', null);
        $this->documento($larga);
        Carbon::setTestNow(Carbon::parse('2026-12-13 09:00:00', 'America/El_Salvador'));
        app(ContingenciaService::class)->terminar(null);
        $corta = $this->terminadaConAvisoPorEnviar();
        $this->actingAs($this->administrador());

        $franja = $this->franja();
        $lineaLarga = Str::betweenFirst($franja, 'Contingencia del 10/12/2026', '</p>');
        $lineaCorta = Str::betweenFirst($franja, 'Contingencia del '.$corta->inicio->format('d/m/Y'), '</p>');
        $this->assertStringContainsString('Informe Técnico de Contingencia', $lineaLarga);
        $this->assertStringContainsString('falta enviar el aviso a Hacienda', $lineaLarga);
        $this->assertStringNotContainsString('Informe Técnico', $lineaCorta);
    }

    public function test_partes_por_regularizar_y_documentos_sin_sello_salen_una_linea_cada_una(): void
    {
        $rechazada = $this->terminadaConAvisoPorEnviar();
        $parteRechazada = $this->parte($rechazada, 'rechazado');
        Dte::whereKey($rechazada->dtes()->value('id'))->update(['contingencia_evento_id' => $parteRechazada->id]);

        $informada = $this->terminadaConAvisoPorEnviar();
        $recibida = $this->parte($informada, 'recibido');
        Dte::whereKey($informada->dtes()->value('id'))->update(['contingencia_evento_id' => $recibida->id]);
        $this->documento($informada, $recibida, conSello: true);
        $informada->update(['estado' => 'informada']);
        $this->actingAs($this->administrador());

        $franja = $this->franja();
        $this->assertSame(1, substr_count($franja, route('facturacion.contingencia.show', $rechazada)));
        // A la informada solo le faltan lotes: su «Revisar» va adonde se mandan.
        $this->assertSame(0, substr_count($franja, route('facturacion.contingencia.show', $informada)));
        $this->assertSame(1, substr_count($franja, route('facturacion.contingencia.pendientes')));
        $this->assertStringContainsString('falta que Hacienda reciba el aviso', $franja);
        $this->assertStringContainsString('hay documentos sin sello de Hacienda', $franja);
    }

    /**
     * «Revisar» nunca lleva a una pantalla sin la acción. Con solo lotes por mandar, la franja
     * lleva a «Pendientes de envío», donde está «Enviar a Hacienda». La ficha muestra los
     * plazos con la misma regla (x-plazos-contingencia): las 72 h del lote con «Por vencer» y
     * «Vencido», y el enlace a «Pendientes de envío» mientras se puedan mandar.
     */
    public function test_con_lotes_por_mandar_la_franja_y_la_ficha_llevan_a_pendientes(): void
    {
        $contingencia = $this->terminadaConAvisoPorEnviar();
        $recibida = $this->parte($contingencia, 'recibido');
        Dte::whereKey($contingencia->dtes()->value('id'))->update(['contingencia_evento_id' => $recibida->id]);
        $contingencia->update(['estado' => 'informada']);
        $this->actingAs($this->administrador());
        $ficha = fn () => Str::between($this->get(route('facturacion.contingencia.show', $contingencia))->assertOk()->getContent(), '<main>', '</main>');

        Carbon::setTestNow(Carbon::parse('2026-12-17 07:00:00', 'America/El_Salvador'));
        $franja = $this->franja();
        $this->assertStringContainsString('hay documentos sin sello de Hacienda', $franja);
        $this->assertStringContainsString('Plazo: 17/12/2026 11:00.', $franja);
        $this->assertStringContainsString('Por vencer: quedan menos de 6 horas.', $franja);
        $this->assertStringContainsString(route('facturacion.contingencia.pendientes'), $franja);
        $this->assertStringNotContainsString(route('facturacion.contingencia.show', $contingencia), $franja);
        $porVencer = $ficha();
        $this->assertStringContainsString('72 h (lote), parte 1: 17/12/2026 11:00:00.', $porVencer);
        $this->assertStringContainsString('Por vencer: quedan menos de 6 horas.', $porVencer);
        $this->assertStringContainsString('Enviar los documentos sin sello en Pendientes de envío', $porVencer);

        Carbon::setTestNow(Carbon::parse('2026-12-17 11:00:01', 'America/El_Salvador'));
        $vencido = $ficha();
        $this->assertStringContainsString('72 h (lote), parte 1: 17/12/2026 11:00:00.', $vencido);
        $this->assertStringContainsString('Vencido: gestioná una prórroga ante el MH.', $vencido);
        $this->assertStringNotContainsString('Enviar los documentos sin sello', $vencido);
    }

    /** Sin documentos no hay aviso ni plazo: la ficha tampoco pide una prórroga, igual que la franja. */
    public function test_la_ficha_de_una_terminada_sin_documentos_no_pide_prorroga(): void
    {
        $contingencia = app(ContingenciaService::class)->activar(1, null, 'manual', null);
        app(ContingenciaService::class)->terminar(null);
        $this->actingAs($this->administrador());
        Carbon::setTestNow(now()->addDays(2));

        $this->assertSame('', $this->franja());
        $this->get(route('facturacion.contingencia.show', $contingencia))->assertOk()
            ->assertDontSee('Vencido')->assertDontSee('prórroga');
    }

    /**
     * En modo oscuro no se leía: texto casi negro (text-amber-950, text-red-900) sobre un
     * ámbar o un rojo transparente. Toda la franja usa la de «espera» de la guía y el error,
     * la caja roja: las dos tienen su tono oscuro en el CSS de producción.
     */
    public function test_la_franja_usa_colores_que_se_leen_en_modo_oscuro(): void
    {
        $this->documento();
        app(ContingenciaService::class)->activar(3, 'Internet inventado', 'manual', null);
        $this->actingAs($this->administrador());

        $franja = (string) $this->withViewErrors(['contingencia' => 'Error inventado.'])->view('components.aviso-contingencia');
        $this->assertStringContainsString('Modo contingencia desde', $franja);
        $this->assertStringContainsString('documentos firmados sin enviar', $franja);
        $this->assertStringContainsString('Error inventado.', $franja);
        foreach (['text-amber-950', 'text-red-900', 'border-amber-400', 'border-amber-700'] as $sinTonoOscuro) {
            $this->assertStringNotContainsString($sinTonoOscuro, $franja);
        }
    }

    /** En el celular, «Revisar» y el enlace de los documentos se tocan con el dedo: 44 px de alto. */
    public function test_los_enlaces_de_la_franja_miden_44_px_en_el_celular(): void
    {
        $this->terminadaConAvisoPorEnviar();
        $this->documento();
        $this->actingAs($this->administrador());

        $franja = $this->franja();
        $this->assertSame(1, preg_match('/<a [^>]*class="([^"]*)"[^>]*>Revisar/', $franja, $revisar));
        $this->assertStringContainsString('min-h-11', $revisar[1]);
        $this->assertSame(1, preg_match('/<a [^>]*class="([^"]*)"[^>]*>Hay 1 documentos/', $franja, $documentos));
        $this->assertStringContainsString('min-h-11', $documentos[1]);
    }

    /** Las consultas no crecen con la cantidad de contingencias: la franja va en toda pantalla. */
    public function test_la_franja_no_hace_una_consulta_por_contingencia(): void
    {
        $this->actingAs($this->administrador());
        $contar = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->franja();
            $cantidad = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $cantidad;
        };
        $this->terminadaConAvisoPorEnviar();
        $this->franja(); // La primera carga trae los permisos; no se cuenta.
        $conUna = $contar();
        foreach (range(1, 3) as $vuelta) {
            $otra = $this->terminadaConAvisoPorEnviar();
            Dte::whereKey($otra->dtes()->value('id'))->update(['contingencia_evento_id' => $this->parte($otra, 'recibido')->id]);
            $otra->update(['estado' => 'informada']);
        }

        $this->assertSame(4, substr_count($this->franja(), 'Revisar'));
        $this->assertSame($conUna, $contar());
    }

    public function test_una_activa_sigue_saliendo_con_terminar(): void
    {
        app(ContingenciaService::class)->activar(3, 'Internet inventado', 'manual', null);
        $this->actingAs($this->administrador());

        $franja = $this->franja();
        $this->assertStringContainsString('Modo contingencia desde las 10:00 del 14/12/2026.', $franja);
        $this->assertStringContainsString('Terminar contingencia', $franja);
        $this->assertStringNotContainsString('Activar modo contingencia', $franja);
    }

    public function test_los_documentos_para_revisar_siguen_saliendo(): void
    {
        $this->documento();
        $this->actingAs($this->administrador());

        $this->assertStringContainsString('Hay 1 documentos firmados sin enviar a Hacienda: revisalos', $this->franja());
    }

    public function test_el_formulario_de_activar_esta_en_pendientes_y_funciona(): void
    {
        $this->actingAs($this->administrador());
        $pendientes = route('facturacion.contingencia.pendientes');
        // En el contenido de la pantalla, no en la franja de arriba.
        $contenido = Str::between($this->get($pendientes)->assertOk()->getContent(), '<main>', '</main>');
        $this->assertStringContainsString('Activar modo contingencia', $contenido);
        $this->assertStringContainsString(route('facturacion.contingencia.activar'), $contenido);

        // El servidor sigue exigiendo el motivo para el tipo 5.
        $this->from($pendientes)->post(route('facturacion.contingencia.activar'), ['tipo' => 5])
            ->assertRedirect($pendientes)->assertSessionHasErrors('motivo');
        $this->assertNull(app(ContingenciaService::class)->activa());

        $this->from($pendientes)->post(route('facturacion.contingencia.activar'), ['tipo' => 1])
            ->assertRedirect($pendientes)->assertSessionHasNoErrors();
        $this->assertNotNull(app(ContingenciaService::class)->activa());
        // Con una activa no se ofrece activar otra: la franja trae «Terminar contingencia».
        $this->get($pendientes)->assertOk()
            ->assertDontSee('Activar modo contingencia')
            ->assertSee('Terminar contingencia');
    }

    /**
     * El plazo legal de una terminada lo ve cualquiera, como antes: si quien tiene el permiso
     * no entra, otro se entera y avisa. Los enlaces y lo que se hace siguen con el permiso.
     */
    public function test_sin_permiso_se_ve_el_plazo_pero_no_los_enlaces(): void
    {
        $contingencia = $this->terminadaConAvisoPorEnviar();
        $this->documento();
        $usuario = User::factory()->create()->assignRole('facturacion');
        $this->assertFalse($usuario->can('dte.contingencia'));
        $this->actingAs($usuario);

        Carbon::setTestNow($contingencia->cese->copy()->addHours(18)->addSecond());
        $franja = $this->franja();
        $this->assertStringContainsString('falta enviar el aviso a Hacienda', $franja);
        $this->assertStringContainsString('Plazo: 15/12/2026 11:00.', $franja);
        $this->assertStringContainsString('Por vencer: quedan menos de 6 horas.', $franja);
        $this->assertStringNotContainsString('Revisar', $franja);
        $this->assertStringNotContainsString(route('facturacion.contingencia.show', $contingencia), $franja);
        $this->assertStringNotContainsString('documentos firmados sin enviar', $franja);
        $this->assertStringNotContainsString(route('facturacion.contingencia.pendientes'), $franja);

        $this->get(route('facturacion.index'))->assertOk()
            ->assertSee('falta enviar el aviso a Hacienda')
            ->assertDontSee(route('facturacion.contingencia.pendientes'), false);
        $this->get(route('facturacion.contingencia.show', $contingencia))->assertForbidden();
        $this->get(route('facturacion.contingencia.pendientes'))->assertForbidden();
        $this->post(route('facturacion.contingencia.activar'), ['tipo' => 1])->assertForbidden();
    }

    /**
     * Activar vive en «Pendientes de envío»: su error va debajo de su campo y se dice una
     * sola vez. Antes salía dos veces, en la franja de arriba y en la línea general de la
     * pantalla, las dos como alerta, y nada junto al campo.
     */
    public function test_el_error_de_activar_sale_una_vez_debajo_de_su_campo(): void
    {
        $this->actingAs($this->administrador());
        $pendientes = route('facturacion.contingencia.pendientes');

        $this->from($pendientes)->post(route('facturacion.contingencia.activar'), ['tipo' => 5])
            ->assertRedirect($pendientes)->assertSessionHasErrors('motivo');
        $mensaje = e(session('errors')->first('motivo'));
        $html = $this->get($pendientes)->assertOk()->getContent();

        $this->assertNotSame('', $mensaje);
        $this->assertSame(1, substr_count($html, $mensaje));
        $campo = Str::betweenFirst($html, 'id="motivo-contingencia"', '</div>');
        $this->assertStringContainsString('aria-invalid="true"', $campo);
        $this->assertStringContainsString('aria-describedby="motivo-contingencia-error"', $campo);
        $this->assertStringContainsString('id="motivo-contingencia-error"', $campo);
        $this->assertStringContainsString($mensaje, $campo);
        $this->assertStringContainsString('Revisá estos datos. No se guardó nada.', $html);
        $this->assertNull(app(ContingenciaService::class)->activa());
    }

    /**
     * La franja va en todas las pantallas: un «motivo» o un «tipo» de otro formulario (el
     * motivo de un ajuste de Planta, el de eliminar un PPQ) no es suyo. Solo dibuja los
     * errores de su botón «Terminar contingencia», que vuelven como 'contingencia' y 'cese'.
     */
    public function test_la_franja_no_muestra_los_errores_de_otros_formularios(): void
    {
        $this->actingAs($this->administrador());

        $ajeno = trim((string) $this->withViewErrors(['motivo' => 'Un ajuste exige motivo inventado.', 'tipo' => 'Tipo de ajuste inventado.'])
            ->view('components.aviso-contingencia'));
        $this->assertSame('', $ajeno);

        $deTerminar = (string) $this->withViewErrors(['contingencia' => 'No hay una contingencia activa.', 'cese' => 'Cese inventado fuera de rango.'])
            ->view('components.aviso-contingencia');
        $this->assertStringContainsString('No hay una contingencia activa.', $deTerminar);
        $this->assertStringContainsString('Cese inventado fuera de rango.', $deTerminar);
    }

    public function test_con_el_interruptor_apagado_no_se_ve_nada(): void
    {
        $this->terminadaConAvisoPorEnviar();
        $this->documento();
        config(['dte.contingencia.enabled' => false]);
        $this->actingAs($this->administrador());

        $this->assertSame('', $this->franja());
        $this->get(route('facturacion.index'))->assertOk()
            ->assertDontSee(route('facturacion.contingencia.pendientes'), false);
        $this->get(route('facturacion.contingencia.pendientes'))->assertNotFound();
    }
}

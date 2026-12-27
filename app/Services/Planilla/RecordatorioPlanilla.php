<?php

namespace App\Services\Planilla;

use App\Ajustes\Correo\ConfiguracionCorreoRuntime;
use App\Enums\ModuloSistema;
use App\Mail\Planilla\RecordatorioPlanillaCorreo;
use App\Services\Alertas\Avisador;
use App\Support\Correo\CandadoCorreoReal;
use App\Support\HoraNegocio;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Spatie\Activitylog\Models\Activity;
use Throwable;

/**
 * El correo que recuerda la planilla (pedido del dueño, 26/12/2026): UNO SOLO por quincena, dos
 * días de trabajo antes de pagar, a las 7 de la mañana. Qué quincena toca y desde cuándo se
 * avisa lo dice {@see QuincenaQueToca}.
 *
 * Es el de la quincena de hoy aunque la anterior siga sin hacer: entonces también la nombra.
 *
 * QUE NO SE PIERDA NI SE REPITA. El planificador corre cada hora desde las 7. Si a esa hora el
 * servidor estaba apagado, sale en cuanto vuelve, mientras la planilla siga sin generarse. La
 * marca que dura es la bitácora, con la quincena: sobrevive a un `cache:clear`. `Cache::add`
 * cubre dos corridas a la vez, por pocos minutos: si el servidor se corta a mitad del envío, la
 * corrida siguiente lo vuelve a intentar.
 *
 * SI EL ENVÍO FALLA queda en el log, no se marca y se reintenta a la hora siguiente. Pudo haber
 * salido igual, así que hay un tope por día ({@see MAX_INTENTOS}).
 *
 * A QUIÉN. A la lista de los avisos ({@see Avisador::destinatarios()}), aunque esos avisos estén
 * apagados. Fuera de producción no sale: pasa por {@see CandadoCorreoReal} y queda simulado.
 */
final class RecordatorioPlanilla
{
    public const AUDITORIA = 'mandó el recordatorio de la planilla';

    /** Desde qué hora de El Salvador sale; la usa también el planificador. */
    public const HORA = 7;

    /** Cuántas veces por día se intenta si el envío falla. */
    public const MAX_INTENTOS = 3;

    public function __construct(
        private QuincenaQueToca $queToca,
        private Avisador $avisador,
        private CandadoCorreoReal $candado,
    ) {}

    /** @return 'apagado'|'no_toca'|'temprano'|'ya_enviado'|'sin_destinatarios'|'sin_intentos'|'simulado'|'enviado'|'fallido' */
    public function enviar(): string
    {
        if (! ModuloSistema::Planilla->activo()) {
            return 'apagado';
        }

        // Null si no hay a quién pagarle; `avisar` es falso antes del día y con la planilla hecha.
        $toca = $this->queToca->deHoy();

        if ($toca === null || ! $toca['avisar']) {
            return 'no_toca';
        }

        if (HoraNegocio::ahora()->hour < self::HORA) {
            return 'temprano';
        }

        $periodo = $toca['periodo'];

        if ($this->yaEnviado($periodo)) {
            return 'ya_enviado';
        }

        $destinatarios = $this->avisador->destinatarios();

        if ($destinatarios === []) {
            Log::info('Planilla: recordatorio NO enviado, falta el correo en Configuración › Módulos › Avisos de fallas', ['periodo' => $periodo]);

            return 'sin_destinatarios';
        }

        $clave = 'planilla.recordatorio.'.$periodo;
        $claveFallas = $clave.'.fallas.'.HoraNegocio::fechaHoy();
        $fallas = (int) Cache::get($claveFallas, 0);

        if ($fallas >= self::MAX_INTENTOS) {
            return 'sin_intentos';
        }

        if (! Cache::add($clave, true, now()->addMinutes(10))) {
            return 'ya_enviado';
        }

        if ($this->candado->debeSimular()) {
            Log::info('Planilla: recordatorio SIMULADO', ['periodo' => $periodo, 'motivo' => $this->candado->motivo()]);
            $this->auditar($periodo, 'simulado', count($destinatarios));

            return 'simulado';
        }

        try {
            // El servidor de correo guardado en Configuración, no el del arranque del proceso.
            app(ConfiguracionCorreoRuntime::class)->aplicar();
            Mail::to($destinatarios)->send(new RecordatorioPlanillaCorreo($toca, $this->queToca->anteriorSinHacer()['nombre'] ?? null));
        } catch (Throwable $e) {
            Cache::put($claveFallas, $fallas + 1, now()->addDay());
            Cache::forget($clave);
            Log::warning('Planilla: recordatorio FALLIDO', ['periodo' => $periodo, 'error' => mb_substr($e->getMessage(), 0, 500)]);

            return 'fallido';
        }

        $this->auditar($periodo, 'enviado', count($destinatarios));

        return 'enviado';
    }

    private function yaEnviado(string $periodo): bool
    {
        return Activity::query()
            ->where('log_name', 'planilla')
            ->where('description', self::AUDITORIA)
            ->where('properties->periodo', $periodo)
            ->exists();
    }

    /** Cuántos correos, no cuáles: la bitácora la lee más gente. */
    private function auditar(string $periodo, string $estado, int $destinatarios): void
    {
        activity('planilla')
            ->withProperties(['periodo' => $periodo, 'estado' => $estado, 'destinatarios' => $destinatarios])
            ->log(self::AUDITORIA);
    }
}

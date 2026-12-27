<?php

namespace App\Console\Commands;

use App\Services\Planilla\RecordatorioPlanilla;
use Illuminate\Console\Command;

/**
 * Manda el correo que recuerda la planilla ({@see RecordatorioPlanilla}). Lo corre el
 * planificador cada hora desde las 7 de la mañana, hora de El Salvador. Sale uno por quincena:
 * correrlo de nuevo no lo repite, y casi todos los días no hay nada que mandar.
 */
class PlanillaRecordatorioCommand extends Command
{
    protected $signature = 'planilla:recordatorio';

    protected $description = 'Manda el correo que recuerda la planilla, dos días de trabajo antes de pagar (uno por quincena)';

    public function handle(RecordatorioPlanilla $recordatorio): int
    {
        $resultado = $recordatorio->enviar();

        $mensaje = match ($resultado) {
            'apagado' => 'Planilla está apagada: no se recuerda nada.',
            'no_toca' => 'Hoy no hay nada que recordar.',
            'temprano' => 'Todavía no son las '.RecordatorioPlanilla::HORA.' de la mañana: el recordatorio sale a esa hora.',
            'ya_enviado' => 'El recordatorio de esta quincena ya se había mandado.',
            'sin_destinatarios' => 'No se mandó: falta el correo en Configuración › Módulos › Avisos de fallas.',
            'sin_intentos' => 'Hoy ya se intentó '.RecordatorioPlanilla::MAX_INTENTOS.' veces y no salió. Se vuelve a probar mañana.',
            'simulado' => 'Recordatorio SIMULADO: fuera de producción el correo no sale.',
            'enviado' => 'Recordatorio enviado.',
            'fallido' => 'El recordatorio no se pudo mandar. El motivo está en el log; pudo haber salido igual.',
        };

        if ($resultado === 'fallido') {
            $this->error($mensaje);

            return self::FAILURE;
        }

        $this->info($mensaje);

        return self::SUCCESS;
    }
}

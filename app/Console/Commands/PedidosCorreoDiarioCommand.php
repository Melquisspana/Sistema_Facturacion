<?php

namespace App\Console\Commands;

use App\Services\Rutas\ResumenDiarioPedidos;
use App\Support\HoraNegocio;
use Illuminate\Console\Command;

/**
 * Manda el resumen diario de los pedidos de sala ({@see ResumenDiarioPedidos}). Lo corre el
 * planificador de lunes a viernes a las 18:00 y el sábado a las 13:00, hora de El Salvador;
 * el domingo no. Una vez por día: correrlo de nuevo no lo repite, y antes de la hora del día
 * (o el domingo) no sale. Con --forzar sale ya, cualquier día, sin contar como el del día.
 * Sin correo en Configuración › Rutas no manda nada y lo deja en el log.
 */
class PedidosCorreoDiarioCommand extends Command
{
    protected $signature = 'pedidos:correo-diario
        {--forzar : Lo manda ya, aunque sea temprano, domingo o ya haya salido; no cuenta como el del día}';

    protected $description = 'Manda el resumen diario de los pedidos de sala (una vez por día)';

    public function handle(ResumenDiarioPedidos $resumen): int
    {
        $resultado = $resumen->enviar((bool) $this->option('forzar'));
        // «Todavía no son las 6 de la tarde», «Todavía no es la 1 de la tarde».
        $hora = ResumenDiarioPedidos::horaDicha(ResumenDiarioPedidos::horaDel(HoraNegocio::ahora()) ?? ResumenDiarioPedidos::HORA);

        $mensaje = match ($resultado) {
            'sin_destinatarios' => 'No se mandó: falta el correo en Configuración › Rutas.',
            'domingo' => 'El domingo el resumen no sale: llega '.ResumenDiarioPedidos::cuandoSale().'. Para mandarlo igual, sin que cuente como el del día, usá --forzar.',
            'temprano' => 'Todavía no '.(str_starts_with($hora, 'la ') ? 'es ' : 'son ').$hora.': el resumen de hoy sale a esa hora. Para mandarlo ya, sin que cuente como el del día, usá --forzar.',
            'ya_enviado' => 'El resumen de hoy ya se había mandado.',
            'simulado' => 'Resumen SIMULADO: fuera de producción el correo no sale.',
            'enviado' => 'Resumen enviado.',
            'fallido' => 'El resumen no se pudo mandar. Mirá el log antes de reintentar: pudo haber salido igual.',
        };

        if ($resultado === 'fallido') {
            $this->error($mensaje);

            return self::FAILURE;
        }

        $this->info($mensaje);

        return self::SUCCESS;
    }
}

<?php

namespace App\Services\Cobros;

use App\Exceptions\Ppq\ArchivoConciliacionInconsistenteException;
use App\Exceptions\Ppq\ArchivoProveedorInvalidoException;
use App\Models\Cliente;
use App\Models\PpqLote;
use App\Models\User;
use App\Services\Ppq\ActualizarPpqConTxt;
use App\Services\Ppq\ArchivoConciliacion;
use App\Services\Ppq\ConciliacionTxtParser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Puesta al día de Cobros: aplica de una vez varios TXT de pago, cada uno con el mismo flujo
 * que el TXT normal (idempotente por huella y línea), con lo que no cuadra en los PPQ que
 * paga cada uno. Un archivo que falla no frena a los demás.
 *
 * La revisión corre en una transacción que siempre se deshace. Las copias privadas
 * se guardan antes de revisar. La cadena no despacha jobs ni manda correos.
 */
class PuestaAlDiaPagos
{
    public function procesar(Cliente $cliente, array $subidas, ?User $usuario, bool $soloRevisar, ?Carbon $fechaPago = null): array
    {
        $preparados = [];
        foreach ($subidas as $orden => $subida) {
            $contenido = $subida instanceof ArchivoConciliacion
                ? $subida->contenido
                : ($subida->isValid() && is_readable($subida->getPathname()) ? file_get_contents($subida->getPathname()) : false);
            $filas = $contenido === false ? [] : app(ConciliacionTxtParser::class)->parse($contenido);
            $preparados[] = compact('subida', 'contenido', 'filas', 'orden') + ['fecha' => collect($filas)->pluck('fecha')->filter()->max() ?? ''];
        }
        // Del más viejo al más nuevo: si un pago se repite en dos TXT, el primero aplica y el
        // segundo queda en revisión, como al subirlos uno por uno en su orden.
        usort($preparados, fn ($a, $b) => strcmp($a['fecha'], $b['fecha']) ?: $a['orden'] <=> $b['orden']);
        $archivos = [];
        if ($soloRevisar) {
            DB::beginTransaction();
        }
        try {
            foreach ($preparados as $preparado) {
                $subida = $preparado['subida'];
                $resultado = ['nombre' => $subida instanceof ArchivoConciliacion ? $subida->nombre : $subida->getClientOriginalName(), 'estado' => 'error', 'mensaje' => '', 'informe' => null, 'lotes' => []];
                if ($subida instanceof ArchivoConciliacion) {
                    $resultado['hash'] = $subida->hash;
                }
                if ($preparado['filas'] === []) {
                    $resultado['mensaje'] = 'El archivo está vacío o no se pudo leer como TXT de pagos.';
                } else {
                    try {
                        $resultado = DB::transaction(function () use ($cliente, $usuario, $soloRevisar, $preparado, $subida, $resultado, $fechaPago) {
                            $archivo = $subida instanceof ArchivoConciliacion ? $subida : ($soloRevisar
                                ? ArchivoConciliacion::desdeContenido($preparado['contenido'], $resultado['nombre'])
                                : ArchivoConciliacion::desdeSubida($subida));

                            return array_replace($resultado, ['estado' => 'aplicado']
                                + $this->aplicarArchivo($cliente, $preparado['filas'], $archivo, $usuario, $fechaPago));
                        });
                    } catch (ArchivoConciliacionInconsistenteException|ArchivoProveedorInvalidoException $e) {
                        $resultado['mensaje'] = $e->getMessage();
                    }
                }
                $archivos[] = $resultado;
            }
            // El informe debe conservar el resultado simulado antes de deshacerlo.
            foreach ($archivos as &$archivo) {
                if ($archivo['estado'] === 'aplicado') {
                    $archivo['pendientes'] = app(PendientesDelTxt::class)->analizar($cliente, collect($archivo['lotes'])->pluck('lote'));
                }
            }
            unset($archivo);

            return compact('archivos');
        } finally {
            if ($soloRevisar) {
                DB::rollBack();
            }
        }
    }

    /**
     * Registra un TXT en Cobros y concilia los PPQ que paga. Es lo mismo subirlo aquí que en
     * la ficha de un lote: si no, el lector de correos lo da por aplicado y Cobros nunca
     * registra esos pagos. Idempotente por huella y línea.
     *
     * @param  array<int, array<string, mixed>>  $filas  del ConciliacionTxtParser
     * @return array{informe: array<string, mixed>, lotes: array<int, array{lote: PpqLote, pagado: bool}>}
     */
    public function aplicarArchivo(Cliente $cliente, array $filas, ArchivoConciliacion $archivo, ?User $usuario, ?Carbon $fechaPago = null): array
    {
        return DB::transaction(fn () => [
            'informe' => app(AplicadorPagosTxt::class)->aplicar($cliente, $filas, $archivo, $usuario, $fechaPago),
            'lotes' => app(ActualizarPpqConTxt::class)->aplicar($filas, $archivo, $usuario),
        ]);
    }
}

<?php

namespace App\Services\Cobros;

use App\Enums\Cobros\EstadoPresentacionCobro;
use App\Enums\EstadoDte;
use App\Enums\EstadoPpq;
use App\Models\Cliente;
use App\Models\Cobros\CobroDocumento;
use App\Models\Dte;
use App\Models\PpqLote;
use App\Models\User;
use App\Services\Ppq\NcPosterioresLotePpq;
use App\Support\EjercicioControl;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Arma un PPQ (lote) con los CCF entregados que se marcan en el Seguimiento, más las NC
 * vigentes emitidas contra ellos que el cliente todavía no descontó
 * ({@see NcPosterioresLotePpq::sinPagoRegistrado()}). Los CCF quedan «en PPQ» hasta que se
 * cargue el reporte del caso (presentado) o el TXT (pagado).
 */
class CrearPpqDesdeSeguimiento
{
    /**
     * @param  array<int, int>  $ids  CobroDocumento de CCF
     *
     * @throws ValidationException si alguno no se puede meter en un PPQ
     */
    public function crear(Cliente $cliente, array $ids, ?User $usuario = null): PpqLote
    {
        return DB::transaction(function () use ($cliente, $ids, $usuario) {
            // Dos armados del mismo cliente no pueden tomar simultáneamente una NC suelta.
            Cliente::whereKey($cliente->id)->lockForUpdate()->firstOrFail();
            $documentos = CobroDocumento::deCliente($cliente->id)->whereIn('id', $ids)->where('tipo_dte', '03')
                ->orderBy('id')->lockForUpdate()->get();
            $documentos->load('albaran', 'dte', 'eventos');

            if ($documentos->count() !== count(array_unique($ids))) {
                throw ValidationException::withMessages(['documentos' => 'Algún documento marcado no es un CCF de este cliente.']);
            }

            $elegibilidad = app(ElegibilidadPpqSeguimiento::class);
            $enLotes = $elegibilidad->claves();
            $problemas = [];
            foreach ($documentos as $doc) {
                $motivo = $elegibilidad->motivo($doc, $enLotes);
                if ($motivo !== null) {
                    $problemas[] = $doc->correlativoCorto().': '.$motivo;
                }
            }
            if ($problemas !== []) {
                throw ValidationException::withMessages(['documentos' => 'No se creó el PPQ. '.implode('; ', $problemas).'.']);
            }

            // Las NC vigentes de esos CCF que todavía no viajaron en otro PPQ ni el cliente ya
            // descontó, leídas de una vez para todos los CCF elegidos.
            $notas = app(NcPosterioresLotePpq::class)->sinPagoRegistrado(Dte::sinNcProntoPago()
                ->whereIn('dte_relacionado_id', $documentos->pluck('dte_id')->filter()->all())->where('tipo_dte', '05')
                ->where('estado', EstadoDte::Aceptado->value)->whereNotNull('sello_recepcion')->orderBy('id')->get()
                ->reject(fn (Dte $nc) => $enLotes->has(EjercicioControl::llave($nc->numero_control, EjercicioControl::de($nc->fecha_emision)))
                    || $enLotes->has('dte:'.$nc->id))->values())
                ->groupBy('dte_relacionado_id');

            $lote = PpqLote::create([
                'referencia' => 'PPQ '.now()->locale('es')->translatedFormat('j \d\e F Y'),
                'fecha' => today(),
                'estado' => EstadoPpq::Borrador->value,
                'cliente_id' => $cliente->id,
                'user_id' => $usuario?->id,
            ]);

            foreach ($documentos->sortBy('numero_control') as $doc) {
                $dte = $doc->dte;
                $lote->items()->create([
                    'dte_id' => $doc->dte_id,
                    'origen' => $doc->dte_id ? 'local' : 'gmail',
                    'numero_control' => $doc->numero_control,
                    'codigo_generacion' => $doc->codigo_generacion ?? $dte?->codigo_generacion,
                    'sello_recepcion' => $dte?->sello_recepcion,
                    'tipo_dte' => '03',
                    'fecha_documento' => $doc->fecha_emision,
                    'ejercicio_control' => $doc->ejercicio_control,
                    'ppq_albaran_id' => $doc->ppq_albaran_id,
                    'sin_albaran' => false,
                    'numero_orden_compra' => $dte?->numero_orden_compra ?? $doc->albaran?->numero_orden_compra,
                    'monto_dte' => $doc->monto,
                    'monto_albaran' => $doc->albaran?->monto_albaran,
                ]);
                $doc->forceFill(['presentacion_estado' => EstadoPresentacionCobro::Preparada->value])->save();

                foreach ($doc->dte_id === null ? [] : $notas->get($doc->dte_id, []) as $nc) {
                    $lote->items()->create(NcPosterioresLotePpq::datosItemNc($nc));
                }
            }

            foreach (app(NcPosterioresLotePpq::class)->sueltasDelCliente($cliente) as $nc) {
                $lote->items()->create(NcPosterioresLotePpq::datosItemNc($nc));
            }

            return $lote;
        });
    }
}

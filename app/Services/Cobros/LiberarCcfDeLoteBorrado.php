<?php

namespace App\Services\Cobros;

use App\Console\Commands\PpqLiberarLotesBorradosCommand;
use App\Enums\Cobros\EstadoEventoCobro;
use App\Enums\Cobros\EstadoPresentacionCobro;
use App\Enums\Cobros\TipoEventoCobro;
use App\Models\Cobros\CobroDocumento;
use App\Models\Cobros\CobroEvento;
use App\Models\PpqItem;
use App\Models\PpqLote;
use App\Models\User;
use App\Support\EjercicioControl;
use App\Support\IdentidadPpq;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Al borrar un PPQ, sus CCF vuelven a «por presentar» en el Seguimiento: el estado «En PPQ»
 * es una columna guardada (`presentacion_estado`) que el lote puso al crearse y que nadie
 * deshacía (issue #8).
 *
 * Solo se libera lo que estaba ahí POR ESTE LOTE. No se toca, y se informa:
 *  · lo pagado o con pago registrado, salvo lo pagado de menos que el TXT devolvió para el
 *    próximo PPQ;
 *  · lo que va en una solicitud de cobro (su estado viene de la solicitud);
 *  · lo que sigue en otro lote vigente (p. ej. el duplicado de un doble clic);
 *  · lo que Calleja registró en un caso: es una presentación real, con evidencia. Cuenta
 *    solo el «recibido» vigente (aplicado).
 *
 * Desde el 14/12/2026 el lote se elimina también ya presentado (el cliente lo rechazó): la
 * ficha primero descarta la presentación de ESE lote ({@see descartarPresentacion()}) y
 * después libera sus CCF y sus NC (`$conNc`), con el motivo en la nota.
 *
 * Lo usan el borrado desde la ficha del lote y el comando de reparación de lotes ya
 * borrados ({@see PpqLiberarLotesBorradosCommand}), que sigue solo con los CCF. Es
 * idempotente: lo que ya está por presentar queda en `sin_cambio`.
 */
class LiberarCcfDeLoteBorrado
{
    /**
     * @return array{liberados: Collection<int, CobroDocumento>, conservados: Collection<int, array{documento: CobroDocumento, motivo: string}>, sin_cambio: Collection<int, CobroDocumento>}
     */
    public function liberar(PpqLote $lote, ?User $usuario = null, bool $aplicar = true, bool $conNc = false, ?string $motivo = null, array $casos = []): array
    {
        return DB::transaction(function () use ($lote, $usuario, $aplicar, $conNc, $motivo, $casos) {
            $tipos = $conNc ? ['03', '05'] : ['03'];
            $items = $lote->items()->whereIn('tipo_dte', $tipos)->get(['dte_id', 'numero_control', 'ejercicio_control']);
            $documentos = $this->documentosDe($lote, $items, $aplicar, $tipos);
            $caso = $casos === [] ? '' : ' (caso '.implode(', ', $casos).')';

            $ocupadas = app(ElegibilidadPpqSeguimiento::class)->claves($lote->id);
            $resultado = ['liberados' => collect(), 'conservados' => collect(), 'sin_cambio' => collect()];

            foreach ($documentos as $doc) {
                if ($doc->presentacion_estado === EstadoPresentacionCobro::SinPresentar) {
                    $resultado['sin_cambio']->push($doc);

                    continue;
                }

                $porQueNo = $this->motivoParaConservar($doc, $ocupadas);
                if ($porQueNo !== null) {
                    $resultado['conservados']->push(['documento' => $doc, 'motivo' => $porQueNo]);

                    continue;
                }

                if ($aplicar) {
                    $doc->forceFill(['presentacion_estado' => EstadoPresentacionCobro::SinPresentar->value])->save();
                    CobroEvento::firstOrCreate(
                        ['cobro_documento_id' => $doc->id, 'tipo' => TipoEventoCobro::Nota->value, 'referencia_linea' => "ppq-{$lote->id}-borrado"],
                        ['origen' => 'manual', 'fecha' => today()->toDateString(), 'user_id' => $usuario?->id]
                        + ($motivo === null ? ['detalle' => "Se borró el {$lote->nombrePpq()}: vuelve a por presentar."] : [
                            'detalle' => mb_substr("Se borró el {$lote->nombrePpq()}{$caso}: {$motivo}. Vuelve a por presentar.", 0, 1000),
                            'datos' => ['caso' => $casos === [] ? null : implode(', ', $casos), 'ppq_lote_id' => $lote->id, 'motivo' => $motivo],
                        ]),
                    );
                }
                $resultado['liberados']->push($doc);
            }

            return $resultado;
        });
    }

    /**
     * Antes de liberar un lote ya presentado: la presentación de ESTE lote deja de contar en
     * sus documentos actuales (CCF y NC). El «recibido» de sus casos y el «presentado»
     * `ppq-{id}-presentado` pasan a Descartado, con quién, cuándo y por qué; no se borran. Lo
     * que ya salió del lote (devuelto por un caso o un TXT) no es renglón y no se toca, ni el
     * recibido de otro lote ({@see PpqLote::esRecibidoPropio()}). Lo que liberar conservaría
     * sin otra constancia ya lo frenó {@see PpqLote::motivoParaNoEliminar()}. No usa
     * {@see CobroEvento::resolver()}, porque su bitácora habla de pagos.
     *
     * @param  list<string>  $casos  los de {@see PpqLote::casos()}
     * @return Collection<int, CobroEvento> los descartados
     */
    public function descartarPresentacion(PpqLote $lote, User $usuario, ?string $motivo, array $casos): Collection
    {
        $documentos = $this->documentosDe($lote, PpqItem::where('ppq_lote_id', $lote->id)->get(), tipos: ['03', '05']);
        $eventos = CobroEvento::whereIn('cobro_documento_id', $documentos->pluck('id'))
            ->where('estado', EstadoEventoCobro::Aplicado->value)
            ->where(fn ($q) => $q->where(fn ($r) => $r->where('tipo', TipoEventoCobro::Recibido->value)
                ->whereIn('referencia_linea', array_map(fn (string $caso) => "caso-{$caso}", $casos)))
                ->orWhere(fn ($r) => $r->where('tipo', TipoEventoCobro::Presentacion->value)->where('referencia_linea', "ppq-{$lote->id}-presentado")))
            ->orderBy('id')->lockForUpdate()->get()
            ->filter(fn (CobroEvento $evento) => $evento->getAttribute('tipo') !== TipoEventoCobro::Recibido || $lote->esRecibidoPropio($evento))->values();
        $texto = "Se eliminó el {$lote->nombrePpq()}".($casos === [] ? '' : ' (caso '.implode(', ', $casos).')')
            .($motivo === null ? '' : ": {$motivo}").' — '.$usuario->name.', '.now()->format('d/m/Y H:i');
        foreach ($eventos as $evento) {
            $evento->forceFill([
                'estado' => EstadoEventoCobro::Descartado->value,
                'estado_motivo' => mb_substr($texto, 0, 255),
                'resuelto_en' => now(),
                'resuelto_por' => $usuario->id,
            ])->save();
        }

        return $eventos;
    }

    /**
     * Los documentos del Seguimiento que corresponden a estos items del lote (por dte_id o por
     * número y ejercicio), con lo que necesita {@see motivoParaConservar()}. CCF, salvo que se
     * pidan también las NC (`$tipos`).
     *
     * @param  Collection<int, PpqItem>  $items  items del lote
     * @param  list<string>  $tipos
     * @return Collection<int, CobroDocumento>
     */
    public function documentosDe(PpqLote $lote, Collection $items, bool $bloquear = true, array $tipos = ['03']): Collection
    {
        $claves = $items->pluck('numero_control')->map(fn ($n) => IdentidadPpq::normalizar($n))->filter()->values();

        $documentos = CobroDocumento::whereIn('tipo_dte', $tipos)
            ->when($lote->cliente_id !== null, fn ($q) => $q->deCliente($lote->cliente_id))
            ->where(fn ($q) => $q->whereIn('dte_id', $items->pluck('dte_id')->filter()->values())
                ->orWhereIn('numero_control_norm', $claves))
            ->orderBy('id')
            ->when($bloquear, fn ($q) => $q->lockForUpdate())
            ->get()->filter(fn ($d) => $items->contains(fn ($i) => ($i->dte_id !== null && $i->dte_id === $d->dte_id)
                || EjercicioControl::llave($i->numero_control, $i->ejercicio_control) === EjercicioControl::llave($d->numero_control, $d->ejercicio_control)));

        // Solo el «recibido» vigente: el de un PPQ eliminado queda descartado como constancia.
        return $documentos->load([
            'solicitud:id,referencia,estado',
            'eventos' => fn ($q) => $q->where('tipo', TipoEventoCobro::Recibido->value)->where('estado', EstadoEventoCobro::Aplicado->value),
        ]);
    }

    /**
     * Por qué un CCF que salió de un lote NO vuelve a «por presentar», o null si vuelve. La
     * comparten el borrado del lote y el «quitar» de un renglón ({@see QuitarItemPpq}).
     *
     * @param  Collection<string, int>  $ocupadas  las de {@see ElegibilidadPpqSeguimiento::claves()}, sin este lote
     * @param  bool  $sueltaDelQuedan  el «quitar» de un CCF que el cliente no aceptó en un quedan presentado: estar en esa solicitud no lo retiene
     */
    public function motivoParaConservar(CobroDocumento $doc, Collection $ocupadas, bool $sueltaDelQuedan = false): ?string
    {
        // Lo pagado de menos que el TXT devolvió para el próximo PPQ sí vuelve, con la misma
        // regla que lo dejó entrar en el lote ({@see ElegibilidadPpqSeguimiento::pagoAdmitePpq()}).
        if (! app(ElegibilidadPpqSeguimiento::class)->pagoAdmitePpq($doc)) {
            return 'pagado o con pago registrado';
        }
        if ($doc->cobro_solicitud_id !== null && ! $sueltaDelQuedan) {
            return 'va en la solicitud '.($doc->solicitud?->referencia ?? '#'.$doc->cobro_solicitud_id);
        }
        if (($otro = $ocupadas->get(EjercicioControl::llave($doc->numero_control_norm, $doc->ejercicio_control))
            ?? ($doc->dte_id !== null ? $ocupadas->get('dte:'.$doc->dte_id) : null)) !== null) {
            return "sigue en el PPQ #{$otro}, que no está borrado";
        }
        $recibido = $doc->eventos->first();
        if ($recibido !== null && in_array($doc->presentacion_estado, [EstadoPresentacionCobro::Presentada, EstadoPresentacionCobro::Recibida], true)) {
            $caso = $recibido->datos['caso'] ?? null;

            return 'Calleja ya lo registró'.($caso ? " (caso {$caso})" : '');
        }

        return null;
    }
}

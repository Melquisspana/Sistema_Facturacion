<?php

namespace App\Services\Cobros;

use App\Enums\EstadoDte;
use App\Enums\TipoDte;
use App\Facades\Ajustes;
use App\Models\Cobros\CobroDocumento;
use App\Models\Dte;
use App\Models\DteAlbaran;
use App\Models\PpqAlbaran;
use App\Services\Ppq\AlbaranParser;
use App\Support\Albaran;
use App\Support\Dinero;
use App\Support\EjercicioControl;
use App\Support\IdentidadPpq;
use App\Support\NumeroAlbaran;
use App\Support\OrdenCompra;
use App\Support\Sala;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** La referencia al CCF o la OC identifican; sala y cliente validan la devolución. */
class DevolucionesAlbaran
{
    /** Solo lectura: la creación y el cálculo siguen en el flujo normal de NC. */
    public function precargar(Dte $ccf, PpqAlbaran $nota): array
    {
        if ($nota->tipo_codigo !== 'AC04' || $nota->dte_id !== $ccf->id) {
            throw ValidationException::withMessages(['ac04_id' => 'La AC04 no pertenece al CCF seleccionado.']);
        }
        if ($this->ncPorAlbaran(collect([$nota]))->isNotEmpty()) {
            throw ValidationException::withMessages(['numero' => 'Esta AC04 ya tiene una nota de crédito vigente o en curso.']);
        }
        $resultado = ['nota' => $nota, 'lineas' => [], 'avisos' => [], 'gravado' => null, 'total' => null];
        try {
            $disk = Storage::disk((string) config('dte.storage.disk', 'local'));
            $datos = $nota->archivo_path ? app(AlbaranParser::class)->desdePdf($disk->get($nota->archivo_path)) : [];
        } catch (\Throwable) {
            $datos = [];
        }
        $resultado['total'] = $datos['total'] ?? null;
        $resultado['gravado'] = $datos['monto'] ?? null;
        if (filled($datos['debug']['error'] ?? null) || empty($datos['lineas'])) {
            $resultado['avisos'][] = 'No se pudieron leer las líneas de la AC04. Revise el PDF y capture las líneas en el editor.';

            return $resultado;
        }
        $originales = $ccf->lineas()->get();
        foreach ($datos['lineas'] as $fila) {
            $coinciden = $originales->filter(fn ($linea) => (string) $linea->codigo === $fila['codigo']
                || (filled($linea->codigo_barra) && (string) $linea->codigo_barra === $fila['codigo_barra']));
            if ($coinciden->count() !== 1) {
                $resultado['avisos'][] = 'El producto '.$fila['codigo'].' no pertenece inequívocamente al CCF; se dejó fuera.';

                continue;
            }
            $linea = $coinciden->first();
            $resultado['lineas'][] = $fila + ['linea_id' => $linea->id];
        }

        return $resultado;
    }

    /** Las AC04 con vínculo propio no dependen de que haya llegado la AC01. */
    public function vinculadas(CobroDocumento $doc): Collection
    {
        return $doc->dte_id === null || $doc->tipo_dte !== '03' || $doc->estaInvalidado()
            ? collect()
            : PpqAlbaran::where('tipo_codigo', 'AC04')->where('dte_id', $doc->dte_id)->orderBy('id')->get();
    }

    public function ncPorAlbaran(Collection $notas): Collection
    {
        $canonicos = $notas->mapWithKeys(fn ($nota) => [$nota->numero_albaran => NumeroAlbaran::desde($nota->numero_albaran)?->canonico]);
        $ncs = DteAlbaran::where('tipo_codigo', 'AC04')->deNotasVigentes()
            ->whereIn('numero_canonico', $canonicos->filter()->values())
            ->whereHas('dte', fn ($q) => $q->where('tipo_dte', '05')->where('tipo_nota_credito', 'devolucion_producto')
                ->whereIn('dte_relacionado_id', $notas->pluck('dte_id')->filter()))
            ->with('dte')->get();

        return $notas->mapWithKeys(function ($nota) use ($ncs, $canonicos) {
            $nc = $ncs->first(fn ($nc) => $nc->numero_canonico === $canonicos->get($nota->numero_albaran)
                && $nc->dte->dte_relacionado_id === $nota->dte_id);

            return $nc === null ? [] : [$nota->numero_albaran => $nc];
        });
    }

    /** Una consulta por conjunto de CCF, no por fila del seguimiento. */
    public function pendientesPorCcf(array $ids): Collection
    {
        $notas = PpqAlbaran::where('tipo_codigo', 'AC04')->whereIn('dte_id', $ids)->get();
        $ocupadas = $this->ncPorAlbaran($notas);

        return $notas->reject(fn ($nota) => $ocupadas->has($nota->numero_albaran))
            ->groupBy('dte_id')->map->count();
    }

    /** La referencia se conserva en la evidencia PDF, sin agregar campos a la tabla. */
    public function auditarRecibida(PpqAlbaran $nota, ?string $referencia = null): array
    {
        if ($nota->tipo_codigo !== 'AC04') {
            return ['dte' => null, 'motivo' => 'no es una devolución AC04'];
        }
        if ($nota->archivo_path !== null) {
            $disk = Storage::disk((string) config('dte.storage.disk', 'local'));
            if (! $disk->exists($nota->archivo_path)) {
                return ['dte' => null, 'motivo' => 'la evidencia de la AC04 no está disponible para comprobar su referencia'];
            }
            $datos = app(AlbaranParser::class)->desdePdf($disk->get($nota->archivo_path));
            if (filled($datos['debug']['error'] ?? null)) {
                return ['dte' => null, 'motivo' => 'no se pudo leer inequívocamente la evidencia de la AC04'];
            }
            $guardada = $datos['numero_control_referenciado'] ?? null;
            if ($referencia !== null && IdentidadPpq::normalizar($referencia) !== IdentidadPpq::normalizar($guardada)) {
                return ['dte' => null, 'motivo' => 'la referencia recibida contradice la evidencia guardada'];
            }
            $referencia = $guardada;
        }
        if (filled($referencia)) {
            $dte = $this->ccfReferenciado($referencia, $nota);
        } else {
            $oc = OrdenCompra::normalizar($nota->numero_orden_compra);
            $candidatos = $oc === '' ? collect() : Dte::where('tipo_dte', '03')
                ->where('estado', EstadoDte::Aceptado->value)->where('ambiente', (string) config('dte.ambiente'))
                ->whereRaw("REPLACE(REPLACE(numero_orden_compra, '-', ''), ' ', '') = ?", [$oc])->limit(2)->get();
            $dte = $candidatos->count() === 1 ? $candidatos->first() : null;
        }
        if ($dte === null || $dte->tipo_dte !== TipoDte::CreditoFiscal || $dte->estado !== EstadoDte::Aceptado) {
            return ['dte' => null, 'motivo' => 'sin CCF aceptado e inequívoco para la referencia o la OC'];
        }
        $clienteNota = $nota->clienteSucursal?->cliente_id ?? Ajustes::cliente('ppq.cliente_default_id');
        $salaNota = Sala::normalizar($nota->sala_codigo ?: Albaran::salaDesdeNumero($nota->numero_albaran));
        $salaNumero = Sala::normalizar(Albaran::salaDesdeNumero($nota->numero_albaran));
        $salaCcf = Sala::normalizar($dte->clienteSucursal?->codigo) ?: OrdenCompra::salaDesde($dte->numero_orden_compra);
        $motivo = match (true) {
            $nota->dte_id !== null && $nota->dte_id !== $dte->id => 'la AC04 ya apunta a otro DTE',
            $clienteNota === null => 'cliente de la AC04 sin confirmar',
            (int) $clienteNota !== $dte->cliente_id => 'el CCF pertenece a otro cliente',
            $salaNota === null || $salaCcf === null || $salaNota !== $salaCcf => 'el CCF corresponde a otra sala o su sala no está confirmada',
            $salaNumero !== null && $salaNumero !== $salaNota => 'la sala registrada contradice el número de la AC04',
            $nota->clienteSucursal !== null && Sala::normalizar($nota->clienteSucursal->codigo) !== $salaNota => 'la sucursal registrada corresponde a otra sala',
            $nota->monto_albaran === null || Dinero::comparar($nota->monto_albaran, '0') < 0 => 'importe de la AC04 ausente o negativo',
            default => null,
        };

        return ['dte' => $motivo === null ? $dte : null, 'motivo' => $motivo];
    }

    /**
     * El CCF que nombra la nota. El número vuelve a 1 cada año: si está en más de uno, es el
     * emitido hasta la fecha de la nota y más cercano a ella. Sin fecha no se adivina.
     */
    private function ccfReferenciado(string $referencia, PpqAlbaran $nota): ?Dte
    {
        $ambiente = (string) config('dte.ambiente');
        $dte = IdentidadPpq::dteLocal($referencia, $ambiente);
        if ($dte !== null || $nota->fecha_albaran === null) {
            return $dte;
        }

        $emision = Dte::where(IdentidadPpq::columnaNormalizada(), IdentidadPpq::normalizar($referencia))
            ->where('ambiente', $ambiente)->whereDate('fecha_emision', '<=', $nota->fecha_albaran)->max('fecha_emision');

        return $emision === null ? null : IdentidadPpq::dteLocal($referencia, $ambiente, EjercicioControl::de($emision));
    }

    public function vincularRecibida(PpqAlbaran $nota, ?string $referencia = null): string
    {
        return DB::transaction(function () use ($nota, $referencia) {
            $nota = PpqAlbaran::lockForUpdate()->findOrFail($nota->id);
            $resultado = $this->auditarRecibida($nota, $referencia);
            if ($resultado['dte'] === null) {
                return 'sin vincular: '.$resultado['motivo'];
            }
            if ($nota->dte_id === null) {
                $nota->update(['dte_id' => $resultado['dte']->id]);
            }

            return 'vinculada al CCF '.$resultado['dte']->numero_control;
        }, 3);
    }

    /**
     * @param  Collection<int, PpqAlbaran>|null  $candidatas  las de {@see candidatasDe()}, ya buscadas
     *                                                        para varios CCF; sin ellas se buscan acá
     * @return array{notas: Collection, rechazadas: array<int, string>}
     */
    public function analizar(CobroDocumento $doc, PpqAlbaran $entrega, bool $bloquear = false, ?Collection $candidatas = null): array
    {
        $oc = OrdenCompra::normalizar($entrega->numero_orden_compra);
        if ($candidatas === null || $bloquear) {
            $consulta = PpqAlbaran::where('tipo_codigo', 'AC04')
                ->where(function ($q) use ($oc, $doc) {
                    $q->whereRaw("REPLACE(REPLACE(numero_orden_compra, '-', ''), ' ', '') = ?", [$oc]);
                    if ($doc->dte_id !== null) {
                        $q->orWhere('dte_id', $doc->dte_id);
                    }
                })->with('clienteSucursal');
            $candidatas = ($bloquear ? $consulta->lockForUpdate() : $consulta)->orderBy('id')->get();
        }
        $sala = Sala::normalizar($entrega->sala_codigo ?: Albaran::salaDesdeNumero($entrega->numero_albaran));
        $salaCcf = Sala::normalizar($doc->dte?->clienteSucursal?->codigo);
        $notas = collect();
        $rechazadas = [];
        foreach ($candidatas as $nota) {
            $salaNumero = Sala::normalizar(Albaran::salaDesdeNumero($nota->numero_albaran));
            $salaNota = Sala::normalizar($nota->sala_codigo ?: $salaNumero);
            $motivo = match (true) {
                $doc->dte_id === null => 'el CCF no tiene DTE local',
                $nota->dte_id !== null && $nota->dte_id !== $doc->dte_id => 'apunta a otro DTE',
                $nota->dte_id !== $doc->dte_id && ($oc === '' || OrdenCompra::normalizar($nota->numero_orden_compra) !== $oc) => 'otra orden de compra',
                $nota->clienteSucursal !== null && $nota->clienteSucursal->cliente_id !== $doc->cliente_id => 'otro cliente',
                $sala === null || $salaNota !== $sala || ($salaNumero !== null && $salaNumero !== $sala)
                    || ($salaCcf !== null && $salaCcf !== $salaNota)
                    || ($nota->clienteSucursal !== null && Sala::normalizar($nota->clienteSucursal->codigo) !== $salaNota) => 'otra sala o sala sin confirmar',
                $nota->monto_albaran === null || Dinero::comparar($nota->monto_albaran, '0') < 0 => 'importe ausente o negativo',
                default => null,
            };
            if ($motivo !== null) {
                $rechazadas[$nota->id] = $nota->numero_albaran.': no vinculada ('.$motivo.').';
            } else {
                $notas->push($nota);
            }
        }

        return ['notas' => $notas, 'rechazadas' => $rechazadas];
    }

    /**
     * Las AC04 que {@see analizar()} mira para cada CCF con albarán, en una consulta para todos
     * (la bandeja de Cobros pide los avisos de cada CCF listo; antes era una consulta por CCF).
     * El mismo criterio que la consulta de a uno: la orden de compra de su entrega sin guiones
     * ni espacios, o su DTE; en orden de id.
     *
     * @param  Collection<int, CobroDocumento>  $docs  con `albaran`
     * @return array<int, Collection<int, PpqAlbaran>> por id del documento con albarán
     */
    public function candidatasDe(Collection $docs): array
    {
        $docs = $docs->filter(fn (CobroDocumento $doc) => $doc->albaran !== null);
        if ($docs->isEmpty()) {
            return [];
        }
        $ocs = $docs->map(fn (CobroDocumento $doc) => OrdenCompra::normalizar($doc->albaran->numero_orden_compra))->unique()->values()->all();
        $dtes = $docs->pluck('dte_id')->filter()->unique()->values()->all();
        $todas = PpqAlbaran::where('tipo_codigo', 'AC04')
            ->where(function ($q) use ($ocs, $dtes) {
                $q->whereRaw("REPLACE(REPLACE(numero_orden_compra, '-', ''), ' ', '') IN (".implode(', ', array_fill(0, count($ocs), '?')).')', $ocs);
                if ($dtes !== []) {
                    $q->orWhereIn('dte_id', $dtes);
                }
            })->with('clienteSucursal')->orderBy('id')->get();

        return $docs->mapWithKeys(function (CobroDocumento $doc) use ($todas) {
            $oc = OrdenCompra::normalizar($doc->albaran->numero_orden_compra);

            return [$doc->id => $todas->filter(fn (PpqAlbaran $nota) => ($nota->numero_orden_compra !== null
                    && str_replace(['-', ' '], '', $nota->numero_orden_compra) === $oc)
                || ($doc->dte_id !== null && (int) $nota->dte_id === (int) $doc->dte_id))->values()];
        })->all();
    }

    /** Se llama dentro de la transacción y bajo el bloqueo de la entrega. */
    public function vincular(CobroDocumento $doc, PpqAlbaran $entrega): array
    {
        $resultado = $this->analizar($doc, $entrega, bloquear: true);
        foreach ($resultado['notas'] as $nota) {
            if ($nota->dte_id === null) {
                $nota->update(['dte_id' => $doc->dte_id]);
            }
        }

        return $resultado;
    }

    /** Con AC04 se reconstruye el importe esperado de la entrega desde la base del CCF. */
    public function diferencia(CobroDocumento $doc, PpqAlbaran $entrega, Collection $notas): ?string
    {
        if ($doc->monto === null || $entrega->monto_albaran === null) {
            return null;
        }
        if ($notas->isEmpty()) {
            return Dinero::redondear(Dinero::restar(Dinero::redondear($doc->monto), Dinero::redondear($entrega->monto_albaran)));
        }
        $dte = $doc->dte;
        $ivaTasa = config('dte.iva_tasa');
        $retencionTasa = config('dte.retencion_iva_tasa');
        if ($dte === null || $dte->total_gravado === null || $dte->descuento_porcentaje_aplicado === null
            || $dte->iva_retenido === null || $ivaTasa === null || $retencionTasa === null) {
            return null;
        }
        $base = $dte->total_gravado;
        foreach ($notas as $nota) {
            if ($nota->monto_albaran === null) {
                return null;
            }
            $base = Dinero::restar($base, $nota->monto_albaran);
        }
        $factor = Dinero::restar('1', Dinero::dividir($dte->descuento_porcentaje_aplicado, '100'));
        $neto = Dinero::redondear(Dinero::multiplicar($base, $factor));
        $iva = Dinero::redondear(Dinero::multiplicar($neto, $ivaTasa));
        $retencion = Dinero::comparar($dte->iva_retenido, '0') > 0
            ? Dinero::redondear(Dinero::multiplicar($neto, $retencionTasa)) : '0';
        $esperado = Dinero::restar(Dinero::sumar($neto, $iva), $retencion);

        return Dinero::redondear(Dinero::restar($entrega->monto_albaran, $esperado));
    }

    /**
     * Solo avisos; no interviene en la elegibilidad del PPQ.
     *
     * @param  Collection<int, PpqAlbaran>|null  $candidatas  ver {@see analizar()}
     */
    public function avisos(CobroDocumento $doc, ?PpqAlbaran $entrega = null, ?Collection $candidatas = null): array
    {
        $entrega ??= $doc->albaran;
        if ($entrega === null || $doc->tipo_dte !== '03' || $doc->estaInvalidado()) {
            return ['reciente' => false, 'pedir_nota' => false];
        }
        $recibidas = $this->analizar($doc, $entrega, candidatas: $candidatas)['notas'];
        $notas = $recibidas->where('dte_id', $doc->dte_id);
        $fecha = $entrega->fecha_albaran ?? $entrega->created_at;
        $ultima = $notas->sortByDesc('created_at')->first()?->created_at;
        if ($ultima !== null && ($fecha === null || $ultima->gt($fecha))) {
            $fecha = $ultima;
        }
        $diferencia = $this->diferencia($doc, $entrega, collect());

        return [
            'reciente' => $fecha !== null && $fecha->betweenIncluded(now()->subDays(max(0, (int) Ajustes::entero('cobros.dias_albaran_reciente', 3))), now()),
            'pedir_nota' => $recibidas->isEmpty() && $diferencia !== null && Dinero::comparar($diferencia, '0') !== 0
                && $entrega->fecha_albaran !== null && today()->gt($entrega->fecha_albaran),
        ];
    }
}

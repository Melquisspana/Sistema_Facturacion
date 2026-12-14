<?php

namespace App\Services\Cobros;

use App\Enums\Cobros\EstadoEventoCobro;
use App\Enums\Cobros\EstadoPagoCobro;
use App\Enums\Cobros\EstadoPresentacionCobro;
use App\Enums\Cobros\TipoEventoCobro;
use App\Enums\EstadoPpq;
use App\Models\Cliente;
use App\Models\Cobros\CobroDocumento;
use App\Models\Cobros\CobroEvento;
use App\Models\PpqItem;
use App\Models\PpqLote;
use App\Models\User;
use App\Support\EjercicioControl;
use App\Support\IdentidadPpq;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;
use Throwable;

/**
 * El reporte que devuelve el portal de Calleja al registrar un caso de quedan
 * («CASO 12027 …», una fila por documento con su DTE y ESTADO).
 *
 * Calleja no siempre toma todo lo enviado. Por eso:
 *  · lo que viene REGISTRADO queda recibido, con el número de caso;
 *  · los CCF que iban en el mismo lote PPQ y NO vinieron vuelven a «por presentar» y SALEN
 *    del lote, con sus NC, para meterlos en el siguiente PPQ: así el lote queda igual al caso.
 *    En las observaciones del lote queda la lista de lo que salió. Lo que ya se había
 *    presentado en un lote anterior no se toca;
 *  · las NC de los CCF que quedan se quedan con ellos, salvo que el reporte liste NC y esa
 *    no venga: Calleja la rechazó, sale y va en el siguiente PPQ (03/11/2026);
 *  · un CCF devuelto que iba en un quedan presentado desde Cobros sin acuse sale también de
 *    ese quedan ({@see SoltarCcfDelQuedan}), para poder ir en otro. Si el quedan no tiene la
 *    presentación registrada o ya tiene el acuse, no podría ir en otro: no sale del lote ni
 *    vuelve a «por presentar», y queda en `retenidos` con el motivo.
 *
 * Volver a cargar el mismo reporte no cambia nada, y corrige un lote cargado antes de que
 * los devueltos salieran (decisión del usuario, 13/10/2026).
 */
class ReporteCasoCalleja
{
    /**
     * @return array{caso: string, documentos: array<string, string>}
     *
     * @throws RuntimeException si el archivo no es el reporte esperado
     */
    public function leer(string $ruta): array
    {
        try {
            $filas = IOFactory::load($ruta)->getActiveSheet()->toArray();
        } catch (Throwable $e) {
            throw new RuntimeException('No se pudo leer el reporte: '.$e->getMessage(), 0, $e);
        }

        if (! preg_match('/CASO\s+(\d+)/i', (string) ($filas[0][0] ?? ''), $m)) {
            throw new RuntimeException('El archivo no parece el reporte de caso de Calleja (falta «CASO …» en la primera celda).');
        }

        $documentos = [];
        foreach ($filas as $fila) {
            $clave = IdentidadPpq::normalizar((string) ($fila[8] ?? ''));
            if ($clave !== null && preg_match('/^DTE0[35]/', $clave)) {
                $documentos[$clave] = strtoupper(trim((string) ($fila[10] ?? '')));
            }
        }

        if ($documentos === []) {
            throw new RuntimeException('El reporte no trae documentos.');
        }

        return ['caso' => $m[1], 'documentos' => $documentos];
    }

    /**
     * @param  array{caso: string, documentos: array<string, string>}  $reporte
     * @return array{caso: string, recibidos: int, no_en_seguimiento: array<int, string>, devueltos: array<int, CobroDocumento>, items_quitados: Collection, conservados: Collection, retenidos: array<int, array{documento: CobroDocumento, motivo: string}>}
     */
    public function aplicar(Cliente $cliente, array $reporte, ?User $usuario = null, ?PpqLote $lote = null): array
    {
        $caso = $reporte['caso'];
        $registrados = array_keys(array_filter($reporte['documentos'], fn ($estado) => $estado === '' || str_contains($estado, 'REGISTRADO')));
        $traeNc = collect(array_keys($reporte['documentos']))->contains(fn ($clave) => str_starts_with($clave, 'DTE05'));

        $porClave = CobroDocumento::deCliente($cliente->id)->get()
            ->keyBy(fn (CobroDocumento $d) => EjercicioControl::llave($d->numero_control, $d->ejercicio_control));

        $resultado = ['caso' => $caso, 'recibidos' => 0, 'no_en_seguimiento' => [], 'devueltos' => [], 'items_quitados' => collect(), 'conservados' => collect(), 'retenidos' => []];

        DB::transaction(function () use ($registrados, $traeNc, $porClave, $caso, $usuario, $lote, &$resultado) {
            $lote ??= ($id = $this->loteDelCaso($registrados, $porClave->values())) !== null ? PpqLote::find($id) : null;
            $lote = $lote ? PpqLote::whereKey($lote->id)->lockForUpdate()->firstOrFail() : null;
            $items = $lote ? $lote->items()->with('dte')->get() : collect();
            // Los quedanes de Cobros de sus CCF se bloquean ANTES que los CCF, en el orden del
            // acuse y de la presentación, y se decide con lo releído bajo candado.
            $salida = app(SoltarCcfDelQuedan::class);
            $docsCcf = $items->where('tipo_dte', '03')->map(fn ($i) => $this->documentoDelItem($i, $porClave->values()))->filter()->unique('id')->values();
            $quedanes = $salida->bloquearQuedanes($docsCcf);
            if ($docsCcf->isNotEmpty()) {
                CobroDocumento::whereKey($docsCcf->pluck('id')->all())->orderBy('id')->lockForUpdate()->get();
                $docsCcf->each->refresh();
            }
            // El reporte solo trae números; el lote aporta el ejercicio. Sin lote,
            // únicamente una coincidencia en el seguimiento permite resolverlo.
            $resueltos = [];
            $ambiguos = [];
            foreach ($registrados as $numero) {
                $candidatos = $lote
                    ? $items->filter(fn ($i) => IdentidadPpq::normalizar($i->numero_control ?? $i->dte?->numero_control) === $numero)
                        ->map(fn ($i) => $this->documentoDelItem($i, $porClave->values()))->filter()->unique('id')
                    : $porClave->filter(fn ($d) => IdentidadPpq::normalizar($d->numero_control) === $numero);
                if ($candidatos->count() !== 1) {
                    if ($candidatos->count() > 1) {
                        $ambiguos[] = $numero;
                    }
                    $resultado['no_en_seguimiento'][] = $numero.($candidatos->count() > 1 ? ': identidad ambigua entre ejercicios' : '');

                    continue;
                }
                $doc = $candidatos->first();
                $resueltos[] = EjercicioControl::llave($doc->numero_control, $doc->ejercicio_control);
            }
            $registrados = $resueltos;
            $anteriores = $lote ? PpqItem::whereHas('lote')->where('ppq_lote_id', '<', $lote->id)->get() : collect();
            $otros = app(ElegibilidadPpqSeguimiento::class)->claves($lote?->id);
            $devueltos = $items->where('tipo_dte', '03')->filter(function ($item) use ($porClave, $registrados, $anteriores, $ambiguos) {
                $doc = $this->documentoDelItem($item, $porClave->values());

                return $doc && ! in_array(IdentidadPpq::normalizar($doc->numero_control), $ambiguos, true) && ! in_array(EjercicioControl::llave($doc->numero_control, $doc->ejercicio_control), $registrados, true)
                    && ! $anteriores->contains(fn ($anterior) => $this->mismoDocumento($anterior, $doc))
                    && $doc->pago_estado === EstadoPagoCobro::Pendiente;
            });
            // El que no puede salir de su quedan tampoco sale del lote: queda como está y se
            // avisa. Sus NC se quedan con él.
            $devueltos = $devueltos->reject(function ($item) use ($porClave, $salida, $quedanes, &$resultado) {
                $doc = $this->documentoDelItem($item, $porClave->values());
                $motivo = $salida->motivoParaRetener($item, $doc, $quedanes);
                if ($motivo !== null) {
                    $resultado['retenidos'][] = ['documento' => $doc, 'motivo' => $motivo];
                }

                return $motivo !== null;
            });
            foreach ($items->where('tipo_dte', '05') as $item) {
                $ccf = $this->ccfDeNota($item, $items);
                $doc = $this->documentoDelItem($item, $porClave->values());
                $noVino = $doc && ! in_array(IdentidadPpq::normalizar($doc->numero_control), $ambiguos, true)
                    && ! in_array(EjercicioControl::llave($doc->numero_control, $doc->ejercicio_control), $registrados, true)
                    && ! $anteriores->contains(fn ($anterior) => $this->mismoDocumento($anterior, $doc))
                    && $doc->pago_estado === EstadoPagoCobro::Pendiente;
                // Si el reporte lista NC, la que no vino la rechazó Calleja aunque su CCF quedara:
                // sale y va en el siguiente PPQ (lote #23, 03/11/2026). Un reporte sin ninguna NC
                // no dice nada de ellas, y entonces siguen a su CCF.
                if (($ccf && $devueltos->contains('id', $ccf->id)) || ($noVino && (! $ccf || $traeNc))) {
                    $devueltos->push($item);
                }
            }
            $docsDevueltos = $devueltos->map(fn ($item) => $this->documentoDelItem($item, $porClave->values()))->filter()->unique('id');
            foreach ($registrados as $clave) {
                $doc = $porClave->get($clave);
                if ($doc === null) {
                    $resultado['no_en_seguimiento'][] = $clave;

                    continue;
                }
                // Una NC registrada que salió con su CCF no se recibe al repetir el reporte.
                if ($docsDevueltos->contains('id', $doc->id) || ($lote && $doc->eventos()->where('referencia_linea', 'caso-'.$caso.'-fuera')->get()
                    ->contains(fn ($evento) => (int) ($evento->datos['ppq_lote_id'] ?? 0) === $lote->id))) {
                    continue;
                }
                $doc->forceFill([
                    'presentacion_estado' => EstadoPresentacionCobro::Recibida->value,
                    'revisar_historico' => false,
                ])->save();
                // Solo se reusa el vigente: el de un PPQ eliminado con el mismo caso quedó
                // descartado, y este registro nuevo lleva su propia fecha.
                CobroEvento::firstOrCreate(
                    ['cobro_documento_id' => $doc->id, 'tipo' => TipoEventoCobro::Recibido->value, 'referencia_linea' => 'caso-'.$caso,
                        'estado' => EstadoEventoCobro::Aplicado->value],
                    ['origen' => 'manual', 'fecha' => today()->toDateString(), 'user_id' => $usuario?->id,
                        'detalle' => "Registrado por Calleja en el caso {$caso}.", 'datos' => ['caso' => $caso]],
                );
                $resultado['recibidos']++;
            }

            if ($lote === null) {
                return;
            }
            // El PPQ queda presentado, con su número de caso.
            $lote->update([
                'estado' => $lote->estado === EstadoPpq::Pagado ? EstadoPpq::Pagado->value : EstadoPpq::Enviado->value,
                'observaciones' => preg_match('/\bCaso\s+'.preg_quote((string) $caso, '/').'\b(?!\d)/i', (string) $lote->observaciones) ? $lote->observaciones
                    : trim(((string) $lote->observaciones)."
Caso {$caso} de Calleja."),
            ]);
            foreach ($docsDevueltos as $doc) {
                if ($otros->has(EjercicioControl::llave($doc->numero_control, $doc->ejercicio_control)) || ($doc->dte_id && $otros->has('dte:'.$doc->dte_id))) {
                    continue;
                }
                $item = $devueltos->first(fn ($i) => $i->tipo_dte === '03' && $this->mismoDocumento($i, $doc));
                $quedan = $item ? $salida->quedanQueSuelta($item, $doc, $quedanes) : null;
                if ($quedan !== null) {
                    $salida->soltar($doc, $quedan, $usuario, "un CCF salió del quedan presentado: el cliente no lo tomó en el caso {$caso}",
                        ['ppq_lote_id' => $lote->id, 'caso' => $caso]);
                } else {
                    $doc->forceFill(['presentacion_estado' => EstadoPresentacionCobro::SinPresentar->value])->save();
                }
                CobroEvento::firstOrCreate(
                    ['cobro_documento_id' => $doc->id, 'tipo' => TipoEventoCobro::Nota->value, 'referencia_linea' => 'caso-'.$caso.'-fuera'],
                    ['origen' => 'manual', 'fecha' => today()->toDateString(), 'user_id' => $usuario?->id,
                        'detalle' => "Calleja no lo tomó en el caso {$caso}: va en el siguiente PPQ."
                            .($quedan !== null ? " Salió del quedan presentado {$quedan->referencia}." : ''),
                        'datos' => ['caso' => $caso, 'ppq_lote_id' => $lote->id] + ($quedan !== null ? ['cobro_solicitud_id' => $quedan->id] : [])],
                );
                $resultado['devueltos'][] = $doc;
            }
            $retiro = $this->sacarDelLote($lote, $caso, $devueltos, $usuario);
            $resultado['items_quitados'] = $retiro['items_quitados'];
            $resultado['conservados'] = $retiro['conservados'];
        });

        return $resultado;
    }

    /** Cruza las dos identidades admitidas en PPQ. */
    public function mismoDocumento(PpqItem $item, CobroDocumento $doc): bool
    {
        return ($doc->dte_id !== null && $item->dte_id === $doc->dte_id)
            || (EjercicioControl::llave($doc->numero_control, $doc->ejercicio_control) !== null
                && EjercicioControl::llave($item->numero_control, $item->ejercicio_control) === EjercicioControl::llave($doc->numero_control, $doc->ejercicio_control));
    }

    private function documentoDelItem(PpqItem $item, Collection $documentos): ?CobroDocumento
    {
        return $documentos->first(fn ($doc) => $this->mismoDocumento($item, $doc));
    }

    /** El item CCF de `$items` al que va esta NC. Resuelve también los snapshots sin dte_id. */
    public function ccfDeNota(PpqItem $nota, Collection $items): ?PpqItem
    {
        $dte = $nota->dte_id ? $nota->dte : IdentidadPpq::dteLocal($nota->numero_control, null, $nota->ejercicio_control);
        if (! $dte?->dte_relacionado_id) {
            return null;
        }

        return $items->where('tipo_dte', '03')->first(function ($item) use ($dte) {
            $ccf = $item->dte_id ? $item->dte : IdentidadPpq::dteLocal($item->numero_control, null, $item->ejercicio_control);

            return $ccf?->id === $dte->dte_relacionado_id;
        });
    }

    /** Retira items sin perder conciliaciones; no modifica el Seguimiento. Acepta documentos o items. */
    public function sacarDelLote(PpqLote $lote, string $caso, Collection $documentos, ?User $usuario = null): array
    {
        return app(RetirarItemsPpq::class)->retirar($lote, $documentos,
            "Devueltos del caso {$caso} (salieron del PPQ, van en el siguiente):", 'ppq.devueltos_caso', ['caso' => $caso], $usuario);
    }

    /** Id del lote PPQ que contiene más documentos del reporte, o null. */
    private function loteDelCaso(array $claves, Collection $documentos): ?int
    {
        $conteo = [];
        $candidatos = PpqItem::whereHas('lote')->whereNotNull('numero_control')->get(['ppq_lote_id', 'numero_control', 'ejercicio_control']);
        // Un número que existe en más de un ejercicio no vota: no se sabe de qué lote es.
        $claves = array_values(array_filter($claves, fn ($numero) => $documentos->filter(fn ($d) => IdentidadPpq::normalizar($d->numero_control) === $numero)->count() <= 1
            && $candidatos->filter(fn ($i) => IdentidadPpq::normalizar($i->numero_control) === $numero)->pluck('ejercicio_control')->unique()->count() <= 1));
        foreach ($candidatos as $item) {
            if (in_array(IdentidadPpq::normalizar($item->numero_control), $claves, true)) {
                $conteo[$item->ppq_lote_id] = ($conteo[$item->ppq_lote_id] ?? 0) + 1;
            }
        }
        arsort($conteo);

        return $conteo === [] ? null : (int) array_key_first($conteo);
    }
}

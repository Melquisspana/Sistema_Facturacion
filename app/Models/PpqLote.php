<?php

namespace App\Models;

use App\Enums\Cobros\EstadoPresentacionCobro;
use App\Enums\EstadoPpq;
use App\Facades\Ajustes;
use App\Models\Cobros\CobroSolicitud;
use App\Services\Cobros\ElegibilidadPpqSeguimiento;
use App\Services\Cobros\LiberarCcfDeLoteBorrado;
use App\Services\Cobros\SoltarCcfDelQuedan;
use App\Services\Ppq\FichaLotePpq;
use App\Support\OrdenCompra;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lote de Prontos Pagos: agrupa CCF/NC para generar el Excel de cobro de Calleja.
 */
class PpqLote extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $table = 'ppq_lotes';

    protected $fillable = [
        'referencia',
        'fecha',
        'estado',
        'cliente_id',
        'user_id',
        'observaciones',
    ];

    protected function casts(): array
    {
        return [
            'fecha' => 'date',
            'estado' => EstadoPpq::class,
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PpqItem::class);
    }

    /**
     * Historial de conciliaciones del lote: cada archivo de pagos procesado y cada
     * corrección manual, de la más reciente a la más vieja.
     *
     * Es una bitácora de solo lectura: acá se consulta, nunca se escribe. Quien escribe es
     * ConciliadorPpq (al procesar un archivo de pagos) o ReversionConciliacion (al quitar
     * un cobro a mano).
     */
    public function conciliaciones(): HasMany
    {
        return $this->hasMany(PpqConciliacion::class, 'ppq_lote_id')->orderByDesc('id');
    }

    /** ¿Alguna vez se concilió este lote contra un archivo de pagos? */
    public function fueConciliado(): bool
    {
        return $this->conciliaciones()->exists();
    }

    /**
     * Items en el ORDEN de cobro de Calleja: primero todos los CCF, después todas las NC; y
     * dentro de cada grupo por correlativo numérico ascendente (CCF 970, 971, 1000; NC 340, 341).
     * Una NC con número menor igual va DESPUÉS de todos los CCF. A igual tipo y correlativo
     * desempata el id, para que el Excel y la ficha paginada ({@see FichaLotePpq})
     * den siempre el mismo orden.
     */
    public function itemsOrdenados(): Collection
    {
        return $this->items
            ->sortBy(fn (PpqItem $i) => [$i->ordenTipo(), $i->correlativoNumero(), (int) $i->id])
            ->values();
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Total neto de CCF/NC del lote: CCF suma, NC resta. */
    public function totalMontoDte(): float
    {
        return round((float) $this->items->sum(fn (PpqItem $i) => $i->montoDteConSigno()), 2);
    }

    /** Total neto de albaranes del lote: CCF suma, NC resta (solo items con albarán). */
    public function totalMontoAlbaran(): float
    {
        return round((float) $this->items->sum(fn (PpqItem $i) => $i->montoAlbaranConSigno() ?? 0), 2);
    }

    /** Diferencia total: total CCF/NC menos total albarán. */
    public function diferenciaTotal(): float
    {
        return round($this->totalMontoDte() - $this->totalMontoAlbaran(), 2);
    }

    /** Items realmente sin albarán vinculado (marcados así o sin ningún albarán). */
    public function cantidadSinAlbaran(): int
    {
        return $this->items->filter(fn (PpqItem $i) => ! $i->tieneAlbaran())->count();
    }

    /** Items con albarán vinculado pero SIN monto capturado (dato incompleto, no "sin albarán"). */
    public function cantidadAlbaranSinMonto(): int
    {
        return $this->items->filter(fn (PpqItem $i) => $i->tieneAlbaran() && $i->monto_albaran === null)->count();
    }

    /** Items cuyo albarán parece ser de otra sala que la del documento (posible equivocación). */
    public function cantidadOtraSala(): int
    {
        $posicionSala = OrdenCompra::posicionSala();

        return $this->items->filter(fn (PpqItem $i) => $i->salaMismatch($posicionSala) !== null)->count();
    }

    /** Items con albarán cuyo monto difiere del CCF/NC más allá de la tolerancia. */
    public function cantidadConDiferencia(): int
    {
        $tolerancia = (float) Ajustes::decimal('ppq.diferencia_coincide', '0.05');

        return $this->items
            ->filter(fn (PpqItem $i) => $i->monto_albaran !== null && abs((float) $i->diferencia) > $tolerancia)
            ->count();
    }

    public function esEditable(): bool
    {
        return $this->estado->esEditable();
    }

    /**
     * Referencia, fecha y observaciones se cambian solo mientras se arma: ningún CCF
     * presentado ni pagado. La columna sola no alcanza: presentar sus CCF desde Cobros la deja
     * en borrador, y el estado real ya dice presentado. La misma condición la usan update() y
     * el botón «Editar»; eliminar fuera de ella pide el motivo ({@see eliminarPideMotivo()}).
     *
     * Se mira lo presentado y lo pagado, no la etiqueta: un lote nuevo con lo pagado de menos
     * que el TXT devolvió de otro lote figura «Con diferencias» y se sigue armando.
     *
     * @param  array{presentados: int, pagados: int}  $estadoReal  el de EstadoRealLotePpq para este lote
     */
    public function seEditaSegun(array $estadoReal): bool
    {
        return $this->esEditable() && $estadoReal['presentados'] === 0 && $estadoReal['pagados'] === 0;
    }

    /**
     * Por qué el lote ya no se elimina, o null si se elimina. Se elimina en cualquier momento
     * (armado, presentado, con reporte del caso u observado), menos cuando ya hay pagos o se
     * subió el TXT de pagos (Melqui, 14/12/2026), cuando sus CCF van en un quedan de Cobros
     * (el armado sin la presentación registrada, o cualquiera si el lote ya se presentó) y
     * cuando un documento tiene otra constancia de «recibido» que no es de este lote.
     *
     * La usan destroy(), con `$bloquear` y el lote bloqueado, y la ficha, que en vez del botón
     * muestra este motivo. Lo pagado de menos que el TXT devolvió de OTRO lote no frena, con la
     * regla de {@see ElegibilidadPpqSeguimiento::pagoAdmitePpq()}.
     *
     * @param  array{presentados: int, pagados: int}  $estadoReal  el de EstadoRealLotePpq para este lote
     */
    public function motivoParaNoEliminar(array $estadoReal, bool $bloquear = false): ?string
    {
        if ($this->getAttribute('estado') === EstadoPpq::Pagado || $estadoReal['pagados'] > 0) {
            return 'ya tiene pagos registrados';
        }
        // Mismo orden de candados que el reporte del caso: renglones, quedanes y documentos.
        $items = PpqItem::where('ppq_lote_id', $this->id)->orderBy('id')->when($bloquear, fn ($q) => $q->lockForUpdate())->get();
        if ($this->conciliaciones()->exists() || $items->contains(fn (PpqItem $item) => $item->estaConciliado())
            || DB::table('ppq_conciliacion_movimientos')->whereIn('ppq_item_id', $items->pluck('id'))->exists()) {
            return 'ya se le subió un TXT de pagos';
        }
        if (($quedan = app(SoltarCcfDelQuedan::class)->quedanSinRegistrarDelLote($this, $bloquear)) !== null) {
            return "sus CCF van en el quedan {$quedan->referencia}, que se armó en Cobros";
        }
        $documentos = app(LiberarCcfDeLoteBorrado::class)->documentosDe($this, $items, $bloquear, ['03', '05']);
        $propias = $this->casos()->map(fn (string $caso) => "caso-{$caso}");
        foreach ($documentos as $doc) {
            $nombre = ($doc->tipo_dte === '05' ? 'la NC ' : 'el CCF ').$doc->correlativoCorto();
            if ($doc->tipo_dte === '03' && ! app(ElegibilidadPpqSeguimiento::class)->pagoAdmitePpq($doc)) {
                return "ya tiene pagos registrados ({$nombre})";
            }
            // Presentado desde un quedan de Cobros: su presentación es la del quedan, no la del PPQ.
            if ($doc->tipo_dte === '03' && $doc->cobro_solicitud_id !== null && ! $this->seEditaSegun($estadoReal)) {
                $quedan = CobroSolicitud::whereKey($doc->cobro_solicitud_id)->value('referencia') ?? '#'.$doc->cobro_solicitud_id;

                return "sus CCF van en el quedan {$quedan}, que se armó en Cobros";
            }
            $ajenas = $doc->eventos->pluck('referencia_linea')->reject(fn ($referencia) => $propias->contains($referencia));
            if ($ajenas->isNotEmpty() && in_array($doc->getAttribute('presentacion_estado'), [EstadoPresentacionCobro::Presentada, EstadoPresentacionCobro::Recibida], true)) {
                return "{$nombre} tiene otra constancia de recibido ({$ajenas->implode(', ')})";
            }
        }

        return null;
    }

    /** Eliminar un lote que ya no se arma (presentado, con caso u observado) pide el motivo. */
    public function eliminarPideMotivo(array $estadoReal): bool
    {
        return ! $this->seEditaSegun($estadoReal);
    }

    /**
     * Los números de caso de Calleja de este lote: el reporte del caso los deja en las
     * observaciones («Caso N de Calleja.»), que en un lote presentado ya no se editan.
     *
     * @return Collection<int, numeric-string>
     */
    public function casos(): Collection
    {
        preg_match_all('/\bCaso\s+(\d{1,12})\b(?!\d)/i', (string) $this->observaciones, $coincidencias);

        return collect($coincidencias[1])->unique()->values();
    }
}

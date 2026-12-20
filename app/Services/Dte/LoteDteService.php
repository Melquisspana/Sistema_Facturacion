<?php

namespace App\Services\Dte;

use App\Enums\EstadoDte;
use App\Exceptions\Dte\DteTransmisionDeshabilitadaException;
use App\Exceptions\Dte\DteTransmisionException;
use App\Models\Contingencia;
use App\Models\ContingenciaEvento;
use App\Models\Dte;
use App\Models\LoteDte;
use App\Services\Alertas\Detectores\ContingenciaLotesRechazados;
use App\Support\Dte\CandadoEndpointOficial;
use App\Support\Dte\CodigoGeneracion;
use App\Support\Dte\EndpointsHacienda;
use App\Support\HoraNegocio;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-type Pendiente array{parte: ContingenciaEvento|null, lote: bool, limite: Carbon|null, vencido: bool, porVencer: bool}
 */
class LoteDteService
{
    /**
     * Espera mínima para VOLVER a consultar un lote ya cerrado. Cada consulta le pega a
     * Hacienda y deja un archivo de respuesta, y un rechazado no pasa a aceptado de un
     * minuto para el otro. No aplica a un lote abierto: ahí pregunta la tarea programada.
     */
    private const ESPERA_RECONSULTA_SEGUNDOS = 120;

    /** Lo que lee la persona de un lote que Hacienda ya tenía ({@see LoteDte::haciendaYaLoTenia()}). */
    public const MENSAJE_YA_LO_TENIA = 'Hacienda ya tenía este lote: se consultan los documentos uno por uno.';

    public function __construct(
        private readonly ContingenciaTransporte $transporte,
        private readonly ContingenciaEventoService $eventos,
        private readonly DteTransmisionService $transmision,
        private readonly CopiaDeAceptadoTardio $copias,
        private readonly DteConsultaService $consulta,
    ) {}

    /** Cuántas horas antes de vencer un plazo se avisa «por vencer», en pantalla y por correo. */
    public const HORAS_AVISO_POR_VENCER = 6;

    public function plazo(ContingenciaEvento $evento): ?Carbon
    {
        $desde = $evento->fecha_procesamiento ?? $evento->fecha_transmision;

        return $desde ? HoraNegocio::aLocal($desde)->addHours(72) : null;
    }

    /**
     * Plazo de un documento en contingencia, según la norma: 24 h desde el cese para
     * informarlo en el aviso a Hacienda (o desde el rechazo del aviso, para corregirlo)
     * y, con el aviso recibido, 72 h para mandarlo en lote. null si todavía no hay cese.
     */
    public function plazoDocumento(Dte $dte): ?Carbon
    {
        if (! $dte->contingencia) {
            return null;
        }
        $evento = $dte->contingenciaEvento;

        return $evento?->estado === 'recibido' ? $this->plazo($evento) : $this->eventos->plazo($dte->contingencia, $evento);
    }

    /**
     * Le quedan menos de {@see HORAS_AVISO_POR_VENCER} horas y todavía no venció. Lo
     * vencido tiene su propio aviso (simulacro del 26/11, F20).
     */
    public function porVencer(?Carbon $plazo): bool
    {
        $ahora = HoraNegocio::ahora();

        return $plazo !== null && $ahora->gt($plazo->copy()->subHours(self::HORAS_AVISO_POR_VENCER)) && ! $ahora->gt($plazo);
    }

    /**
     * Lo que falta hacer con una contingencia terminada, cada cosa con su plazo: el aviso a
     * Hacienda sin enviar, una parte del aviso que Hacienda todavía no recibió o una recibida
     * con documentos por enviar ({@see porEnviar()}). Sin documentos que informar no hay
     * aviso que mandar (preparar() no arma nada). Vencida, ya no se manda nada de ninguna
     * parte (verificarEvento() y el aviso la rechazan): todo sale vencido. Es la regla de
     * x-plazos-contingencia y de la franja de arriba de las pantallas; vacío si todavía no
     * terminó o si no falta nada.
     *
     * @return Collection<int, Pendiente>
     */
    public function pendientes(Contingencia $contingencia): Collection
    {
        if (! $contingencia->cese) {
            return collect();
        }
        $partes = $this->eventos->vigentes($contingencia->relationLoaded('eventos') ? $contingencia->eventos : $contingencia->eventos()->get());
        $vencida = $contingencia->estado === 'vencida';
        $pendiente = function (?ContingenciaEvento $parte, bool $lote, ?Carbon $limite) use ($vencida): array {
            $vencido = $vencida || ($limite !== null && HoraNegocio::ahora()->gt($limite));

            return ['parte' => $parte, 'lote' => $lote, 'limite' => $limite, 'vencido' => $vencido, 'porVencer' => ! $vencido && $this->porVencer($limite)];
        };
        if ($partes->isEmpty()) {
            return $this->tieneSinSello($contingencia)
                ? collect([$pendiente(null, false, $this->eventos->plazo($contingencia))])
                : collect();
        }

        return $partes
            ->filter(fn (ContingenciaEvento $parte) => $parte->estado !== 'sin_documentos'
                && ($parte->estado !== 'recibido' || $this->tieneSinSello($parte)))
            ->map(fn (ContingenciaEvento $parte) => $parte->estado === 'recibido'
                ? $pendiente($parte, true, $this->plazo($parte))
                : $pendiente($parte, false, $this->eventos->plazo($contingencia, $parte)))
            ->values();
    }

    /**
     * Las terminadas que todavía tienen algo pendiente ({@see pendientes()}), la última
     * primero. Va en la franja de todas las pantallas: dos consultas, por muchas que haya.
     *
     * @return Collection<int, array{contingencia: Contingencia, pendientes: Collection<int, Pendiente>}>
     */
    public function terminadasConPendientes(): Collection
    {
        $porEnviar = fn ($dtes) => $this->porEnviar($dtes);

        return Contingencia::whereIn('estado', ['cerrada', 'informada', 'vencida'])->whereNotNull('cese')
            ->withExists(['dtes as tiene_sin_sello' => $porEnviar])
            ->with(['eventos' => fn ($eventos) => $eventos->orderBy('id')->withExists(['dtes as tiene_sin_sello' => $porEnviar])])
            ->orderByDesc('id')->get()
            ->map(fn (Contingencia $contingencia) => ['contingencia' => $contingencia, 'pendientes' => $this->pendientes($contingencia)])
            ->filter(fn (array $fila) => $fila['pendientes']->isNotEmpty())
            ->values();
    }

    /**
     * Los documentos que todavía esperan a Hacienda: firmados y sin sello, los mismos que
     * preparar() mete en un lote. Un rechazado tampoco tiene sello, pero ya terminó: se emite
     * corregido, no se manda.
     *
     * @param  mixed  $dtes  la consulta o la relación de documentos
     * @return mixed la misma, filtrada
     */
    private function porEnviar($dtes)
    {
        return $dtes->where('estado', EstadoDte::Firmado->value)
            ->where(fn ($q) => $q->whereNull('sello_recepcion')->orWhere('sello_recepcion', ''));
    }

    /** Si tiene documentos por enviar ({@see porEnviar()}); usa lo traído con withExists, si vino. */
    private function tieneSinSello(Contingencia|ContingenciaEvento $modelo): bool
    {
        $traido = $modelo->getAttributes()['tiene_sin_sello'] ?? null;

        return $traido !== null
            ? (bool) $traido
            : $this->porEnviar($modelo->dtes())->exists();
    }

    /**
     * Plazo de cada documento emitido en contingencia que sigue sin sello. Lo usan los
     * avisos por correo de «por vencer» y «vencido».
     *
     * @return Collection<int, Carbon|null>
     */
    public function plazosSinSello(): Collection
    {
        return Dte::query()
            ->where('estado', EstadoDte::Firmado->value)
            ->whereNotNull('contingencia_id')
            ->whereNull('sello_recepcion')
            ->with(['contingencia', 'contingenciaEvento'])
            ->get(['id', 'contingencia_id', 'contingencia_evento_id'])
            ->map(fn (Dte $dte) => $this->plazoDocumento($dte))
            ->values();
    }

    public function actualizarEstado(Contingencia $contingencia): void
    {
        abort_unless(config('dte.contingencia.enabled', false), 404);
        if (! in_array($contingencia->estado, ['cerrada', 'informada', 'vencida'], true)) {
            return;
        }
        $pendientes = $contingencia->dtes()->whereNotIn('estado', [EstadoDte::Aceptado->value, EstadoDte::Rechazado->value]);
        if ($contingencia->dtes()->exists() && ! $pendientes->exists()) {
            $contingencia->update(['estado' => 'regularizada']);

            return;
        }
        foreach ($this->eventos->partesVigentes($contingencia) as $evento) {
            $plazo = $this->plazo($evento);
            if ($evento->estado === 'recibido' && $plazo && HoraNegocio::ahora()->gt($plazo)
                && $evento->dtes()->whereNotIn('estado', ['aceptado', 'rechazado'])->exists()) {
                $contingencia->update(['estado' => 'vencida']);

                return;
            }
        }
    }

    private function verificarEvento(ContingenciaEvento $evento): void
    {
        abort_unless(config('dte.contingencia.enabled', false), 404);
        $contingencia = $evento->contingencia;
        $this->actualizarEstado($contingencia);
        if ($evento->estado !== 'recibido' || in_array($contingencia->estado, ['vencida', 'regularizada'], true)
            || $this->eventos->partesVigentes($contingencia)->firstWhere('parte', $evento->parte)?->id !== $evento->id
            || ! $this->plazo($evento) || HoraNegocio::ahora()->gt($this->plazo($evento))) {
            throw ValidationException::withMessages(['contingencia' => 'Evento no recibido, reemplazado o plazo de 72 horas vencido.']);
        }
    }

    /** @param  bool  $esperarTrasRechazos  ver {@see enviar()} */
    public function preparar(ContingenciaEvento $evento, bool $esperarTrasRechazos = false): Collection
    {
        $this->verificarEvento($evento);

        return DB::transaction(function () use ($evento, $esperarTrasRechazos) {
            Contingencia::whereKey($evento->contingencia_id)->lockForUpdate()->firstOrFail();
            $evento = ContingenciaEvento::whereKey($evento->id)->lockForUpdate()->firstOrFail();
            $this->verificarEvento($evento);
            // Con el candado tomado: cuenta también el lote que un envío del botón acaba de
            // ver rechazado mientras esta llamada esperaba.
            if ($esperarTrasRechazos && $this->pausaTrasRechazos($evento) !== null) {
                return LoteDte::where('contingencia_evento_id', $evento->id)->orderBy('id')->get();
            }
            $documentos = $evento->dtes()->whereNull('lote_dte_id')->where('estado', EstadoDte::Firmado->value)
                ->where(fn ($q) => $q->whereNull('sello_recepcion')->orWhere('sello_recepcion', ''))
                ->orderBy('id')->lockForUpdate()->get();
            // La copia de un rechazado que Hacienda después aceptó espera a que alguien la
            // revise: queda firmada y sin lote, y entra en el siguiente cuando se resuelva. Lo
            // mismo la nota o el CCF nuevo de una refacturación que dejó de cuadrar.
            $documentos = $documentos->reject(fn (Dte $dte) => $this->motivoParaNoEmitir($dte) !== null)->values();
            foreach ($documentos->chunk(max(1, min(100, (int) config('dte.contingencia.lote_max', 100)))) as $chunk) {
                $lote = LoteDte::create(['contingencia_evento_id' => $evento->id, 'id_envio' => CodigoGeneracion::generar(),
                    'estado' => 'pendiente', 'cantidad' => $chunk->count()]);
                Dte::whereIn('id', $chunk->modelKeys())->whereNull('lote_dte_id')->update(['lote_dte_id' => $lote->id]);
            }

            return LoteDte::where('contingencia_evento_id', $evento->id)->orderBy('id')->get();
        });
    }

    /** Lotes rechazados enteros de un mismo aviso desde los que la tarea programada ya no reenvía sola. */
    public const TOPE_RECHAZOS_AUTOMATICOS = 3;

    /** Minutos que espera la tarea programada para volver a armar lotes, según cuántos rechazó Hacienda. */
    private const ESPERA_TRAS_RECHAZOS_MINUTOS = [1 => 15, 2 => 60];

    /**
     * Por qué la tarea programada todavía no vuelve a armar lotes de este aviso, o null.
     *
     * Un lote rechazado entero libera sus documentos, y Hacienda suele rechazar igual el
     * siguiente: antes salía otro cada 5 minutos hasta vencer las 72 h. Ahora la tarea
     * espera 15 minutos después del primer rechazo y una hora después del segundo; desde
     * el tercero ya no los reenvía sola y queda para una persona, con el botón «Enviar a
     * Hacienda», que no espera. Avisa {@see ContingenciaLotesRechazados}.
     */
    public function pausaTrasRechazos(ContingenciaEvento $evento): ?string
    {
        $rechazados = $evento->lotes()->where('estado', 'error');
        $cantidad = (clone $rechazados)->count();
        if ($cantidad === 0) {
            return null;
        }
        if ($cantidad >= self::TOPE_RECHAZOS_AUTOMATICOS) {
            return 'Hacienda rechazó '.$cantidad.' lotes enteros del aviso '.$evento->codigo_generacion
                .': la tarea ya no los reenvía sola. Revisá la respuesta en «Pendientes de envío» y reenviá con «Enviar a Hacienda».';
        }
        // Se guardó con la hora del negocio: se compara reloj contra reloj en esa zona.
        $desde = Carbon::parse((string) $rechazados->max('enviado_en'), HoraNegocio::zona())
            ->addMinutes(self::ESPERA_TRAS_RECHAZOS_MINUTOS[$cantidad]);

        return HoraNegocio::ahora()->lt($desde)
            ? 'Hacienda rechazó el último lote del aviso '.$evento->codigo_generacion.': la tarea lo vuelve a intentar desde las '.$desde->format('H:i').'.'
            : null;
    }

    /**
     * @param  bool  $esperarTrasRechazos  la tarea programada: mientras dure la espera de
     *                                     {@see pausaTrasRechazos()}, solo sale lo que ya tiene
     *                                     lote pendiente (una respuesta perdida, con su mismo
     *                                     idEnvio), sin armar lotes con lo que liberó un rechazo.
     *                                     El botón «Enviar a Hacienda» no espera.
     */
    public function enviar(ContingenciaEvento $evento, bool $esperarTrasRechazos = false): array
    {
        $lotes = $this->preparar($evento, $esperarTrasRechazos);
        $resultados = [];
        foreach ($lotes->where('estado', 'pendiente') as $lote) {
            $resultado = $this->enviarLote($lote);
            $resultados[] = $resultado;
            if (in_array($resultado['resultado'], ['error_conexion', 'respuesta_incierta'], true)) {
                break;
            }
        }

        return $resultados;
    }

    public function enviarLote(LoteDte $lote): array
    {
        $this->verificarEvento($lote->contingenciaEvento);

        return DB::transaction(function () use ($lote) {
            Contingencia::whereKey($lote->contingenciaEvento->contingencia_id)->lockForUpdate()->firstOrFail();
            $lote = LoteDte::whereKey($lote->id)->lockForUpdate()->firstOrFail();
            if ($lote->estado !== 'pendiente' || filled($lote->codigo_lote)) {
                return ['resultado' => $lote->estado];
            }
            $this->verificarEvento($lote->contingenciaEvento);
            $documentos = $lote->dtes()->with('establecimiento.empresa')->orderBy('id')->get();
            // El conflicto pudo aparecer con el lote ya armado: entonces el lote no sale.
            foreach ($documentos as $dte) {
                if ($dte instanceof Dte && ($motivo = $this->motivoParaNoEmitir($dte))) {
                    throw ValidationException::withMessages(['contingencia' => 'El lote no se envió. '.$motivo]);
                }
            }
            $ambiente = $documentos->first()?->ambiente;
            if (! $ambiente || $documentos->contains(fn ($dte) => $dte->estado !== EstadoDte::Firmado || filled($dte->sello_recepcion)
                || $dte->ambiente !== $ambiente || $dte->contingencia_evento_id !== $lote->contingencia_evento_id)) {
                throw ValidationException::withMessages(['contingencia' => 'El lote contiene documentos no elegibles.']);
            }
            $url = EndpointsHacienda::lote($ambiente);
            $this->transporte->verificar($ambiente, 'lote', EndpointsHacienda::loteOficial($ambiente), $url);
            $disco = Storage::disk(config('dte.storage.disk', 'local'));
            $ruta = 'dte/contingencia/lotes/'.$lote->id_envio;
            // Se conserva el mismo payload e idEnvio ante respuestas inciertas.
            if ($disco->exists($ruta.'.json')) {
                $payload = json_decode($disco->get($ruta.'.json'), true, 512, JSON_THROW_ON_ERROR);
            } else {
                $firmados = $documentos->map(function ($dte) use ($disco) {
                    if (blank($dte->json_firmado_path) || ! $disco->exists($dte->json_firmado_path)) {
                        throw ValidationException::withMessages(['contingencia' => 'Falta el JWS del documento.']);
                    }
                    $jws = trim($disco->get($dte->json_firmado_path));
                    if ($jws === '' || str_contains($jws, 'MOCK')) {
                        throw ValidationException::withMessages(['contingencia' => 'Firma vacia o simulada.']);
                    }

                    return $jws;
                })->all();
                $payload = ['ambiente' => $ambiente->value, 'idEnvio' => $lote->id_envio,
                    'version' => config('dte.contingencia.lote_version', 1),
                    'nitEmisor' => preg_replace('/\D/', '', $documentos->first()->establecimiento->empresa->nit), 'documentos' => $firmados];
                $this->transporte->guardar($ruta.'.json', json_encode($payload, JSON_THROW_ON_ERROR));
            }
            try {
                $respuesta = $this->cliente()->post($url, $payload);
            } catch (ConnectionException) {
                return ['resultado' => 'error_conexion'];
            }
            $cuerpo = $respuesta->json();
            $path = $ruta.'-envio-'.CodigoGeneracion::generar().'.json';
            $this->transporte->guardar($path, $respuesta->body());
            // Hacienda ya tiene un lote con este idEnvio: el primer envío llegó y se perdió su
            // respuesta. No es un rechazo —soltar los documentos para otro lote los duplicaría—
            // ni una duda que se reintenta: queda recibido, sin código, y sus documentos se
            // consultan uno por uno ({@see consultarUnoPorUno()}). Llega con 208 en apitest; el
            // código no está documentado, así que vale cualquier 2xx o 4xx.
            $yaLoTenia = ($respuesta->successful() || $respuesta->clientError()) && LoteDte::esIdEnvioRepetido($cuerpo);
            $recibido = ! $yaLoTenia && $respuesta->successful() && is_array($cuerpo) && ($cuerpo['estado'] ?? '') === 'RECIBIDO' && filled($cuerpo['codigoLote'] ?? null);
            $rechazado = ! $yaLoTenia && $respuesta->status() === 400 && is_array($cuerpo) && ($cuerpo['estado'] ?? '') === 'RECHAZADO';
            $lote->update(['respuesta_envio' => is_array($cuerpo) ? $cuerpo : null, 'respuesta_envio_path' => $path,
                'estado' => $recibido || $yaLoTenia ? 'recibido' : ($rechazado ? 'error' : 'pendiente'),
                'codigo_lote' => $recibido ? $cuerpo['codigoLote'] : null, 'enviado_en' => HoraNegocio::ahora()]);

            if ($yaLoTenia) {
                activity('dte_contingencia')->performedOn($lote)
                    ->withProperties(['id_envio' => $lote->id_envio, 'http_status' => $respuesta->status(), 'respuesta_envio_path' => $path])
                    ->log('Hacienda ya tenía este lote: se consultan los documentos uno por uno');

                return ['resultado' => 'recibido', 'mensaje' => self::MENSAJE_YA_LO_TENIA];
            }

            if ($rechazado) {
                // El rechazo definitivo permite otro idEnvio; el intento y su evidencia se conservan.
                $lote->dtes()->where('estado', EstadoDte::Firmado->value)
                    ->where(fn ($q) => $q->whereNull('sello_recepcion')->orWhere('sello_recepcion', ''))
                    ->update(['lote_dte_id' => null]);
            }

            return ['resultado' => $recibido ? 'recibido' : ($rechazado ? 'error' : 'respuesta_incierta')];
        });
    }

    /** Segundos que faltan para poder volver a consultar un lote cerrado; 0 si ya se puede. */
    private function esperaParaReconsultar(LoteDte $lote): int
    {
        if ($lote->ultima_consulta_en === null) {
            return 0;
        }

        // Se guardó con la hora del negocio: se compara reloj contra reloj en esa zona.
        $ultima = Carbon::parse($lote->ultima_consulta_en->format('Y-m-d H:i:s'), HoraNegocio::zona());

        return max(0, self::ESPERA_RECONSULTA_SEGUNDOS - (int) $ultima->diffInSeconds(HoraNegocio::ahora(), false));
    }

    private function cliente(): PendingRequest
    {
        return Http::timeout((int) config('dte.transmision.timeout', 8))->acceptJson()
            ->withHeaders(['Authorization' => $this->transporte->token(), 'User-Agent' => config('dte.transmision.user_agent', 'DTE/1.0')]);
    }

    /**
     * Pregunta a Hacienda por el resultado de un lote recibido y lo guarda.
     *
     * `$reconciliar` vuelve a preguntar por un lote YA CERRADO que dejó documentos
     * rechazados: Hacienda puede tenerlos aceptados. Es a pedido de una persona (el
     * botón de la pantalla); la tarea programada no vuelve a consultar lo cerrado.
     */
    public function consultar(LoteDte $lote, bool $reconciliar = false): array
    {
        abort_unless(config('dte.contingencia.enabled', false), 404);

        return DB::transaction(function () use ($lote, $reconciliar) {
            Contingencia::whereKey($lote->contingenciaEvento->contingencia_id)->lockForUpdate()->firstOrFail();
            $lote = LoteDte::whereKey($lote->id)->lockForUpdate()->firstOrFail();
            if ($lote->estado === 'recibido' && $lote->haciendaYaLoTenia()) {
                $this->consultarUnoPorUno($lote);

                return $this->contarYCerrar($lote);
            }
            $cerradoConRechazos = $reconciliar && $lote->estado === 'procesado'
                && $lote->dtes()->where('estado', EstadoDte::Rechazado->value)->exists();
            if (($lote->estado !== 'recibido' && ! $cerradoConRechazos) || blank($lote->codigo_lote)) {
                return ['resultado' => $lote->estado];
            }
            // Antes de hablar con Hacienda y de escribir nada.
            if ($cerradoConRechazos && ($faltan = $this->esperaParaReconsultar($lote)) > 0) {
                $minutos = (int) ceil($faltan / 60);

                return ['resultado' => 'Este lote ya se consultó hace un momento. Probá de nuevo en '
                    .$minutos.($minutos === 1 ? ' minuto.' : ' minutos.')];
            }
            $ambiente = $lote->dtes()->firstOrFail()->ambiente;
            $url = EndpointsHacienda::consultaLote($ambiente, $lote->codigo_lote);
            $this->transporte->verificar($ambiente, 'consulta_lote', EndpointsHacienda::consultaLoteOficial($ambiente, $lote->codigo_lote), $url);
            $lote->update(['consultas' => min(65535, $lote->consultas + 1), 'ultima_consulta_en' => HoraNegocio::ahora()]);
            try {
                $respuesta = $this->cliente()->get($url);
            } catch (ConnectionException) {
                return ['resultado' => 'error_conexion'];
            }
            $cuerpo = $respuesta->json();
            $ruta = 'dte/contingencia/lotes/'.$lote->id_envio.'-consulta-'.CodigoGeneracion::generar().'.json';
            $this->transporte->guardar($ruta, $respuesta->body());
            $lote->update(['respuesta_consulta' => is_array($cuerpo) ? $cuerpo : null, 'respuesta_consulta_path' => $ruta]);
            if (! $respuesta->successful() || ! is_array($cuerpo)) {
                return ['resultado' => 'respuesta_incierta'];
            }
            $documentos = $lote->dtes()->lockForUpdate()->get()->keyBy('codigo_generacion');
            // index es solo informativo: nunca identifica un DTE.
            $entradas = [];
            foreach (['procesados' => 'aceptado', 'rechazados' => 'rechazado'] as $grupo => $estado) {
                foreach (is_array($cuerpo[$grupo] ?? null) ? $cuerpo[$grupo] : [] as $item) {
                    if (! is_array($item) || blank($item['codigoGeneracion'] ?? null)) {
                        continue;
                    }
                    $entradas[$item['codigoGeneracion']][] = [$estado, $item];
                }
            }
            foreach ($entradas as $codigo => $items) {
                $dte = $documentos->get($codigo);
                if (! $dte || count($items) !== 1) {
                    continue;
                }
                [$estado, $item] = $items[0];
                if ($estado === 'aceptado' && blank($item['selloRecibido'] ?? null)) {
                    continue;
                }
                // Lo normal es un documento firmado. Uno que acá figura RECHAZADO solo pasa si
                // ahora Hacienda lo informa aceptado: si el sello prevalece lo decide la regla
                // compartida de la transmisión (mismo código de generación), no este servicio.
                // Lo demás —un aceptado otra vez, un rechazo repetido— no trae nada nuevo.
                $aceptacionTardia = $dte->estado === EstadoDte::Rechazado && $estado === 'aceptado';
                if ($dte->estado !== EstadoDte::Firmado && ! $aceptacionTardia) {
                    continue;
                }
                $item['estado'] = $estado === 'aceptado' ? 'PROCESADO' : 'RECHAZADO';
                $item['fhProcesamiento'] ??= $cuerpo['fhProcesamiento'] ?? $cuerpo['fechaHora'] ?? null;
                $this->transmision->aplicarResultadoDeConsulta($dte, ['resultado' => $estado, 'http_status' => $respuesta->status(),
                    'ambiente' => $ambiente->value, 'sello' => $item['selloRecibido'] ?? null, 'mensaje' => $item['descripcionMsg'] ?? $item['mensaje'] ?? '', 'cuerpo' => $item]);
            }

            return $this->contarYCerrar($lote);
        });
    }

    /**
     * Un lote que Hacienda ya tenía ({@see LoteDte::haciendaYaLoTenia()}): su código de lote
     * no se supo, así que cada documento todavía firmado se pregunta con la consulta
     * individual, por su código de generación. Lo que Hacienda da por procesado con sello, o
     * por rechazado, se guarda por la misma regla compartida que usa la consulta del lote; lo
     * que todavía no aparece sigue en el lote y se pregunta en la vuelta siguiente. Nunca se
     * reenvía el lote. Corre con el candado de la contingencia, dentro de {@see consultar()}.
     */
    private function consultarUnoPorUno(LoteDte $lote): void
    {
        $documentos = $lote->dtes()->where('estado', EstadoDte::Firmado->value)
            ->where(fn ($q) => $q->whereNull('sello_recepcion')->orWhere('sello_recepcion', ''))
            ->with('establecimiento.empresa')->orderBy('id')->lockForUpdate()->get();
        if ($documentos->isEmpty()) {
            return;
        }
        $primero = $documentos->first();
        if (! $primero instanceof Dte) {
            return;
        }
        $ambiente = $primero->ambiente;
        $this->transporte->verificar($ambiente, CandadoEndpointOficial::CONSULTA, EndpointsHacienda::consultaOficial($ambiente), EndpointsHacienda::consulta($ambiente));
        // Sin poder iniciar sesión no se pregunta nada: sale el mismo aviso que al consultar un lote.
        $this->transporte->token();
        $lote->update(['consultas' => min(65535, $lote->consultas + 1), 'ultima_consulta_en' => HoraNegocio::ahora()]);
        foreach ($documentos as $dte) {
            if (! $dte instanceof Dte) {
                continue;
            }
            try {
                $resultado = $this->consulta->consultar($dte);
            } catch (DteTransmisionDeshabilitadaException $e) {
                throw $e;
            } catch (DteTransmisionException $e) {
                Log::warning('Contingencia: no se pudo consultar un documento de un lote que Hacienda ya tenía', ['dte_id' => $dte->id, 'error' => $e->getMessage()]);

                return;
            }
            // Sin conexión no tiene sentido seguir con los demás: se pregunta en la vuelta siguiente.
            if ($resultado['resultado'] === 'error_conexion') {
                return;
            }
            if (($resultado['resultado'] === 'aceptado' && filled($resultado['sello'])) || $resultado['resultado'] === 'rechazado') {
                $this->transmision->aplicarResultadoDeConsulta($dte, $resultado);
            }
        }
    }

    /** Cuenta lo resuelto del lote y lo cierra cuando ya no le queda nada firmado. */
    private function contarYCerrar(LoteDte $lote): array
    {
        $aceptados = $lote->dtes()->where('estado', 'aceptado')->count();
        $rechazados = $lote->dtes()->where('estado', 'rechazado')->count();
        $cerrado = $aceptados + $rechazados === $lote->cantidad;
        $lote->update(['procesados' => $aceptados, 'rechazados' => $rechazados,
            'estado' => $cerrado ? 'procesado' : 'recibido', 'cerrado_en' => $cerrado ? ($lote->cerrado_en ?? HoraNegocio::ahora()) : null]);
        $this->actualizarEstado($lote->contingenciaEvento->contingencia);

        return ['resultado' => $lote->estado];
    }

    /** Por qué este documento no sale en un lote: la copia de un aceptado tardío o una refacturación que ya no cuadra. */
    private function motivoParaNoEmitir(Dte $dte): ?string
    {
        return $this->copias->motivoParaNoEmitir($dte) ?? app(Refacturacion::class)->motivoParaNoEmitir($dte);
    }
}

<x-app-layout>
    <x-slot name="header"><h2 class="text-xl font-semibold">Pendientes de envío</h2></x-slot>
    <div class="mx-auto max-w-7xl space-y-4 px-6 py-8 text-gray-900 dark:text-gray-100">
        @if (session('status'))<p role="status">{{ session('status') }}</p>@endif
        {{-- Cada error se dice una sola vez: 'contingencia' lo dibuja la franja de arriba (esta
             pantalla pide el interruptor prendido), y 'tipo' y 'motivo', activar, debajo de su
             campo. Acá, lo demás. --}}
        @php
            $otrosErrores = collect($errors->getMessages())->except(['tipo', 'motivo', 'contingencia'])->flatten();
        @endphp
        @if ($otrosErrores->isNotEmpty())<p role="alert">{{ $otrosErrores->first() }}</p>@endif
        {{-- Activar estaba en la franja de arriba de todas las pantallas (hasta el 14/12/2026).
             Con una activa no se ofrece: la franja trae «Terminar contingencia». --}}
        @unless (app(\App\Services\Dte\ContingenciaService::class)->activa())
            <section class="space-y-3 rounded-md border border-gray-300 p-4" aria-labelledby="activar-contingencia">
                <h3 id="activar-contingencia" class="font-semibold">Activar modo contingencia</h3>
                <p class="text-sm">Los documentos se firmarán sin transmitirse al MH hasta su regularización.</p>
                {{-- El resumen de la guía, sin repetir la lista: son dos campos y cada mensaje ya
                     está debajo del suyo; repetido, el lector de pantalla lo leía dos veces. --}}
                @if ($errors->hasAny(['tipo', 'motivo']))
                    <p role="alert" class="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700">Revisá estos datos. No se guardó nada.</p>
                @endif
                <form method="POST" action="{{ route('facturacion.contingencia.activar') }}" class="space-y-3">
                    @csrf
                    <div>
                        <label for="tipo-contingencia" class="block text-sm font-medium text-gray-700">Tipo de contingencia</label>
                        <select id="tipo-contingencia" name="tipo" required @error('tipo') aria-invalid="true" aria-describedby="tipo-contingencia-error" @enderror class="mt-1 block min-h-11 w-full rounded-md border-gray-300 text-gray-900 sm:w-auto">
                            @foreach ([1 => 'MH no disponible', 2 => 'Sistema del emisor no disponible', 3 => 'Falla de internet del emisor', 4 => 'Falla de energía del emisor', 5 => 'Otro'] as $tipoContingencia => $nombreContingencia)
                                <option value="{{ $tipoContingencia }}" @selected((int) old('tipo') === $tipoContingencia)>{{ $tipoContingencia }} · {{ $nombreContingencia }}</option>
                            @endforeach
                        </select>
                        <x-input-error id="tipo-contingencia-error" :messages="$errors->get('tipo')" class="mt-1" />
                    </div>
                    <div>
                        <label for="motivo-contingencia" class="block text-sm font-medium text-gray-700">Motivo (obligatorio para el tipo 5)</label>
                        <textarea id="motivo-contingencia" name="motivo" maxlength="500" rows="2" @error('motivo') aria-invalid="true" aria-describedby="motivo-contingencia-error" @enderror class="mt-1 block w-full rounded-md border-gray-300 text-gray-900">{{ old('motivo') }}</textarea>
                        <x-input-error id="motivo-contingencia-error" :messages="$errors->get('motivo')" class="mt-1" />
                    </div>
                    <x-primary-button>Activar contingencia</x-primary-button>
                </form>
            </section>
        @endunless
        @if ($paraRevision->isNotEmpty())
            <section class="space-y-3 rounded border border-amber-500 p-4" aria-labelledby="revision-manual">
                <h3 id="revision-manual" class="font-semibold">Para revisión manual</h3>
                <p>Abrí el documento e intentá «Firmar y transmitir» de nuevo. Si Hacienda sigue sin responder, consultá con la contadora antes de emitir otro.</p>
                <div class="overflow-x-auto">
                    <table class="w-full text-left">
                        <caption class="sr-only">Documentos firmados sin enviar a Hacienda que requieren revisión manual</caption>
                        <thead><tr><th scope="col">Número / cliente</th><th scope="col">Total</th><th scope="col">Fecha/hora de emisión</th><th scope="col">Antigüedad</th><th scope="col">Acciones</th></tr></thead>
                        <tbody>
                            @foreach ($paraRevision as $revision)
                                @php
                                    $emisionRevision = \Illuminate\Support\Carbon::parse($revision->fecha_emision->format('Y-m-d').' '.$revision->hora_emision, \App\Support\HoraNegocio::zona());
                                @endphp
                                <tr class="border-t border-gray-300 dark:border-gray-600">
                                    <td class="p-3">{{ $revision->numero_control }}<br>{{ $revision->cliente?->nombre ?? $revision->cliente?->razon_social ?? 'Sin cliente' }}</td>
                                    <td class="p-3">${{ number_format((float) $revision->total_pagar, 2) }}</td>
                                    <td class="p-3">{{ $emisionRevision->format('d/m/Y H:i:s') }}</td>
                                    <td class="p-3">{{ (int) $emisionRevision->diffInMinutes(\App\Support\HoraNegocio::ahora()) }} minutos</td>
                                    <td class="p-3"><a class="underline" href="{{ route('facturacion.show', $revision) }}">Abrir documento</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                {{ $paraRevision->withQueryString()->links() }}
            </section>
        @endif
        <p>Plazos en hora de El Salvador. Vencida la contingencia, gestioná una prórroga ante el MH.</p>
        {{-- Llegó desde «Revisar» o desde la ficha: la lista trae solo esa contingencia. --}}
        @if ($deContingencia)
            <p>Documentos de la contingencia del {{ $deContingencia->inicio->format('d/m/Y H:i') }}{{ $deContingencia->cese ? ' al '.$deContingencia->cese->format('d/m/Y H:i') : '' }}, primero los que faltan enviar.
                <a class="inline-flex min-h-11 items-center underline" href="{{ route('facturacion.contingencia.pendientes') }}">Ver todos</a></p>
        @endif
        @if ($lotesConError->isNotEmpty())
            <section class="space-y-3 rounded border border-amber-500 p-4" aria-labelledby="lotes-rechazados">
                <h3 id="lotes-rechazados" class="font-semibold">Lotes rechazados al enviar</h3>
                <p>Revisá la respuesta de Hacienda antes de reenviar los documentos liberados.</p>
                @foreach ($lotesConError as $loteConError)
                    <div class="border-t border-amber-500 pt-2">
                        <p>Lote {{ $loteConError->id_envio }} · {{ $loteConError->cantidad }} documentos · error</p>
                        @if ($loteConError->contingenciaEvento)
                            <a class="underline" href="{{ route('facturacion.contingencia.show', $loteConError->contingenciaEvento->contingencia_id) }}">Ver contingencia</a>
                        @endif
                        <p>{{ \App\Support\Dte\TextoRespuestaMh::de($loteConError->respuesta_envio['mensaje'] ?? $loteConError->respuesta_envio['descripcionMsg'] ?? 'Revisar respuesta de Hacienda.') }}</p>
                        @foreach (\App\Support\Dte\TextoRespuestaMh::observaciones($loteConError->respuesta_envio['observaciones'] ?? null) as $observacion)
                            <p>{{ $observacion }}</p>
                        @endforeach
                    </div>
                @endforeach
                @if ($lotesConError instanceof \Illuminate\Contracts\Pagination\Paginator){{ $lotesConError->withQueryString()->links() }}@endif
            </section>
        @endif
        <div class="overflow-x-auto">
            <table class="w-full text-left">
                <caption class="sr-only">Documentos emitidos en contingencia y sus resultados</caption>
                <thead><tr><th scope="col">Documento / cliente</th><th scope="col">Total</th><th scope="col">Estado</th><th scope="col">Plazo</th><th scope="col">Acciones</th></tr></thead>
                <tbody>
                @forelse ($documentos as $dte)
                    @php
                        $evento = $dte->contingenciaEvento;
                        $recibido = $evento?->estado === 'recibido';
                        $plazo = $service->plazoDocumento($dte);
                        $vencido = $dte->contingencia->estado === 'vencida' || ($plazo && \App\Support\HoraNegocio::ahora()->gt($plazo));
                        $final = in_array($dte->estado->value, ['aceptado', 'rechazado'], true);
                        $estado = $final ? $dte->estado->value : ($dte->lote_dte_id ? 'en lote' : ($recibido ? 'informado' : 'pendiente'));
                        $segundos = $plazo ? max(0, (int) \App\Support\HoraNegocio::ahora()->diffInSeconds($plazo)) : 0;
                        // El provisional se le manda al cliente también a mano: sin internet el
                        // automático pudo no salir (simulacro del 17/11, F8).
                        $provisional = $dte->esTransitorio();
                        $ultimoAlCliente = $dte->envios->reject(fn ($e) => $e->esCanalContabilidad())->sortByDesc('id')->first();
                    @endphp
                    <tr class="border-t border-gray-300 dark:border-gray-600">
                        <td class="p-3"><a class="underline" href="{{ route('facturacion.show', $dte) }}">{{ $dte->codigo_generacion }}</a><br>{{ $dte->cliente?->nombre ?? $dte->cliente?->razon_social ?? 'Sin cliente' }}</td>
                        <td class="p-3">${{ number_format((float) $dte->total_pagar, 2) }}</td>
                        <td class="p-3">{{ $estado }}
                            @if (!$final && $dte->loteDte?->haciendaYaLoTenia())
                                <p>{{ \App\Services\Dte\LoteDteService::MENSAJE_YA_LO_TENIA }}</p>
                            @endif
                            @if ($dte->estado === \App\Enums\EstadoDte::Rechazado)
                                <p>Motivo de Hacienda: {{ $dte->motivoRechazo() }}</p>
                            @else
                                @foreach ($dte->respuestaMhEnTexto()['observaciones'] as $observacion)<p>{{ $observacion }}</p>@endforeach
                            @endif
                        </td>
                        <td class="p-3">{{ $recibido ? '72 h (lote)' : '24 h (evento)' }}
                            @if ($eventos->requiereInformeTecnico($dte->contingencia))
                                <p role="alert">Informe Técnico de Contingencia: alcanzó tres días. Presentalo al MH si duró más de tres días.</p>
                            @endif
                            @if ($plazo && !$final)
                                <br>{{ $plazo->format('d/m/Y H:i:s') }}
                                <br>{{ $vencido ? 'Vencido' : 'Restan '.sprintf('%02d:%02d:%02d', intdiv($segundos, 3600), intdiv($segundos % 3600, 60), $segundos % 60).' (hh:mm:ss)' }}
                            @endif
                        </td>
                        <td class="space-y-2 p-3">
                            @if ($provisional && $ultimoAlCliente?->estado === 'error')
                                <p role="alert">El correo provisional al cliente no salió.</p>
                            @endif
                            @if (($dte->estado === \App\Enums\EstadoDte::Aceptado && filled($dte->sello_recepcion)) || $provisional)
                                @can('enviarCorreo', $dte)
                                    <form method="POST" action="{{ route('facturacion.correo.cliente', $dte) }}">@csrf<button class="underline" type="submit">Reenviar al cliente</button></form>
                                @endcan
                            @endif
                            @if (!$final && (!$dte->lote_dte_id || $dte->loteDte?->estado === 'pendiente') && !$vencido)
                                <form method="POST" action="{{ $recibido ? route('facturacion.contingencia.lotes.enviar', $evento) : route('facturacion.contingencia.enviar', $dte->contingencia) }}">@csrf<button class="underline" type="submit">Enviar a Hacienda</button></form>
                            @endif
                            @if ($dte->loteDte?->estado === 'error')
                                <p role="alert">Lote rechazado: {{ \App\Support\Dte\TextoRespuestaMh::de($dte->loteDte->respuesta_envio['mensaje'] ?? $dte->loteDte->respuesta_envio['descripcionMsg'] ?? 'Revisar respuesta de Hacienda.') }}</p>
                                @foreach (\App\Support\Dte\TextoRespuestaMh::observaciones($dte->loteDte->respuesta_envio['observaciones'] ?? null) as $observacion)
                                    <p>{{ $observacion }}</p>
                                @endforeach
                            @endif
                            @if ($dte->loteDte?->estado === 'recibido')
                                <form method="POST" action="{{ route('facturacion.contingencia.lotes.consultar', $dte->loteDte) }}">@csrf<button class="underline" type="submit">Consultar resultado</button></form>
                            @endif
                            {{-- Rechazado en un lote ya cerrado: Hacienda puede tenerlo aceptado.
                                 Antes de corregirlo conviene preguntar otra vez. --}}
                            @if ($dte->estado === \App\Enums\EstadoDte::Rechazado && $dte->loteDte?->estado === 'procesado' && filled($dte->loteDte->codigo_lote))
                                <form method="POST" action="{{ route('facturacion.contingencia.lotes.consultar', $dte->loteDte) }}">@csrf<input type="hidden" name="reconciliar" value="1"><button class="underline" type="submit">Volver a consultar en Hacienda</button></form>
                            @endif
                            @if ($dte->estado === \App\Enums\EstadoDte::Rechazado)
                                @if ($dte->tipo_dte === \App\Enums\TipoDte::CreditoFiscal)
                                    <form method="POST" action="{{ route('facturacion.contingencia.corregir', $dte) }}">@csrf<button class="underline" type="submit">Emitir corregido</button></form>
                                @else
                                    <button disabled aria-describedby="sin-duplicador-{{ $dte->id }}">Emitir corregido</button>
                                    <p id="sin-duplicador-{{ $dte->id }}">Este tipo de documento todavía no tiene duplicador.</p>
                                @endif
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="p-3">No hay documentos pendientes o falta habilitar la tabla de lotes.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if ($documentos instanceof \Illuminate\Contracts\Pagination\Paginator){{ $documentos->links() }}@endif
    </div>
</x-app-layout>

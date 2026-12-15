{{-- Va arriba de todas las pantallas y sale solo lo que pide hacer algo (14/12/2026: el dueño
     la veía en todas y pidió «quitame eso»): los documentos firmados sin enviar, la
     contingencia activa y cada terminada con algo pendiente. Activar y la lista de pendientes
     están en «Pendientes de envío», que se abre desde «Contingencia» en Facturación. Cada
     tabla se pregunta antes de consultarla: una que falte no puede tumbar todo el sistema. --}}
@php $contingencia = app(\App\Services\Dte\ContingenciaService::class)->activa(); @endphp
@if (config('dte.contingencia.enabled', false) && \Illuminate\Support\Facades\Schema::hasTable('contingencias'))
    @can('dte.contingencia')
        @if (\Illuminate\Support\Facades\Schema::hasTable('dtes'))
            @php $cantidadRevision = app(\App\Services\Dte\ContingenciaService::class)->documentosParaRevision()->count(); @endphp
            @if ($cantidadRevision > 0)
                <p role="status" class="border-b border-amber-400 bg-amber-100 px-6 py-3 text-amber-950">
                    <a class="underline" href="{{ route('facturacion.contingencia.pendientes') }}">Hay {{ $cantidadRevision }} documentos firmados sin enviar a Hacienda: revisalos</a>
                </p>
            @endif
        @endif
    @endcan
@endif
@if (config('dte.contingencia.enabled', false) && isset($errors))
    @foreach (['tipo', 'motivo', 'contingencia', 'cese'] as $campoContingencia)
        @error($campoContingencia)
            <p role="alert" class="bg-red-100 px-6 py-2 text-red-900">{{ $message }}</p>
        @enderror
    @endforeach
@endif
@if ($contingencia)
    <div role="status" class="border-b border-amber-400 bg-amber-100 px-6 py-3 text-amber-950">
        Modo contingencia desde las {{ $contingencia->inicio->format('H:i') }} del {{ $contingencia->inicio->format('d/m/Y') }}.
        Tipo {{ $contingencia->tipo }}: {{ [1 => 'MH no disponible', 2 => 'Sistema del emisor no disponible', 3 => 'Falla de internet del emisor', 4 => 'Falla de energía del emisor', 5 => 'Otro'][$contingencia->tipo] ?? '' }}.
        {{ $contingencia->motivo }}
        <p>Los documentos se generan y firman, pero todavía no se envían a Hacienda.</p>
        {{-- Una manual no se cierra sola: la reconexión solo anota que Hacienda ya responde. --}}
        @php $haciendaRespondeDesde = app(\App\Services\Dte\ContingenciaService::class)->haciendaRespondeDesde($contingencia); @endphp
        @if ($haciendaRespondeDesde)
            <p class="font-semibold">Hacienda ya responde desde las {{ $haciendaRespondeDesde->format('H:i') }} del {{ $haciendaRespondeDesde->format('d/m/Y') }}. Si el motivo de la contingencia ya pasó, hay que terminarla: mientras siga activa, todo sale provisional.</p>
        @endif
        @if (\Illuminate\Support\Facades\Schema::hasTable('contingencia_eventos'))
            <x-plazos-contingencia :contingencia="$contingencia" />
        @endif
        @can('dte.contingencia')
            <form method="POST" action="{{ route('facturacion.contingencia.terminar') }}" class="mt-2">
                @csrf
                <button type="submit" class="rounded border border-amber-700 px-3 py-1 font-semibold">Terminar contingencia</button>
            </form>
        @endcan
    </div>
@endif
@if (config('dte.contingencia.enabled', false) && \Illuminate\Support\Facades\Schema::hasTable('contingencias') && \Illuminate\Support\Facades\Schema::hasTable('contingencia_eventos'))
    @can('dte.contingencia')
        {{-- Una línea por terminada con algo pendiente; las demás no salen. La regla es la de
             x-plazos-contingencia y las trae todas en dos consultas, por muchas que haya. --}}
        @foreach (app(\App\Services\Dte\LoteDteService::class)->terminadasConPendientes() as $terminadaPendiente)
            @php
                $terminada = $terminadaPendiente['contingencia'];
                $faltaTerminada = $terminadaPendiente['pendientes']->map(fn (array $pendiente) => match (true) {
                    $pendiente['parte'] === null => 'falta enviar el aviso a Hacienda',
                    $pendiente['lote'] => 'hay documentos sin sello de Hacienda',
                    default => 'falta que Hacienda reciba el aviso',
                })->unique()->implode('; ');
                // El plazo que vence primero manda: si está por vencer o vencido, se dice.
                $plazoTerminada = $terminadaPendiente['pendientes']->sortBy(fn (array $pendiente) => $pendiente['limite']?->getTimestamp() ?? PHP_INT_MAX)->first();
                $periodoTerminada = $terminada->inicio->format('d/m/Y H:i').' al '.$terminada->cese->format('d/m/Y H:i');
            @endphp
            {{-- Franja ámbar de «espera» de la guía: text-amber-800 tiene su tono en oscuro. --}}
            <p role="status" class="border-b border-amber-300 bg-amber-50 px-6 py-3 text-amber-800">
                Contingencia del {{ $periodoTerminada }}: {{ $faltaTerminada }}.
                @if ($plazoTerminada['limite'])
                    Plazo: {{ $plazoTerminada['limite']->format('d/m/Y H:i') }}.
                @endif
                @if ($plazoTerminada['vencido'])
                    <strong>Vencido: gestioná una prórroga ante el MH.</strong>
                @elseif ($plazoTerminada['porVencer'])
                    <strong>Por vencer: quedan menos de {{ \App\Services\Dte\LoteDteService::HORAS_AVISO_POR_VENCER }} horas.</strong>
                @endif
                <a class="font-semibold underline" href="{{ route('facturacion.contingencia.show', $terminada) }}">Revisar<span class="sr-only"> la contingencia del {{ $periodoTerminada }}</span></a>
            </p>
        @endforeach
    @endcan
@endif

{{-- Va arriba de todas las pantallas y sale solo lo que pide hacer algo (14/12/2026: el dueño
     la veía en todas y pidió «quitame eso»): los documentos firmados sin enviar, la
     contingencia activa y cada terminada con algo pendiente. Activar y la lista de pendientes
     están en «Pendientes de envío», que se abre desde «Contingencia» en Facturación. Cada
     tabla se pregunta antes de consultarla: una que falte no puede tumbar todo el sistema.
     Todo usa el ámbar de «espera» de la guía y el rojo de error, que se leen en modo oscuro;
     lo que se toca mide 44 px de alto en el celular. --}}
@php $contingencia = app(\App\Services\Dte\ContingenciaService::class)->activa(); @endphp
@if (config('dte.contingencia.enabled', false) && \Illuminate\Support\Facades\Schema::hasTable('contingencias'))
    @can('dte.contingencia')
        @if (\Illuminate\Support\Facades\Schema::hasTable('dtes'))
            @php $cantidadRevision = app(\App\Services\Dte\ContingenciaService::class)->documentosParaRevision()->count(); @endphp
            @if ($cantidadRevision > 0)
                <p role="status" class="border-b border-amber-300 bg-amber-50 px-6 py-3 text-amber-800">
                    <a class="inline-flex min-h-11 items-center underline" href="{{ route('facturacion.contingencia.pendientes') }}">Hay {{ $cantidadRevision }} documentos firmados sin enviar a Hacienda: revisalos</a>
                </p>
            @endif
        @endif
    @endcan
@endif
{{-- Solo 'contingencia': vuelve así «Terminar contingencia», que se toca desde cualquier
     pantalla, y también enviar el aviso, los lotes o consultar. Las pantallas de contingencia
     no la repiten. Un 'tipo', un 'motivo' o un 'cese' es un campo de otro formulario (activar,
     en Pendientes de envío; «Guardar corrección», en la ficha; el motivo de un ajuste o de un
     PPQ) y va debajo de su campo, en su pantalla. --}}
@if (config('dte.contingencia.enabled', false) && isset($errors))
    @error('contingencia')
        <p role="alert" class="border-b border-red-200 bg-red-50 px-6 py-2 text-red-700">{{ $message }}</p>
    @enderror
@endif
@if ($contingencia)
    <div role="status" class="border-b border-amber-300 bg-amber-50 px-6 py-3 text-amber-800">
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
                <x-secondary-button type="submit" class="min-h-11">Terminar contingencia</x-secondary-button>
            </form>
        @endcan
    </div>
@endif
@if (config('dte.contingencia.enabled', false) && \Illuminate\Support\Facades\Schema::hasTable('contingencias') && \Illuminate\Support\Facades\Schema::hasTable('contingencia_eventos'))
    {{-- Una línea por terminada con algo pendiente; las demás no salen. La regla es la de
         x-plazos-contingencia y las trae todas en dos consultas, por muchas que haya. La ve
         cualquiera, como antes: es un plazo legal y, si quien tiene el permiso no entra, otro
         se entera. Solo «Revisar» pide el permiso de contingencia. --}}
    @foreach (app(\App\Services\Dte\LoteDteService::class)->terminadasConPendientes() as $terminadaPendiente)
        @php
            $terminada = $terminadaPendiente['contingencia'];
            $faltaTerminada = $terminadaPendiente['pendientes']->map(fn (array $pendiente) => match (true) {
                $pendiente['parte'] === null => 'falta enviar el aviso a Hacienda',
                $pendiente['lote'] => 'hay documentos sin sello de Hacienda',
                default => 'falta que Hacienda reciba el aviso',
            })
                // Duró tres días o más: el Informe Técnico va al MH antes del aviso, mientras se pueda enviar.
                ->when($terminada->estado === 'cerrada' && app(\App\Services\Dte\ContingenciaEventoService::class)->requiereInformeTecnico($terminada),
                    fn ($faltas) => $faltas->prepend('falta presentar al MH el Informe Técnico de Contingencia antes del aviso, porque duró tres días o más'))
                ->unique()->implode('; ');
            // El plazo que vence primero manda, pero uno vencido no tapa otro que todavía corre
            // (otra parte con lotes por enviar): sale el primero de cada uno.
            $plazosTerminada = $terminadaPendiente['pendientes']->filter(fn (array $pendiente) => $pendiente['limite'] !== null)
                ->sortBy(fn (array $pendiente) => $pendiente['limite']->getTimestamp())->unique('vencido');
            $periodoTerminada = $terminada->inicio->format('d/m/Y H:i').' al '.$terminada->cese->format('d/m/Y H:i');
            // «Revisar» lleva adonde está la acción: si solo faltan lotes y alguno todavía se
            // puede mandar, a sus documentos en «Pendientes de envío» («Enviar a Hacienda»);
            // si falta el aviso o ya venció todo, a la ficha.
            $revisarTerminada = $terminadaPendiente['pendientes']->every(fn (array $pendiente) => $pendiente['lote'])
                && $terminadaPendiente['pendientes']->contains(fn (array $pendiente) => ! $pendiente['vencido'])
                ? route('facturacion.contingencia.pendientes', ['contingencia' => $terminada->id])
                : route('facturacion.contingencia.show', $terminada);
        @endphp
        <p role="status" class="border-b border-amber-300 bg-amber-50 px-6 py-3 text-amber-800">
            Contingencia del {{ $periodoTerminada }}: {{ $faltaTerminada }}.
            @foreach ($plazosTerminada as $plazoTerminada)
                Plazo: {{ $plazoTerminada['limite']->format('d/m/Y H:i') }}.
                @if ($plazoTerminada['vencido'])
                    <strong>Vencido: gestioná una prórroga ante el MH.</strong>
                @elseif ($plazoTerminada['porVencer'])
                    <strong>Por vencer: quedan menos de {{ \App\Services\Dte\LoteDteService::HORAS_AVISO_POR_VENCER }} horas.</strong>
                @endif
            @endforeach
            @can('dte.contingencia')
                <a class="ml-1 inline-flex min-h-11 items-center rounded-md border border-gray-300 bg-white px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50" href="{{ $revisarTerminada }}">Revisar<span class="sr-only"> la contingencia del {{ $periodoTerminada }}</span></a>
            @endcan
        </p>
    @endforeach
@endif

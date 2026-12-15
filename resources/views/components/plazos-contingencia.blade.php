@props(['contingencia'])
@php
    $eventosPlazo = app(\App\Services\Dte\ContingenciaEventoService::class);
    $lotesPlazo = app(\App\Services\Dte\LoteDteService::class);
    // Vencido, por vencer (menos de 6 horas) o el texto de siempre.
    $estadoPlazo = fn (array $pendiente, string $texto) => $pendiente['vencido']
        ? 'Vencido: gestioná una prórroga ante el MH.'
        : ($pendiente['porVencer'] ? 'Por vencer: quedan menos de '.\App\Services\Dte\LoteDteService::HORAS_AVISO_POR_VENCER.' horas. ' : '').$texto;
@endphp
@if ($eventosPlazo->requiereInformeTecnico($contingencia))
    <p role="alert">Informe Técnico de Contingencia: alcanzó tres días. Presentalo al MH antes del evento si duró más de tres días.</p>
@endif
@if ($contingencia->cese)
    {{-- Solo mientras el aviso se puede enviar, igual que el botón «Enviar aviso de
         contingencia»: recibido, la contingencia pasa a «informada» (simulacro del 17/11, F12).
         Sin persona que la cerró, la cerró la reconexión porque Hacienda contestó. Si la terminó
         alguien con el botón, Hacienda puede seguir caída (simulacro del 26/11, F16). --}}
    @if ($contingencia->origen === 'automatica' && $contingencia->estado === 'cerrada')
        <p>{{ $contingencia->cerrada_por ? 'Contingencia terminada: enviá el aviso a Hacienda cuando haya conexión.' : 'Volvió la conexión: enviá el aviso a Hacienda.' }}</p>
    @endif
    {{-- Lo pendiente sale de LoteDteService::pendientes(), la misma regla que usa la franja
         de arriba de las pantallas para decidir qué contingencia terminada se muestra. Lo de
         una terminada lo dibuja su ficha, adonde lleva «Revisar»; en la caja de la activa,
         que no tiene cese, solo sale el Informe Técnico. --}}
    @foreach ($lotesPlazo->pendientes($contingencia) as $pendientePlazo)
        @if ($pendientePlazo['parte'] === null)
            <p>24 h (evento): {{ $pendientePlazo['limite']?->format('d/m/Y H:i:s') }}.
                {{ $estadoPlazo($pendientePlazo, 'Pendiente de envío.') }}</p>
        @else
            <p>{{ $pendientePlazo['lote'] ? '72 h (lote)' : '24 h (evento)' }}, parte {{ $pendientePlazo['parte']->parte }}: {{ $pendientePlazo['limite']?->format('d/m/Y H:i:s') }}.
                {{ $estadoPlazo($pendientePlazo, 'Pendiente de regularización.') }}</p>
        @endif
    @endforeach
@endif

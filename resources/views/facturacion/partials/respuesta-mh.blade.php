{{-- La respuesta de Hacienda guardada en el documento, plegada. La usan la ficha de un aceptado
     y la de un rechazado; sin respuesta guardada no se dibuja. --}}
@if ($dte->respuesta_mh)
    @php $r = $dte->respuestaMhEnTexto(); @endphp
    <details class="group">
        <summary class="min-h-11 sm:min-h-0 py-3 sm:py-0 cursor-pointer text-sm font-medium text-indigo-600 hover:text-indigo-800">Ver respuesta MH</summary>
        <dl class="mt-3 grid grid-cols-2 md:grid-cols-4 gap-3 text-sm">
            <div><dt class="text-gray-500">Estado MH</dt><dd>{{ $r['estado'] ?: '—' }}</dd></div>
            <div><dt class="text-gray-500">Código</dt><dd class="font-mono">{{ $r['codigoMsg'] ?: '—' }}</dd></div>
            <div class="md:col-span-2"><dt class="text-gray-500">Descripción</dt><dd class="break-words">{{ $r['descripcionMsg'] ?: '—' }}</dd></div>
            @if ($r['clasificaMsg'] !== '')
                <div><dt class="text-gray-500">Clasificación</dt><dd>{{ $r['clasificaMsg'] }}</dd></div>
            @endif
        </dl>
        @if ($r['observaciones'] !== [])
            <div class="mt-3 text-sm">
                <dt class="text-gray-500">Observaciones</dt>
                <ul class="list-disc ml-5 break-words text-gray-700">
                    @foreach ($r['observaciones'] as $o)<li>{{ $o }}</li>@endforeach
                </ul>
            </div>
        @endif
        @if ($dte->respuesta_mh_path)
            <p class="mt-3 text-xs text-gray-400 font-mono break-all">Respuesta guardada: {{ $dte->respuesta_mh_path }}</p>
        @endif
    </details>
@endif

{{-- «Lo dejó Claude»: el borrador salió de un pedido hecho desde el celular. En borrador dice
     qué se pidió, qué avisó y qué revisar antes de emitir; ya emitido queda una línea. Lo usan la ficha y
     el editor. Lo que se pidió es texto de afuera: siempre escapado.

     Variables: $dte con `marcaDeClaude` y `cliente` cargados (App\Services\Dte\BorradorDeClaude). --}}
@if ($marca = $dte->marcaDeClaude)
    @php $cuando = $marca->created_at?->format('d/m/Y H:i'); @endphp
    @if ($dte->esEditable())
        <div role="status" class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800">
            <p class="font-semibold">Lo dejó Claude el {{ $cuando }}</p>
            <p class="mt-1 break-words">Lo que se pidió: «{{ $marca->getExtraProperty('mensaje') }}»</p>
            @foreach ($marca->getExtraProperty('avisos') ?? [] as $aviso)
                <p class="mt-1 break-words">Avisó al dejarlo: {{ \Illuminate\Support\Str::after($aviso, 'Ojo: ') }}</p>
            @endforeach
            <p class="mt-1 break-words">Cliente: {{ $dte->cliente?->nombre ?? '—' }} · <span class="whitespace-nowrap">{{ $dte->cliente?->tipo_documento?->label() ?? 'NIT' }} {{ $dte->cliente?->num_documento ?? '—' }}</span> · <span class="whitespace-nowrap">NRC {{ $dte->cliente?->nrc ?? '—' }}</span></p>
            <p class="mt-1">Revisá cliente, sala, orden, productos, cantidades, precios y total antes de emitir.
                Un producto o una cantidad se corrigen con «Editar». Si está mal el cliente, la sala o la orden, eliminá este borrador en la lista de Facturación y hacelo de nuevo.</p>
        </div>
    @else
        <p class="text-sm text-gray-600">Lo dejó Claude el {{ $cuando }}</p>
    @endif
@endif

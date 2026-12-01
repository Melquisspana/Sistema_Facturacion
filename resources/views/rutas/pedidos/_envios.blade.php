{{-- Los envíos de la fábrica, uno por caja: n.º, fecha y hora, quién lo marcó y qué llevó.
     Los anulados se ven tachados con quién y cuándo los anuló. Lo usan el detalle de la
     oficina (rutas/pedidos/show) y «Hechos» de la fábrica (fabrica/pedidos/index).

     Variables: $envios (con lineas.linea.producto, registradoPor, anuladoPor y, si
     $conSala, pedido.sala; con $conFacturacion o $conDeshacer, también dte); $conSala (bool);
     $conDeshacer (bool, solo la fábrica: «Corregir» y «Deshacer» los envíos que se pueden
     anular; si ya se facturó, en vez de los botones dice que avise a la oficina);
     $conFacturacion (bool, solo la oficina: «Por facturar», «Borrador abierto» o
     «Facturado en CCF n.º …» por envío; la fábrica no ve nada de esto);
     $conImprimir (bool, solo la fábrica: «Imprimir de nuevo» la hoja de cada envío vigente);
     $enColumnas (bool, solo la fábrica: en monitor, dos columnas de envíos);
     $volvieron (list<int>, PedidosFabrica::enviosQueVolvieron: los envíos que salieron y
     volvieron a la fábrica, 27/11/2026; se ven sin tachar y con «Salió y volvió», no como
     deshechos). --}}
@php
    $conSala ??= false;
    $conDeshacer ??= false;
    $conFacturacion ??= false;
    $conImprimir ??= false;
    $enColumnas ??= false;
    $volvieron ??= [];
@endphp
<ul class="space-y-3 {{ $enColumnas ? 'lg:grid lg:grid-cols-2 lg:gap-3 lg:space-y-0' : '' }}">
    @foreach ($envios as $envio)
        @php
            $anulado = ! $envio->estaVigente();
            $volvio = $anulado && in_array($envio->id, $volvieron, true);
            $tachado = $anulado && ! $volvio;
        @endphp
        <li class="rounded-lg border border-gray-200 bg-white p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="font-semibold text-gray-800 {{ $tachado ? 'line-through text-gray-400' : '' }}">
                    Envío {{ $envio->numero }}{{ $conSala ? ' · '.$envio->pedido?->nombreSala() : '' }} · {{ $envio->created_at->format('d/m/Y H:i') }} · lo marcó {{ $envio->registradoPor?->name }}
                </p>
                <x-rutas.estado-badge :estado="$volvio ? \App\Enums\EstadoPedidoSala::Volvio : ($anulado ? \App\Enums\EstadoPedidoSala::Anulado : \App\Enums\EstadoPedidoSala::Enviado)" />
            </div>
            @if ($volvio)
                <p class="mt-1 text-sm text-gray-600">Salió y volvió a la fábrica el {{ $envio->anulado_en->format('d/m/Y') }} · lo marcó {{ $envio->anuladoPor?->name }}</p>
            @elseif ($anulado)
                <p class="mt-1 text-sm text-gray-500">Anulado por {{ $envio->anuladoPor?->name }} el {{ $envio->anulado_en->format('d/m/Y') }}</p>
            @elseif ($conFacturacion)
                <p class="mt-1 text-sm text-gray-700">
                    @if ($envio->estaFacturado())
                        @include('facturacion.por-facturar._ccf', ['dte' => $envio->dte])
                    @else
                        <x-planta.badge color="amber">Por facturar</x-planta.badge>
                    @endif
                </p>
            @endif
            <ul class="mt-2 space-y-1 text-sm {{ $tachado ? 'line-through text-gray-400' : 'text-gray-700' }}">
                @foreach ($envio->lineas as $linea)
                    <li><span class="font-semibold tabular-nums">{{ $linea->cantidadLegible() }}</span> × {{ $linea->linea?->producto?->nombre }}</li>
                @endforeach
            </ul>
            @php($puedeAnular = $conDeshacer && auth()->user()->can('anular', $envio))
            @if (($conImprimir && ! $anulado) || $puedeAnular)
                <div class="mt-3 flex flex-wrap gap-3">
                    @if ($conImprimir && ! $anulado)
                        <a href="{{ route($envio->pedido->origen === \App\Enums\OrigenPedidoSala::Web ? 'fabrica.pedidos.imprimir-web' : 'fabrica.pedidos.imprimir', [$envio->pedido_sala_id, $envio]) }}"
                           class="inline-flex min-h-12 items-center justify-center rounded-xl border border-gray-300 bg-white px-5 py-4 text-lg font-semibold text-gray-800 hover:bg-gray-50">Imprimir de nuevo</a>
                    @endif
                    @if ($puedeAnular)
                        {{-- «Corregir»: lo anula como «Deshacer» y abre el pedido con lo que llevaba marcado. --}}
                        <form method="POST" action="{{ route('fabrica.pedidos.corregir-envio', [$envio->pedido_sala_id, $envio]) }}"
                              onsubmit="if (this.dataset.enviado || ! confirm('¿Corregir este envío? Se anula y se abre el pedido con lo que llevaba, para cambiar lo que estuvo mal.')) return false; this.dataset.enviado = '1';">
                            @csrf @method('PATCH')
                            <button class="inline-flex min-h-12 items-center justify-center rounded-xl border border-gray-300 bg-white px-5 py-4 text-lg font-semibold text-gray-800 hover:bg-gray-50">Corregir</button>
                        </form>
                        <form method="POST" action="{{ route('fabrica.pedidos.anular-envio', [$envio->pedido_sala_id, $envio]) }}"
                              onsubmit="return confirm('¿Deshacer este envío? Lo que llevaba vuelve a quedar pendiente.');">
                            @csrf @method('PATCH')
                            <button class="inline-flex min-h-12 items-center justify-center rounded-xl border border-gray-300 bg-white px-5 py-4 text-lg font-semibold text-gray-800 hover:bg-gray-50">Deshacer</button>
                        </form>
                    @endif
                </div>
            @endif
            {{-- Sin «Corregir» ni «Deshacer» porque la oficina ya lo facturó: la fábrica sabe a
                 quién avisar (el mismo texto que da PedidosFabrica si tocan a la vez). --}}
            @php($frenoFactura = $conDeshacer && ! $puedeAnular && ! $anulado ? \App\Services\Rutas\ReglasPedidoSala::porQueNoDeshaceLaFabrica($envio) : null)
            @if ($frenoFactura !== null)
                <p class="mt-3 text-base font-medium text-amber-800">{{ $frenoFactura }}</p>
            @endif
        </li>
    @endforeach
</ul>

{{-- La orden del correo que no es igual al pedido (30/12/2026), en «Llegó de pedidos» y en la
     ficha del pedido: qué cambia, producto por producto, los dos montos y qué hacer. «Facturar
     así» hace lo mismo que «Facturar»; «Esperar orden nueva» la descarta. Debajo, las que ya se
     descartaron en esta sala, con «Volver a usarla». Los botones, solo para quien factura y ve
     el pedido. Sin nada de eso, no dibuja nada.

     Variables: $pedido, $oc (OrdenDelPedido::revisar), $formulario y $desde (los de _facturar). --}}
@php
    $distinta = $oc['comparacion']?->estado === \App\Support\Dte\ComparacionOrdenCompra::DISTINTA;
    $decide = auth()->user()->can('create', App\Models\Dte::class) && auth()->user()->can('view', $pedido);
@endphp
@if ($distinta)
    <div class="mt-3 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800">
        <p class="font-semibold">⚠ La orden no es igual al pedido: {{ $oc['comparacion']->cuantosCambian() }}</p>
        <ul class="mt-1 max-h-64 list-disc space-y-0.5 overflow-y-auto pl-5">
            @foreach ($oc['comparacion']->renglones('pedido') as $renglon)
                <li>{{ $renglon }}</li>
            @endforeach
        </ul>
        @if ($oc['comparacion']->totalOrden !== null && $oc['comparacion']->totalNuestro !== null)
            <p class="mt-2">La orden suma <strong class="tabular-nums">${{ number_format((float) $oc['comparacion']->totalOrden, 2) }}</strong>
                y el pedido <strong class="tabular-nums">${{ number_format((float) $oc['comparacion']->totalNuestro, 2) }}</strong>, sin IVA y antes del descuento.</p>
        @endif
        @if ($decide)
            <div class="mt-3 flex flex-col gap-2 sm:flex-row">
                @unless ($pedido->esTiendaNueva())
                    @include('facturacion.por-facturar._facturar', ['texto' => 'Facturar así'])
                @endunless
                @include('facturacion.por-facturar._esperar-orden')
            </div>
        @endif
    </div>
@endif
@if ($decide)
    @foreach ($oc['descartadas'] as $descartada)
        <form method="POST" action="{{ route('facturacion.pedidos.orden.usar', [$pedido, $descartada]) }}" class="mt-1 flex flex-wrap items-center gap-x-2 text-sm text-gray-600">
            @csrf @method('PATCH')
            <span>Descartaste la orden <span class="font-mono text-gray-800">{{ $descartada->numero }}</span></span>
            <button type="submit" class="inline-flex min-h-11 items-center text-sm text-indigo-600 underline">Volver a usarla</button>
        </form>
    @endforeach
@endif

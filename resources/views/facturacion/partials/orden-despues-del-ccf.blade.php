{{-- La orden de compra llegó por correo con este CCF ya generado y no es igual (o no se pudieron
     leer sus productos): nadie la vio antes y «Imprimir» la saca con el CCF. Solo avisa.

     Variables: $dte y $ordenDespues (ComparacionOrdenCompra, o null). --}}
@if (($ordenDespues?->avisos() ?? []) !== [])
    <div role="alert" class="rounded-md bg-amber-50 border border-amber-300 p-3 text-sm text-amber-800">
        <strong>⚠ La orden de compra {{ $dte->numero_orden_compra }} llegó por correo después de generar este CCF.</strong>
        @if ($ordenDespues->estado === \App\Support\Dte\ComparacionOrdenCompra::SIN_LEER)
            <p class="mt-1">No se pudieron leer sus productos: comparala vos con este CCF antes de entregarlos.</p>
        @else
            <ul class="mt-1 list-disc list-inside">
                @foreach ($ordenDespues->avisos() as $aviso)
                    <li>{{ $aviso }}</li>
                @endforeach
            </ul>
        @endif
    </div>
@endif

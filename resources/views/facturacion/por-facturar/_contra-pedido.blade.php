{{-- Junto al número de la OC: si la orden del correo es igual al pedido, o si no se pudieron leer
     sus productos y la revisa una persona. La distinta va en _orden, con lo que cambia.

     Variables: $oc (comparacion: OrdenDelPedido::revisar). --}}
@switch($oc['comparacion']?->estado)
    @case(\App\Support\Dte\ComparacionOrdenCompra::IGUAL)
        <span class="text-green-700">✓ Igual al pedido</span>
        @break
    @case(\App\Support\Dte\ComparacionOrdenCompra::SIN_LEER)
        <span class="text-amber-800">Revisá la orden: no se pudieron leer sus productos.</span>
        @break
@endswitch

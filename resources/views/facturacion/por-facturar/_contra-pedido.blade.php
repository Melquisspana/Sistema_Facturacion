{{-- Junto al número de la OC: si la orden del correo es igual al pedido, o si no se pudieron leer
     sus productos y la revisa una persona. La distinta va en _orden, con lo que cambia. En
     cualquiera, si después llegó otra con el mismo número: se comparó con la vieja.

     Variables: $oc (comparacion, otra_posterior y descartar: OrdenDelPedido::revisar). --}}
@switch($oc['comparacion']?->estado)
    @case(\App\Support\Dte\ComparacionOrdenCompra::IGUAL)
        <span class="text-green-700">✓ Igual al pedido</span>
        @break
    @case(\App\Support\Dte\ComparacionOrdenCompra::SIN_LEER)
        <span class="text-amber-800">No se pudieron leer los productos de la orden: al facturar, abrila con «Ver CCF y orden».</span>
        @break
@endswitch
@if ($oc['otra_posterior'])
    <span class="block text-amber-800">Llegó otra orden con este mismo número: revisala en el correo.{{ $oc['descartar'] ? ' Si vale la nueva, tocá «Esperar orden nueva».' : '' }}</span>
@endif

{{-- «Esperar orden nueva» (30/12/2026): descarta la orden que la sala mandó mal; se deshace con
     «Volver a usarla». Sin confirmación por eso. No sale si la orden ya tiene un CCF, es de otra
     sala o es igual a otro pedido de la sala.

     Variables: $pedido y $oc (orden, descartar: OrdenDelPedido::revisar). --}}
@if ($oc['descartar'])
    <form method="POST" action="{{ route('facturacion.pedidos.orden.esperar', [$pedido, $oc['orden']]) }}">
        @csrf @method('PATCH')
        <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50">Esperar orden nueva</button>
    </form>
@endif

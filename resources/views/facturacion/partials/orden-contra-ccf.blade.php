{{--
    La orden de compra que llegó por correo contra este CCF, en el panel del editor: se
    vuelve a medir con cada cambio de cantidad (DteController::respuestaLineas).

    Igual: una línea verde. Distinta o sin leer: qué cambia y «Facturar así», que la confirma
    (confirmar_avisos_oc) y queda en la bitácora. Si no llegó por correo, una línea gris y no
    frena nada. Si después llegó otra con el mismo número, lo dice: se comparó con la vieja.

    Parámetros: $dte, $comparacionOc (ReglaOrdenCompra::comparacion, o null), $otraOrdenOc
    (OrdenCompraRecibida::hayOtraPosterior) y $confirmar (la pregunta antes de generar).
--}}
@if ($otraOrdenOc)
    <div role="alert" class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800">
        <p class="font-semibold">⚠ Llegó otra orden con este mismo número</p>
        <p class="mt-1">Revisala en el correo: acá se compara con la primera. Si vale la nueva, no generes: eliminá este borrador en la lista
            de Facturación y, si salió de un pedido, tocá «Esperar orden nueva» en la ficha de ese pedido.</p>
    </div>
@endif
@if ($comparacionOc === null)
    @if (filled($dte->numero_orden_compra) && $dte->requiereOrdenCompra())
        <p class="px-4 sm:px-0 text-xs text-gray-500">La orden {{ $dte->numero_orden_compra }} no llegó por correo: no se pudo comparar.</p>
    @endif
@elseif ($comparacionOc->estado === \App\Support\Dte\ComparacionOrdenCompra::IGUAL)
    <p class="px-4 sm:px-0 text-sm font-medium text-green-700">✓ La orden es igual a este CCF</p>
@else
    <div role="alert" class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800">
        @if ($comparacionOc->estado === \App\Support\Dte\ComparacionOrdenCompra::SIN_LEER)
            <p class="font-semibold">⚠ No se pudieron leer los productos de la orden</p>
            <p class="mt-1">Abrila y comparala vos con este CCF antes de facturar.</p>
        @else
            <p class="font-semibold">⚠ La orden no es igual a este CCF: {{ $comparacionOc->cuantosCambian() }}</p>
            <div class="mt-2 max-h-64 overflow-y-auto rounded-md border border-amber-300 bg-white">
                <table class="w-full text-sm text-gray-700">
                    <thead class="bg-gray-50 text-left text-xs font-medium uppercase tracking-wide text-gray-500">
                        <tr>
                            <th scope="col" class="px-2 py-1">Producto</th>
                            <th scope="col" class="px-2 py-1 text-right">Orden</th>
                            <th scope="col" class="px-2 py-1 text-right">CCF</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($comparacionOc->diferencias as $d)
                            <tr>
                                <td class="px-2 py-1">
                                    {{ $d['nombre'] }}
                                    @if ($d['sin_codigo'])
                                        <span class="block text-xs text-gray-500">No tiene código de barras en el sistema: buscalo vos en la orden.</span>
                                    @elseif ($d['precio_orden'] !== null)
                                        <span class="block text-xs text-gray-500">Van {{ $d['nuestra'] }} en los dos; cambia el precio.</span>
                                    @endif
                                </td>
                                <td class="px-2 py-1 text-right tabular-nums">{{ $d['sin_codigo'] ? '—' : ($d['precio_orden'] !== null ? '$'.$d['precio_orden'] : $d['orden']) }}</td>
                                <td class="px-2 py-1 text-right tabular-nums">{{ $d['precio_nuestro'] !== null ? '$'.$d['precio_nuestro'] : $d['nuestra'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{-- Fuera de la lista, que se desliza: los dos montos se ven siempre. --}}
            @if ($comparacionOc->totalOrden !== null && $comparacionOc->totalNuestro !== null)
                <p class="mt-2">La orden suma <strong class="tabular-nums">${{ number_format((float) $comparacionOc->totalOrden, 2) }}</strong>
                    y este CCF <strong class="tabular-nums">${{ number_format((float) $comparacionOc->totalNuestro, 2) }}</strong>, sin IVA y antes del descuento.</p>
            @endif
        @endif

        <p class="mt-2">Si la orden viene mal, no generes: eliminá este borrador en la lista de Facturación y, si salió de un pedido,
            tocá «Esperar orden nueva» en la ficha de ese pedido.</p>
        <div class="mt-2 flex flex-wrap items-center gap-2">
            @can('update', $dte)
                <form method="POST" action="{{ route('facturacion.generar', $dte) }}" onsubmit="return confirm(@js($confirmar));">
                    @csrf
                    <input type="hidden" name="confirmar_avisos_oc" value="1">
                    <button @disabled($dte->lineas->isEmpty())
                            class="inline-flex min-h-11 items-center justify-center rounded-md border border-gray-300 px-4 text-sm font-medium {{ $dte->lineas->isEmpty() ? 'bg-gray-100 text-gray-400 cursor-not-allowed' : 'bg-white text-gray-700 hover:bg-gray-50' }}">
                        Facturar así
                    </button>
                </form>
            @endcan
            <a href="{{ route('facturacion.pdf-con-orden', $dte) }}" target="_blank" class="inline-flex min-h-11 items-center px-2 font-medium text-amber-800 underline">Ver CCF y orden</a>
        </div>
    </div>
@endif

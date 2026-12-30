{{-- Detalle de un pedido de sala para la oficina (docs/GUIA_PANTALLAS.md, «Fichas y
     detalles»): estado y datos arriba, la OC (que suele llegar después por EDI y se agrega
     acá), los productos y lo que mandó la fábrica, con cómo va la facturación de cada envío.

     Variables: $pedido (con envios.dte), $regresa [producto_id => llego, facturado,
     regresa] (FacturarPedido::regresa): la columna «Regresa» sale solo si ya se facturó algo;
     $oc (FacturarPedido::oc más `directo` y OrdenDelPedido::revisar; null para quien no factura)
     y $volvio (la auditoría de «Volvió a la fábrica», PedidosFabrica::volvieron; null si no
     volvió): cuándo, por qué y quién, y sus envíos se ven como «salió y volvió», no como deshechos.
     «Facturar» (solo quien factura) lleva lo que sigue sin facturar: con una sola OC clara,
     directo al borrador; si no, al formulario del CCF (facturacion.por-facturar._facturar, la
     misma regla que «Llegó de pedidos», 24/11/2026). Si la orden del correo no es igual al pedido
     (30/12/2026), en su lugar va la caja facturacion.por-facturar._orden. Con un borrador abierto no sale y se dice
     por qué: lo nuevo va en ese mismo CCF. Lleva `desde=pedido` para que «Cancelar» vuelva a
     esta ficha. «Corregir» y «Anular» (13/11/2026)
     y «No mandar lo que falta» (30/11/2026) solo para quien puede (`corregirEnOficina`) y cuando
     ReglasPedidoSala lo deja. --}}
<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-xl font-semibold leading-tight text-gray-800">Pedido de {{ $pedido->nombreSala() }}</h1>
            {{-- A la historia de la sala si se abrió desde ahí; si no, a «Todos los pedidos» ($volver, del controlador). --}}
            <a href="{{ $volver['url'] }}"
               class="inline-flex min-h-11 items-center justify-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50">{{ $volver['texto'] }}</a>
        </div>
    </x-slot>

    @php
        $caja = 'rounded-lg border border-gray-200 bg-white p-4 sm:p-5';
        $dt = 'text-xs font-medium text-gray-500';
        $dd = 'mt-0.5 text-sm text-gray-800';
        $avisos = $pedido->avisosOrdenCompra();
        // Sin consultas: los envíos ya traen su CCF.
        $facturacion = \App\Services\Rutas\FacturarPedido::estado($pedido);
        $puedeFacturar = $pedido->estaVigente() && $facturacion['por_facturar']->isNotEmpty() && ! $facturacion['borrador'];
        $llegoDespues = $pedido->estaVigente() && $facturacion['por_facturar']->isNotEmpty() && $facturacion['borrador'] !== null;
        $distinta = ($oc['comparacion'] ?? null)?->estado === \App\Support\Dte\ComparacionOrdenCompra::DISTINTA;
        $formulario = route('facturacion.create-ccf', ['pedido' => $pedido->id, 'desde' => 'pedido']);
        // La oficina corrige o anula (13/11/2026): no si ya se facturó; anular, solo sin envíos vigentes.
        $noSeCorrige = \App\Services\Rutas\ReglasPedidoSala::porQueNoCorrigeLaOficina($pedido);
        $noSeAnula = \App\Services\Rutas\ReglasPedidoSala::porQueNoAnulaLaOficina($pedido);
        // «No mandar lo que falta» (30/11/2026): lo mandado en parte, como en la fábrica.
        $noSeCierra = \App\Services\Rutas\ReglasPedidoSala::porQueNoCierraLaOficina($pedido);
    @endphp

    <div class="py-6 sm:py-8">
        <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
            <x-rutas.avisos />

            <section class="{{ $caja }}">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <x-rutas.estado-badge :estado="$pedido->estado" />
                    {{-- Barra de acciones de la ficha (x-secondary-button es solo <button>). La hoja,
                         solo si salió algo o ya se cerró: pendiente o anulado no dice nada. --}}
                    <div class="flex flex-wrap gap-2">
                        @if ($pedido->tieneHoja())
                            <a href="{{ route('rutas.pedidos.hoja', $pedido) }}" target="_blank" rel="noopener"
                               class="inline-flex min-h-11 items-center justify-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50">Imprimir hoja</a>
                        @endif
                        @if ($pedido->esTiendaNueva() && $pedido->estaVigente())
                            {{-- Tienda nueva: antes de facturar se da de alta y se enlaza a su sala. --}}
                            @can('enlazarSala', $pedido)
                                <a href="{{ route('facturacion.pedidos.tienda', $pedido) }}"
                                   class="inline-flex min-h-11 items-center justify-center rounded-md bg-indigo-600 px-4 text-sm font-semibold text-white hover:bg-indigo-700">Dar de alta la tienda</a>
                            @endcan
                        @elseif ($puedeFacturar && ! $distinta)
                            @can('create', App\Models\Dte::class)
                                @include('facturacion.por-facturar._facturar', ['desde' => 'pedido'])
                            @endcan
                        @endif
                        @can('corregirEnOficina', $pedido)
                            @if ($noSeCorrige === null)
                                <a href="{{ route('rutas.pedidos.corregir', $pedido) }}"
                                   class="inline-flex min-h-11 items-center justify-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50">Corregir</a>
                                @if ($noSeCierra === null)
                                    <a href="{{ route('rutas.pedidos.no-mandar', $pedido) }}"
                                       class="inline-flex min-h-11 items-center justify-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50">No mandar lo que falta</a>
                                @endif
                                @if ($noSeAnula === null)
                                    <a href="{{ route('rutas.pedidos.anular', $pedido) }}"
                                       class="inline-flex min-h-11 items-center justify-center rounded-md bg-red-600 px-4 text-sm font-semibold text-white hover:bg-red-700">Anular</a>
                                @endif
                            @endif
                        @endcan
                    </div>
                </div>
                @can('corregirEnOficina', $pedido)
                    @if ($noSeCorrige !== null)
                        {{-- El pedido web (P8) lleva a «Pedidos web», solo para quien la abre (02/12/2026). --}}
                        <p class="mt-3 text-sm text-gray-600">{{ $noSeCorrige }}
                            @if ($pedido->origen === \App\Enums\OrigenPedidoSala::Web)
                                @can('dte.ver')
                                    <a href="{{ route('facturacion.pedidos-web.index') }}" class="text-indigo-600 underline">Ir a Pedidos web</a>
                                @endcan
                            @endif
                        </p>
                    @endif
                @endcan
                @if ($oc !== null)
                    @include('facturacion.por-facturar._orden', ['desde' => 'pedido'])
                @endif
                @if ($llegoDespues)
                    <p class="mt-3 text-sm text-amber-800">{{ \App\Services\Rutas\FacturarPedido::LLEGO_DESPUES_DEL_BORRADOR }}</p>
                @endif
                @if ($volvio)
                    {{-- «Volvió a la fábrica» (27/11/2026): de su auditoría, como «Corrige al envío N.º». --}}
                    <p class="mt-3 text-sm text-gray-700">Volvió a la fábrica el {{ $volvio->created_at->format('d/m/Y') }} · Motivo: {{ $volvio->properties['motivo'] ?? '—' }} · Lo marcó {{ $volvio->causer?->name ?? '—' }}</p>
                @endif
                <dl class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div><dt class="{{ $dt }}">Sala</dt><dd class="{{ $dd }}">{{ $pedido->nombreSala() }}{{ $pedido->sala?->codigo ? ' · '.$pedido->sala->codigo : '' }}</dd></div>
                    <div><dt class="{{ $dt }}">Fecha</dt><dd class="{{ $dd }}">{{ $pedido->fecha->format('d/m/Y') }}</dd></div>
                    <div><dt class="{{ $dt }}">Zona</dt><dd class="{{ $dd }}">{{ $pedido->zonaNombre() }}</dd></div>
                    {{-- El viaje, por su nombre («Lunes · San Miguel»); una salida armada a mano de antes, por su fecha. --}}
                    <div><dt class="{{ $dt }}">{{ $pedido->salida && ! $pedido->salida->esViaje() ? 'Salida' : 'Viaje' }}</dt><dd class="{{ $dd }}">
                        @if ($pedido->salida)
                            <a href="{{ route('rutas.salidas.show', $pedido->salida) }}" class="text-indigo-600 underline">{{ $pedido->salida->esViaje() ? $pedido->salida->nombreViaje() : $pedido->salida->fecha_inicio->format('d/m/Y') }}</a>
                        @else
                            —
                        @endif
                    </dd></div>
                    <div><dt class="{{ $dt }}">Lo sacó</dt><dd class="{{ $dd }}">{{ $pedido->sacadoPor?->nombre ?? '—' }}</dd></div>
                    <div><dt class="{{ $dt }}">Guardado</dt><dd class="{{ $dd }}">{{ $pedido->created_at->format('d/m/Y H:i') }} · {{ $pedido->registradoPor?->name }}</dd></div>
                    @if ($pedido->notas)
                        <div class="sm:col-span-2"><dt class="{{ $dt }}">Notas</dt><dd class="{{ $dd }} whitespace-pre-line">{{ $pedido->notas }}</dd></div>
                    @endif
                </dl>
            </section>

            {{-- La OC: casi nunca se sabe en la sala, llega después por EDI. --}}
            <section class="{{ $caja }}" aria-labelledby="oc-titulo">
                <h2 id="oc-titulo" class="text-base font-semibold text-gray-800">Orden de compra</h2>
                @if ($pedido->numero_orden_compra !== null || ($oc['orden'] ?? null) === null)
                    <p class="mt-1 font-mono text-sm text-gray-800">{{ $pedido->numero_orden_compra ?? 'Todavía sin OC' }}</p>
                @endif
                @foreach ($avisos as $aviso)
                    <p class="mt-1 text-sm text-amber-800">{{ $aviso }}</p>
                @endforeach
                @if (($oc['orden'] ?? null) !== null)
                    {{-- La del correo con que se factura, que no siempre está anotada en el pedido. Igual en
                         cantidades puede traer mal un precio: acá también se puede esperar otra. --}}
                    <p class="mt-1 text-sm text-gray-600">Llegó por correo: <span class="font-mono text-gray-800">{{ $oc['orden']->numero }}</span> @include('facturacion.por-facturar._contra-pedido')</p>
                    @unless ($distinta)
                        <div class="mt-2 flex">@include('facturacion.por-facturar._esperar-orden')</div>
                    @endunless
                @endif
                @can('cambiarOrdenCompra', $pedido)
                    <form method="POST" action="{{ route('rutas.pedidos.orden-compra', $pedido) }}" class="mt-3 flex flex-col gap-3 sm:flex-row sm:items-end">
                        @csrf @method('PATCH')
                        <div class="min-w-0 flex-1">
                            <label for="oc" class="block text-sm font-medium text-gray-700">{{ $pedido->numero_orden_compra ? 'Corregir la OC' : 'Agregar la OC' }}</label>
                            <input id="oc" name="numero_orden_compra" inputmode="numeric" maxlength="30" autocomplete="off"
                                   value="{{ old('numero_orden_compra', $pedido->numero_orden_compra) }}"
                                   class="mt-1 min-h-11 w-full rounded-md border-gray-300 font-mono text-sm">
                            <p class="mt-1 text-xs text-gray-500">De 11 a 15 números, del portal EDI. Si la forma no cuadra, avisa y se guarda igual. Vacía, se quita.</p>
                            <x-input-error :messages="$errors->get('numero_orden_compra')" class="mt-1" />
                        </div>
                        <button class="inline-flex min-h-11 items-center justify-center rounded-md bg-indigo-600 px-4 text-sm font-semibold text-white hover:bg-indigo-700">Guardar OC</button>
                    </form>
                @endcan
            </section>

            <section class="rounded-lg border border-gray-200 bg-white" aria-labelledby="productos-titulo">
                <h2 id="productos-titulo" class="px-4 pt-4 text-base font-semibold text-gray-800 sm:px-5">Productos</h2>
                <div class="overflow-x-auto">
                <table class="mt-2 min-w-full text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-medium uppercase tracking-wide text-gray-500">
                        <tr>
                            <th class="px-4 py-3 sm:px-5">Producto</th>
                            <th class="px-4 py-3 text-right sm:px-5">Pidió</th>
                            <th class="px-4 py-3 text-right sm:px-5">Mandado</th>
                            @if ($regresa !== [])
                                {{-- Llegó − lo que quedó en los CCF (lo que la OC no pidió y se bajó en el editor). --}}
                                <th class="px-4 py-3 text-right sm:px-5">Regresa</th>
                            @endif
                            <th class="px-4 py-3 text-right sm:px-5">Falta</th>
                            <th class="px-4 py-3 sm:px-5">Motivo</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($pedido->lineas as $linea)
                            <tr>
                                <td class="px-4 py-3 sm:px-5">
                                    <span class="block text-gray-800">{{ $linea->producto?->nombre }}</span>
                                    <span class="block text-xs text-gray-500">{{ $linea->producto?->codigo }}</span>
                                </td>
                                <td class="px-4 py-3 text-right tabular-nums sm:px-5">{{ $linea->cantidadLegible() }}</td>
                                <td class="px-4 py-3 text-right tabular-nums sm:px-5">{{ \App\Models\PedidoSalaLinea::legible($linea->mandado()) }}</td>
                                @if ($regresa !== [])
                                    <td class="px-4 py-3 text-right font-semibold tabular-nums sm:px-5">{{ isset($regresa[$linea->producto_id]) ? \App\Models\PedidoSalaLinea::legible($regresa[$linea->producto_id]['regresa']) : '—' }}</td>
                                @endif
                                <td class="px-4 py-3 text-right tabular-nums sm:px-5">{{ \App\Models\PedidoSalaLinea::legible($linea->pendiente()) }}</td>
                                <td class="px-4 py-3 text-gray-600 sm:px-5">{{ $linea->motivo_no_enviado ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                </div>
            </section>

            {{-- Cada envío por separado, para compararlo con el sugerido y la OC. --}}
            <section class="{{ $caja }}" aria-labelledby="envios-titulo">
                <h2 id="envios-titulo" class="text-base font-semibold text-gray-800">Lo que se despachó</h2>
                @if ($pedido->envios->isEmpty())
                    <p class="mt-1 text-sm text-gray-500">Todavía no se despachó nada.</p>
                @else
                    <div class="mt-3">@include('rutas.pedidos._envios', ['envios' => $pedido->envios, 'conFacturacion' => true,
                        'volvieron' => \App\Services\Rutas\PedidosFabrica::enviosQueVolvieron(array_filter([$volvio]))])</div>
                @endif
            </section>
        </div>
    </div>
</x-app-layout>

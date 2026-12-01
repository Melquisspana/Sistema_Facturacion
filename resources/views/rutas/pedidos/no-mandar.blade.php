{{-- La oficina cierra lo que falta de un pedido que salió en parte (Melqui, 30/11/2026, P4):
     lo mismo que «No mandar lo que falta» de la fábrica. El faltante queda a la vista (la F
     en la hoja, «Cerrados con faltantes» y el correo del día) y la fábrica lo puede reabrir
     con «Mandar lo que faltó»: se deshace, así que va sin `confirm()` (docs/GUIA_PANTALLAS.md,
     «Confirmaciones», nivel 1). La regla está en PedidosOficina. Botones con las clases de la
     guía escritas a mano, como el detalle del pedido y «Anular».

     Variables: $pedido (líneas con lo mandado, envíos y sala). --}}
<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-xl font-semibold leading-tight text-gray-800">No mandar lo que falta de {{ $pedido->nombreSala() }}</h1>
            <a href="{{ route('rutas.pedidos.show', $pedido) }}"
               class="inline-flex min-h-11 items-center justify-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50">Volver al pedido</a>
        </div>
    </x-slot>

    @php
        $caja = 'rounded-lg border border-gray-200 bg-white p-4 sm:p-5';
    @endphp

    <div class="py-6 sm:py-8">
        <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
            <x-rutas.avisos />

            <section class="{{ $caja }}" aria-labelledby="falta-titulo">
                <h2 id="falta-titulo" class="text-base font-semibold text-gray-800">Lo que falta</h2>
                <p class="mt-1 text-sm text-gray-700">El pedido queda mandado con lo que falta a la vista: la F en la hoja, «Cerrados con faltantes» y el correo del día. Si después hay, la fábrica lo reabre con «Mandar lo que faltó».</p>
                <ul class="mt-2 divide-y divide-gray-100">
                    @foreach ($pedido->lineas->filter->tienePendiente() as $linea)
                        <li class="py-2 text-sm text-gray-800">
                            <span class="font-medium">{{ $linea->producto?->nombre }}</span>
                            <span class="block text-xs text-gray-500">Pidió {{ $linea->cantidadLegible() }} · llegó {{ \App\Models\PedidoSalaLinea::legible($linea->mandado()) }} · falta {{ \App\Models\PedidoSalaLinea::legible($linea->pendiente()) }}</span>
                        </li>
                    @endforeach
                </ul>
            </section>

            <form method="POST" action="{{ route('rutas.pedidos.no-mandar.guardar', $pedido) }}" class="{{ $caja }}">
                @csrf @method('PATCH')
                <input type="hidden" name="version" value="{{ \App\Services\Rutas\PedidosOficina::version($pedido) }}">
                <label for="motivo" class="block text-sm font-medium text-gray-700">Motivo</label>
                <textarea id="motivo" name="motivo" rows="3" maxlength="200" required aria-describedby="motivo-ayuda"
                          class="mt-1 w-full rounded-md border-gray-300 text-sm">{{ old('motivo') }}</textarea>
                <p id="motivo-ayuda" class="mt-1 text-xs text-gray-500">Sale en «Hechos» de la fábrica y en el correo del día, y la auditoría guarda quién lo cerró.</p>
                <x-input-error :messages="$errors->get('motivo')" class="mt-1" />

                <div class="mt-4 flex flex-col gap-3 border-t border-gray-100 pt-4 sm:flex-row sm:justify-end">
                    <a href="{{ route('rutas.pedidos.show', $pedido) }}" class="inline-flex min-h-11 items-center justify-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50">Cancelar</a>
                    <button class="inline-flex min-h-11 items-center justify-center rounded-md bg-red-600 px-4 text-sm font-semibold text-white hover:bg-red-700">No mandar lo que falta</button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>

{{--
    Una persona en «Adelantos»: lo que debe y, al abrirla, la cuenta de cada adelanto: lo que se le
    entregó, en qué planillas se descontó y lo que queda. Sin consultas: recibe `$persona` de
    App\Services\Planilla\ControlAdelantos, con todo cargado.

    Un descuento en borrador se muestra pero no resta: todavía no baja la deuda. El de una planilla
    anulada tampoco: volvió a quedar pendiente.
--}}
@php
    use App\Services\Gastos\Dinero;

    $empleado = $persona['empleado'];
    $panel = 'adelantos-de-'.$empleado->id;
    $debe = collect($persona['debe'])->map(fn ($centavos, $moneda) => Dinero::conMoneda($centavos, $moneda))->join(', ', ' y ');
    [$porDescontar, $saldados] = $persona['adelantos']->partition(fn ($a) => $a->pendiente() > 0);
@endphp
<li x-data="{ abierto: false }" class="rounded-lg border border-gray-200 bg-white">
    <h3>
        <button type="button" class="block w-full p-4 text-left" @click="abierto = ! abierto"
                :aria-expanded="abierto ? 'true' : 'false'" aria-expanded="false" aria-controls="{{ $panel }}">
            <span class="flex items-start justify-between gap-3">
                <span class="min-w-0">
                    <span class="block text-base font-semibold text-gray-900">{{ $empleado->nombre }}</span>
                    @unless ($empleado->activo)
                        <x-planta.badge color="amber" class="mt-1">Ya no trabaja{{ $empleado->baja_el ? ' desde el '.\Illuminate\Support\Carbon::parse($empleado->baja_el)->format('d/m/Y') : '' }}</x-planta.badge>
                    @endunless
                </span>
                <span class="whitespace-nowrap text-right text-base font-semibold tabular-nums {{ $debe === '' ? 'text-gray-500' : 'text-amber-800' }}">{{ $debe === '' ? 'No debe' : 'Debe '.$debe }}</span>
            </span>
            <span class="mt-1 block text-sm text-indigo-600 underline" x-text="abierto ? 'Ocultar adelantos' : 'Ver adelantos'">Ver adelantos</span>
        </button>
    </h3>

    <div id="{{ $panel }}" x-show="abierto" x-cloak class="border-t border-gray-100">
        @if ($porDescontar->isNotEmpty())
            <ul class="divide-y divide-gray-100">
                @foreach ($porDescontar as $a)
                    @include('planilla.partials.adelanto-cuenta')
                @endforeach
            </ul>
        @endif
        @if ($porDescontar->isNotEmpty() && $saldados->isNotEmpty())
            <details class="border-t border-gray-100" x-data="{ abierto: false }" @toggle="abierto = $el.open">
                <summary class="flex min-h-11 cursor-pointer items-center gap-2 px-4 text-sm text-gray-600">
                    Los que ya no debe ({{ $saldados->count() }})
                    <span class="text-sm text-indigo-600 underline" x-text="abierto ? 'Ocultar' : 'Ver'">Ver</span>
                </summary>
        @endif
        @if ($saldados->isNotEmpty())
            <ul class="divide-y divide-gray-100">
                @foreach ($saldados as $a)
                    @include('planilla.partials.adelanto-cuenta')
                @endforeach
            </ul>
        @endif
        @if ($porDescontar->isNotEmpty() && $saldados->isNotEmpty())
            </details>
        @endif
    </div>
</li>

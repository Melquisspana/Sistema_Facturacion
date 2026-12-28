@php
    use App\Models\Planilla\Planilla;
    use App\Services\Gastos\Dinero;

    $d = $totales->enDecimal($resumen);
    $secundario = 'inline-flex min-h-11 items-center justify-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50';
    // El aguinaldo y la Quincena 25 son distintos: «Generar» no los genera, los arma en
    // borrador para imprimirlos y cambiarle el monto a quien la empresa le da más que lo de
    // ley (Melqui, 11/12 y 14/12/2026). Los genera recién la confirmación final, la que viene
    // de «Preparar» (con `accion`).
    $aguinaldo = $planilla->esAguinaldoOQuincena25();
    $armaAguinaldo = $aguinaldo && ! isset($accion);
    $q25 = $planilla->clase === 'quincena25';
    $hoy = \App\Support\HoraNegocio::hoy();
@endphp

<x-app-layout>
    <x-slot name="header">
        @if ($planilla->esIndividual())
            {{-- De una persona: el año o el tiempo de servicio, sin mes ni tipo de período. --}}
            <h1 class="text-xl font-semibold leading-tight text-gray-800">{{ $planilla->nombreDelPago() }}</h1>
            <p class="text-sm text-gray-500">{{ $planilla->periodoEnPalabras() }}</p>
        @else
            <h1 class="text-xl font-semibold leading-tight text-gray-800">Generar · {{ $planilla->nombreEnPalabras() }}</h1>
        @endif
    </x-slot>

    <div class="px-4 py-5 sm:px-6">
        <div class="mx-auto max-w-3xl space-y-3">
            {{-- Solo el de «Poner la de hoy», que vuelve a la confirmación de un borrador. --}}
            @if (isset($accion) && session('planilla.aviso'))
                <div class="rounded-md border border-emerald-300 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800" role="status">{{ session('planilla.aviso') }}</div>
            @endif
            @if ($errors->any())
                <div class="rounded-md border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-700" role="alert">
                    <p class="font-medium">No se generó nada.</p>
                    <ul class="list-inside list-disc">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
                </div>
            @endif

            @if ($planilla->esIndividual())
                {{-- Vacaciones o indemnización: de una persona. Sin tipo de período ni mes: la
                     fecha de pago y el monto con sus descuentos. --}}
                @php($detalle = $planilla->detalles->first())
                <section class="rounded-lg border border-indigo-200 bg-indigo-50 p-4" aria-labelledby="que-se-crea">
                    <h2 id="que-se-crea" class="text-sm font-semibold text-indigo-900">Se va a generar</h2>
                    <p class="mt-1 text-sm text-indigo-900">
                        @if ($detalle?->cargo_snapshot) Puesto: {{ $detalle->cargo_snapshot }} · @endif
                        Pago el {{ $planilla->fecha_pago?->format('d/m/Y') }}
                    </p>

                    @if ($detalle)
                        <dl class="mt-3 space-y-1 rounded-md border border-indigo-200 bg-white px-3 py-2 text-sm">
                            @foreach ($detalle->conceptos->where('tipo', 'ingreso') as $ingreso)
                                <div class="flex justify-between gap-4"><dt class="text-gray-700">{{ $ingreso->concepto }}</dt><dd class="whitespace-nowrap tabular-nums">{{ $planilla->moneda }} {{ Dinero::mostrar(Dinero::centavos((string) $ingreso->importe)) }}</dd></div>
                            @endforeach
                            {{-- Una renta en cero no dice nada: como en el recibo, no se muestra. --}}
                            @foreach ($detalle->conceptos->where('tipo', 'descuento')->reject(fn ($c) => $c->ley !== null && Dinero::centavos((string) $c->importe) === 0) as $descuento)
                                <div class="flex justify-between gap-4 pl-4 text-gray-600"><dt>− {{ $descuento->concepto }}</dt><dd class="whitespace-nowrap tabular-nums">{{ Dinero::mostrar(Dinero::centavos((string) $descuento->importe)) }}</dd></div>
                            @endforeach
                            <div class="flex justify-between gap-4 border-t border-gray-200 pt-1 font-semibold"><dt>A pagar</dt><dd class="whitespace-nowrap tabular-nums text-indigo-900">{{ $planilla->moneda }} {{ $d['a_pagar'] }}</dd></div>
                        </dl>
                        @if ($planilla->esIndemnizacion() && filled($detalle->observaciones))
                            <p class="mt-2 text-xs text-gray-600">{{ $detalle->observaciones }}</p>
                        @endif
                    @endif

                    <p class="mt-3 text-sm text-indigo-900">
                        Queda lo que se le debe a la persona y a los terceros, y sale el recibo para imprimir y firmar.
                    </p>
                </section>
            @else
            {{-- Toca dinero: la confirmación va en la pantalla y dice qué queda, con los datos del caso. --}}
            <section class="rounded-lg border border-indigo-200 bg-indigo-50 p-4" aria-labelledby="que-se-crea">
                <h2 id="que-se-crea" class="text-sm font-semibold text-indigo-900">{{ $armaAguinaldo ? 'Se va a armar en borrador' : 'Se va a generar' }}</h2>
                <p class="mt-1 text-sm text-indigo-900">
                    {{ Planilla::TIPOS_PERIODO[$planilla->tipo_periodo] }}
                    @if ($planilla->clase !== 'regular') · {{ Planilla::CLASES[$planilla->clase] }} @endif
                    · {{ $planilla->periodoEnPalabras() }}
                    @if ($planilla->fecha_pago) · pago el {{ $planilla->fecha_pago->format('d/m/Y') }} @endif
                </p>

                <dl class="mt-3 grid gap-3 sm:grid-cols-2">
                    <div class="rounded-md border border-indigo-200 bg-white px-3 py-2">
                        <dt class="text-xs uppercase tracking-wide text-gray-500">Personas</dt>
                        <dd class="text-2xl font-bold tabular-nums text-gray-900">{{ count($personas) }}</dd>
                    </div>
                    <div class="rounded-md border border-indigo-200 bg-white px-3 py-2">
                        <dt class="text-xs uppercase tracking-wide text-gray-500">Total a pagar · {{ $planilla->moneda }}</dt>
                        <dd class="text-2xl font-bold tabular-nums text-indigo-900">{{ $d['a_pagar'] }}</dd>
                    </div>
                </dl>

                {{-- Si queda en borrador no se debe nada: lo dice el aviso de abajo. --}}
                @unless ($por_preparar || $armaAguinaldo)
                    <p class="mt-3 text-sm text-indigo-900">
                        {{-- La Quincena 25 no lleva descuentos: no le debe nada a terceros. --}}
                        Queda lo que se le debe a cada persona{{ $q25 ? '' : ' y a los terceros' }}, y sale la hoja para imprimir y firmar.
                        Si hay que corregirla, se puede borrar mientras sea la última.
                        @if ($aguinaldo)
                            Al generar, los importes ya no se cambian.
                        @endif
                    </p>
                @endunless
            </section>
            @endif

            {{-- La que se abrió a tiempo y se termina tarde conserva la fecha vieja, y así sale en el
                 papel. Solo avisa: puede ser que de verdad se haya pagado ese día. --}}
            @if ($planilla->fecha_pago !== null && $planilla->fecha_pago->toDateString() < $hoy->toDateString())
                <div class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-800" role="status">
                    <p class="font-medium">La fecha de pago es el {{ $planilla->fecha_pago->format('d/m/Y') }}, que ya pasó.</p>
                    <p>Es la que sale en el papel que se firma. Si se pagó ese día, dejala así.</p>
                    @if ($contraPagarHoy !== null)
                        <p>{{ $contraPagarHoy }}</p>
                    @elseif (! isset($accion))
                        {{-- Todavía no se guardó nada: la misma revisión, con la fecha de hoy. --}}
                        <a href="{{ route('planilla.revisar', ['fecha_pago' => $hoy->toDateString()] + $datos) }}" class="{{ $secundario }} mt-2">Poner la de hoy ({{ $hoy->format('d/m/Y') }})</a>
                    @else
                        <form method="POST" action="{{ route('planilla.fecha-pago', $planilla) }}" class="mt-2">
                            @csrf
                            @method('PUT')
                            <button type="submit" class="{{ $secundario }}">Poner la de hoy ({{ $hoy->format('d/m/Y') }})</button>
                        </form>
                    @endif
                </div>
            @endif

            @if ($avisos !== [])
                <div class="rounded-md border border-sky-200 bg-sky-50 px-3 py-2 text-sm text-sky-900" role="status">
                    <p class="font-medium">Para revisar antes de generar:</p>
                    @include('planilla.partials.avisos-por-persona', ['lista' => $avisos])
                </div>
            @endif

            @if ($reparos !== [])
                <div class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-800" role="alert">
                    <p class="font-medium">Antes de generar hay que resolver:</p>
                    @include('planilla.partials.avisos-por-persona', ['lista' => $reparos])
                </div>
            @endif

            {{-- Con un anticipo por descontar o un importe por revisar no se genera en un
                 paso: eso se elige en «Preparar». Los motivos van arriba, en los avisos.
                 El aguinaldo y la Quincena 25 tampoco: se arman en borrador para imprimirlos y cambiar montos. --}}
            @if ($por_preparar)
                <div class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-800" role="status">
                    @if ($armaAguinaldo && $q25)
                        <p class="font-medium">La Quincena 25 queda en borrador.</p>
                        <p>La imprimís para revisarla, cambiás los montos que haga falta y recién ahí la generás. Mientras tanto no se debe nada.</p>
                    @elseif ($armaAguinaldo)
                        <p class="font-medium">El aguinaldo queda en borrador.</p>
                        <p>Lo imprimís para revisarlo, cambiás los montos que haga falta y recién ahí lo generás. Mientras tanto no se debe nada.</p>
                    @else
                        <p class="font-medium">Queda en borrador para que la revises.</p>
                        <p>En el paso que sigue ponés los descuentos o corregís los importes de los avisos de arriba, y recién ahí se genera. Mientras tanto no se debe nada.</p>
                    @endif
                </div>
            @endif

            @unless ($planilla->esIndividual())
            <section class="overflow-hidden rounded-lg border border-gray-200 bg-white" aria-labelledby="personas-a-generar">
                <h2 id="personas-a-generar" class="border-b border-gray-200 bg-gray-50 px-4 py-2 text-sm font-semibold uppercase tracking-wide text-gray-500">Quién entra</h2>
                <ul class="divide-y divide-gray-100">
                    @forelse ($personas as $persona)
                        <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-2.5 text-sm">
                            <span class="min-w-0">
                                <span class="block font-medium text-gray-900">{{ $persona['nombre'] }}</span>
                                @if ($persona['nota'] ?? null)
                                    <span class="block text-xs text-amber-700">{{ $persona['nota'] }}</span>
                                @endif
                            </span>
                            <span class="whitespace-nowrap tabular-nums text-gray-900">{{ $planilla->moneda }} {{ Dinero::mostrar($persona['a_pagar']) }}</span>
                        </li>
                    @empty
                        <li class="px-4 py-6 text-center text-sm text-gray-600">No hay personas activas para este período.</li>
                    @endforelse
                </ul>
            </section>
            @endunless

            {{-- La misma pantalla confirma un período nuevo (`planilla.store`, con los datos del
                 período) y un borrador que viene de «Preparar» (`accion`, con la huella de lo
                 que se ve acá: si cambió al confirmar, no se genera).

                 Al tocar uno se apagan los dos: con doble toque, el segundo caía en «ya existe» en
                 vez de en la hoja. Al volver con «atrás» se prenden de nuevo. --}}
            <div x-data="{ enviando: false }" @submit="enviando ? $event.preventDefault() : enviando = true" @pageshow.window="enviando = false"
                 class="flex flex-col gap-3 border-t border-gray-100 pt-4 sm:flex-row sm:justify-end">
                <a href="{{ $volver ?? ($planilla->esVacaciones() ? route('planilla.vacaciones')
                    : ($planilla->esIndemnizacion() ? route('planilla.empleados.indemnizacion', $planilla->individual_de)
                    : route('planilla.index'))) }}" class="{{ $secundario }}">Cancelar</a>
                {{-- Para un extra o un ajuste sin que haya nada que lo pida: la misma, en borrador.
                     Va en su propio formulario: apagado, un botón no manda su `name`. --}}
                @if (! isset($accion) && ! $por_preparar && $reparos === [] && ! $planilla->esIndividual())
                    <form method="POST" action="{{ route('planilla.store') }}">
                        @csrf
                        @foreach ($datos as $campo => $valor)
                            <input type="hidden" name="{{ $campo }}" value="{{ $valor }}">
                        @endforeach
                        <input type="hidden" name="accion" value="preparar">
                        <button type="submit" :disabled="enviando" class="{{ $secundario }} w-full disabled:opacity-50">Cambiar algo antes</button>
                    </form>
                @endif
                @if ($por_preparar || $reparos === [])
                    <form method="POST" action="{{ $accion ?? route('planilla.store') }}">
                        @csrf
                        @foreach ($ocultos ?? $datos as $campo => $valor)
                            <input type="hidden" name="{{ $campo }}" value="{{ $valor }}">
                        @endforeach
                        <button type="submit" :disabled="enviando" class="inline-flex min-h-11 w-full items-center justify-center rounded-md bg-indigo-600 px-5 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50">
                            @if ($por_preparar)
                                {{ $armaAguinaldo ? ($q25 ? 'Armar la Quincena 25 en borrador' : 'Armar el aguinaldo en borrador')
                                    : ($planilla->esIndividual() ? 'Seguir a revisar el pago' : 'Seguir a revisar la planilla') }}
                            @else
                                {{ $planilla->esIndividual() ? 'Sí, generar el pago' : 'Sí, generar la planilla' }}
                            @endif
                        </button>
                    </form>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>

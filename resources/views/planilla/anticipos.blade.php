{{--
    Adelantos (26/12/2026): cuánto deben, quién y en qué planilla se descontó cada uno, y «Dar un
    adelanto». Quien solo puede mirar importes no recibe el formulario ni sus datos.

    Los botones llevan las clases de docs/GUIA_PANTALLAS.md escritas acá: x-primary-button y
    x-secondary-button todavía tienen el aspecto viejo.
--}}
@php
    use App\Services\Gastos\Dinero;

    $campo = 'mt-1 block min-h-11 w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500';
    $etiqueta = 'block text-sm font-medium text-gray-700';
    $principal = 'inline-flex min-h-11 items-center justify-center rounded-md bg-indigo-600 px-4 text-sm font-semibold text-white hover:bg-indigo-700';
    $secundario = 'inline-flex min-h-11 items-center justify-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50';

    $puedeDar = auth()->user()->can('planilla.gestionar');
    // Si el servidor rechazó el formulario, vuelve abierto y con lo escrito. La clave solo la manda él.
    $volvio = $puedeDar && $errors->any() && old('clave') !== null;
    $escrito = fn (string $nombre, string $si_no = '') => is_scalar(old($nombre)) ? (string) old($nombre) : $si_no;
@endphp

<x-app-layout>
    <x-slot name="header">
        <h1 class="text-xl font-semibold leading-tight text-gray-800">Adelantos</h1>
    </x-slot>

    <div class="px-4 py-5 sm:px-6">
        <div class="mx-auto max-w-3xl space-y-3" x-data="{ dando: @js($volvio) }">

            @if (session('planilla.aviso'))
                <div class="rounded-md border border-emerald-300 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800" role="status">
                    {{ session('planilla.aviso') }}
                    @if (is_array(session('planilla.aviso_enlace')))
                        <a href="{{ session('planilla.aviso_enlace')['url'] }}" class="inline-flex min-h-11 items-center font-medium underline underline-offset-2 sm:min-h-0">{{ session('planilla.aviso_enlace')['texto'] }}</a>
                    @endif
                </div>
            @endif
            @if ($errors->any())
                <div class="rounded-md border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-700" role="alert">
                    <p class="font-medium">{{ $volvio ? 'Revisá estos datos. No se guardó nada.' : 'No se borró nada.' }}</p>
                    <ul class="list-inside list-disc">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
                </div>
            @endif

            {{-- Cuánto le deben, de un vistazo. Suma los saldos que usa la planilla al descontar. --}}
            <section aria-labelledby="te-deben" class="flex flex-col gap-3 rounded-lg border border-gray-200 bg-white p-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    @if ($deben->isEmpty())
                        <h2 id="te-deben" class="text-base font-semibold text-gray-900">Nadie te debe adelantos</h2>
                    @else
                        <h2 id="te-deben" class="text-sm font-medium text-gray-600">Te deben</h2>
                        @foreach ($total as $suMoneda => $centavos)
                            <p class="text-2xl font-semibold tabular-nums text-gray-900">{{ Dinero::conMoneda($centavos, $suMoneda) }}</p>
                        @endforeach
                        <p class="text-sm text-gray-600">{{ $deben->count() === 1 ? '1 persona' : $deben->count().' personas' }}</p>
                    @endif
                </div>
                @if ($puedeDar)
                    <button type="button" x-show="! dando" @click="dando = true; $nextTick(() => document.getElementById('empleado')?.focus())"
                            :aria-expanded="dando ? 'true' : 'false'" aria-controls="dar-un-adelanto" class="{{ $principal }}">Dar un adelanto</button>
                @endif
            </section>

            @if ($puedeDar)
                <section id="dar-un-adelanto" aria-labelledby="dar-titulo" x-show="dando" x-cloak class="rounded-lg border border-gray-200 bg-white p-4">
                    <h2 id="dar-titulo" class="text-base font-semibold text-gray-900">Dar un adelanto</h2>
                    @if ($empleados->isEmpty())
                        <p class="mt-2 text-sm text-gray-600">
                            Primero hay que tener personas en planilla.
                            <a href="{{ route('personal.empleados') }}" class="underline">Registrar o vincular una persona</a>.
                        </p>
                    @else
                        <p class="mt-1 text-sm text-gray-600">Anotalo cuando lo entregás. Se descuenta después, al hacer la planilla.</p>
                        @include('planilla.partials.dar-adelanto')
                    @endif
                </section>
            @endif

            @if ($deben->isNotEmpty())
                <h2 class="sr-only">Quién debe</h2>
                <ul class="space-y-2">
                    @foreach ($deben as $persona)
                        @include('planilla.partials.adelantos-de-persona')
                    @endforeach
                </ul>
            @endif

            @if ($noDeben->isNotEmpty())
                {{-- En flex el navegador no dibuja el triangulito: «Ver» / «Ocultar» dice que se abre. --}}
                <details class="space-y-2" x-data="{ abierto: false }" @toggle="abierto = $el.open">
                    <summary class="flex min-h-11 cursor-pointer items-center gap-2 text-sm font-medium text-gray-600">
                        Quienes ya no deben ({{ $noDeben->count() }})
                        <span class="text-sm text-indigo-600 underline" x-text="abierto ? 'Ocultar' : 'Ver'">Ver</span>
                    </summary>
                    <ul class="space-y-2">
                        @foreach ($noDeben as $persona)
                            @include('planilla.partials.adelantos-de-persona')
                        @endforeach
                    </ul>
                </details>
            @endif
        </div>
    </div>

    @if ($puedeDar)
        @foreach ($deben->concat($noDeben) as $persona)
            @foreach ($persona['adelantos']->filter(fn ($a) => $impedimentos[$a->id] === null) as $a)
                @include('planilla.partials.borrar-adelanto', ['empleado' => $persona['empleado']])
            @endforeach
        @endforeach
    @endif
</x-app-layout>

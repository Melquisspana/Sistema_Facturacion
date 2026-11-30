{{-- «Pedidos y entregas» (Melqui, 26/11/2026): la pantalla de la dueña, primero para el celular.
     Concisa (pedido de Melqui sobre las capturas: «más concisa, cuál pedido es»): el total chico
     en el título de cada bloque y la lista a la vista, una línea corta por pedido o entrega
     (rutas/_pye-lista), sin tocar nada para verla. Los bloques van en el orden en que pasa el día
     (30/11/2026): lo que sacaron los vendedores, lo que salió de la fábrica, lo que sigue en ella,
     lo entregado y lo vendido; sin N.º de pedido. Solo mira: el único botón lleva a «Sacar
     pedido», que ya existe. Arriba el período en pastillas que son enlaces (?periodo=, «atrás»
     funciona) y, debajo, el día en grande con dos flechas que son enlaces (?dia=), de a un día de
     trabajo (30/11/2026: el domingo no se trabaja). Una columna en el celular; desde md, dos. Un
     bloque sin nada lo dice en una línea.
     Los datos vienen armados de App\Services\Rutas\PedidosYEntregas: acá no hay consultas. --}}
<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-xl font-semibold leading-tight text-gray-800">Pedidos y entregas</h1>
            @can('rutas.pedidos.registrar')
                <a href="{{ route('rutas.sacar-pedido.index') }}" class="inline-flex min-h-11 items-center justify-center rounded-md bg-indigo-600 px-4 text-sm font-semibold text-white hover:bg-indigo-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600">Sacar un pedido</a>
            @endcan
        </div>
    </x-slot>

    @php
        $caja = 'min-w-0 rounded-lg border border-gray-200 bg-white p-4 sm:p-5';
        $titulo = 'text-base font-semibold text-gray-900';
        $total = 'font-normal text-gray-500';
        $grupo = 'mt-3 text-xs font-semibold uppercase tracking-wide text-gray-500';
        $vacio = 'mt-1 text-sm text-gray-500';
        $pastilla = 'inline-flex min-h-11 items-center justify-center whitespace-nowrap rounded-full px-4 text-sm font-medium focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600';
        // Las flechas: el secundario de la guía, como enlace.
        $flecha = 'inline-flex min-h-11 items-center justify-center gap-1 rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600';
        $plural = fn (int $n, string $uno, string $varios) => $n === 1 ? $uno : $varios;
        $unDia = $desde->isSameDay($hasta);
        $diaDicho = fn ($dia) => ucfirst($dia->copy()->locale('es')->dayName).' '.$dia->format('d/m/Y');
        // «Nada hoy.», «Nada ayer.», «Nada el sábado.» o «Nada en los últimos 7 días.»
        $cuando = match (true) {
            ! $unDia => 'en los últimos 7 días',
            $desde->isSameDay($actualizado) => 'hoy',
            $desde->isSameDay($actualizado->copy()->subDay()) => 'ayer',
            default => 'el '.$desde->copy()->locale('es')->dayName,
        };
        $dinero = fn (float $monto) => ($monto < 0 ? '−' : '').'$'.number_format(abs($monto), 2);

        $grupos = array_filter(['Terminados, esperan que los traigan' => $fabrica['listos'], 'Armando' => $fabrica['armando'], 'Sin empezar' => $fabrica['sin_empezar']]);
        $enFabrica = array_sum(array_map('count', $grupos));
        $intentos = $entregas['entregadas'] + $entregas['no_se_pudo'];
    @endphp

    <div class="py-6 sm:py-8">
        <div class="mx-auto max-w-5xl space-y-4 px-4 sm:px-6 lg:px-8">

            {{-- El período: tres pastillas que son enlaces, del ancho de su texto para que entren
                 en una fila a 375 px; la elegida en índigo (ninguna, si es otro día). Debajo, el día
                 en grande y las flechas: «‹ Día anterior» y «Día siguiente ›», que no pasa de hoy. --}}
            <div class="space-y-3">
                <nav aria-label="Período" class="flex flex-wrap gap-2">
                    @foreach (['hoy' => 'Hoy', 'anterior' => 'Día anterior', '7dias' => 'Últimos 7 días'] as $clave => $texto)
                        <a href="{{ route('rutas.pedidos-entregas', ['periodo' => $clave]) }}" @if ($periodo === $clave) aria-current="page" @endif
                           class="{{ $pastilla }} {{ $periodo === $clave ? 'bg-indigo-600 text-white' : 'bg-white text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50' }}">{{ $texto }}</a>
                    @endforeach
                </nav>
                <p class="text-2xl font-semibold text-gray-900">{{ $unDia ? $diaDicho($desde) : $desde->format('d/m/Y').' al '.$hasta->format('d/m/Y') }}</p>
                @if ($dia_anterior !== null || $dia_siguiente !== null)
                    <nav aria-label="Cambiar de día" class="grid max-w-md grid-cols-2 gap-2">
                        @if ($dia_anterior !== null)
                            <a href="{{ route('rutas.pedidos-entregas', ['dia' => $dia_anterior->toDateString()]) }}" class="{{ $flecha }}"><span aria-hidden="true">‹</span> Día anterior</a>
                        @endif
                        @if ($dia_siguiente !== null)
                            <a href="{{ route('rutas.pedidos-entregas', ['dia' => $dia_siguiente->toDateString()]) }}" class="{{ $flecha }} col-start-2">Día siguiente <span aria-hidden="true">›</span></a>
                        @endif
                    </nav>
                @endif
                <p class="text-sm text-gray-600">Actualizado a las {{ $actualizado->format('H:i') }}</p>
            </div>

            <div class="grid items-start gap-4 md:grid-cols-2">

                {{-- 1. Los pedidos que sacaron los vendedores en el período: la sala y quién. --}}
                <section aria-labelledby="pye-pedidos" class="{{ $caja }}">
                    <h2 id="pye-pedidos" class="{{ $titulo }}">
                        Sacaron los vendedores
                        @if ($pedidos['total'] > 0)
                            <span class="{{ $total }}">· {{ $pedidos['total'] }}</span>
                        @endif
                    </h2>
                    @if ($pedidos['total'] === 0)
                        <p class="{{ $vacio }}">Nada {{ $cuando }}.</p>
                    @else
                        <div class="mt-1">@include('rutas._pye-lista', ['filas' => $pedidos['lista'], 'tipo' => 'pedido'])</div>
                    @endif
                </section>

                {{-- 2. Lo que salió de la fábrica en el período, aunque se haya sacado otro día. --}}
                <section aria-labelledby="pye-salio" class="{{ $caja }}">
                    <h2 id="pye-salio" class="{{ $titulo }}">
                        Salió de la fábrica
                        @if ($salio !== [])
                            <span class="{{ $total }}">· {{ count($salio) }}</span>
                        @endif
                    </h2>
                    @if ($salio === [])
                        <p class="{{ $vacio }}">Nada {{ $cuando }}.</p>
                    @else
                        <div class="mt-1">@include('rutas._pye-lista', ['filas' => $salio, 'tipo' => 'salio'])</div>
                    @endif
                </section>

                {{-- 3. Lo que está ahora en la fábrica, de cualquier día. --}}
                <section aria-labelledby="pye-fabrica" class="{{ $caja }}">
                    <h2 id="pye-fabrica" class="{{ $titulo }}">
                        Sigue en la fábrica
                        @if ($enFabrica > 0)
                            <span class="{{ $total }}">· {{ $enFabrica }}</span>
                        @endif
                    </h2>
                    @if ($enFabrica === 0)
                        <p class="{{ $vacio }}">Nada en la fábrica.</p>
                    @endif
                    @foreach ($grupos as $nombre => $lista)
                        <h3 class="{{ $grupo }}">{{ $nombre }} · {{ count($lista) }}</h3>
                        @include('rutas._pye-lista', ['filas' => $lista, 'tipo' => 'fabrica'])
                    @endforeach
                </section>

                {{-- 4. Las entregas del período, por zona, con su CCF: sirve para cobrar. --}}
                <section aria-labelledby="pye-entregado" class="{{ $caja }}">
                    <h2 id="pye-entregado" class="{{ $titulo }}">
                        Entregado
                        @if ($intentos > 0)
                            <span class="{{ $total }}">· {{ $entregas['entregadas'] }}</span>
                            @if ($entregas['no_se_pudo'] > 0)
                                <span class="font-normal text-red-700">({{ $entregas['no_se_pudo'] }} no se pudo)</span>
                            @endif
                        @endif
                    </h2>
                    @if ($intentos === 0)
                        <p class="{{ $vacio }}">Nada {{ $cuando }}.</p>
                    @else
                        @foreach ($entregas['zonas'] as $zona)
                            <h3 class="{{ $grupo }}">{{ $zona['nombre'] }}</h3>
                            @include('rutas._pye-lista', ['filas' => $zona['lista'], 'tipo' => 'entrega'])
                        @endforeach
                    @endif
                </section>

                {{-- 5. Lo vendido, en una línea, como «Ventas del día» del correo. --}}
                <section aria-labelledby="pye-vendido" class="{{ $caja }}">
                    <h2 id="pye-vendido" class="{{ $titulo }}">Vendido</h2>
                    @if ($vendido === null)
                        <p class="{{ $vacio }}">No se pudo calcular lo vendido.</p>
                    @elseif ($vendido['nacional']['facturas'] === 0 && $vendido['nacional']['monto'] == 0)
                        <p class="{{ $vacio }}">Nada {{ $cuando }}.</p>
                    @else
                        <p class="mt-1 text-gray-700">
                            <span class="text-lg font-semibold tabular-nums text-gray-900">{{ $dinero($vendido['nacional']['monto']) }}</span>
                            sin IVA · {{ $vendido['nacional']['facturas'] }} {{ $plural($vendido['nacional']['facturas'], 'factura', 'facturas') }}
                        </p>
                    @endif
                    @if ($vendido !== null && ($vendido['exportacion']['facturas'] > 0 || $vendido['exportacion']['monto'] != 0))
                        <p class="mt-1 text-sm text-gray-600">Exportación: {{ $dinero($vendido['exportacion']['monto']) }} · {{ $vendido['exportacion']['facturas'] }} {{ $plural($vendido['exportacion']['facturas'], 'factura', 'facturas') }}</p>
                    @endif
                </section>

            </div>
        </div>
    </div>
</x-app-layout>

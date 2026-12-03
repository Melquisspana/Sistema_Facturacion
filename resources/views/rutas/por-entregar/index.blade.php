{{-- «Por entregar» (06/11/2026): todos los CCF que faltan entregar, por la zona de su sala,
     para el celular del vendedor. Desde el 10/11/2026, con su viaje en curso, arriba elige
     «Este viaje», «Toda la zona» o «Todas»; al entregar dice cómo le pagaron. Arriba,
     pastillas para mirar una zona (?ruta=, no guarda nada). Cada tarjeta lleva la sala de
     título, la hoja para firmar (si salió de un pedido) y el PDF del CCF («Ver PDF» y
     «Compartir» desde el 03/12/2026), y
     marca «Entregado» o «No se pudo entregar»: el sistema elige el viaje o arma la salida
     (App\Services\Rutas\PorEntregar). Una sala sin zona se entrega igual. Lo marcado hoy
     queda abajo, con «Deshacer». Desde el 12/11/2026 toda tarjeta pregunta «¿Quién lo
     entregó?» (viene el que tiene el celular); la sala con albarán solo anota quién y espera
     el albarán, y la que ya tiene albarán sin quién se anota abajo. Desde el 16/11/2026 van
     también los pedidos web con ruta, con su tarjeta (rutas.por-entregar._web): ya están
     pagados, así que solo «¿Quién lo entregó?» y «Entregado». --}}
@extends('layouts.vendedor')

@section('titulo', 'Por entregar')

@section('content')
    @php
        $caja = 'rounded-2xl bg-white shadow-sm ring-1 ring-gray-200 dark:bg-ink-800 dark:ring-ink-600 dark:shadow-none';
        $pastilla = 'inline-flex min-h-11 shrink-0 items-center rounded-full px-4 text-sm font-medium focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600';
        $corto = fn ($dte) => $dte?->numero_control ? '…'.\App\Support\OrdenCompra::ultimosDigitos($dte->numero_control) : '—';
    @endphp

    <h1 class="text-3xl font-bold">Por entregar</h1>
    <p class="mt-1 text-sm text-gray-600 dark:text-paper-300">{{ $total - $cuantosWeb }} CCF de los últimos {{ \App\Services\Rutas\EntregasCcf::DIAS_POR_ENTREGAR }} días{{ $cuantosWeb > 0 ? ' y '.$cuantosWeb.($cuantosWeb === 1 ? ' pedido web' : ' pedidos web') : '' }}. Los más viejos van primero.</p>
    @if ($cobroHoy)
        <p class="mt-1 text-xs text-gray-500 dark:text-paper-300">El efectivo de hoy se entrega a la oficina con el PDF del día («Terminar el día»).</p>
    @endif

    {{-- Quien no marca entregas (la oficina; Jefatura, aunque tenga ficha para sacar pedidos)
         mira la lista. --}}
    @if (! $puedeMarcar)
        <p class="mt-4 rounded-2xl bg-white p-5 dark:bg-ink-800">Tu usuario no es vendedor: podés mirar la lista, pero no marcar entregas.</p>
    @endif

    {{-- «¿Quién lo entregó?», una vez para toda la página: cada tarjeta la copia (_quien). --}}
    @if ($puedeMarcar)
        @include('rutas.por-entregar._quienes')
    @endif

    {{-- Con su viaje en curso: «Este viaje», «Toda la zona» y «Todas» (?ver=, no guarda nada). --}}
    @if ($vistas !== [])
        @php
            $nombres = ['viaje' => 'Este viaje', 'zona' => 'Toda la zona', 'todas' => 'Todas'];
        @endphp
        <nav aria-label="Qué mostrar" class="mt-4 flex flex-wrap gap-2">
            @foreach ($vistas as $clave => $cuantos)
                <a href="{{ route('rutas.por-entregar.index', ['ver' => $clave]) }}" @if ($ver === $clave) aria-current="page" @endif
                   class="{{ $pastilla }} {{ $ver === $clave ? 'bg-indigo-600 text-white' : 'bg-white text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 dark:bg-ink-800 dark:text-paper-100 dark:ring-ink-500' }}">{{ $nombres[$clave] }} {{ $cuantos }}</a>
            @endforeach
        </nav>
    @endif

    @if ($grupos->isNotEmpty() && $ver === 'todas')
        <nav aria-label="Qué zona mostrar" class="mt-4 flex flex-wrap gap-2">
            <a href="{{ request()->fullUrlWithQuery(['ruta' => null]) }}" @if ($ruta === null) aria-current="page" @endif
               class="{{ $pastilla }} {{ $ruta === null ? 'bg-indigo-600 text-white' : 'bg-white text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 dark:bg-ink-800 dark:text-paper-100 dark:ring-ink-500' }}">Todas {{ $total }}</a>
            @foreach ($grupos as $grupo)
                <a href="{{ request()->fullUrlWithQuery(['ruta' => $grupo['clave']]) }}" @if ($ruta === $grupo['clave']) aria-current="page" @endif
                   class="{{ $pastilla }} {{ $ruta === $grupo['clave'] ? 'bg-indigo-600 text-white' : 'bg-white text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 dark:bg-ink-800 dark:text-paper-100 dark:ring-ink-500' }}">{{ $grupo['nombre'] }} {{ $grupo['dtes']->count() }}</a>
            @endforeach
        </nav>
    @endif

    @if ($filtroInvalido)
        <div class="{{ $caja }} mt-4 px-5 py-8 text-center">
            <p class="text-base font-medium text-gray-800 dark:text-paper-100">Esa zona no tiene CCF por entregar.</p>
            <a href="{{ request()->fullUrlWithQuery(['ruta' => null]) }}" class="mt-2 inline-flex min-h-11 items-center text-sm text-indigo-600 underline dark:text-indigo-300">Ver todas</a>
        </div>
    @elseif ($grupos->isEmpty())
        <div class="{{ $caja }} mt-4 px-5 py-10 text-center">
            <p class="text-base font-medium text-gray-800 dark:text-paper-100">No hay CCF por entregar</p>
            <p class="mt-1 text-sm text-gray-500 dark:text-paper-300">Lo que se facture aparece acá solo.</p>
        </div>
    @endif

    @foreach ($visibles as $grupo)
        <section aria-labelledby="ruta-{{ $grupo['clave'] }}">
            <h2 id="ruta-{{ $grupo['clave'] }}" class="mt-6 text-xl font-semibold">{{ $grupo['nombre'] }} <span class="text-sm font-normal text-gray-500 dark:text-paper-300">· {{ $grupo['dtes']->count() }} {{ $grupo['dtes']->contains(fn ($d) => $d->pedidoWeb !== null) ? 'entregas' : 'CCF' }}</span></h2>
            @foreach ($grupo['dtes'] as $dte)
                @php
                    $camino = $enCamino->get($dte->id);
                    $planificada = $camino?->salida->estado === \App\Enums\EstadoSalidaRuta::Planificada;
                @endphp
                <div class="{{ $caja }} mt-3 px-4 py-3">
                    @if ($dte->pedidoWeb)
                        @include('rutas.por-entregar._web', ['web' => $dte->pedidoWeb])
                    @else
                    {{-- Como en la maqueta: la sala es el título; el cliente, en letra chica. --}}
                    <h3 class="text-lg font-semibold leading-tight text-gray-800 dark:text-paper-100">{{ $dte->clienteSucursal?->nombre ?? 'Sala sin identificar' }}</h3>
                    <p class="truncate text-xs text-gray-500 dark:text-paper-300">{{ $dte->cliente?->nombre_comercial ?: $dte->cliente?->nombre }}</p>
                    @php
                        $pedidoDte = $pedidos->get($dte->id);
                        $quien = $pedidoDte?->sacadoPor;
                        // Lo que la fábrica no mandó, con el pedido ya cerrado: solo para avisar.
                        $noVino = $pedidoDte && $pedidoDte->estado->cerrado() ? $pedidoDte->lineas->filter->tienePendiente() : collect();
                    @endphp
                    @if ($quien && $quien->id !== $persona?->id)
                        <p class="text-xs text-gray-500 dark:text-paper-300">Lo sacó {{ $quien->nombre }}</p>
                    @endif
                    @foreach ($noVino as $linea)
                        @php
                            // Con la unidad del producto («12 u»); sin abreviatura, solo el número.
                            $unidad = $linea->producto?->unidadMedida?->abreviatura;
                        @endphp
                        <p class="mt-1 text-sm text-amber-800 dark:text-amber-300">No vino: {{ \App\Models\PedidoSalaLinea::legible($linea->pendiente()) }}{{ $unidad ? ' '.$unidad : '' }} de {{ $linea->producto?->nombre }}</p>
                    @endforeach
                    @if (($fallas[$dte->id] ?? 0) >= \App\Services\Rutas\EntregasCcf::FALLAS_AVISO)
                        <p class="mt-1 text-sm font-medium text-red-700 dark:text-red-300">No se pudo entregar {{ $fallas[$dte->id] }} veces. El jefe ya lo ve en su tablero.</p>
                    @endif
                    <div class="mt-1 flex min-w-0 flex-wrap items-baseline gap-x-2 gap-y-1">
                        <p class="font-mono text-sm text-gray-600 dark:text-paper-300" title="{{ $dte->numero_control }}">
                            <span aria-hidden="true">CCF {{ $corto($dte) }}</span>
                            <span class="sr-only">CCF {{ $dte->numero_control }}</span>
                        </p>
                        <p class="text-sm text-gray-600 dark:text-paper-300">{{ $dte->fecha_emision?->format('d/m/Y') }}</p>
                        <p class="text-sm font-semibold text-gray-800 dark:text-paper-100">${{ number_format((float) $dte->total_pagar, 2) }}</p>
                    </div>
                    {{-- Los botones del CCF (03/12/2026), todos secundarios y de 44 px de alto. Con pedido,
                         «Hoja para firmar» va arriba, sola y a todo el ancho; debajo, «Ver PDF» y
                         «Compartir», mitad y mitad (x-rutas.compartir-pdf, el mismo de Clientes). Sin
                         pedido, solo esos dos. Los tres en una fila no entran a 375 px sin partir
                         «Hoja para firmar» en dos renglones. El PDF ya no se descarga: en el iPhone se
                         abría sin forma de guardarlo ni mandarlo. --}}
                    @if ($pedidoDte)
                        <a href="{{ route('rutas.por-entregar.hoja', $dte) }}" target="_blank" rel="noopener"
                           class="mt-2 flex min-h-11 w-full items-center justify-center rounded-md border border-gray-300 bg-white px-4 text-center text-sm font-medium text-gray-700 hover:bg-gray-50">
                            Hoja para firmar<span class="sr-only"> del CCF {{ $dte->numero_control }}</span>
                        </a>
                    @endif
                    <x-rutas.compartir-pdf class="mt-2" :url="route('rutas.por-entregar.pdf', $dte)" :archivo="'CCF-'.$dte->numero_control.'.pdf'"
                        :titulo="'CCF '.$corto($dte).' · '.($dte->clienteSucursal?->nombre ?? 'Sala sin identificar')" :que="'CCF '.$dte->numero_control" />
                    @endif
                    @if ($planificada)
                        <p class="mt-3 text-sm text-gray-600 dark:text-paper-300">Va en {{ $camino->salida->conArticulo() }}, que quedó programada y ya no sale: pedile a la oficina que la cancele.</p>
                    @elseif ($trabados->has($dte->id))
                        {{-- Día cerrado, o una salida formal donde no va: los botones siempre fallarían. --}}
                        <p class="mt-3 text-sm text-amber-800 dark:text-amber-300">{{ $trabados->get($dte->id) }}</p>
                    @elseif ($puedeMarcar)
                        @if ($camino)
                            <p class="mt-2 text-xs text-gray-500 dark:text-paper-300">Va en {{ $camino->salida->conArticulo() }}: se marca ahí.</p>
                        @endif
                        @if ($dte->pedidoWeb)
                        {{-- Ya pagado: quién lo entregó (como toda tarjeta, sin nadie elegido) y
                             «Entregado», sin forma de pago, avería ni «No se pudo». Verde: es
                             «Terminar» en la guía de pantallas. --}}
                        <div x-data="{ quien: '' }">
                            @include('rutas.por-entregar._quien', ['clave' => 'web-'.$dte->id])
                            <form method="POST" action="{{ route('rutas.por-entregar.marcar', $dte) }}" class="mt-2">
                                @csrf
                                <input type="hidden" name="resultado" value="entregado">
                                <input type="hidden" name="entregado_por_id" value="" x-bind:value="quien">
                                <button disabled x-bind:disabled="! quien" class="min-h-11 w-full rounded-xl bg-green-600 px-3 py-3 text-sm font-semibold text-white hover:bg-green-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-green-600 disabled:cursor-not-allowed disabled:opacity-50">Entregado</button>
                            </form>
                        </div>
                        @else
                        @include('rutas.salidas._marcar', [
                            'accion' => route('rutas.por-entregar.marcar', $dte),
                            'metodo' => 'POST',
                            'clave' => 'dte-'.$dte->id,
                            'habitual' => $dte->cliente?->cobro_en_entrega,
                            'textoNo' => 'No se pudo entregar',
                            'pidePago' => true,
                            'portal' => $portal !== null && (int) $dte->cliente_id === $portal,
                            'quienes' => $quienes,
                        ])
                        @endif
                    @endif
                </div>
            @endforeach
        </section>
    @endforeach

    {{-- Salas con albarán cuyo albarán cayó (hoy o ayer) sin que nadie anotara quién las
         entregó: ya están entregadas; solo falta el nombre (12/11/2026). --}}
    @if ($sinQuien->isNotEmpty())
        <section aria-labelledby="sin-quien">
            <h2 id="sin-quien" class="mt-8 text-xl font-semibold">Llegó el albarán: falta quién lo entregó</h2>
            @foreach ($sinQuien as $dte)
                <div class="{{ $caja }} mt-3 px-4 py-3" x-data="{ quien: '' }">
                    <h3 class="text-lg font-semibold leading-tight text-gray-800 dark:text-paper-100">{{ $dte->clienteSucursal?->nombre ?? 'Sala sin identificar' }}</h3>
                    <div class="mt-1 flex min-w-0 flex-wrap items-baseline gap-x-2 gap-y-1">
                        <p class="font-mono text-sm text-gray-600 dark:text-paper-300" title="{{ $dte->numero_control }}">
                            <span aria-hidden="true">CCF {{ $corto($dte) }}</span>
                            <span class="sr-only">CCF {{ $dte->numero_control }}</span>
                        </p>
                        <p class="text-sm text-gray-600 dark:text-paper-300">{{ $dte->fecha_emision?->format('d/m/Y') }}</p>
                        <p class="text-sm font-semibold text-gray-800 dark:text-paper-100">${{ number_format((float) $dte->total_pagar, 2) }}</p>
                    </div>
                    <p class="mt-1 text-sm font-medium text-green-700 dark:text-green-400">✓ Entregado: llegó el albarán</p>
                    @include('rutas.por-entregar._quien', ['clave' => 'albaran-'.$dte->id])
                    <form method="POST" action="{{ route('rutas.por-entregar.marcar', $dte) }}" class="mt-2">
                        @csrf
                        <input type="hidden" name="resultado" value="entregado">
                        <input type="hidden" name="entregado_por_id" value="" x-bind:value="quien">
                        <button disabled x-bind:disabled="! quien" class="min-h-11 w-full rounded-xl bg-green-600 px-3 py-3 text-sm font-semibold text-white hover:bg-green-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-green-600 disabled:cursor-not-allowed disabled:opacity-50">Anotar quién lo entregó</button>
                    </form>
                </div>
            @endforeach
        </section>
    @endif

    @if ($marcados->isNotEmpty())
        <section aria-labelledby="marcados-hoy">
            <h2 id="marcados-hoy" class="mt-8 text-xl font-semibold">Marcados hoy</h2>
            @foreach ($marcados as $entrega)
                <div class="{{ $caja }} mt-3 px-4 py-3">
                    @php
                        $web = $entrega->dte?->pedidoWeb;
                    @endphp
                    @if ($web)
                        {{-- El pedido web: su nombre y WEB; en vez del monto, «Ya pagado». --}}
                        <div class="flex flex-wrap items-center gap-2">
                            <h3 class="text-base font-semibold leading-tight text-gray-800 dark:text-paper-100">{{ $entrega->nombreDestino() }}</h3>
                            <x-planta.badge color="red">WEB</x-planta.badge>
                        </div>
                    @else
                        <h3 class="text-base font-semibold leading-tight text-gray-800 dark:text-paper-100">{{ $entrega->nombreDestino() }}</h3>
                    @endif
                    @if ($entrega->salida->esViaje())
                        <p class="truncate text-xs text-gray-500 dark:text-paper-300">Viaje {{ $entrega->salida->nombreViaje() }}</p>
                    @endif
                    <div class="mt-1 flex flex-wrap items-center justify-between gap-3">
                        <div class="flex min-w-0 flex-wrap items-baseline gap-x-2 gap-y-1">
                            <p class="font-mono text-sm text-gray-600 dark:text-paper-300" title="{{ $entrega->dte?->numero_control }}">
                                <span aria-hidden="true">{{ $corto($entrega->dte) }}</span>
                                <span class="sr-only">{{ $entrega->dte?->numero_control }}</span>
                            </p>
                            @if ($web)
                                <p class="text-sm font-medium text-green-700 dark:text-green-400">Ya pagado</p>
                            @else
                                <p class="text-sm font-medium text-gray-800 dark:text-paper-100">${{ number_format((float) $entrega->dte?->total_pagar, 2) }}</p>
                            @endif
                        </div>
                        <div class="text-right">
                            @if ($entrega->resultado === \App\Enums\ResultadoEntrega::Entregado)
                                <p class="text-sm font-medium text-green-700 dark:text-green-400">✓ Entregado</p>
                                <p class="text-xs text-gray-500 dark:text-paper-300">{{ $entrega->fecha_resultado?->format('H:i') }}{{ $entrega->trae_nota_averia ? ' · con nota de avería' : '' }}</p>
                            @else
                                <p class="text-sm font-medium text-red-700 dark:text-red-400">✗ No se pudo entregar</p>
                                <p class="text-xs text-gray-500 dark:text-paper-300">{{ $entrega->motivo_no_entrega?->label() }}{{ $entrega->nota ? ' · '.$entrega->nota : '' }}</p>
                            @endif
                            @can('deshacer', [$entrega->salida, $entrega])
                                <form method="POST" action="{{ route('rutas.mi-salida.deshacer', [$entrega->salida, $entrega]) }}" class="mt-1">
                                    @csrf @method('PATCH')
                                    <button class="min-h-11 px-1 text-sm font-medium text-indigo-600 underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600 dark:text-indigo-300">Deshacer</button>
                                </form>
                            @endcan
                        </div>
                    </div>
                    {{-- Quién lo entregó (o quién fue); la sala con albarán dice si su albarán ya cayó. --}}
                    @if ($entrega->entregadoPor)
                        @php
                            $albaranDe = $albaranMarcados[$entrega->dte_id] ?? null;
                            // «No se pudo» no entregó nada: no espera albarán; solo dice quién fue.
                            $entregado = $entrega->resultado === \App\Enums\ResultadoEntrega::Entregado;
                        @endphp
                        <p class="mt-1 text-sm text-gray-700 dark:text-paper-100">{{ $entregado ? 'Entregó' : 'Fue' }}: {{ $entrega->entregadoPor->nombre }}{{ ! $entregado || $albaranDe === null ? '' : ($albaranDe->estaVinculado() ? ' · llegó el albarán' : ' · esperando albarán') }}</p>
                    @endif
                </div>
            @endforeach
        </section>
    @endif
@endsection

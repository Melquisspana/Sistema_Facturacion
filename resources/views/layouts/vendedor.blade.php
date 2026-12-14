<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- Con qué versión se dibujó la página (layouts/partials/version-nueva). Sin consultas: sale de la configuración. --}}
    <meta name="app-version" content="{{ config('app.version') }}">
    <title>@yield('titulo', 'Rutas') · {{ \App\Support\NombreEmpresa::actual() }}</title>
    @include('layouts.partials.instalar-app')
    <script>
        (function () {
            var t = localStorage.getItem('dlg-theme');
            document.documentElement.classList.toggle('dark', t ? t === 'dark' : true);
        })();
        // Si el celular devuelve la pantalla desde su memoria al tocar «atrás», se pide
        // de nuevo: así no muestra como pendiente lo que ya se marcó o se cerró.
        window.addEventListener('pageshow', function (e) { if (e.persisted) location.reload(); });
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    {{-- x-cloak como en los otros layouts (03/12/2026): lo que solo anda con Alpine, como
         «Compartir» de x-rutas.compartir-pdf, no se ve sin JavaScript ni antes de que arranque. --}}
    <style>
        [x-cloak] { display: none !important; }
        :where(a, button, input, summary):focus-visible { outline: 3px solid #16a34a; outline-offset: 3px; }
    </style>
</head>
<body class="min-h-screen bg-gray-100 font-sans text-ink-900 antialiased dark:bg-ink-950 dark:text-paper-100">
    <header class="mx-auto flex max-w-3xl items-center justify-between gap-4 px-4 py-3">
        <span class="min-w-0 truncate text-sm">{{ auth()->user()->name }}</span>
        <div class="flex shrink-0 items-center">
            {{-- El jefe de vendedores también sale a ruta: desde acá vuelve a su tablero. --}}
            @can('rutas.ver')
                <a href="{{ route('rutas.dashboard') }}" class="inline-flex min-h-11 items-center rounded-lg px-3 text-sm font-medium underline">Volver al tablero</a>
            @endcan
            {{-- El cierre lo atiende layouts/partials/sw-contingencia, como en los otros layouts: un
                 segundo toque no manda otro cierre, anota la hora de salida para «atrás»
                 (layouts/partials/salio-atras) y borra el aviso sin internet antes de salir. --}}
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button class="min-h-11 rounded-lg px-4 text-sm font-medium underline">Salir</button>
            </form>
        </div>
    </header>
    <main class="mx-auto max-w-3xl px-4 pb-8">
        {{-- El menú del vendedor (flujo único, 10/11/2026): Inicio, Sacar pedido, Por entregar y,
             desde el 28/11/2026, Clientes (con `rutas.pedidos.ver`). Cada título en una línea,
             también en el celular más angosto: con cuatro van de a dos (2×2) y desde `sm`, en
             una fila. Solo permisos: sin consultas. --}}
        @can('rutas.entregas.registrar')
            @php
                $pantallas = array_filter([
                    'rutas.mi-salida.index' => 'Inicio',
                    'rutas.sacar-pedido.index' => auth()->user()->can('rutas.pedidos.registrar') ? 'Sacar pedido' : null,
                    'rutas.por-entregar.index' => 'Por entregar',
                    'rutas.clientes.index' => auth()->user()->can('rutas.pedidos.ver') ? 'Clientes' : null,
                ]);
            @endphp
            <nav aria-label="Pantallas del vendedor" class="mb-4 grid gap-2 {{ match (count($pantallas)) { 3 => 'grid-cols-3', 4 => 'grid-cols-2 sm:grid-cols-4', default => 'grid-cols-2' } }}">
                @foreach ($pantallas as $destino => $texto)
                    @php($aqui = request()->routeIs(str_replace('.index', '.*', $destino)))
                    <a href="{{ route($destino) }}" @if ($aqui) aria-current="page" @endif
                       class="inline-flex min-h-11 items-center justify-center whitespace-nowrap rounded-full px-2 text-sm font-medium {{ $aqui ? 'bg-indigo-600 text-white' : 'bg-white text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 dark:bg-ink-800 dark:text-paper-100 dark:ring-ink-500' }}">{{ $texto }}</a>
                @endforeach
            </nav>
        @endcan
        <x-rutas.avisos />
        @yield('content')
    </main>
    {{-- Con la contingencia prendida, sin señal ve «No se pudo abrir el sistema» y se vuelve a
         abrir solo (06/12/2026); apagada, lo borra. --}}
    @include('layouts.partials.sw-contingencia')
    @include('layouts.partials.version-nueva')
</body>
</html>

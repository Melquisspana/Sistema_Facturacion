<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Facturación</h2>

            {{-- Invalidaciones: acción ocasional del propio listado, no una fila del
                 sidebar. Antes la pantalla existía sin ninguna puerta —el único
                 route('facturacion.invalidaciones') del proyecto estaba dentro de su
                 propio formulario de filtros—, así que solo se llegaba escribiendo la
                 URL.

                 Va detrás de `dte.invalidar` (hoy, solo administrador) y no de
                 `dte.ver`: aunque el listado se puede mirar con permiso de lectura,
                 todo lo que se hace desde ahí exige invalidar. Ofrecer la puerta a
                 quien no puede cruzarla es la clase de enlace que enseña a
                 desconfiar del resto del menú. Ocultar no autoriza: la pantalla
                 sigue detrás de DtePolicy. --}}
            @can('dte.invalidar')
                <a href="{{ route('facturacion.invalidaciones') }}"
                   class="inline-flex items-center gap-1.5 rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                              d="M10 14 21 3m-3 8v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h7" />
                    </svg>
                    Invalidaciones
                </a>
            @endcan

            {{-- Contingencia: activarla y lo pendiente de envío. Hasta el 14/12/2026 iba arriba
                 de todas las pantallas; ahora la franja sale solo cuando hay algo que hacer y
                 esta es la puerta. La política pide el interruptor prendido y el permiso. --}}
            @can('contingencia', \App\Models\Dte::class)
                <a href="{{ route('facturacion.contingencia.pendientes') }}"
                   class="inline-flex items-center gap-1.5 rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                              d="M12 9v4m0 4h.01M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z" />
                    </svg>
                    Contingencia
                </a>
            @endcan

            {{-- Acción secundaria, no una sección: llenar el formato de notas de crédito
                 de un cliente es algo que se hace cada tantos días, así que vive acá —al
                 lado de los documentos que lo alimentan— y no como una fila permanente en
                 el sidebar. Solo aparece si hay un cliente con perfil documental activo:
                 sin eso el botón llevaría a una pantalla vacía. --}}
            {{-- Facturas por cobrar: cada CCF de la entrega al pago. Va acá, al lado de los
                 documentos que lo alimentan, porque es donde se decide qué se cobra. --}}
            @can('ppq.ver')
                <a href="{{ route('cobros.index') }}"
                   class="inline-flex items-center gap-1.5 rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                              d="M3 6l3 1m0 0l-3 9a5.002 5.002 0 006.001 0M6 7l3 9M6 7l6-2m6 2l3-1m-3 1l-3 9a5.002 5.002 0 006.001 0M18 7l3 9m-3-9l-6-2m0-2v2m0 16V5m0 16H9m3 0h3" />
                    </svg>
                    Facturas por cobrar
                </a>
            @endcan

            {{-- Jefatura no lo usa (12/11/2026); NcExportacionController le da 403. --}}
            @can('ppq.ver')
                @unlessrole('jefatura')
                @if (\App\Models\ClientePerfilDocumento::where('activo', true)->whereNotNull('formato_export')->exists())
                    <a href="{{ route('ppq.nc-exportaciones.index') }}"
                       class="inline-flex items-center gap-1.5 rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                  d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                        </svg>
                        Generar formato de NC
                    </a>
                @endif
                @endunlessrole
            @endcan
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white shadow sm:rounded-lg p-4 sm:p-6">

                @if (session('status'))
                    <div class="mb-4 rounded-md bg-green-50 border border-green-200 p-3 text-sm text-green-700">
                        {{ session('status') }}
                    </div>
                @endif
                @if (session('error'))
                    <div role="alert" class="mb-4 rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700">
                        {{ session('error') }}
                    </div>
                @endif

                @php
                    // El badge de estado del DTE vive en <x-estado-dte-badge> (mismo componente
                    // que ficha/edición). Los colores del último envío de correo viven en el
                    // partial 'facturacion.partials.lista-dtes' (reutilizado por Auditoría).
                    $tiposOpciones = [
                        \App\Enums\TipoDte::CreditoFiscal->value => 'CCF',
                        \App\Enums\TipoDte::Factura->value => 'Factura consumidor final',
                        \App\Enums\TipoDte::FacturaExportacion->value => 'Factura de exportación',
                        \App\Enums\TipoDte::NotaCredito->value => 'Nota de crédito',
                    ];
                    $hoy = \App\Support\HoraNegocio::ahora()->toDateString();
                    $semIni = \App\Support\HoraNegocio::ahora()->startOfWeek()->toDateString();
                    $semFin = \App\Support\HoraNegocio::ahora()->endOfWeek()->toDateString();
                    $mesIni = \App\Support\HoraNegocio::ahora()->startOfMonth()->toDateString();
                    $mesFin = \App\Support\HoraNegocio::ahora()->endOfMonth()->toDateString();

                    // Contador de filtros activos: solo valores reales (sin contar "Todos"/vacíos).
                    $filtrosActivos = collect([
                        $filtros['q'] !== '',
                        filled($filtros['tipo_dte'] ?? null),
                        filled($filtros['estado'] ?? null),
                        filled($filtros['cliente_id'] ?? null),
                        filled($filtros['fecha_desde'] ?? null),
                        filled($filtros['fecha_hasta'] ?? null),
                    ])->filter()->count();
                    $panelAbiertoInicial = $filtrosActivos > 0
                        || $errors->hasAny(['q', 'tipo_dte', 'estado', 'cliente_id', 'fecha_desde', 'fecha_hasta']);

                    // Botones de creación: los 4 sólidos, misma altura/padding/radius/texto/foco,
                    // solo cambia el color de fondo por tipo (sin variante outline).
                    // En el celular: 44 px y dos por fila (sm:min-h-0 devuelve el alto de siempre).
                    $btnBase = 'inline-flex min-h-11 sm:min-h-0 items-center justify-center text-center w-full lg:w-auto px-4 py-2.5 text-sm font-medium text-white '
                        .'rounded-lg shadow-sm transition-colors duration-150 '
                        .'focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2';

                    // Accesos rápidos por estado/tipo: distinguir el activo según los filtros actuales.
                    $chipBase = 'inline-flex items-center px-3 py-1 rounded-full text-xs font-medium border transition-colors duration-150';
                    $chipInactivo = $chipBase.' bg-white border-gray-200 text-gray-600 hover:bg-gray-50';
                    $chipActivo = $chipBase.' bg-indigo-600 border-indigo-600 text-white';
                    $estadoActual = $filtros['estado'] ?? '';
                    $tipoActual = $filtros['tipo_dte'] ?? '';
                @endphp

                {{-- La pantalla ya pide `dte.ver`: «Llegó de la fábrica» también (Jefatura y
                     Contabilidad la ven sin facturar); los botones de crear, solo con `dte.gestionar`. --}}
                <div class="grid grid-cols-2 lg:flex lg:flex-wrap gap-2 mb-4">
                    @can('create', App\Models\Dte::class)
                        <a href="{{ route('facturacion.create-ccf') }}"
                           class="{{ $btnBase }} col-span-2 sm:col-span-1 bg-indigo-600 hover:bg-indigo-700 focus-visible:ring-indigo-500">
                            Nuevo CCF
                        </a>
                    @endcan
                    {{-- Lo que mandó la fábrica hoy, con su hoja: de ahí sale el CCF. Secundario (blanco). --}}
                    <a href="{{ route('facturacion.llego-de-fabrica') }}"
                       class="inline-flex min-h-11 sm:min-h-0 items-center justify-center text-center w-full lg:w-auto px-4 py-2.5 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-lg shadow-sm hover:bg-gray-50 transition-colors duration-150 focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-indigo-500">
                        Llegó de pedidos
                    </a>
                    @can('create', App\Models\Dte::class)
                        <a href="{{ route('facturacion.create-nota-credito') }}"
                           class="{{ $btnBase }} bg-rose-600 hover:bg-rose-700 focus-visible:ring-rose-500">
                            Nueva nota de crédito
                        </a>
                        <a href="{{ route('facturacion.create-factura') }}"
                           class="{{ $btnBase }} bg-emerald-600 hover:bg-emerald-700 focus-visible:ring-emerald-500">
                            Nueva factura consumidor final
                        </a>
                        <a href="{{ route('facturacion.create-exportacion') }}"
                           class="{{ $btnBase }} bg-sky-600 hover:bg-sky-700 focus-visible:ring-sky-500">
                            Nueva factura exportación
                        </a>
                    @endcan
                </div>

                {{-- El listado muestra el ambiente OPERATIVO ACTUAL de esta instalación (00 en
                     desarrollo/APITEST, 01 en el servidor de producción), con todos sus estados
                     (borrador incluido). Nunca mezcla ambos ambientes en la misma vista. El otro
                     ambiente vive escondido en Auditoría; a propósito no hay botón para verlo aquí. --}}
                @php $soloProcesados = (bool) auth()->user()?->abreDocumentosComoPdf(); @endphp
                {{-- Jefatura (12/11/2026): solo ve lo que Hacienda ya procesó; sin ambiente,
                     estados ni filtros que no usa. El servidor aplica el mismo alcance. --}}
                @unless ($soloProcesados)
                <p class="mb-2 text-xs text-gray-400">Mostrando documentos del ambiente <strong class="text-gray-500">{{ $ambienteListado }}</strong> (el activo de esta instalación).</p>
                @endunless

                {{-- Accesos rápidos por tipo/estado (chips). En el celular ocupaban cinco renglones
                     de pastillas de 26 px: ahí van dentro del panel «Filtros», con 44 px. --}}
                @php
                    $accesos = [
                        ['Todos', [], $estadoActual === '' && $tipoActual === ''],
                        ['CCF', ['tipo_dte' => '03'], $tipoActual === '03'],
                        ['Facturas consumidor final', ['tipo_dte' => '01'], $tipoActual === '01'],
                        ['Notas de crédito', ['tipo_dte' => '05'], $tipoActual === '05'],
                        ['Facturas de exportación', ['tipo_dte' => '11'], $tipoActual === '11'],
                    ];
                    if (! $soloProcesados) {
                        $accesos[] = ['Pendientes', ['estado' => 'pendientes'], $estadoActual === 'pendientes'];
                        $accesos[] = ['Aceptados', ['estado' => 'aceptado'], $estadoActual === 'aceptado'];
                        $accesos[] = ['Rechazados / invalidados', ['estado' => 'rechazados_invalidados'], $estadoActual === 'rechazados_invalidados'];
                        $accesos[] = ['Rechazados archivados', ['estado' => 'rechazados_archivados'], $estadoActual === 'rechazados_archivados'];
                    }
                @endphp
                <div class="hidden md:block">
                <div class="flex flex-wrap items-center gap-1.5 mb-2">
                    <span class="text-xs font-medium text-gray-400 mr-0.5">Accesos rápidos:</span>
                    <a href="{{ route('facturacion.index') }}" class="{{ $estadoActual === '' && $tipoActual === '' ? $chipActivo : $chipInactivo }}">Todos</a>
                    <a href="{{ route('facturacion.index', ['tipo_dte' => '03']) }}" class="{{ $tipoActual === '03' ? $chipActivo : $chipInactivo }}">CCF</a>
                    <a href="{{ route('facturacion.index', ['tipo_dte' => '01']) }}" class="{{ $tipoActual === '01' ? $chipActivo : $chipInactivo }}">Facturas consumidor final</a>
                    <a href="{{ route('facturacion.index', ['tipo_dte' => '05']) }}" class="{{ $tipoActual === '05' ? $chipActivo : $chipInactivo }}">Notas de crédito</a>
                    <a href="{{ route('facturacion.index', ['tipo_dte' => '11']) }}" class="{{ $tipoActual === '11' ? $chipActivo : $chipInactivo }}">Facturas de exportación</a>
                    @unless ($soloProcesados)
                    <a href="{{ route('facturacion.index', ['estado' => 'pendientes']) }}" class="{{ $estadoActual === 'pendientes' ? $chipActivo : $chipInactivo }}">Pendientes</a>
                    <a href="{{ route('facturacion.index', ['estado' => 'aceptado']) }}" class="{{ $estadoActual === 'aceptado' ? $chipActivo : $chipInactivo }}">Aceptados</a>
                    <a href="{{ route('facturacion.index', ['estado' => 'rechazados_invalidados']) }}" class="{{ $estadoActual === 'rechazados_invalidados' ? $chipActivo : $chipInactivo }}">Rechazados / invalidados</a>
                    {{-- Único acceso a los rechazados archivados: el resto del listado los excluye. --}}
                    <a href="{{ route('facturacion.index', ['estado' => 'rechazados_archivados']) }}" class="{{ $estadoActual === 'rechazados_archivados' ? $chipActivo : $chipInactivo }}">Rechazados archivados</a>
                    @endunless
                </div>
                </div>

                {{-- Buscador siempre visible + filtros avanzados colapsables. En el celular el
                     panel arranca cerrado aunque haya filtros: el número del botón los avisa. --}}
                <form method="GET" action="{{ route('facturacion.index') }}"
                      x-data="{
                          open: @js($panelAbiertoInicial) && window.matchMedia('(min-width: 768px)').matches,
                          desde: @js($filtros['fecha_desde'] ?? ''),
                          hasta: @js($filtros['fecha_hasta'] ?? ''),
                      }"
                      class="mb-5">

                    {{-- Barra compacta: buscador principal + botón Filtros + Limpiar --}}
                    <div class="flex flex-col sm:flex-row gap-2">
                        <div class="flex-1">
                            <label for="q" class="sr-only">Buscar por número, orden de compra, cliente o sala</label>
                            <input id="q" name="q" type="text" value="{{ $filtros['q'] }}"
                                   placeholder="Buscar por número, orden de compra, cliente o sala..."
                                   class="block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                        </div>
                        <div class="flex gap-2 shrink-0">
                            <button type="button" @click="open = !open" :aria-expanded="open ? 'true' : 'false'"
                                    class="inline-flex min-h-11 sm:min-h-0 items-center gap-1.5 px-3.5 py-2 rounded-lg border border-gray-300 bg-white text-sm font-medium text-gray-700 hover:bg-gray-50 whitespace-nowrap">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 text-gray-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 6h9M3.75 6h3.75m0 0a1.5 1.5 0 10-3 0 1.5 1.5 0 003 0zM3.75 12h9m8.25 0h-3.75m0 0a1.5 1.5 0 103 0 1.5 1.5 0 00-3 0zM10.5 18h9m-13.5 0h-3.75m0 0a1.5 1.5 0 103 0 1.5 1.5 0 00-3 0z" />
                                </svg>
                                Filtros
                                @if ($filtrosActivos > 0)
                                    <span class="inline-flex items-center justify-center min-w-[1.1rem] h-[1.1rem] px-1 rounded-full bg-indigo-600 text-white text-[11px] font-semibold leading-none">{{ $filtrosActivos }}</span>
                                @endif
                            </button>
                            @if ($filtrosActivos > 0)
                                <a href="{{ route('facturacion.index') }}"
                                   class="inline-flex min-h-11 sm:min-h-0 items-center px-3 py-2 text-sm text-gray-500 hover:text-gray-700 hover:underline whitespace-nowrap">
                                    Limpiar
                                </a>
                            @endif
                        </div>
                    </div>

                    {{-- Panel de filtros avanzados: cerrado por defecto, abierto si hay filtros activos --}}
                    <div x-show="open" x-cloak x-transition.duration.150ms
                         class="mt-2 rounded-lg border border-gray-200 bg-gray-50/60 p-3 space-y-2">

                        {{-- Solo en el celular: los accesos rápidos, como pastillas de 44 px. --}}
                        <nav aria-label="Accesos rápidos" class="md:hidden flex flex-wrap gap-2">
                            @foreach ($accesos as [$texto, $params, $activo])
                                <a href="{{ route('facturacion.index', $params) }}" @if ($activo) aria-current="page" @endif
                                   class="{{ $activo ? $chipActivo : $chipInactivo }} min-h-11">{{ $texto }}</a>
                            @endforeach
                        </nav>

                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                            <div>
                                <x-input-label for="tipo_dte" value="Tipo de documento" />
                                <select id="tipo_dte" name="tipo_dte" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm py-1.5">
                                    <option value="">Todos</option>
                                    @foreach ($tiposOpciones as $valor => $label)
                                        <option value="{{ $valor }}" @selected(($filtros['tipo_dte'] ?? '') === $valor)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            @unless ($soloProcesados)
                            <div>
                                <x-input-label for="estado" value="Estado" />
                                <select id="estado" name="estado" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm py-1.5">
                                    <option value="">Todos</option>
                                    @foreach (\App\Enums\EstadoDte::cases() as $estado)
                                        <option value="{{ $estado->value }}" @selected(($filtros['estado'] ?? '') === $estado->value)>{{ $estado->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                            @endunless
                            <div>
                                <x-input-label for="cliente_id" value="Cliente" />
                                <select id="cliente_id" name="cliente_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm py-1.5">
                                    <option value="">Todos</option>
                                    @foreach ($clientes as $c)
                                        <option value="{{ $c->id }}" @selected((string) ($filtros['cliente_id'] ?? '') === (string) $c->id)>{{ $c->nombre }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-end gap-2">
                            <div>
                                <x-input-label for="fecha_desde" value="Fecha desde" />
                                <input id="fecha_desde" name="fecha_desde" type="date" x-model="desde"
                                       class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm py-1.5">
                            </div>
                            <div>
                                <x-input-label for="fecha_hasta" value="Fecha hasta" />
                                <input id="fecha_hasta" name="fecha_hasta" type="date" x-model="hasta"
                                       class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm py-1.5">
                            </div>
                            <div class="flex gap-1.5 pb-0.5">
                                <button type="button" @click="desde = '{{ $hoy }}'; hasta = '{{ $hoy }}'"
                                        class="inline-flex min-h-11 sm:min-h-0 items-center px-2.5 py-1 rounded-full text-xs border bg-white border-gray-200 text-gray-600 hover:bg-gray-100">Hoy</button>
                                <button type="button" @click="desde = '{{ $semIni }}'; hasta = '{{ $semFin }}'"
                                        class="inline-flex min-h-11 sm:min-h-0 items-center px-2.5 py-1 rounded-full text-xs border bg-white border-gray-200 text-gray-600 hover:bg-gray-100">Esta semana</button>
                                <button type="button" @click="desde = '{{ $mesIni }}'; hasta = '{{ $mesFin }}'"
                                        class="inline-flex min-h-11 sm:min-h-0 items-center px-2.5 py-1 rounded-full text-xs border bg-white border-gray-200 text-gray-600 hover:bg-gray-100">Este mes</button>
                            </div>
                            <div class="flex gap-2 pb-0.5">
                                <x-primary-button class="min-h-11 sm:min-h-0">Filtrar</x-primary-button>
                                <a href="{{ route('facturacion.index') }}" class="inline-flex min-h-11 sm:min-h-0 items-center px-3 py-2 text-sm text-gray-500 hover:underline">Limpiar</a>
                            </div>
                        </div>
                    </div>
                </form>

                @include('facturacion.partials.lista-dtes')
            </div>
        </div>
    </div>
</x-app-layout>

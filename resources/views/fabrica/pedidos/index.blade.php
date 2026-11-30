{{-- «Pedidos» de la fábrica: lo que falta mandar a cada sala y lo hecho hoy. Pantalla
     táctil de fábrica (docs/GUIA_PANTALLAS.md, «Pantalla táctil»): botones de min-h-12 con
     py-4/py-5 y letra text-xl/2xl, más grandes que en la oficina. Funciona igual con el
     mouse.

     Se recarga sola cada 30 s, solo si nadie la usó (dedo, mouse, rueda ni teclado) en los
     últimos 20 s y no hay un formulario enviándose: así no se corren las
     tarjetas bajo el dedo ni bajo el puntero. Cada recarga renueva la sesión, así que para
     quien ve más que Fábrica se corta tras `$limiteRecarga` ms sin uso (lo último que se
     usó se recuerda entre recargas en sessionStorage; sin él, no se recarga sola). La
     tableta de la fábrica ($limiteRecarga = null) se recarga sin tope. No se escucha
     `scroll` ni el movimiento sin desplazamiento: el navegador los dispara solo al
     recargar (restaura la posición, actualiza el hover) y la recarga no tendría fin. Sin
     librerías: Alpine, que ya está.

     A pantalla completa (12/11/2026): sin el menú del sistema. La lista es solo de nombres;
     al tocar uno se abre el pedido (show), donde se marca qué va y se manda.

     «Terminados» (28/11/2026; antes, el grupo «Listos para salir» de arriba): su propio
     apartado con las cajas terminadas que solo esperan que alguien se las lleve a la casa
     («Imprimir sin mandar»; hasta el 30/11/2026, también «Listo para salir»), con la misma
     tarjeta y sin colores llamativos. Debajo de cada una, «Mandar» (principal): registra el
     envío como «Imprimir y mandar», sin imprimir, porque la caja ya tiene su papel; vuelve acá
     con el aviso y «Deshacer». La que nunca sacó su papel lleva además «Imprimir y mandar»
     (secundario). En «Por mandar», lo demás («Armando» y pendientes) por día, como antes. --}}
<x-app-layout :pantalla-completa="true">
    @php($hoy = \App\Support\HoraNegocio::fechaHoy())

    <div class="py-6 sm:py-8"
         x-data="{
             ultimo: Date.now(), enviando: false, limite: @js($limiteRecarga), recuerda: false,
             uso() {
                 const ahora = Date.now();
                 if (ahora - this.ultimo < 1000) return;
                 this.ultimo = ahora;
                 try { sessionStorage.setItem('fabrica.ultimo', String(ahora)); } catch (e) {}
             },
             {{-- En init() y no en x-init: Alpine evalúa x-init como expresión y un «try» al
                  comienzo daba error de sintaxis, así que la lista nunca se recargaba sola. --}}
             init() {
                 try {
                     const antes = Number(sessionStorage.getItem('fabrica.ultimo'));
                     if (antes) this.ultimo = antes; else sessionStorage.setItem('fabrica.ultimo', String(this.ultimo));
                     this.recuerda = true;
                 } catch (e) {}
                 setInterval(() => {
                     const quieto = Date.now() - this.ultimo;
                     if (! this.enviando && quieto > 20000 && (this.limite === null || (this.recuerda && quieto < this.limite))) location.reload();
                 }, 30000);
             },
         }"
         @pointerdown.window="uso()" @pointermove.window="if ($event.movementX || $event.movementY) uso()" @wheel.window="uso()" @keydown.window="uso()">
        {{-- En monitor usa todo el ancho (max-w-full): cuatro columnas de nombres desde lg. --}}
        <div class="max-w-full mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
            <h1 class="text-xl font-semibold leading-tight text-gray-800">Pedidos</h1>
            <x-rutas.avisos />

            {{-- Lo último se puede deshacer: sin confirmación al hacerlo, con este botón después. --}}
            @if (session('deshacer'))
                @php($deshacer = session('deshacer'))
                <form method="POST" @submit="enviando = true"
                      action="{{ match ($deshacer['tipo']) {
                          'envio' => route('fabrica.pedidos.anular-envio', [$deshacer['pedido'], $deshacer['envio']]),
                          'listo' => route('fabrica.pedidos.listo', $deshacer['pedido']),
                          default => route('fabrica.pedidos.reabrir', $deshacer['pedido']),
                      } }}">
                    @csrf @method('PATCH')
                    @if ($deshacer['tipo'] === 'listo')
                        <input type="hidden" name="listo" value="0">
                    @endif
                    <button :disabled="enviando"
                            class="inline-flex min-h-12 items-center justify-center rounded-xl border border-gray-300 bg-white px-5 py-4 text-lg font-semibold text-gray-800 hover:bg-gray-50 disabled:opacity-50">Deshacer</button>
                </form>
            @endif

            <nav aria-label="Qué mirar" class="flex flex-wrap gap-3">
                @foreach (['por-mandar' => 'Por mandar ('.$cuantosPorMandar.')', 'para-mandar' => 'Terminados ('.$cuantosParaMandar.')', 'hechos' => 'Hechos hoy', 'para-recoger' => 'Para recoger ('.$paraRecoger->count().')'] as $valor => $texto)
                    @php($aqui = $ver === $valor)
                    <a href="{{ route('fabrica.pedidos.index', $valor === 'por-mandar' ? [] : ['ver' => $valor]) }}"
                       @if ($aqui) aria-current="page" @endif
                       class="inline-flex min-h-12 items-center justify-center rounded-full px-5 text-lg font-semibold {{ $aqui ? 'bg-indigo-600 text-white' : 'bg-white text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50' }}">{{ $texto }}</a>
                @endforeach
            </nav>

            @if ($ver === 'por-mandar')
                @if ($atrasados->isEmpty() && $deHoy->isEmpty())
                    <div class="rounded-lg border border-gray-200 bg-white px-4 py-10 text-center text-lg text-gray-500">No hay pedidos por mandar.{{ $cuantosParaMandar > 0 ? ' Las cajas terminadas están en «Terminados».' : '' }}</div>
                @endif

                @foreach (['De días anteriores' => [$atrasados, true], 'De hoy' => [$deHoy, false]] as $titulo => [$lista, $atrasado])
                    @if ($lista->isNotEmpty())
                        <section aria-label="{{ $titulo }}" class="space-y-3">
                            <h2 class="text-lg font-semibold text-gray-800">{{ $titulo }}</h2>
                            <ul class="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-4">
                                @foreach ($lista as $pedido)
                                    <li>@include('fabrica.pedidos._tarjeta', ['pedido' => $pedido, 'atrasado' => $atrasado, 'hoy' => $hoy])</li>
                                @endforeach
                            </ul>
                        </section>
                    @endif
                @endforeach
            @elseif ($ver === 'para-mandar')
                <p class="text-base text-gray-600">Cajas terminadas que esperan que alguien se las lleve. «Mandar» avisa que salieron, sin imprimir.</p>
                @if ($listos->isEmpty())
                    <div class="rounded-lg border border-gray-200 bg-white px-4 py-10 text-center text-lg text-gray-500">No hay cajas esperando.</div>
                @else
                    {{-- Se mezclan días: el de otro día dice de cuándo es. Cada formulario lleva su
                         clave (contra el doble toque) y la versión del pedido que se ve: si cambió
                         mientras tanto, el servidor avisa en vez de mandar otra cosa. --}}
                    <section aria-label="Terminados">
                        <ul class="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-4">
                            @foreach ($listos as $pedido)
                                @php($version = $pedido->versionProduccion())
                                <li class="space-y-2">
                                    @include('fabrica.pedidos._tarjeta', ['pedido' => $pedido, 'atrasado' => $pedido->fecha->toDateString() < $hoy, 'hoy' => $hoy])
                                    <form method="POST" action="{{ route('fabrica.pedidos.mandar-caja', $pedido) }}" @submit="enviando = true">
                                        @csrf
                                        <input type="hidden" name="clave" value="{{ \Illuminate\Support\Str::uuid() }}">
                                        <input type="hidden" name="version" value="{{ $version }}">
                                        <button :disabled="enviando"
                                                class="inline-flex min-h-12 w-full items-center justify-center rounded-xl bg-indigo-600 px-5 py-5 text-xl font-bold text-white hover:bg-indigo-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600 disabled:opacity-50">
                                            Mandar<span class="sr-only"> el pedido de {{ $pedido->nombreSala() }}</span>
                                        </button>
                                    </form>
                                    @unless (in_array($pedido->id, $conPapel, true))
                                        <form method="POST" action="{{ route('fabrica.pedidos.mandar-caja', $pedido) }}" @submit="enviando = true">
                                            @csrf
                                            <input type="hidden" name="clave" value="{{ \Illuminate\Support\Str::uuid() }}">
                                            <input type="hidden" name="version" value="{{ $version }}">
                                            <input type="hidden" name="imprimir" value="1">
                                            <button :disabled="enviando"
                                                    class="inline-flex min-h-12 w-full items-center justify-center rounded-xl border border-gray-300 bg-white px-5 py-4 text-lg font-semibold text-gray-800 hover:bg-gray-50 disabled:opacity-50">
                                                Imprimir y mandar<span class="sr-only"> el pedido de {{ $pedido->nombreSala() }}</span>
                                            </button>
                                        </form>
                                    @endunless
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif
            @elseif ($ver === 'para-recoger')
                <ul class="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-4">
                    @forelse ($paraRecoger as $pedido)
                        <li class="rounded-2xl border border-gray-200 bg-white p-5">
                            <h2 class="text-2xl font-bold text-gray-800">{{ $pedido->nombreSala() }}</h2>
                            @include('fabrica.pedidos._web-badges')
                            <p class="mt-2 text-base text-gray-700">{{ $pedido->pedidoWeb->codigo }} · lista desde {{ $pedido->pedidoWeb->lista_en->format('H:i') }}</p>
                            <form method="POST" action="{{ route('fabrica.pedidos.recogido', $pedido) }}" @submit="enviando = true" class="mt-3">
                                @csrf @method('PATCH')
                                <button :disabled="enviando" class="inline-flex min-h-12 items-center justify-center rounded-xl bg-indigo-600 px-5 py-5 text-xl font-bold text-white hover:bg-indigo-700 disabled:opacity-50">Ya lo recogieron</button>
                            </form>
                        </li>
                    @empty
                        <li class="text-lg text-gray-600">No hay pedidos para recoger.</li>
                    @endforelse
                </ul>
            @else
                <section aria-labelledby="envios-hoy" class="space-y-3">
                    <h2 id="envios-hoy" class="text-lg font-semibold text-gray-800">Envíos de hoy</h2>
                    @if ($hechos['envios']->isEmpty())
                        <div class="rounded-lg border border-gray-200 bg-white px-4 py-10 text-center text-gray-500">Hoy todavía no salió nada.</div>
                    @else
                        @include('rutas.pedidos._envios', ['envios' => $hechos['envios'], 'conSala' => true, 'conDeshacer' => true, 'conImprimir' => true, 'enColumnas' => true, 'volvieron' => $hechos['volvieron']])
                    @endif
                </section>

                <section aria-labelledby="cerrados" class="space-y-3">
                    <h2 id="cerrados" class="text-lg font-semibold text-gray-800">Cerrados con faltantes o que no se mandaron</h2>
                    <p class="text-sm text-gray-500">De los últimos {{ \App\Services\Rutas\PedidosFabrica::DIAS_CERRADOS }} días.</p>
                    @if ($hechos['cerrados']->isEmpty())
                        <div class="rounded-lg border border-gray-200 bg-white px-4 py-10 text-center text-gray-500">No hay pedidos cerrados con faltantes.</div>
                    @else
                        <ul class="space-y-3 lg:grid lg:grid-cols-2 lg:gap-3 lg:space-y-0">
                            @foreach ($hechos['cerrados'] as $pedido)
                                <li class="rounded-lg border border-gray-200 bg-white p-4">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <p class="text-lg font-semibold text-gray-800">{{ $pedido->nombreSala() }}</p>
                                        <x-rutas.estado-badge :estado="$pedido->estado" />
                                    </div>
                                    <p class="mt-1 text-sm text-gray-600">Del {{ $pedido->fecha->format('d/m/Y') }} · {{ $pedido->zonaNombre() }}</p>
                                    @isset($hechos['motivos'][$pedido->id])
                                        <p class="mt-1 text-sm text-gray-800"><span class="font-semibold">Por qué no se mandó:</span> {{ $hechos['motivos'][$pedido->id] }}</p>
                                    @endisset
                                    <ul class="mt-2 space-y-1 text-sm text-gray-700">
                                        @foreach ($pedido->lineas->filter->tienePendiente() as $linea)
                                            <li>Faltó <span class="font-semibold tabular-nums">{{ \App\Models\PedidoSalaLinea::legible($linea->pendiente()) }}</span> × {{ $linea->producto?->nombre }}{{ $linea->motivo_no_enviado ? ' · '.$linea->motivo_no_enviado : '' }}</li>
                                        @endforeach
                                    </ul>
                                    @can('reabrir', $pedido)
                                        <form method="POST" action="{{ route('fabrica.pedidos.reabrir', $pedido) }}" class="mt-3" @submit="enviando = true">
                                            @csrf @method('PATCH')
                                            @if ($pedido->estado === \App\Enums\EstadoPedidoSala::Enviado)
                                                <input type="hidden" name="abrir" value="1">
                                            @endif
                                            <button :disabled="enviando"
                                                    class="inline-flex min-h-12 items-center justify-center rounded-xl border border-gray-300 bg-white px-5 py-4 text-lg font-semibold text-gray-800 hover:bg-gray-50 disabled:opacity-50">
                                                {{ $pedido->estado === \App\Enums\EstadoPedidoSala::Enviado ? 'Mandar lo que faltó' : 'Volver a pendiente' }}
                                            </button>
                                        </form>
                                    @endcan
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            @endif
        </div>
    </div>
</x-app-layout>

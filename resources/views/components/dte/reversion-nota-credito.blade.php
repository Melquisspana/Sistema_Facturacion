@props(['dte', 'salasNotaCredito' => [], 'refacturacion' => null, 'refacturar' => null])

{{--
    Reversión con NOTA DE CRÉDITO — atajo desde la ficha del CCF.

    Es un concepto DISTINTO de la invalidación oficial y por eso vive en su propia
    tarjeta, con su propio encabezado y su propio color: aquí no hay ningún evento
    `anulardte`. Crear la nota deja un BORRADOR; nunca emite, firma ni transmite.

    Ofrece LAS MISMAS cuatro modalidades operativas que la pantalla «Nueva nota de
    crédito» (ver App\Enums\ModalidadNotaCredito), para que el mismo trabajo no se pida
    de dos formas distintas según por dónde se entre. La única diferencia es el atajo: acá
    el CCF ya está elegido —es este documento— y no hay que buscarlo.

    Mismas rutas de siempre (`nota-credito.revertir` y `nota-credito.store`), mismas
    abilities y mismas validaciones de DteBorradorService.

    Solo lo usa el CCF (03) aceptado: es el único tipo con reversión por NC. Quien
    decide si se muestra es la vista contenedora (x-dte.acciones-documento).

    «Refacturar» (App\Services\Dte\Refacturacion) va acá y no en la barra de arriba, que no
    lleva acciones con consecuencia fiscal. `$refacturar` (candidatos, nota ya hecha, las notas
    parciales ya descontadas con el monto de lo que falta, y si el plazo de invalidación sigue
    abierto) y `$refacturacion` los calcula DteController::show.
    Mientras la refacturación sigue, el CCF no lleva otras notas: no se ofrecen «Revertir CCF
    completo» ni «Otra nota» (DteBorradorService::crearNotaCredito tampoco las crea).
--}}

@php
    $refacturandose = ($refacturacion['rol'] ?? null) === 'refacturado' && ($refacturacion['vigente'] ?? false);
    $servicioRefacturacion = app(\App\Services\Dte\Refacturacion::class);
    // Un borrador se abre donde se edita y se genera; lo demás, en su ficha.
    $abrirDoc = fn (\App\Models\Dte $doc) => $doc->esEditable() ? route('facturacion.edit', $doc) : route('facturacion.show', $doc);
@endphp

<div class="bg-white shadow sm:rounded-lg p-6 border border-gray-200">
    <div class="flex items-start justify-between gap-3 flex-wrap">
        <div>
            <h3 class="font-semibold text-gray-700">Revertir con nota de crédito</h3>
            <p class="mt-1 text-sm text-gray-500 max-w-prose">
                Corrige el documento emitiendo una <strong>nota de crédito</strong> nueva.
                Se crea un <strong>borrador</strong> para revisión: no se emite, no se firma y
                <strong>no se transmite nada a Hacienda</strong> en este paso.
            </p>
        </div>
        <span class="inline-flex shrink-0 items-center rounded-full bg-emerald-100 px-2.5 py-0.5 text-xs font-medium text-emerald-800">Crea un borrador</span>
    </div>

    {{-- Reversión TOTAL: crea un borrador de devolución con TODAS las líneas del CCF
         (saldo acreditable disponible). Solo visible con CCF aceptado REAL por Hacienda
         (ability revertirConNotaCredito). No emite/firma/transmite. --}}
    @if ($refacturandose)
        <p class="mt-4 text-sm text-gray-600 max-w-prose">
            Mientras se refactura, este CCF no lleva otras notas de crédito: la que lo anula es la
            <a href="{{ $abrirDoc($refacturacion['nc']) }}" class="underline font-semibold">{{ $servicioRefacturacion->nombre($refacturacion['nc']) }}</a>.
        </p>
    @else
    <div class="mt-4">
        @can('revertirConNotaCredito', $dte)
            <form method="POST" action="{{ route('facturacion.nota-credito.revertir', $dte) }}"
                  onsubmit="return confirm('¿Crear un borrador de nota de crédito que revierte TODO el CCF? Se copian todas las líneas con saldo disponible. No se emite ni transmite: quedará en borrador para revisión.');">
                @csrf
                <button class="inline-flex min-h-11 sm:min-h-0 items-center px-4 py-2 bg-indigo-600 text-white text-sm rounded-md hover:bg-indigo-700 font-medium">
                    Revertir CCF completo con NC
                </button>
            </form>
            <p class="mt-1 text-xs text-gray-400">
                Copia todas las líneas del CCF (cantidades, precios, descuentos e impuestos) a un
                borrador de devolución, respetando el saldo acreditable. No emite nada.
            </p>
        @else
            <button type="button" disabled title="Requiere aceptación real de Hacienda"
                    class="inline-flex min-h-11 sm:min-h-0 items-center px-4 py-2 bg-gray-100 text-gray-400 text-sm rounded-md font-medium cursor-not-allowed">
                Revertir CCF completo con NC
            </button>
            <p class="mt-1 text-xs text-gray-400">
                Bloqueado: la reversión total requiere un CCF con <strong>aceptación real</strong> de Hacienda
                (APITEST o producción). Una aceptación simulada (MOCK) no habilita esta acción.
            </p>
        @endcan
    </div>
    @endif

    {{-- REFACTURAR un CCF de un mes anterior que el cliente no pudo registrar: deja en borrador
         el CCF nuevo (o elige uno que ya exista) y la nota «otro» que deja a este en $0.00. Solo
         con la ability `refacturar` (dte.gestionar y ppq.gestionar, CCF aceptado de verdad y sin
         invalidar). Con una refacturación vigente no se muestra el formulario sino el estado:
         lo que falta está en el aviso de arriba de la ficha. Con notas parciales que el cliente
         ya descontó, la nota va por lo que falta y se nombran; si alguna no sirve, en lugar del
         formulario va el porqué (caja ámbar de espera), el mismo que daría el servidor.

         Confirmación de nivel 3 de la guía de pantallas: antes del botón, qué va a pasar con
         los datos de este CCF. El campo se llama `motivo_refacturacion` porque la ficha ya
         tiene otros «motivo» (otra nota, invalidación): su error saldría también debajo de
         ellos. Lo valida y lo vuelve a revisar todo el servidor. --}}
    @can('refacturar', $dte)
        <div id="refacturar" class="mt-5 border-t border-gray-100 pt-4 scroll-mt-6">
            <h4 class="text-sm font-semibold text-gray-600">Refacturar</h4>
            @if ($refacturandose)
                <p class="mt-1 text-sm text-gray-600">
                    Este CCF ya se está refacturando en el
                    <a href="{{ $abrirDoc($refacturacion['ccf_nuevo']) }}" class="underline font-semibold">{{ $servicioRefacturacion->nombre($refacturacion['ccf_nuevo']) }}</a>
                    con la
                    <a href="{{ $abrirDoc($refacturacion['nc']) }}" class="underline font-semibold">{{ $servicioRefacturacion->nombre($refacturacion['nc']) }}</a>.
                    Lo que falta está en el aviso de arriba de la ficha.
                </p>
            @elseif ($refacturar)
                @php
                    // Con el CCF nuevo de una vez anterior que sigue valiendo, se ofrece solo ese:
                    // otro facturaría la venta dos veces (el servidor tampoco acepta otro).
                    $ccfPrevio = $refacturar['ccf_nuevo_previo'] ?? null;
                    $ccfElegido = (string) old('ccf_nuevo', $ccfPrevio?->id ?? \App\Services\Dte\Refacturacion::DUPLICAR);
                    $notaHecha = $refacturar['nc_candidatas']->first();
                    $comoOpcion = fn (\App\Models\Dte $doc) => $servicioRefacturacion->nombre($doc)
                        .' · '.($doc->fecha_emision?->format('d/m/Y') ?? 'sin fecha')
                        .' · $'.number_format((float) $doc->total_pagar, 2);
                    // Las notas parciales que el cliente ya descontó: quedan como están. El CCF
                    // nuevo sigue por la venta entera; la nota, por lo que le falta al viejo, que
                    // no es la resta a la vista (retiene sobre su base) y puede dejarle el
                    // centavo que el redondeo del IVA no deja anular (`residuo`).
                    $previas = $refacturar['notas']['previas'];
                    $descontadas = $previas->map(fn (\App\Models\Dte $nc) => 'la '.$servicioRefacturacion->nombre($nc)
                        .' ($'.number_format((float) $nc->total_pagar, 2).')')->implode(' y ');
                    $junto = $previas->isEmpty() ? '' : ' junto con '.$descontadas.', que el cliente ya descontó';
                    $residuo = $refacturar['notas']['residuo'];
                    $quedaEn = '$'.number_format((float) $residuo, 2);
                    $restaVisible = '$'.number_format((float) $dte->total_pagar, 2)
                        .$previas->map(fn (\App\Models\Dte $nc) => ' − $'.number_format((float) $nc->total_pagar, 2))->implode('')
                        .' = $'.number_format((float) $refacturar['notas']['resta'], 2);
                @endphp
                <p class="mt-1 text-sm text-gray-500 max-w-prose">
                    @if ($previas->isEmpty())
                        Anula este CCF con una nota de crédito del mismo monto y lo vuelve a hacer con fecha de hoy.
                    @else
                        Anula lo que le falta a este CCF con una nota de crédito y hace el CCF nuevo por la venta entera, con fecha de hoy.
                    @endif
                    Es para un CCF de un mes anterior que el cliente no pudo registrar.
                </p>

                @if ($refacturar['plazo_abierto'])
                    <div class="mt-3 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800" role="status">
                        Este CCF todavía se puede invalidar con reemplazo: es lo correcto. Refacturalo solo si eso ya no sirve.
                    </div>
                @endif

                @if ($refacturar['notas']['motivo'])
                    <div class="mt-3 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800" role="status">
                        {{ $refacturar['notas']['motivo'] }}
                    </div>
                @else
                @if ($errors->has('refacturar') || (! $notaHecha && $errors->has('nc_existente')))
                    <div role="alert" class="mt-3 rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700">
                        @foreach ([...$errors->get('refacturar'), ...($notaHecha ? [] : $errors->get('nc_existente'))] as $mensaje)
                            <p>{{ $mensaje }}</p>
                        @endforeach
                    </div>
                @endif

                <form method="POST" action="{{ route('facturacion.refacturar', $dte) }}" class="mt-3 grid grid-cols-1 gap-4"
                      x-data="{ enviando: false }" @submit="enviando = true">
                    @csrf
                    <fieldset>
                        <legend class="text-sm font-medium text-gray-700">El CCF nuevo</legend>
                        <div class="mt-2 space-y-2">
                            @if ($ccfPrevio)
                                <label class="flex min-h-11 items-center gap-3 rounded-md border border-gray-200 px-3 py-2 text-sm text-gray-700">
                                    <input type="radio" name="ccf_nuevo" value="{{ $ccfPrevio->id }}" checked required class="border-gray-300 text-indigo-600">
                                    <span class="tabular-nums">{{ $comoOpcion($ccfPrevio) }}</span>
                                </label>
                            @else
                                <label class="flex min-h-11 items-center gap-3 rounded-md border border-gray-200 px-3 py-2 text-sm text-gray-700">
                                    <input type="radio" name="ccf_nuevo" value="{{ \App\Services\Dte\Refacturacion::DUPLICAR }}" @checked($ccfElegido === \App\Services\Dte\Refacturacion::DUPLICAR) required class="border-gray-300 text-indigo-600">
                                    <span>Hacer el CCF nuevo ahora <span class="text-gray-500">(borrador con fecha de hoy)</span></span>
                                </label>
                                @foreach ($refacturar['candidatos'] as $candidato)
                                    <label class="flex min-h-11 items-center gap-3 rounded-md border border-gray-200 px-3 py-2 text-sm text-gray-700">
                                        <input type="radio" name="ccf_nuevo" value="{{ $candidato->id }}" @checked($ccfElegido === (string) $candidato->id) class="border-gray-300 text-indigo-600">
                                        <span class="tabular-nums">{{ $comoOpcion($candidato) }}</span>
                                    </label>
                                @endforeach
                            @endif
                        </div>
                        @if ($ccfPrevio)
                            <p class="mt-1 text-xs text-gray-500">Es el CCF nuevo de cuando se empezó a refacturar, y sigue valiendo: se usa ese para no facturar la venta dos veces. Si no sirve, {{ $ccfPrevio->esEditable() ? 'borralo' : 'invalidalo' }} antes de refacturar.</p>
                        @elseif ($refacturar['candidatos']->isNotEmpty())
                            <p class="mt-1 text-xs text-gray-500">Si ya hiciste el CCF nuevo (a mano o con «Duplicar»), elegilo: así no queda otro más.</p>
                        @endif
                        <x-input-error :messages="$errors->get('ccf_nuevo')" class="mt-1" />
                    </fieldset>

                    @if ($notaHecha)
                        <fieldset>
                            <legend class="text-sm font-medium text-gray-700">La nota de crédito</legend>
                            <label class="mt-2 flex min-h-11 items-center gap-3 rounded-md border border-gray-200 px-3 py-2 text-sm text-gray-700">
                                <input type="radio" name="nc_existente" value="{{ $notaHecha->id }}" checked required class="border-gray-300 text-indigo-600">
                                <span class="tabular-nums">Usar la nota que ya hiciste ({{ $comoOpcion($notaHecha) }})</span>
                            </label>
                            <p class="mt-1 text-xs text-gray-500">
                                @if ($previas->isEmpty())
                                    Ya deja este CCF en {{ $quedaEn }}: no se hace otra.
                                @else
                                    Junto con {{ $servicioRefacturacion->nombres($previas) }}, que el cliente ya descontó, deja este CCF en {{ $quedaEn }}: no se hace otra.
                                @endif
                            </p>
                            <x-input-error :messages="$errors->get('nc_existente')" class="mt-1" />
                        </fieldset>
                    @endif

                    <div>
                        <x-input-label for="refacturar-motivo" value="Por qué se refactura" />
                        <x-text-input id="refacturar-motivo" name="motivo_refacturacion" type="text" class="mt-1 block w-full min-h-11"
                                      minlength="5" maxlength="300" required :value="old('motivo_refacturacion')"
                                      placeholder="Ej. El cliente no pudo registrar el CCF del mes pasado" />
                        <p class="mt-1 text-xs text-gray-500">Queda anotado en la bitácora con tu usuario.</p>
                        <x-input-error :messages="$errors->get('motivo_refacturacion')" class="mt-1" />
                    </div>

                    <div class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800">
                        <p class="font-semibold">Al tocar «Refacturar» pasa esto con el {{ $servicioRefacturacion->nombre($dte) }} (total ${{ number_format((float) $dte->total_pagar, 2) }}):</p>
                        <ul class="mt-1 list-disc space-y-1 ps-5">
                            @if ($notaHecha)
                                <li>Lo anula la nota que ya hiciste ({{ $servicioRefacturacion->nombre($notaHecha) }}, ${{ number_format((float) $notaHecha->total_pagar, 2) }}), que lo deja en {{ $quedaEn }}{{ $junto }}.</li>
                            @elseif ($previas->isNotEmpty())
                                <li>
                                    @if (\App\Support\Dinero::comparar($residuo, '0') === 0)
                                        Queda en borrador una nota de crédito por ${{ number_format((float) $refacturar['notas']['monto'], 2) }}, lo que le falta para quedar en $0.00.
                                    @else
                                        Queda en borrador una nota de crédito por ${{ number_format((float) $refacturar['notas']['monto'], 2) }}, lo que le falta. El CCF queda en {{ $quedaEn }}, que el redondeo del IVA no deja anular.
                                    @endif
                                    @if (\App\Support\Dinero::comparar($refacturar['notas']['resta'], $refacturar['notas']['monto']) !== 0)
                                        No es la resta exacta ({{ $restaVisible }}): la nota calcula su IVA y su retención sobre su propio monto, y el redondeo cambia unos centavos.
                                    @endif
                                    {{ ucfirst($descontadas) }} ya {{ $previas->count() === 1 ? 'la descontó el cliente: queda como está' : 'las descontó el cliente: quedan como están' }}.
                                </li>
                            @else
                                <li>Queda en borrador una nota de crédito por ${{ number_format((float) $dte->total_pagar, 2) }} que lo deja en $0.00.</li>
                            @endif
                            @if ($previas->isEmpty())
                                <li>El CCF nuevo queda en borrador con fecha de hoy, o se usa el que elegiste.</li>
                            @else
                                <li>El CCF nuevo, por la venta entera (${{ number_format((float) $dte->total_pagar, 2) }}), queda en borrador con fecha de hoy, o se usa el que elegiste.</li>
                            @endif
                            @if ($refacturar['cobros'] ?? false)
                                <li>Cuando Hacienda acepte los dos, su albarán de entrega pasa solo al CCF nuevo en Cobros, listo para el PPQ.</li>
                            @endif
                            <li><strong>No se emite nada en este paso:</strong> cada uno se emite desde su ficha.</li>
                        </ul>
                    </div>

                    <div class="flex flex-col gap-3 sm:flex-row sm:justify-end">
                        <x-primary-button class="min-h-11 justify-center" x-bind:disabled="enviando">Refacturar</x-primary-button>
                    </div>
                </form>
                @endif
            @endif
        </div>
    @endcan

    @unless ($refacturandose)
    {{-- Nota de crédito parcial: las cuatro modalidades operativas.

         La INVALIDACIÓN oficial no está entre las opciones a propósito: no es una
         modalidad de nota de crédito sino otro proceso, con su propia tarjeta. --}}
    <div class="mt-5 border-t border-gray-100 pt-4">
        <h4 class="text-sm font-semibold text-gray-600 mb-2">Otra nota de crédito para este CCF</h4>
        @php
            $modalidadesNc = \App\Enums\ModalidadNotaCredito::cases();
            // Modalidades que admiten emitir la NC a una sala distinta a la del CCF.
            $modalidadesOtraSala = collect($modalidadesNc)
                ->filter(fn ($m) => $m->permiteOtraSalaReceptora())->map(fn ($m) => $m->value)->values()->all();
            $submotivosNc = collect($modalidadesNc)
                ->mapWithKeys(fn ($m) => [$m->value => collect($m->submotivos())
                    ->map(fn ($label, $valor) => ['valor' => $valor, 'label' => $label])->values()->all()])
                ->all();
            // Códigos de albarán del CLIENTE de este CCF, solo si declaró un perfil
            // documental. La mayoría no tiene y no ve ningún código: la nota se emite con
            // las reglas fiscales generales.
            $perfilNc = app(\App\Services\Dte\PerfilDocumentoResolver::class)->paraCliente($dte->cliente_id);
            // Una modalidad operativa, un codigo: reglaOperativaPara() ya resuelve la
            // modalidad interna hermana (devolucion/faltante comparten albaran), y es la
            // MISMA resolucion que aplica el motor fiscal. Antes se recorrian los tipos
            // internos aca a mano, y esa copia podia desalinearse del servidor.
            $codigosNc = collect($modalidadesNc)
                ->mapWithKeys(fn ($m) => [
                    $m->value => $perfilNc?->reglaOperativaPara($m->tipoPorDefecto())?->codigo_externo,
                ])
                ->filter()->all();
        @endphp
        <form method="POST" action="{{ route('facturacion.nota-credito.store', $dte) }}"
              class="grid grid-cols-1 gap-3"
              x-data="{
                  modalidad: @js(old('modalidad', '')),
                  tipo: @js(old('tipo', '')),
                  otraSala: @js($modalidadesOtraSala),
                  subs: @js($submotivosNc),
                  salaCcf: @js((string) $dte->cliente_sucursal_id),
                  salaNc: @js((string) old('cliente_sucursal_id', $dte->cliente_sucursal_id)),
                  get permiteOtraSala() { return this.otraSala.includes(this.modalidad); },
                  get submotivos() { return this.subs[this.modalidad] ?? []; },
                  {{-- Mismo criterio que el formulario grande: las dos formas de cruzar de
                       sala cuestan lo mismo, una explicación escrita, y el servidor la
                       exige igual. --}}
                  get motivoObligatorio() { return this.permiteOtraSala && this.salaNc !== this.salaCcf; },
                  onModalidad() {
                      const s = this.submotivos;
                      this.tipo = s.length > 0 ? (s.some(x => x.valor === this.tipo) ? this.tipo : s[0].valor) : '';
                      if (! this.permiteOtraSala) { this.salaNc = this.salaCcf; }
                  },
              }"
              onsubmit="return confirm('¿Crear una nota de crédito para este CCF?');">
            @csrf
            <div>
                <x-input-label for="modalidad_nc" value="Modalidad de la nota de crédito *" />
                <select id="modalidad_nc" name="modalidad" x-model="modalidad" @change="onModalidad()"
                        class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm" required>
                    <option value="">— Seleccione —</option>
                    @foreach ($modalidadesNc as $m)
                        <option value="{{ $m->value }}" @selected(old('modalidad') === $m->value)>{{ $m->label() }}@if (! empty($codigosNc[$m->value])) · {{ $codigosNc[$m->value] }}@endif</option>
                    @endforeach
                </select>
                <x-input-error :messages="$errors->get('modalidad')" class="mt-1" />
                <p class="mt-1 text-xs text-gray-400">Devolución y faltante usan las líneas de este CCF. Avería permite otros productos. Pronto pago y otro ajuste usan conceptos por monto.</p>
            </div>

            {{-- Submotivo (devolución vs. faltante): mismo tratamiento fiscal, dos hechos
                 distintos que conviene no perder. --}}
            <div x-show="submotivos.length > 0" x-cloak>
                <x-input-label for="submotivo_nc" value="¿Cuál de los dos fue?" />
                <select id="submotivo_nc" name="tipo" x-model="tipo"
                        class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm">
                    <template x-for="s in submotivos" :key="s.valor">
                        <option :value="s.valor" x-text="s.label"></option>
                    </template>
                </select>
                <x-input-error :messages="$errors->get('tipo')" class="mt-1" />
            </div>

            {{-- SALA RECEPTORA: solo para las modalidades que la admiten (pronto pago, otro
                 ajuste). Permite emitir a una sala administrativa del mismo cliente que no
                 tenga CCF propios. El CCF relacionado y el cliente NO cambian. --}}
            @if (! empty($salasNotaCredito))
                <div x-show="permiteOtraSala" x-cloak
                     class="rounded-md border border-amber-200 bg-amber-50 p-3">
                    <x-input-label for="sala_nc_ccf" value="Sala receptora de la Nota de Crédito" />
                    <select id="sala_nc_ccf" name="cliente_sucursal_id" x-model="salaNc"
                            class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm">
                        @foreach ($salasNotaCredito as $sala)
                            <option value="{{ $sala['id'] }}"
                                @selected((int) old('cliente_sucursal_id', $dte->cliente_sucursal_id) === (int) $sala['id'])>
                                {{ $sala['nombre'] }}@if ($sala['es_sala_ccf']) — sala del CCF @endif
                            </option>
                        @endforeach
                    </select>
                    <x-input-error :messages="$errors->get('cliente_sucursal_id')" class="mt-1" />
                    <p class="mt-1.5 text-xs text-amber-800">
                        Podés emitir la nota a una sala administrativa del mismo cliente, aunque
                        nunca haya recibido un CCF.
                        Solo cambia el establecimiento y la dirección mostrados:
                        <strong>el CCF relacionado, el NIT/NRC del cliente y el saldo acreditable no cambian.</strong>
                    </p>
                    <p class="mt-1.5 text-xs font-semibold text-amber-900" x-show="motivoObligatorio" x-cloak role="status">
                        Vas a emitir a una sala distinta a la del CCF: el motivo pasa a ser obligatorio.
                    </p>
                </div>
                <p class="text-xs text-gray-400" x-show="modalidad !== '' && ! permiteOtraSala" x-cloak>
                    Esta nota se emite a la misma sala del CCF relacionado.
                </p>
            @endif

            <div>
                <x-input-label for="motivo">
                    <span>Motivo / observaciones</span>
                    <span x-show="motivoObligatorio" x-cloak class="text-amber-700 font-semibold"> — obligatorio</span>
                    <span x-show="! motivoObligatorio" class="text-gray-400 font-normal"> (opcional)</span>
                </x-input-label>
                <x-text-input id="motivo" name="motivo" type="text" class="mt-1 block w-full"
                              ::required="motivoObligatorio"
                              placeholder="Ej. Devolución parcial de mercadería" :value="old('motivo')" />
                <x-input-error :messages="$errors->get('motivo')" class="mt-1" />
            </div>

            <div>
                <button class="inline-flex min-h-11 sm:min-h-0 items-center px-4 py-2 bg-indigo-600 text-white text-sm rounded-md hover:bg-indigo-700">
                    Crear nota de crédito
                </button>
            </div>
        </form>
    </div>
    @endunless
</div>

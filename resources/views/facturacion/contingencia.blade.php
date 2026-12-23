<x-app-layout>
    <x-slot name="header"><h2 class="text-xl font-semibold">Aviso de contingencia a Hacienda</h2></x-slot>
    <div class="mx-auto max-w-5xl space-y-4 px-6 py-8 text-gray-900 dark:text-gray-100">
        <a class="underline" href="{{ route('facturacion.contingencia.pendientes') }}">Pendientes de envío</a>
        @if (session('status'))<p role="status">{{ session('status') }}</p>@endif
        {{-- Cada error se dice una sola vez: 'contingencia' (enviar el aviso, «Terminar»…) lo
             dibuja la franja de arriba, que esta pantalla tiene siempre (pide el interruptor
             prendido), y 'cese', 'tipo' y 'motivo', «Guardar corrección», debajo de su campo. --}}
        @php
            $otrosErrores = collect($errors->getMessages())->except(['contingencia', 'cese', 'tipo', 'motivo'])->flatten();
        @endphp
        @if ($otrosErrores->isNotEmpty())<p role="alert">{{ $otrosErrores->first() }}</p>@endif
        @if (!app(\App\Services\Dte\ContingenciaService::class)->eventoEnviado($contingencia))
            {{-- El resumen de la guía, sin repetir la lista: cada mensaje ya está debajo de su campo. --}}
            @if ($errors->hasAny(['cese', 'tipo', 'motivo']))
                <p role="alert" class="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700">Revisá estos datos. No se guardó nada.</p>
            @endif
            <form method="POST" action="{{ route('facturacion.contingencia.actualizar', $contingencia) }}" class="space-y-2">
                @csrf @method('PATCH')
                @if ($contingencia->cese)
                    <div>
                        <label class="block" for="cese-contingencia">Ajustar cese (hora de El Salvador)</label>
                        <input id="cese-contingencia" class="text-gray-900" type="datetime-local" step="1" name="cese" value="{{ old('cese', $contingencia->cese->format('Y-m-d\TH:i:s')) }}" min="{{ $contingencia->inicio->format('Y-m-d\TH:i:s') }}" max="{{ \App\Support\HoraNegocio::ahora()->format('Y-m-d\TH:i:s') }}" @error('cese') aria-invalid="true" aria-describedby="cese-contingencia-error" @enderror>
                        <x-input-error id="cese-contingencia-error" :messages="$errors->get('cese')" class="mt-1" />
                    </div>
                @endif
                <div>
                    <label class="block" for="tipo-contingencia">Tipo</label>
                    <select id="tipo-contingencia" name="tipo" class="text-gray-900" @error('tipo') aria-invalid="true" aria-describedby="tipo-contingencia-error" @enderror>@foreach ([1 => 'MH no disponible', 2 => 'Sistema del emisor', 3 => 'Internet', 4 => 'Energía', 5 => 'Otro'] as $tipo => $nombre)<option value="{{ $tipo }}" @selected((int) old('tipo', $contingencia->tipo) === $tipo)>{{ $tipo }} · {{ $nombre }}</option>@endforeach</select>
                    <x-input-error id="tipo-contingencia-error" :messages="$errors->get('tipo')" class="mt-1" />
                </div>
                <div>
                    <label class="block" for="motivo-contingencia">Motivo</label>
                    <textarea id="motivo-contingencia" class="text-gray-900" name="motivo" maxlength="500" @error('motivo') aria-invalid="true" aria-describedby="motivo-contingencia-error" @enderror>{{ old('motivo', $contingencia->motivo) }}</textarea>
                    <x-input-error id="motivo-contingencia-error" :messages="$errors->get('motivo')" class="mt-1" />
                </div>
                <p>El tipo y motivo solo se pueden corregir mientras no haya documentos firmados.</p>
                <button type="submit" class="underline">Guardar corrección</button>
            </form>
        @endif
        <p>Estado: {{ $contingencia->estado }}. Tipo {{ $contingencia->tipo }}: {{ $contingencia->motivo }}</p>
        <p>Inicio: {{ $contingencia->inicio->format('d/m/Y H:i:s') }}.
            Cese: {{ $contingencia->cese?->format('d/m/Y H:i:s') ?? 'Todavía no registrado' }}.</p>
        {{-- Los plazos, con la misma regla de la franja de arriba (LoteDteService::pendientes()):
             24 h del aviso, 72 h de cada lote con documentos sin sello, «Por vencer» y «Vencido».
             Sin documentos que informar no hay plazo ni prórroga que pedir. El Informe Técnico
             también sale de ahí. --}}
        @php
            $pendientesFicha = app(\App\Services\Dte\LoteDteService::class)->pendientes($contingencia);
        @endphp
        @if ($pendientesFicha->isNotEmpty())
            <p>Plazos en hora de El Salvador.</p>
        @endif
        <x-plazos-contingencia :contingencia="$contingencia" />
        {{-- «Enviar a Hacienda» de los lotes está en Pendientes de envío, con los documentos de
             esta contingencia; vencido, ya no se puede. --}}
        @if ($pendientesFicha->contains(fn (array $pendiente) => $pendiente['lote'] && ! $pendiente['vencido']))
            <a class="inline-flex min-h-11 items-center rounded-md border border-gray-300 bg-white px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50" href="{{ route('facturacion.contingencia.pendientes', ['contingencia' => $contingencia->id]) }}">Enviar los documentos sin sello en Pendientes de envío</a>
        @endif
        @foreach ($partes as $parte)
            <p>Parte {{ $parte->parte }}: {{ $parte->estado }}.</p>
            @if ($parte->estado === 'incierto')
                <p role="alert" class="rounded border border-amber-500 p-3">Parte {{ $parte->parte }} en duda: un envío anterior se cortó y, al reintentar, Hacienda la rechazó. Puede que ya la tenga.
                    Buscá en Hacienda el aviso con el código {{ $parte->codigo_generacion }}. Si lo tiene, no mandes otro: confirmalo abajo con «Hacienda sí lo tiene».
                    Si no lo tiene, marcá «Ya verifiqué en Hacienda que no tiene la parte en duda» y enviá el aviso de nuevo.</p>
                @if ($contingencia->estado === 'cerrada')
                    @php($horaDelAviso = $service->horaDelAviso($parte))
                    <form method="POST" action="{{ route('facturacion.contingencia.eventos.recibido', $parte) }}" class="space-y-2">
                        @csrf
                        {{-- Confirmación de nivel 3 (toca a Hacienda): dice qué pasa con los documentos y el plazo. --}}
                        <label class="flex items-start gap-2">
                            <input type="checkbox" name="confirmo_recibido" value="1" required class="mt-1 h-5 w-5">
                            <span>Vi en Hacienda el aviso {{ $parte->codigo_generacion }}. Se da por recibido sin mandar otro, sus {{ $parte->dtes()->count() }} documentos salen en lote y las 72 horas para mandarlos cuentan desde las {{ $horaDelAviso->format('H:i') }} del {{ $horaDelAviso->format('d/m/Y') }}, la hora del aviso.</span>
                        </label>
                        <x-secondary-button type="submit">Hacienda sí lo tiene</x-secondary-button>
                    </form>
                @endif
            @endif
        @endforeach
        @foreach ($eventos as $evento)
            <section class="rounded border border-gray-400 p-4">
                <h3>Parte {{ $evento->parte }} · {{ $evento->codigo_generacion }} · {{ $evento->estado }}</h3>
                @if ($evento->sello_recibido)<p>Sello: {{ $evento->sello_recibido }}</p>@endif
                {{-- Recibida sin sello: una persona apretó «Hacienda sí lo tiene». La respuesta
                     guardada es el rechazo del reintento y queda en la base, pero ya no vale
                     como rechazo (simulacro del 26/11, F17). --}}
                @if ($evento->estado === 'recibido' && ! $evento->sello_recibido)
                    <p>Dada por recibida: se verificó en Hacienda que tiene este aviso.</p>
                @elseif ($evento->respuesta_mh)
                    <p>{{ \App\Support\Dte\TextoRespuestaMh::de($evento->respuesta_mh['mensaje'] ?? $evento->respuesta_mh['descripcionMsg'] ?? '') }}</p>
                    @foreach (\App\Support\Dte\TextoRespuestaMh::observaciones($evento->respuesta_mh['observaciones'] ?? null) as $observacion)
                        <p role="alert">{{ $observacion }}</p>
                    @endforeach
                @endif
            </section>
        @endforeach
        @if ($contingencia->cese && $contingencia->estado === 'cerrada')
            <p>Revisá los datos del responsable en la configuración antes de firmar. Un rechazo permite corregir y reenviar con un código nuevo durante 24 horas.</p>
            <form method="POST" action="{{ route('facturacion.contingencia.enviar', $contingencia) }}" class="space-y-2">
                @csrf
                {{-- Confirmación de nivel 3 (toca a Hacienda): sin la casilla, una parte en duda no se reemplaza. --}}
                @if ($partes->contains('estado', 'incierto'))
                    <label class="flex items-start gap-2">
                        <input type="checkbox" name="reemplazar_incierto" value="1" class="mt-1 h-5 w-5">
                        <span>Ya verifiqué en Hacienda que no tiene la parte en duda: mandar un aviso nuevo, con otro código, para sus documentos.</span>
                    </label>
                @endif
                <button type="submit" class="rounded border border-blue-500 px-4 py-2 font-semibold">Enviar aviso de contingencia</button>
            </form>
        @endif
    </div>
</x-app-layout>

{{-- La confirmación de borrar un adelanto mal anotado: de quién es, de cuánto y por qué. Si el
     servidor rechaza el motivo, vuelve abierta y con lo escrito. Recibe `$a`, `$empleado` y las
     clases de la pantalla (`$campo`, `$etiqueta`, `$secundario`). --}}
@php
    $esEste = $escrito('borrar_adelanto') === (string) $a->id;
@endphp
<x-modal name="borrar-adelanto-{{ $a->id }}" :show="$esEste && $errors->has('motivo')" maxWidth="md" focusable>
    <form method="POST" action="{{ route('planilla.anticipos.destroy', $a) }}" class="p-5 sm:p-6"
          role="dialog" aria-modal="true" aria-labelledby="borrar-titulo-{{ $a->id }}"
          x-data="{ enviando: false }" @submit="enviando ? $event.preventDefault() : enviando = true" @pageshow.window="enviando = false">
        @csrf @method('DELETE')
        <input type="hidden" name="borrar_adelanto" value="{{ $a->id }}">
        <h2 id="borrar-titulo-{{ $a->id }}" class="text-lg font-semibold text-gray-800">¿Borrar el adelanto de {{ \App\Services\Gastos\Dinero::conMoneda($a->importe, $a->moneda) }} de {{ $empleado->nombre }}?</h2>
        <p class="mt-2 text-sm text-gray-600">
            Es el que se le dio el {{ $a->fecha->format('d/m/Y') }}. Borralo solo si se anotó mal: deja de deberlo y no se puede deshacer.
            Si ya firmó el comprobante, ese papel deja de valer.
        </p>
        <div class="mt-4">
            <label for="borrar-motivo-{{ $a->id }}" class="{{ $etiqueta }}">¿Por qué se borra?</label>
            <input id="borrar-motivo-{{ $a->id }}" name="motivo" type="text" required minlength="5" maxlength="200" autocomplete="off"
                   value="{{ $esEste ? $escrito('motivo') : '' }}" aria-describedby="borrar-ayuda-{{ $a->id }}" class="{{ $campo }}">
            <p id="borrar-ayuda-{{ $a->id }}" class="mt-1 text-xs text-gray-500">Una línea corta, por ejemplo: se anotó dos veces. Queda en la bitácora con tu nombre.</p>
            @if ($esEste)
                <x-input-error :messages="$errors->get('motivo')" class="mt-1" />
            @endif
        </div>
        <div class="mt-6 flex flex-col gap-3 border-t border-gray-100 pt-4 sm:flex-row sm:justify-end">
            <button type="button" @click="$dispatch('close-modal', 'borrar-adelanto-{{ $a->id }}')" class="{{ $secundario }}">Cancelar</button>
            <button type="submit" :disabled="enviando"
                    class="inline-flex min-h-11 items-center justify-center rounded-md bg-red-600 px-4 text-sm font-semibold text-white hover:bg-red-700 disabled:opacity-50">Sí, borrar el adelanto</button>
        </div>
    </form>
</x-modal>

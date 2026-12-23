{{-- Aviso SUAVE de OC duplicada: solo advierte (con link); no bloquea generar ni emitir. Lo
     usan el editor y la ficha de un borrador, que es desde donde se emite.

     Variables: $dte y $ocDuplicada (el otro CCF, o null). --}}
@if ($ocDuplicada ?? null)
    <div class="rounded-md bg-amber-50 border border-amber-300 p-3 text-sm text-amber-800">
        <strong>⚠ La orden de compra {{ $dte->numero_orden_compra }} ya se usó en el CCF
        <a href="{{ route('facturacion.show', $ocDuplicada) }}" class="underline font-semibold">
            {{ $ocDuplicada->numero_control ?? $ocDuplicada->numero_interno ?? ('#'.$ocDuplicada->id) }}</a>.</strong>
        Verificá que no estés facturando dos veces la misma orden. Podés generar igual si es correcto.
    </div>
@endif

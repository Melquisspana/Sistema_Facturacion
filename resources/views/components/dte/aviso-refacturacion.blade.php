@props(['dte', 'refacturacion' => null])

{{-- REFACTURACIÓN (App\Services\Dte\Refacturacion): un CCF de un mes anterior que se anula con
     una nota de crédito por lo que le falta (todo, o lo que dejan sus parciales ya descontadas)
     y se vuelve a hacer por la venta entera con fecha de hoy. El aviso sale en
     los tres documentos, siempre con enlaces a los otros dos y su número (o «borrador»):

       · en el CCF viejo (rol `refacturado`): con quién se refacturó y qué falta. Mientras
         Hacienda no acepte los dos, caja ámbar de espera con lo que falta emitir. Con los dos
         aceptados y el albarán sin pasar, el motivo y «Pasar el albarán al CCF nuevo».
         Completa, una nota gris. Si el CCF nuevo o la nota ya no valen, se dice;
       · en el CCF nuevo (`refactura`) y en la nota (`anula`): a quién refactura o anula.

     Todo lo calcula DteController::show; acá no se consulta nada. Como el de la copia, no es
     `x-avisos`: es un estado del documento, no el mensaje de una acción. Mientras la
     refacturación sigue, los errores de «Refacturar» (clave `refacturar`) salen acá, porque la
     tarjeta de reversión ya no muestra el formulario. --}}
@if ($refacturacion)
    @php
        $servicio = app(\App\Services\Dte\Refacturacion::class);
        // Nombre con enlace a su ficha (un borrador, a donde se edita y se genera, como las
        // copias de la ficha); uno borrado se nombra sin enlace (su ficha ya no abre).
        $enlace = function (?\App\Models\Dte $doc) use ($servicio): \Illuminate\Support\HtmlString {
            if ($doc === null) {
                return new \Illuminate\Support\HtmlString('un documento que ya no existe');
            }
            $nombre = e($servicio->nombre($doc));
            $ruta = $doc->esEditable() ? route('facturacion.edit', $doc) : route('facturacion.show', $doc);

            return new \Illuminate\Support\HtmlString($doc->trashed()
                ? $nombre.' (borrado)'
                : '<a href="'.e($ruta).'" class="underline font-semibold">'.$nombre.'</a>');
        };
        $viejo = $refacturacion['ccf'];
        $nuevo = $refacturacion['ccf_nuevo'];
        $nota = $refacturacion['nc'];
    @endphp

    @if ($refacturacion['rol'] === 'refacturado')
        @php
            $vigente = (bool) ($refacturacion['vigente'] ?? false);
            $pendientes = $vigente ? collect([$nuevo, $nota])->reject(fn ($doc) => $doc->aceptadoRealmentePorMh()) : collect();
        @endphp
        @if ($vigente && $refacturacion['completada'])
            <div class="rounded-md border border-gray-200 bg-gray-50 p-3 text-sm text-gray-700">
                <p><strong>Refacturado en el {{ $enlace($nuevo) }} con la {{ $enlace($nota) }}.</strong></p>
                @if ($refacturacion['albaran_pasado'] ?? false)
                    <p class="mt-1">La refacturación quedó completa: Hacienda aceptó los dos, y en Cobros el que va en el PPQ es el CCF nuevo.</p>
                @else
                    <p class="mt-1">La refacturación quedó completa: Hacienda aceptó los dos. Este CCF no tenía albarán en Cobros: no había nada que pasar.</p>
                @endif
            </div>
        @elseif (! $vigente)
            <div class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800" role="status">
                <p><strong>Se empezó a refacturar en el {{ $enlace($nuevo) }} con la {{ $enlace($nota) }}, pero ya no sigue.</strong></p>
                <p class="mt-1">El CCF nuevo o la nota de crédito se borró, se rechazó o se invalidó. Si todavía hay que refacturar este CCF, usá «Refacturar» en «Revertir con nota de crédito», más abajo.</p>
            </div>
        @elseif ($pendientes->isNotEmpty())
            <div class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800" role="status">
                <p><strong>Refacturado en el {{ $enlace($nuevo) }} con la {{ $enlace($nota) }}.</strong></p>
                <ul class="mt-1 list-disc space-y-1 ps-5">
                    @foreach ($pendientes as $doc)
                        @php $esNuevo = $doc->is($nuevo); @endphp
                        @if ($doc->esEditable())
                            <li>Falta emitir {{ $esNuevo ? 'el CCF nuevo' : 'la nota de crédito' }} ({{ $enlace($doc) }}): está en borrador, {{ $esNuevo ? 'abrilo y emitilo' : 'abrila y emitila' }}.</li>
                        @else
                            <li>Falta que Hacienda acepte {{ $esNuevo ? 'el CCF nuevo' : 'la nota de crédito' }} ({{ $enlace($doc) }}).</li>
                        @endif
                    @endforeach
                </ul>
                @if ($refacturacion['cobros'] ?? false)
                    <p class="mt-1">Cuando Hacienda acepte los dos, el albarán de entrega de este CCF pasa solo al CCF nuevo en Cobros.</p>
                @endif
            </div>
        @else
            <div class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800" role="status">
                <p><strong>Refacturado en el {{ $enlace($nuevo) }} con la {{ $enlace($nota) }}.</strong></p>
                <p class="mt-1">Hacienda ya aceptó los dos, pero el albarán de entrega todavía no pasó al CCF nuevo. {{ $refacturacion['falta'] ?? '' }}</p>
                @can('refacturar', $dte)
                    <form method="POST" action="{{ route('facturacion.refacturar.completar', $dte) }}" class="mt-3 flex flex-col gap-3 border-t border-amber-300 pt-3 sm:flex-row sm:justify-end">
                        @csrf
                        <x-primary-button class="min-h-11 justify-center">Pasar el albarán al CCF nuevo</x-primary-button>
                    </form>
                @else
                    <p class="mt-1">Ese botón lo tiene quien gestiona los PPQ: pedile que lo pase.</p>
                @endcan
            </div>
        @endif
        @if ($vigente)
            @error('refacturar')
                <div role="alert" class="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700">{{ $message }}</div>
            @enderror
        @endif
    @elseif ($refacturacion['rol'] === 'refactura')
        @php $falta = ! $dte->aceptadoRealmentePorMh(); @endphp
        <div class="rounded-md border p-3 text-sm {{ $falta ? 'border-amber-300 bg-amber-50 text-amber-800' : 'border-gray-200 bg-gray-50 text-gray-700' }}">
            <p><strong>Refactura al {{ $enlace($viejo) }}.</strong> Es la misma venta, con fecha nueva: el CCF viejo se anula con una nota de crédito.</p>
            @if ($falta && ($refacturacion['cobros'] ?? false))
                <p class="mt-1">Cuando Hacienda acepte este CCF y la nota que anula al viejo, el albarán de entrega pasa solo a este CCF en Cobros.</p>
            @endif
        </div>
    @else
        @php $falta = ! $dte->aceptadoRealmentePorMh(); @endphp
        <div class="rounded-md border p-3 text-sm {{ $falta ? 'border-amber-300 bg-amber-50 text-amber-800' : 'border-gray-200 bg-gray-50 text-gray-700' }}">
            @php
                // Las parciales ya descontadas con las que se contó, y lo que le queda al viejo
                // (nada, o el centavo que el redondeo del IVA no deja anular): DteController::show.
                $previas = $refacturacion['previas'] ?? collect();
                $residuo = $refacturacion['residuo'] ?? '0.00';
                $junto = $previas->isEmpty() ? '' : ' junto con '.$previas->map(fn ($nc) => 'la '.$servicio->nombre($nc)
                    .' ($'.number_format((float) $nc->total_pagar, 2).')')->implode(' y ').', que el cliente ya descontó';
            @endphp
            <p><strong>Anula al {{ $enlace($viejo) }} (refacturado en el {{ $enlace($nuevo) }}).</strong></p>
            <p class="mt-1">
                Deja al CCF viejo en ${{ number_format((float) $residuo, 2) }}{{ $junto }}.
                @if (\App\Support\Dinero::comparar($residuo, '0') > 0)
                    Lo que le queda es el redondeo del IVA, que no se puede anular.
                @endif
                No entra sola a ningún PPQ: si el cliente la pide, se agrega a mano.
            </p>
        </div>
    @endif
@endif

{{-- La cuenta de UN adelanto, en orden: lo entregado, lo que ya se descontó y lo que queda.
     Recibe `$a` (con conSaldos()), `$empleado`, `$puedeDar` e `$impedimentos` (por qué no se
     puede borrar cada uno: el botón sale solo si se puede). --}}
@php
    use App\Models\Planilla\Planilla;
    use App\Services\Gastos\Dinero;

    $queda = $a->pendiente();
    $revertido = $a->pagoRevertido();
    $conGastos = \App\Enums\ModuloSistema::Gastos->activo();
    $descuentos = $a->conceptos->sortBy(fn ($c) => $c->detalle->planilla->desde);
    // «Primera quincena de enero de 2027 · Fuera de calendario»: acá se ven planillas de varios
    // años juntas, y dos de las mismas fechas. El año sale del código: una semana puede cruzarlo.
    $nombre = fn ($p) => $p->nombreEnPalabras()
        .($p->esIndividual() || $p->esAguinaldoOQuincena25() ? '' : ' de '.substr($p->periodo, 0, 4))
        .($p->clase === 'extraordinaria' ? ' · '.Planilla::CLASES[$p->clase] : '');
@endphp
<li class="space-y-1 px-4 py-3 text-sm text-gray-600">
    <p class="flex justify-between gap-3 font-medium text-gray-900">
        <span>Se le dio el {{ $a->fecha->format('d/m/Y') }}</span>
        <span class="whitespace-nowrap tabular-nums">{{ Dinero::conMoneda($a->importe, $a->moneda) }}</span>
    </p>

    @foreach ($descuentos as $descuento)
        @php
            $planilla = $descuento->detalle->planilla;
            [$que, $nota] = match (true) {
                $planilla->confirmada() => ['Se descontó', null],
                $planilla->borrador() => ['En borrador', 'Todavía no baja la deuda.'],
                default => ['Se anuló', 'Volvió a la deuda.'],
            };
        @endphp
        <div @class(['text-amber-800' => $planilla->borrador()])>
            <p class="flex items-baseline justify-between gap-3">
                <span>{{ $que }}: <a href="{{ route('planilla.show', $planilla) }}" class="inline-flex min-h-11 items-center underline {{ $planilla->confirmada() ? 'text-indigo-600' : '' }}">{{ $nombre($planilla) }}</a></span>
                <span class="whitespace-nowrap tabular-nums">{{ $planilla->confirmada() ? '− ' : '' }}{{ Dinero::conMoneda($descuento->importe, $a->moneda) }}</span>
            </p>
            @if ($nota)<p>{{ $nota }}</p>@endif
        </div>
    @endforeach

    @if ($revertido)
        {{-- Sin esto, «queda $0.00» se leería como descontado. --}}
        <p class="text-amber-800">Pago revertido: no hay nada que descontar.</p>
    @else
        <p class="flex justify-between gap-3 border-t border-gray-100 pt-1 font-semibold {{ $queda > 0 ? 'text-amber-800' : 'text-emerald-800' }}">
            <span>{{ $queda > 0 ? 'Queda por descontar' : 'Ya se descontó todo' }}</span>
            <span class="whitespace-nowrap tabular-nums">{{ Dinero::conMoneda($queda, $a->moneda) }}</span>
        </p>
    @endif

    <p class="text-xs text-gray-500">
        @if ($conGastos)
            {{ $a->origen() }}{{ $a->pago_id === null ? ' · Sin pago enlazado' : '' }} ·
        @elseif (filled($a->referencia))
            {{ $a->referencia }} ·
        @endif
        @if (filled($a->descripcion)) {{ $a->descripcion }} · @endif
        Lo anotó {{ $a->registrador?->name ?? '—' }} el {{ $a->created_at->format('d/m/Y') }}
    </p>

    <div class="flex flex-wrap items-center justify-between gap-3">
        {{-- Revertido el pago, ese dinero no se entregó: no hay papel que firmar. --}}
        @unless ($revertido)
            <a href="{{ route('planilla.anticipos.comprobante', $a) }}" class="inline-flex min-h-11 items-center font-medium text-indigo-600 underline">Comprobante<span class="sr-only"> del adelanto de {{ $empleado->nombre }} del {{ $a->fecha->format('d/m/Y') }}</span></a>
        @endunless
        @if ($puedeDar && $impedimentos[$a->id] === null)
            {{-- La confirmación está al final de la página: acá adentro quedaría escondida con la fila. --}}
            <button type="button" @click="$dispatch('open-modal', 'borrar-adelanto-{{ $a->id }}')" class="inline-flex min-h-11 items-center font-medium text-red-600 underline">Borrar<span class="sr-only"> el adelanto de {{ $empleado->nombre }} del {{ $a->fecha->format('d/m/Y') }}</span></button>
        @endif
    </div>
    @if ($puedeDar && $impedimentos[$a->id] !== null)
        <p class="text-xs text-gray-500">{{ $impedimentos[$a->id] }}</p>
    @endif
</li>

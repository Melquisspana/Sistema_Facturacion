{{--
    La planilla que toca (App\Services\Planilla\QuincenaQueToca::buscar), con UNA sola acción.
    La dibujan Planillas (caja blanca, botón principal) y el Inicio (`enInicio`: la caja ámbar
    de «espera», con el enlace de 44 px). Recibe `$toca`. Quien la incluye ya miró los permisos.

    Solo cantidades: ni nombres ni importes. «Hacer la planilla» abre la revisión, que no guarda
    nada: lo que se genera se confirma ahí.
--}}
@php
    $enInicio ??= false;
    $quincena = 'la planilla de la '.lcfirst($toca['nombre']);
    [$titulo, $accion, $direccion] = match ($toca['estado']) {
        'lista' => [ucfirst($quincena), 'Imprimir', route('planilla.impresos', $toca['planilla'])],
        'a_medias' => ['Quedó a medias '.$quincena, 'Seguir', route('planilla.preparar', $toca['planilla'])],
        default => [($toca['atrasada'] ? 'Falta ' : 'Toca ').$quincena, 'Hacer la planilla', route('planilla.revisar', [
            'tipo_periodo' => 'quincenal',
            'fecha' => $toca['desde'],
            'clase' => 'regular',
            'moneda' => config('gastos.monedas')[0],
            // La que se paga tarde sale con la fecha de hoy: es la que lleva el papel que se firma.
            'fecha_pago' => $toca['atrasada'] ? \App\Support\HoraNegocio::fechaHoy() : $toca['fecha_pago']->toDateString(),
        ])],
    };
    $pago = $toca['fecha_pago']->locale('es')->translatedFormat('l d/m/Y');
@endphp
<section aria-labelledby="planilla-que-toca" class="{{ $enInicio
    ? 'rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800'
    : 'flex flex-col gap-3 rounded-lg border border-gray-200 bg-white p-4 text-sm text-gray-700 sm:flex-row sm:items-center sm:justify-between' }}">
    <div>
        <h2 id="planilla-que-toca" class="font-semibold {{ $enInicio ? '' : 'text-base text-gray-900' }}">{{ $titulo }}</h2>
        @if ($toca['estado'] === 'lista')
            {{-- Solo la fecha que tiene la planilla: sin ella, el papel sale con «—». --}}
            <p class="mt-0.5">Ya está hecha.@if ($toca['planilla']->fecha_pago) Fecha de pago: {{ $pago }}.@endif</p>
        @else
            <p class="mt-0.5">{{ $toca['atrasada'] ? 'Tocaba pagarla' : 'Se paga' }} el {{ $pago }}.</p>
            <p class="mt-0.5">
                @if ($toca['con_adelanto'] > 0)
                    {{ $toca['con_adelanto'] }} {{ $toca['con_adelanto'] === 1 ? 'persona tiene' : 'personas tienen' }} adelanto por descontar. Si diste otro, anotalo antes.
                @else
                    Si diste un adelanto, anotalo antes.
                @endif
            </p>
        @endif
    </div>
    <a href="{{ $direccion }}" class="{{ $enInicio
        ? 'mt-1 inline-flex min-h-11 items-center font-medium underline'
        : 'inline-flex min-h-11 items-center justify-center whitespace-nowrap rounded-md bg-indigo-600 px-4 text-sm font-semibold text-white hover:bg-indigo-700' }}">{{ $accion }}@if ($accion !== 'Hacer la planilla')<span class="sr-only">: {{ $quincena }}</span>@endif</a>
</section>

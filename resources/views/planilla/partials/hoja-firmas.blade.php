{{-- Hoja grupal para firma · EL FORMATO PRINCIPAL.

     Un renglón por persona, diez por carta. Entraron diez comprimiendo el entorno
     —logo de 13 mm, márgenes de 10, pie de firmas en una fila baja— antes que la
     letra, que es la misma que se aprobó. Cada renglón conserva 17 mm y la columna
     de firma es la más ancha de la hoja.

     Las EXCEPCIONES se leen sin buscarlas: el período particular de quien entró a
     mitad va en su columna, el pago a cuenta lleva recuadro con lo que falta, y una
     fecha de pago distinta de la del encabezado se dice en el renglón.

     Los totales NO se cuadran a la fuerza. Si «total recibido» no coincide con
     importe menos descuentos es porque alguien cobró a cuenta, y esconder esa
     diferencia sería esconder justo lo que hay que revisar. --}}
{{-- Se recibe de quien incluye la parte; si no lo dice, lo dice la planilla. --}}
@php($esBorrador = $esBorrador ?? (isset($planilla) && $planilla->borrador()))
{{-- Vacaciones e indemnización: de una persona, sin quincena ni mes. --}}
@php($deVacaciones = isset($planilla) && $planilla->esVacaciones())
@php($deIndemnizacion = isset($planilla) && $planilla->esIndemnizacion())
{{-- Aguinaldo y Quincena 25: no pagan tiempo. Se nombran con su año, el de la fecha de pago,
     como el concepto del recibo («Aguinaldo 2026», «Quincena 25 2027»), y en vez del período
     dice el año. La columna se deja: la tabla tiene anchos fijos en milímetros. --}}
@php($aguinaldoDe = isset($planilla) && $planilla->esAguinaldoOQuincena25() ? ($planilla->fecha_pago ?? $planilla->hasta)->year : null)
@php($q25 = isset($planilla) && $planilla->clase === 'quincena25')

<div class="hoja-impresa">
    @if ($esBorrador)
        <div class="hi-sello">Borrador<small>no es comprobante de pago</small></div>
    @endif

    {{-- Hecha de nuevo después de anularla, dice su versión: la hoja de la anulada, quizá ya firmada, no se confunde con esta. --}}
    @include('planilla.partials.membrete', [
        'documento' => $deVacaciones ? 'Vacaciones para firma' : ($deIndemnizacion ? \App\Models\Planilla\Planilla::CLASES[$planilla->clase].' para firma'
            : ($aguinaldoDe ? \App\Models\Planilla\Planilla::CLASES[$planilla->clase].' '.$aguinaldoDe.' para firma' : 'Planilla para firma')),
        'folio' => implode('<br>', array_filter([
            implode(' · ', array_filter([
                $aguinaldoDe ? null : e($cabecera['periodo_largo']),
                ($cabecera['vez'] ?? 1) > 1 ? 'versión '.e($cabecera['vez']) : null,
            ])),
            $esBorrador
                ? 'Sin pagar · impresa el '.e($cabecera['hoy'])
                : 'Pagada el '.e($cabecera['fecha_pago'] ?? '—'),
        ])),
        'leyenda' => ($deVacaciones || $deIndemnizacion) && ! $esBorrador ? '' : 'Documento interno',
    ])

    <table class="hi-grupal">
        <thead>
            <tr>
                <th class="izq" style="width:6mm">N.º</th>
                <th class="izq" style="width:46mm">Trabajador</th>
                <th class="izq" style="width:16mm">{{ $deVacaciones ? 'Año de servicio' : ($deIndemnizacion ? 'Tiempo de servicio' : ($aguinaldoDe ? 'Año' : 'Período')) }}</th>
                <th style="width:18mm">Importe</th>
                <th style="width:18mm">Descuento</th>
                <th style="width:26mm">{{ $esBorrador ? 'A pagar' : 'Total recibido' }}</th>
                @unless ($esBorrador)
                    <th class="izq" style="width:66mm">Firma</th>
                @endunless
            </tr>
        </thead>
        <tbody>
            @foreach ($lineas as $i => $l)
                <tr>
                    <td class="n mono">{{ $i + 1 }}</td>
                    <td>
                        <div class="nomg">{{ $l['nombre'] }}</div>
                        @if ($l['dui'])
                            <div class="duig mono">{{ \App\Models\Planilla\PlanillaEmpleado::DOCUMENTO_TIPOS[$l['documento_tipo'] ?? 'dui'] }} {{ $l['dui'] }}</div>
                        @endif
                    </td>
                    <td class="perg mono">{{ $aguinaldoDe ?? $l['periodo'] }}</td>
                    <td class="imp mono">{{ $l['t']['total_ingresos_txt'] }}</td>
                    <td class="imp mono">{{ $l['t']['descuentos'] > 0 ? $l['t']['descuentos_txt'] : '—' }}</td>
                    <td class="imp mono">
                        {{ $esBorrador ? $l['t']['a_pagar_txt'] : $l['pagado_txt'] }}
                        @if (! $esBorrador && $l['parcial'])
                            <span class="marca">Pago parcial<em>faltan {{ $moneda }} {{ $l['pendiente_txt'] }}</em></span>
                        @endif
                        @if (! $esBorrador && $l['fecha_pago_propia'])
                            <span class="aparte mono">pagado el {{ $l['fecha_pago_propia'] }}</span>
                        @endif
                    </td>
                    @unless ($esBorrador)
                        {{-- La celda de la firma. La clase no es decorativa: le da el
                             ancho mínimo para que quepa una rúbrica de verdad. --}}
                        <td class="firma-celda"></td>
                    @endunless
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td></td>
                <td>{{ count($lineas) }} {{ count($lineas) === 1 ? 'trabajador' : 'trabajadores' }}</td>
                <td></td>
                <td class="imp mono">{{ $suma['total_ingresos_txt'] }}</td>
                <td class="imp mono">{{ $suma['descuentos_txt'] }}</td>
                <td class="imp mono">{{ $esBorrador ? $suma['a_pagar_txt'] : $suma['pagado_txt'] }}</td>
                @unless ($esBorrador)
                    <td></td>
                @endunless
            </tr>
        </tfoot>
    </table>

    @unless ($esBorrador)
        <div class="hi-pie">
            <div class="bloque">
                <div class="linea"></div>
                {{-- OJO con pegar una directiva a una palabra: «pago@if» NO se
                     compila —Blade exige que no venga precedida de un carácter de
                     palabra— y en cambio su @endif sí, dejando un endif suelto que
                     rompe la vista entera. Por eso la condición va en su propio
                     bloque y no incrustada en la frase. --}}
                <div class="txt">
                    @if ($entregaron !== '')
                        Entregó el pago · <strong>{{ $entregaron }}</strong>
                        <br><em>según los pagos registrados {{ $deVacaciones || $deIndemnizacion ? 'de este pago' : ($q25 ? 'de esta Quincena 25' : ($aguinaldoDe ? 'de este aguinaldo' : 'de esta quincena')) }}</em>
                    @else
                        Entregó el pago · nombre y firma
                    @endif
                </div>
            </div>
            <div class="bloque">
                <div class="linea"></div>
                <div class="txt">Revisó · nombre y firma</div>
            </div>
        </div>
    @endunless

    <p class="hi-legal">
        @if ($deIndemnizacion)
            Control interno de remuneraciones con importes revisados. Este documento no sustituye
            la Planilla Única. No incluye aguinaldo ni vacaciones proporcionales.
        @elseif ($q25)
            Control interno de remuneraciones con importes revisados.
            La Quincena 25 se paga entera: el sistema no descuenta ISSS, AFP, renta ni ningún otro concepto.
            Este documento no sustituye la Planilla Única.
        @elseif ($aguinaldoDe)
            Control interno de remuneraciones con importes revisados.
            En el aguinaldo el sistema no descuenta ISSS, AFP ni renta.
            Este documento no sustituye la Planilla Única.
        @else
            Control interno de remuneraciones con importes revisados. ISSS, AFP y renta son una
            propuesta del sistema revisada por una persona, y este documento no sustituye la Planilla
            Única. No incluye aporte patronal, indemnización ni horas extra.
        @endif
        @unless ($esBorrador)
            Cada trabajador firma únicamente por el total recibido de su renglón; las diferencias
            entre importe y total recibido están señaladas donde corresponde.
        @else
            Esta planilla todavía no se confirma: no hay obligaciones, no se ha pagado nada y por
            eso no lleva espacio para firmar.
        @endunless
    </p>
</div>

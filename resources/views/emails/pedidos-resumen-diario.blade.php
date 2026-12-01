{{-- El correo diario (de lunes a viernes a las 18:00 y el sábado a las 13:00), para la lista de Configuración › Rutas (Melqui, 25/11/2026: «que ella entienda
     de forma fácil todo»). Tres partes, en este orden: lo que llegó de los vendedores, lo que
     salió de la fábrica (con lo que faltó y por qué) y lo que quedó allá (terminados que
     esperan que los traigan, armando y sin empezar, cada uno con su día); al final, lo
     vendido, como antes. Un renglón corto por pedido, sin N.º ni productos (30/11/2026: «no
     tiene que tener correlativo cada pedido»): los arma ResumenDiarioPedidos::renglones(). Sin
     botón al sistema: la hoja de despacho de cada envío va en el PDF adjunto. Los ceros no se
     dicen; si una parte no tuvo nada, lo dice en una frase. Lo escrito por alguien (sala,
     motivo, vendedor) se escapa también para Markdown mediante $literal. --}}
@php
    // La versión de texto no pasa por markdown: ahí lo escrito va tal cual, sin las barras
    // que lo protegen en el HTML («Súper 2-B», no «Súper 2\-B»). Va antes que todo lo que lo usa.
    if (($message ?? null) instanceof \Illuminate\Mail\TextMessage) {
        $literal = fn (?string $texto) => trim((string) preg_replace('/\s+/u', ' ', (string) $texto));
    }
    $dinero = fn ($n) => ($n < 0 ? '−' : '').'$'.number_format(abs($n), 2);
    $plural = fn (int $n, string $uno, string $varios) => $n === 1 ? '1 '.$uno : $n.' '.$varios;
    $facturas = fn (int $n) => $plural($n, 'factura', 'facturas');
    $ventas = $contenido['ventas'] ?? null;
    $vendedores = $contenido['vendedores'] ?? null;
    // Hasta qué hora cuenta lo de hoy: la del envío diario o, a mano, la hora en que salió.
    $hastaLas = $contenido['hasta_las'] ?? $hora;
    $nombres = fn (array $lista) => implode(', ', array_map($literal, $lista));
    // Los dos PDF, con el nombre con que llegan: «Pedidos del 09-11-2026.pdf» y «Vendedores del …».
    $adjunto = fn (string $que) => \App\Services\Rutas\ResumenDiarioPedidos::adjunto($que, $contenido['fecha']);
    // Un renglón: la sala en negrita y, si hay algo más, dos puntos y lo demás.
    $renglon = fn (string $sala, array $resto) => '**'.$literal($sala).'**'.($resto !== [] ? ': '.$literal(implode(', ', $resto)) : '');
    // Lo que salió: la hora (y el día, si hace falta distinguirlo) y los avisos, en oraciones.
    $salio = fn (array $r) => $renglon($r['sala'], [collect([implode(', ', array_filter([$r['hora'], $r['dia']])), ...$r['avisos']])
        ->filter()->values()->map(fn ($p, $i) => $i === 0 ? $p : ucfirst($p))->join('. ').'.']);
@endphp
<x-mail::documento titulo="Resumen diario">
# Pedidos del {{ $contenido['fecha'] }}

## Llegó de los vendedores

@forelse ($renglones['llego'] as $r)
- {{ $renglon($r['sala'], array_filter([$r['vendedor'], $r['dia']])) }}
@empty
No llegaron pedidos nuevos.
@endforelse

## Salió de la fábrica

@if (! $contenido['salio_algo'])
Hoy no salió ningún pedido.

@endif
@foreach ($renglones['salio'] as $r)
- {{ $salio($r) }}
@endforeach

## Quedó allá

@foreach ($renglones['quedo'] as $grupo => $filas)
### {{ $grupo }}

@foreach ($filas as $r)
- {{ $renglon($r['sala'], [($r['resto'] ? 'el resto del pedido ' : '').$r['dia']]) }}
@endforeach

@endforeach
@if ($renglones['quedo'] === [])
No quedó nada por mandar.

@endif
## Ventas del día

@if ($ventas === null)
**No se pudo calcular lo vendido hoy.** Se puede ver en el sistema, en Ventas.
@elseif ($ventas['nacional']['facturas'] === 0 && $ventas['nacional']['monto'] == 0)
**Hoy no se facturó nada.**
@else
**Vendido hoy hasta {{ $hastaLas }}: {{ $dinero($ventas['nacional']['monto']) }} en {{ $facturas($ventas['nacional']['facturas']) }}.** Sin IVA.
@endif
@if ($ventas !== null && ($ventas['exportacion']['facturas'] > 0 || $ventas['exportacion']['monto'] != 0))

Exportación: {{ $dinero($ventas['exportacion']['monto']) }} en {{ $facturas($ventas['exportacion']['facturas']) }}.
@endif

@if ($vendedores === null)
**No se pudo preparar el PDF «{{ $adjunto('Vendedores') }}».** El día de cada vendedor se puede abrir en el sistema, en su viaje.
@elseif ($vendedores['pdf_fallo'])
**No se pudo adjuntar el PDF «{{ $adjunto('Vendedores') }}».** El día de cada vendedor se puede abrir en el sistema, en su viaje.
@elseif (count($vendedores['adjuntos']) > 0)
El día de cada vendedor va en el PDF adjunto «{{ $adjunto('Vendedores') }}», con lo marcado hasta {{ $hastaLas }}.
@elseif (count($vendedores['fallaron']) === 0)
Hoy ningún vendedor marcó entregas.
@endif
@if ($vendedores !== null && count($vendedores['fallaron']) > 0)

**No se pudo poner en el PDF el día de: {{ $nombres($vendedores['fallaron']) }}.** Se puede abrir en el sistema, en su viaje.
@endif

@foreach ($vendedores['resumenes'] ?? [] as $vendedor)
@php
    $partes = array_filter([
        'Entregas '.$vendedor['entregas'],
        $vendedor['no_se_pudo'] > 0 ? 'No se pudo '.$vendedor['no_se_pudo'] : null,
        'Cobrado '.$dinero($vendedor['cobrado'] / 100),
        $vendedor['quedan'] != 0 ? 'Quedan recibidos '.$dinero($vendedor['quedan'] / 100) : null,
        $vendedor['portal'] != 0 ? 'Cobro por el portal '.$dinero($vendedor['portal'] / 100) : null,
    ]);
@endphp
- **{{ $literal($vendedor['nombre']) }}**: {{ implode(' · ', $partes) }}
@endforeach

@foreach ($vendedores['cuentas_fallaron'] ?? [] as $nombre)
No se pudo calcular el día de {{ $literal($nombre) }}.

@endforeach
{{-- Cada PDF con el nombre con que llega (30/11/2026: solo dos, «Pedidos del …» y «Vendedores
     del …»), igual en el aviso y en la nota, para saber cuál abrir. El detalle de lo que
     salió va en la hoja de despacho de cada envío; sin envíos, el PDF es el mismo resumen. --}}
@if ($contenido['fabrica_pdf_fallo'] ?? false)
**No se pudo adjuntar el PDF «{{ $adjunto('Pedidos') }}».**

@endif
<x-slot:subcopy>
@if ($contenido['salas'] !== [] && ! ($contenido['fabrica_pdf_fallo'] ?? false))
@if (($contenido['envios_ids'] ?? []) !== [])
La hoja de despacho de cada envío, con sus productos, va en el PDF adjunto «{{ $adjunto('Pedidos') }}».
@else
El mismo resumen va en el PDF adjunto «{{ $adjunto('Pedidos') }}».
@endif

@endif
Este resumen llega {{ $cuando }}. Los correos que lo reciben se cambian en **Configuración › Rutas**.
</x-slot:subcopy>
</x-mail::documento>

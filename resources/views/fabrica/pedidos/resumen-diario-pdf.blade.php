<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Pedidos del {{ $contenido['fecha'] }}</title>
    {{-- El PDF del correo de las 18:00 (ResumenDiarioPedidos). Primero el resumen, con las mismas
         tres partes del correo, en el mismo orden (Melqui, 25/11/2026) y con los mismos renglones
         cortos, sin N.º ni productos (30/11/2026; ResumenDiarioPedidos::renglones()): lo que llegó
         de los vendedores, lo que salió de la fábrica (con lo que faltó y por qué) y lo que quedó
         allá (terminados, que esperan que los traigan, armando y sin empezar). Después, la hoja de
         despacho de cada envío, una por página, con todo su detalle. Si una parte no tuvo nada,
         una frase. Con el verde de los papeles de pedidos (docs/GUIA_PANTALLAS.md, «Documentos
         impresos»). --}}
    <style>
        @include('fabrica.pedidos._estilos-despacho')
        /* DomPDF: sin padding de pantalla; cada despacho comienza en una página. */
        body { padding: 0; }
        .pagina-nueva { page-break-before: always; }
        .hoja { max-width: none; }
        .head, .sec { page-break-inside: avoid; }
        h2.parte { margin-top: 1.6em; font-size: 1.25em; border-bottom: 2px solid #2F6B4E; padding-bottom: .2em; }
        h3 { margin: 1.1em 0 .35em; font-size: .85em; letter-spacing: .6px; text-transform: uppercase; color: #4A4F58; }
        .vacio { margin: .4em 0 0; color: #4A4F58; }
        .items td.sala { font-weight: bold; width: 40%; }
        .items td.num { white-space: nowrap; width: 18%; }
    </style>
</head>
<body>
@php
    // Los avisos de lo que salió, en oraciones: «Faltó 1 producto: no había. Lo que faltó ya no va: …».
    $avisos = fn (array $r) => $r['avisos'] === [] ? '' : collect($r['avisos'])->map(fn ($a) => ucfirst($a))->join('. ').'.';
@endphp
<main class="hoja">
    <x-documento.encabezado :empresa="$empresa" :logo="$logo" detalle="Pedidos · resumen del día"
        etiqueta="Documento interno de pedidos" titulo="RESUMEN DE PEDIDOS">
        <tr class="key"><td class="k">Fecha</td><td class="v">{{ $contenido['fecha'] }}</td></tr>
    </x-documento.encabezado>

    <h2 class="parte">Llegó de los vendedores</h2>
    @if ($renglones['llego'] === [])
        <p class="vacio">No llegaron pedidos nuevos.</p>
    @else
        <table class="items">
            <thead><tr>
                <th>Sala</th>
                <th>Vendedor</th>
            </tr></thead>
            <tbody>
            @foreach ($renglones['llego'] as $r)
                <tr><td class="sala">{{ $r['sala'] }}</td>
                    <td>{{ implode(', ', array_filter([$r['vendedor'], $r['dia']])) ?: '—' }}</td></tr>
            @endforeach
            </tbody>
        </table>
    @endif

    <h2 class="parte">Salió de la fábrica</h2>
    @if (! $contenido['salio_algo'])
        <p class="vacio">Hoy no salió ningún pedido.</p>
    @endif
    @if ($renglones['salio'] !== [])
        <table class="items">
            <thead><tr>
                <th>Sala</th>
                <th>Hora</th>
                <th>Qué faltó y por qué</th>
            </tr></thead>
            <tbody>
            @foreach ($renglones['salio'] as $r)
                <tr><td class="sala">{{ $r['sala'] }}</td>
                    <td class="num">{{ implode(', ', array_filter([$r['hora'], $r['dia']])) ?: '—' }}</td>
                    <td>{{ $avisos($r) }}</td></tr>
            @endforeach
            </tbody>
        </table>
    @endif
    @if (count($hojas) > 0)
        <p class="nota">La hoja de despacho de cada envío va después, una por página.</p>
    @endif

    <h2 class="parte">Quedó allá</h2>
    @foreach ($renglones['quedo'] as $grupo => $filas)
        <h3>{{ $grupo }}</h3>
        <table class="items">
            <thead><tr>
                <th>Sala</th>
                <th>Del</th>
            </tr></thead>
            <tbody>
            @foreach ($filas as $r)
                <tr><td class="sala">{{ $r['sala'] }}</td>
                    <td>{{ $r['fecha'] }}@if ($r['resto']) (el resto)@endif</td></tr>
            @endforeach
            </tbody>
        </table>
    @endforeach
    @if ($renglones['quedo'] === [])
        <p class="vacio">No quedó nada por mandar.</p>
    @endif
</main>

@foreach ($hojas as $hoja)
    <div class="pagina-nueva">
    @if ($hoja['web'])
        @php
            $pedido = $hoja['pedido'];
            $web = $pedido->pedidoWeb;
            $nombres = collect($web->lineas ?? [])->pluck('nombre', 'producto');
        @endphp
        <x-documento.encabezado :empresa="$empresa" :logo="$logo" detalle="Pedidos web"
            etiqueta="Documento interno de pedidos" titulo="HOJA DE DESPACHO" />
        <h2>{{ $pedido->nombreSala() }}</h2>
        <p>Pedido {{ $web->codigo }} · {{ collect($web->cajitas_detalle ?? [])->sum(fn ($c) => $c['cantidad'] ?? 1) }} cajitas</p>
        @foreach ($web->cajitas_detalle ?? [] as $cajita)
            <h2>Cajita {{ $cajita['n'] ?? $loop->iteration }} · {{ $cajita['cantidad'] ?? 1 }} cajitas</h2>
            <ul>
            @foreach ($cajita['contenido'] ?? [] as $producto => $cantidad)
                <li>{{ $nombres[$producto] ?? 'Producto sin nombre' }}: {{ $cantidad }}</li>
            @endforeach
            </ul>
        @endforeach
    @else
        @include('fabrica.pedidos._hoja-despacho', $hoja)
    @endif
    </div>
@endforeach
</body>
</html>

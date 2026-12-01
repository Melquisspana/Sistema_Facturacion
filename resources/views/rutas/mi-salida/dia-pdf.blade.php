{{-- PDF del día del vendedor (maqueta del 10/11/2026): lo entregado, lo que no se pudo, lo
     cobrado y sus gastos, con el efectivo que entrega. Es el control del viaje: lo firman
     quien entrega y quien recibe. Lo baja el vendedor en «Terminar el día» y la oficina en
     Viajes, con una sola hoja. El correo diario lleva en un solo PDF, «Vendedores del día»
     (30/11/2026), la hoja de cada vendedor, cada una desde una página nueva. La hoja es
     _dia-pdf-hoja; acá van los estilos, que son los mismos para una o para varias.

     Forma (12/11/2026, pedido del dueño): la de los documentos impresos (docs/GUIA_PANTALLAS.md,
     «Documentos impresos»), como el PDF del CCF y la hoja de despacho de la fábrica, con el
     acento AZUL PIZARRA y «RESUMEN DEL DÍA» con «No es factura · Sin valor tributario» en el
     recuadro. Lo común sale de components/documento. Se lee igual en blanco y negro: nada se
     dice solo con color. Hoja carta vertical. DomPDF: sin flex ni grid, todo con tablas.

     Variables: $titulo y $hojas (el HTML de cada hoja, DiaVendedor::hoja()). --}}
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>{{ $titulo }}</title>
<style>
    <x-documento.estilos acento="pizarra" />

    @page { size: letter portrait; margin: 26px 30px; }
    body { font-size: 10px; }
    /* Los totales en cajitas de borde fino, como los del CCF (separadas con padding: DomPDF no corre márgenes negativos). */
    .datos { margin: 10px 0 4px; }
    .datos td { width: 25%; padding: 0 3px; vertical-align: top; }
    .datos td:first-child { padding-left: 0; }
    .datos td:last-child { padding-right: 0; }
    .datos.tres td { width: 33.33%; }
    .caja { background: #FAFBFC; border: 1px solid #C9CDD4; border-radius: 5px; padding: 7px 10px; }
    .caja.clave { background: #2B4A6F; border-color: #2B4A6F; }
    .caja.clave .etiqueta, .caja.clave .valor { color: #fff; }
    .etiqueta { display: block; font-size: 7.5px; color: #6B7280; text-transform: uppercase; letter-spacing: .8px; }
    .valor { display: block; font-size: 14px; font-weight: bold; color: #20242C; margin-top: 2px; }
    .items tr.par td { background: #F8F9FA; }
    .items td.mono { font-size: 8.5px; }
    .num, .items th.num { text-align: right; white-space: nowrap; }
    .total td { font-weight: bold; border-top: 1.5px solid #2B4A6F; }
    .marca { display: inline-block; border: 1px solid; border-radius: 3px; padding: 0 4px; font-weight: bold; }
    .ok { color: #235C42; background: #EEF5F0; border-color: #2F6B4E; }
    .no { color: #8A2440; background: #FBEDF0; border-color: #B0334F; }
    .aviso { color: #7A4A0C; }
    .vacio { color: #6B7280; padding: 8px 6px; }
    /* Con varias hojas, cada una desde una página nueva. */
    .pagina-nueva { page-break-before: always; }
</style>
</head>
<body>
@foreach ($hojas as $hoja)
<div @class(['pagina-nueva' => ! $loop->first])>
{!! $hoja !!}
</div>
@endforeach
</body>
</html>

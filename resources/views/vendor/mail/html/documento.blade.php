@props(['titulo'])
{{-- Como mail::message, pero con el encabezado de la empresa: el nombre de la empresa y, debajo,
     el nombre del correo en el rojo de la marca. Va con el tema «documento»
     (themes/documento.css). Hoy lo usa solo el resumen diario de pedidos.
     Sin logo (Melqui, 30/11/2026): incrustado, el correo lo mostraba como una imagen adjunta
     más; lo único adjunto es el PDF del día, que sí lleva el logo. --}}
@php
    $empresa = \App\Support\NombreEmpresa::actual();
@endphp
<x-mail::layout>
{{-- En el celular, menos margen alrededor. --}}
<x-slot:head>
<style>
@media only screen and (max-width: 600px) {
.doc-header { padding: 20px 16px 12px !important; }
.doc-head { width: 100% !important; }
.content-cell { padding: 20px !important; }
}
</style>
</x-slot:head>

{{-- Header --}}
<x-slot:header>
<tr>
<td class="doc-header">
<table class="doc-head" align="center" width="600" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td class="doc-emisor">
<span class="doc-razon">{{ $empresa }}</span><br>
<span class="doc-ttl">{{ $titulo }}</span>
</td>
</tr>
</table>
</td>
</tr>
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy: las notas del final, más chicas y en gris (como mail::message). --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
© {{ date('Y') }} {{ $empresa }}. {{ __('All rights reserved.') }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>

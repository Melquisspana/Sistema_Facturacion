@props(['titulo'])
{{-- Como mail::message, pero con el encabezado de la empresa: el logo como un sello, el nombre
     de la empresa y, debajo, el nombre del correo en el rojo de la marca. Va con el tema
     «documento» (themes/documento.css). Lo usan el resumen diario de pedidos y el recordatorio
     de la planilla.
     El logo va por su dirección, `mail.logo_url` (MAIL_LOGO_URL en el .env; Melqui,
     30/11/2026): un PNG de 216×216 con su círculo blanco, que se ve igual en el modo oscuro de
     Gmail, publicado por la página web. Nunca incrustado ni adjunto: incrustado (cid:) llegaba
     como una imagen adjunta más; lo único adjunto es el PDF del día. Sin dirección, o si no
     es https, sale solo el nombre. --}}
@php
    $empresa = \App\Support\NombreEmpresa::actual();
    $logo = config('mail.logo_url');
    $logo = is_string($logo) && strtolower((string) parse_url($logo, PHP_URL_SCHEME)) === 'https'
        && filter_var($logo, FILTER_VALIDATE_URL) !== false ? $logo : null;
@endphp
<x-mail::layout>
{{-- En el celular, menos margen alrededor. Solo eso: el ancho ya es fluido en los estilos en
     línea (themes/documento.css), porque algunos Gmail no leen el @media. --}}
<x-slot:head>
<style>
@media only screen and (max-width: 600px) {
.doc-header { padding: 20px 16px 12px !important; }
.content-cell { padding: 20px !important; }
}
</style>
</x-slot:head>

{{-- Header --}}
<x-slot:header>
<tr>
<td class="doc-header">
<table class="doc-head" align="center" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
@if ($logo)
{{-- 72 px y no menos: a 64 o menos, el modo oscuro de Gmail para Android lo toma por ícono y lo invierte. --}}
<td class="doc-logo-cell" width="72"><img src="{{ $logo }}" class="doc-logo" width="72" height="72" alt="Logo de {{ $empresa }}"></td>
@endif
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

{{-- El recordatorio de la planilla: uno por quincena, dos días de trabajo antes de pagar. Solo
     cantidades, nunca nombres ni importes. El botón va a Planillas, donde la tarjeta «la que
     toca» dice cómo está en el momento de abrirlo. --}}
<x-mail::documento titulo="Planilla">
# {{ $nombre }}

{{ $cuando }} la planilla {{ $dias }}.
@if ($aMedias)
Quedó a medias: falta terminarla.
@endif

@if ($anterior)
También falta la de la {{ lcfirst($anterior) }}: hacé esa primero.

@endif
@if ($conAdelanto > 0)
{{ $conAdelanto }} {{ $conAdelanto === 1 ? 'persona tiene' : 'personas tienen' }} adelanto por descontar. Si diste otro, anotalo antes.
@else
Si diste un adelanto, anotalo antes.
@endif

<x-mail::button :url="route('planilla.index')">
Hacer la planilla
</x-mail::button>

<x-slot:subcopy>
Llega una vez por quincena. Los correos que lo reciben se cambian en **Configuración › Módulos › Avisos de fallas**.
</x-slot:subcopy>
</x-mail::documento>

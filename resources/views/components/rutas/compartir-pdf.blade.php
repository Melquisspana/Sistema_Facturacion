@props(['url', 'archivo', 'titulo', 'que'])

{{-- «Ver PDF» y «Compartir» de un PDF, para el teléfono: los dos botones del mismo ancho y sus
     avisos. Nació en Clientes (28/11/2026); desde el 03/12/2026 lo usan también «Por entregar»
     (cada CCF) y «Mi salida» (el PDF del día, el de hoy y el de cada día anterior). En el iPhone,
     sobre todo con el sistema instalado como app, un PDF que se descarga se abre a pantalla
     completa sin forma de guardarlo, mandarlo ni volver (Melqui, 03/12/2026). Por eso:

     - «Ver PDF» lo abre en una ventana aparte (target="_blank"), que en el iPhone trae su botón
       de compartir y se cierra para volver. La ruta responde `inline`, no como adjunto.
     - «Compartir» baja el PDF de la misma ruta y abre el menú de compartir del aparato
       (navigator.share con el archivo: Guardar en Archivos, Drive, WhatsApp). No solo en el
       iPhone: Chrome en Android y Chrome o Edge en la computadora también comparten archivos y
       abren su menú. Solo donde no se puede compartir (Firefox, por ejemplo) lo descarga.

     Alpine escrito acá (el JS de producción no se recompila), registrado una sola vez por página
     (@once). El <script> queda en el cuerpo y corre mientras se lee la página, antes que app.js
     (módulo, diferido), así que `alpine:init` se escucha antes de que Alpine arranque. Si el
     teléfono ya no deja compartir después de bajarlo (Safari pide el toque fresco), el archivo
     queda listo y se pide tocar otra vez. Si se cerró la sesión (401) lo dice; si el PDF ya no
     está o la ruta redirige (un día que ya no se puede abrir), pide recargar y la página dice
     por qué; sin señal, también lo dice. Los avisos van en cajas que siempre están (role="alert" el error,
     role="status" el «tocá otra vez»), así el lector de pantalla los lee al cambiar. Sin
     JavaScript «Compartir» no se ve (x-cloak) y «Ver PDF» anda igual.

     Props: $url (la ruta del PDF), $archivo (el nombre del archivo que se comparte), $titulo
     (el del menú de compartir) y $que (lo que oye el lector de pantalla: «Ver PDF del …»,
     «Compartir el …»). Las clases de afuera (el margen) van en la caja. Botones: el secundario
     de la guía; en modo oscuro, app.css pasa esos colores al tono oscuro. --}}
@php
    $secundario = 'inline-flex min-h-11 items-center justify-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50';
@endphp
<div {{ $attributes }} x-data="compartirPdf(@js($url), @js($archivo), @js($titulo))">
    <div class="grid grid-cols-2 gap-2">
        <a href="{{ $url }}" target="_blank" rel="noopener" class="{{ $secundario }}">Ver PDF<span class="sr-only"> del {{ $que }}</span></a>
        <button type="button" x-cloak @click="compartir()" :disabled="ocupado" :aria-busy="ocupado ? 'true' : 'false'" class="{{ $secundario }}">
            <span x-text="ocupado ? 'Preparando…' : 'Compartir'">Compartir</span><span class="sr-only"> el {{ $que }}</span>
        </button>
    </div>
    <div role="alert"><p x-cloak x-show="error" x-text="error" class="mt-2 text-sm text-red-600"></p></div>
    <div role="status"><p x-cloak x-show="listo" x-text="listo" class="mt-2 text-sm text-gray-600"></p></div>
</div>

@once
    <script>
        document.addEventListener('alpine:init', () => {
            Alpine.data('compartirPdf', (url, nombre, titulo) => ({
                archivo: null,
                ocupado: false,
                error: '',
                listo: '',
                async compartir() {
                    if (this.ocupado) return;
                    this.error = '';
                    this.listo = '';
                    if (this.archivo) { this.mandar(); return; }
                    this.ocupado = true;
                    try {
                        let respuesta;
                        try {
                            {{-- Como version-nueva: con X-Requested-With, la sesión cerrada contesta 401 en
                                 vez de mandar a la página de entrar; y sin seguir redirecciones, porque la de
                                 un día que ya no se puede abrir lleva el motivo para la página y seguirla lo gastaría. --}}
                            respuesta = await fetch(url, { credentials: 'same-origin', redirect: 'manual', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                        } catch (sinSenal) {
                            this.error = 'No se pudo traer el PDF. Revisá la señal y probá de nuevo.';
                            return;
                        }
                        if ([401, 403, 419].includes(respuesta.status)) {
                            this.error = 'Se cerró la sesión. Volvé a entrar y probá de nuevo.';
                            return;
                        }
                        {{-- Una redirección o algo que no es el PDF nunca se comparte; al recargar, la página dice por qué. --}}
                        if (respuesta.type === 'opaqueredirect' || ! respuesta.ok || ! (respuesta.headers.get('Content-Type') || '').includes('pdf')) {
                            this.error = 'Ese PDF ya no está. Recargá la página.';
                            return;
                        }
                        this.archivo = new File([await respuesta.blob()], nombre, { type: 'application/pdf' });
                    } catch (error) {
                        this.error = 'No se pudo traer el PDF. Revisá la señal y probá de nuevo.';
                        return;
                    } finally {
                        this.ocupado = false;
                    }
                    this.mandar();
                },
                {{-- El menú de compartir del teléfono; donde no hay, se descarga. --}}
                mandar() {
                    if (navigator.canShare && navigator.canShare({ files: [this.archivo] })) {
                        navigator.share({ files: [this.archivo], title: titulo }).catch((error) => {
                            {{-- Cerró el menú (AbortError) o ya había uno abierto (InvalidStateError): no se baja nada. --}}
                            if (error.name === 'NotAllowedError') this.listo = 'El PDF ya está listo: tocá «Compartir» otra vez.';
                            else if (error.name !== 'AbortError' && error.name !== 'InvalidStateError') this.bajar();
                        });
                    } else {
                        this.bajar();
                    }
                },
                bajar() {
                    const enlace = document.createElement('a');
                    enlace.href = URL.createObjectURL(this.archivo);
                    enlace.download = this.archivo.name;
                    document.body.appendChild(enlace);
                    enlace.click();
                    enlace.remove();
                    setTimeout(() => URL.revokeObjectURL(enlace.href), 60000);
                },
            }));
        });
    </script>
@endonce

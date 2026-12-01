{{-- La app del teléfono se pone al día sola (aprobado por Melqui el 30/11/2026). En el celular la
     app instalada queda abierta días y, después de una subida, seguía mostrando el HTML y el CSS
     de antes hasta cerrarla del todo.

     Al volver a la app (la pantalla vuelve a verse, o «atrás» la trae de la memoria) se pregunta
     a /version, como mucho una vez por minuto, y se compara con el <meta name="app-version"> del
     layout. Si cambió, se recarga sola; si la persona había tocado algo sin mandar (un campo, o un
     botón dentro de un formulario), no se recarga: aparece arriba el aviso con «Actualizar». Sin
     señal, sin sesión o con cualquier otra respuesta, no pasa nada. El aviso sin internet
     (public/sw-contingencia.js) solo atiende navegaciones: esta pregunta no pasa por él.

     Escrito acá y no en resources/js: el JS de producción no se recompila. Sin consultas: la
     versión sale de la configuración (App\Support\VersionSistema). Lo incluyen layouts/app y
     layouts/vendedor; el de invitado no, porque sin sesión /version no contesta. --}}
<div id="version-nueva" role="status">
    <template>
        {{-- Fondo blanco (ink en oscuro) debajo del ámbar, que en oscuro es transparente: el aviso
             queda fijo encima de la página y no se tiene que ver lo de abajo. --}}
        <div class="fixed inset-x-0 top-0 z-50 bg-white shadow-md">
            <div class="border-b border-amber-300 bg-amber-50 text-amber-800">
                <div class="mx-auto flex max-w-3xl items-center gap-3 px-4 py-2">
                    <p class="min-w-0 flex-1 text-sm font-semibold">Hay una versión nueva: tocá para actualizar</p>
                    <button type="button" data-actualizar class="inline-flex min-h-11 shrink-0 items-center justify-center rounded-md bg-indigo-600 px-4 text-sm font-semibold text-white hover:bg-indigo-700">Actualizar</button>
                </div>
            </div>
        </div>
    </template>
</div>
<script>
(() => {
    const meta = document.querySelector('meta[name="app-version"]');
    const zona = document.getElementById('version-nueva');
    const actual = meta ? meta.content : '';
    if (! actual || ! zona || ! window.fetch) return;

    // La página recién cargada ya es la última versión: la primera pregunta, pasado un minuto.
    const CADA_MS = 60 * 1000;
    let ultima = Date.now();
    let preguntando = false;
    let nueva = false;

    // Algo sin mandar: un campo que cambió la persona (no un script, como el borrador que se
    // recupera en Sacar pedido) o un botón dentro de un formulario (sumar, recuperar…).
    let tocado = false;
    const tocar = (evento) => {
        const el = evento.target;
        if (! evento.isTrusted || ! (el instanceof Element)) return;
        if (evento.type !== 'click' || el.closest('form button[type="button"]')) tocado = true;
    };
    ['input', 'change', 'click'].forEach((tipo) => document.addEventListener(tipo, tocar, true));

    const avisar = () => {
        zona.appendChild(zona.querySelector('template').content.cloneNode(true));
        zona.querySelector('[data-actualizar]').addEventListener('click', () => location.reload());
    };

    const preguntar = async (reintento) => {
        if (nueva || preguntando || document.visibilityState !== 'visible' || Date.now() - ultima < CADA_MS) return;
        preguntando = true;
        try {
            const respuesta = await fetch('/version', {
                cache: 'no-store',
                credentials: 'same-origin',
                redirect: 'manual',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            ultima = Date.now();
            if (! respuesta.ok || ! (respuesta.headers.get('Content-Type') || '').includes('application/json')) return;
            const datos = await respuesta.json();
            const version = datos && datos.version;
            if (typeof version !== 'string' || version === '' || version === actual) return;
            nueva = true;
            if (tocado) avisar(); else location.reload();
        } catch (error) {
            // Sin señal, en silencio. Al volver del segundo plano el teléfono tarda en despertar la
            // conexión y el primer intento puede fallar aunque haya señal: uno más a los 2 segundos.
            if (! reintento) setTimeout(() => preguntar(true), 2000);
        } finally {
            preguntando = false;
        }
    };

    document.addEventListener('visibilitychange', () => preguntar(false));
    window.addEventListener('pageshow', (evento) => { if (evento.persisted) preguntar(false); });
})();
</script>

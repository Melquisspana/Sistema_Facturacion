<script>
(() => {
    const workerPath = '/sw-contingencia.js';
    const cleanup = async () => {
        if ('serviceWorker' in navigator) {
            const registrations = await navigator.serviceWorker.getRegistrations();
            await Promise.all(registrations.filter((registration) =>
                [registration.installing, registration.waiting, registration.active].some((worker) =>
                    worker && new URL(worker.scriptURL).pathname === workerPath))
                .map((registration) => registration.unregister()));
        }
        if ('caches' in window) {
            const names = await caches.keys();
            await Promise.all(names.filter((name) => name.startsWith('sin-internet-'))
                .map((name) => caches.delete(name)));
        }
    };

    document.addEventListener('submit', async (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || form.method.toLowerCase() !== 'post'
            || !['/logout', '/logout-completo'].includes(new URL(form.action).pathname)) return;
        event.preventDefault();
        // Un segundo toque mientras sale no manda otro cierre (con el token ya vencido).
        if (form.dataset.saliendo) return;
        form.dataset.saliendo = '1';
        // Anota la hora de salida, para todas las pestañas: «atrás» pide de nuevo las pantallas de antes (layouts/partials/salio-atras).
        try { localStorage.setItem('dlg-salio', String(Date.now())); } catch (error) {}
        try { await cleanup(); } catch (error) { console.warn('No se pudo limpiar el aviso sin internet', error); }
        HTMLFormElement.prototype.submit.call(form);
    }, true);

    @if (auth()->check() && config('dte.contingencia.enabled'))
        if ('serviceWorker' in navigator) {
            // El aviso guardado cambia si ve la red del local (la oficina sí, el vendedor no). Si le
            // cambian el rol sin salir, la dirección cambia y el teléfono lo guarda de nuevo.
            navigator.serviceWorker.register(workerPath + '?red={{ auth()->user()->veRedDelLocal() ? 1 : 0 }}', { scope: '/' })
                .catch((error) => console.warn('No se pudo registrar el aviso sin internet', error));
        }
    @else
        cleanup().catch((error) => console.warn('No se pudo limpiar el aviso sin internet', error));
    @endif
})();
</script>

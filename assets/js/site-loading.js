/* Indicador "Em Processamento..." para as páginas do cliente. Uso: SiteLoading.start() / SiteLoading.stop() */
(() => {
    'use strict';
    let busy = 0;
    let shownAt = 0;
    let timer = 0;
    const MIN_MS = 450;

    const overlay = document.createElement('div');
    overlay.className = 'site-loading';
    overlay.setAttribute('role', 'status');
    overlay.setAttribute('aria-live', 'polite');
    const spinner = document.createElement('span');
    spinner.className = 'site-loading-spinner';
    spinner.setAttribute('aria-hidden', 'true');
    const label = document.createElement('span');
    label.textContent = 'Em Processamento...';
    overlay.append(spinner, label);
    document.body.append(overlay);

    const render = () => overlay.classList.toggle('is-visible', busy > 0);

    window.SiteLoading = {
        start() { window.clearTimeout(timer); if (busy === 0) shownAt = Date.now(); busy += 1; render(); },
        stop() {
            busy = Math.max(0, busy - 1);
            if (busy > 0) return;
            window.clearTimeout(timer);
            timer = window.setTimeout(render, Math.max(0, MIN_MS - (Date.now() - shownAt)));
        },
    };

    // Formulário de consulta do código de rastreio (navegação normal)
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (form instanceof HTMLFormElement && !event.defaultPrevented && form.method.toLowerCase() === 'get') window.SiteLoading.start();
    });
    window.addEventListener('pageshow', (event) => { if (event.persisted) { busy = 0; render(); } });
})();

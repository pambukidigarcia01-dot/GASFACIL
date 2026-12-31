/* Indicador global "Em Processamento..." (pílula + barra no topo).
   Uso: AdminLoading.start() / AdminLoading.stop(); AdminLoading.quiet(true|false) mostra só a barra. */
(() => {
    'use strict';

    const MIN_VISIBLE_MS = 450;
    let busy = 0;
    let quietBusy = 0;
    let shownAt = 0;
    let hideTimer = 0;

    const pill = document.createElement('div');
    pill.className = 'admin-loading';
    pill.setAttribute('role', 'status');
    pill.setAttribute('aria-live', 'polite');
    const spinner = document.createElement('span');
    spinner.className = 'admin-loading-spinner';
    spinner.setAttribute('aria-hidden', 'true');
    const label = document.createElement('span');
    label.textContent = 'Em Processamento...';
    pill.append(spinner, label);

    const bar = document.createElement('div');
    bar.className = 'admin-loading-bar';
    bar.setAttribute('aria-hidden', 'true');
    document.body.append(bar, pill);

    function render() {
        const loud = busy > 0;
        const any = loud || quietBusy > 0;
        pill.classList.toggle('is-visible', loud);
        bar.classList.toggle('is-visible', any);
        document.documentElement.toggleAttribute('aria-busy', any);
    }

    function start() {
        window.clearTimeout(hideTimer);
        if (busy === 0) shownAt = Date.now();
        busy += 1;
        render();
    }

    function stop() {
        busy = Math.max(0, busy - 1);
        if (busy > 0) return;
        // Mantém visível o mínimo necessário para não "piscar"
        const wait = Math.max(0, MIN_VISIBLE_MS - (Date.now() - shownAt));
        window.clearTimeout(hideTimer);
        hideTimer = window.setTimeout(render, wait);
    }

    function quiet(on) {
        quietBusy = Math.max(0, quietBusy + (on ? 1 : -1));
        render();
    }

    window.AdminLoading = { start, stop, quiet };

    // Fim do carregamento inicial da página
    document.documentElement.classList.remove('is-booting');
    document.body.classList.remove('is-booting');

    // Qualquer formulário: mostra o indicador e impede envio duplicado
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || event.defaultPrevented) return;
        start();
        window.setTimeout(() => {
            form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach((button) => {
                button.classList.add('is-busy');
                button.disabled = true;
            });
        }, 0);
    });

    // Links que saem da página (ex.: Sair)
    document.addEventListener('click', (event) => {
        const link = event.target.closest('a[href]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey) return;
        if (link.target === '_blank' || link.hasAttribute('data-tab-link') || link.getAttribute('href').startsWith('#')) return;
        start();
    });

    // Voltar pelo histórico (cache do navegador): limpa o estado
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        busy = 0; quietBusy = 0;
        render();
        document.querySelectorAll('button.is-busy').forEach((button) => { button.classList.remove('is-busy'); button.disabled = false; });
    });
})();

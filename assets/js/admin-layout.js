/* Barra lateral, abas, filtros de pedidos e persistência da aba nos formulários. */
(() => {
    'use strict';

    const panels = Array.from(document.querySelectorAll('[data-tab]'));
    const links = Array.from(document.querySelectorAll('[data-tab-link]'));
    const titleEl = document.getElementById('admin-page-title');
    const sidebar = document.getElementById('admin-sidebar');
    const backdrop = document.getElementById('sidebar-backdrop');
    const toggle = document.getElementById('sidebar-toggle');
    const titles = {};
    document.querySelectorAll('.sidebar-link').forEach((link) => {
        titles[link.dataset.tabLink] = link.querySelector('span').textContent.trim();
    });
    const valid = new Set(Object.keys(titles));

    function closeSidebar() {
        if (!sidebar) return;
        sidebar.classList.remove('is-open');
        if (backdrop) backdrop.hidden = true;
        if (toggle) { toggle.setAttribute('aria-expanded', 'false'); }
    }

    function showTab(tab, push) {
        if (!valid.has(tab)) tab = 'dashboard';
        panels.forEach((panel) => panel.classList.toggle('is-active', panel.dataset.tab === tab));
        document.querySelectorAll('.sidebar-link').forEach((link) => {
            const active = link.dataset.tabLink === tab;
            link.classList.toggle('is-active', active);
            if (active) link.setAttribute('aria-current', 'page'); else link.removeAttribute('aria-current');
        });
        if (titleEl) titleEl.textContent = titles[tab];
        document.title = `${titles[tab]} — Painel Admin — GÁS FACIL`;
        if (push) history.pushState({ tab }, '', `?tab=${tab}`);
        window.scrollTo({ top: 0 });
        closeSidebar();
        document.dispatchEvent(new CustomEvent('admin:tabchange', { detail: { tab } }));
    }

    links.forEach((link) => {
        link.addEventListener('click', (event) => {
            if (event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) return;
            event.preventDefault();
            showTab(link.dataset.tabLink, true);
        });
    });
    window.addEventListener('popstate', (event) => {
        const tab = (event.state && event.state.tab) || new URLSearchParams(location.search).get('tab') || 'dashboard';
        showTab(tab, false);
    });
    const initial = new URLSearchParams(location.search).get('tab');
    history.replaceState({ tab: valid.has(initial) ? initial : (document.querySelector('.sidebar-link.is-active')?.dataset.tabLink || 'dashboard') }, '');

    // Mantém a aba ao enviar qualquer formulário
    document.querySelectorAll('form[method="post"]').forEach((form) => {
        form.addEventListener('submit', () => {
            const panel = form.closest('[data-tab]');
            if (!panel) return;
            let input = form.querySelector('input[name="tab"]');
            if (!input) {
                input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'tab';
                form.appendChild(input);
            }
            input.value = panel.dataset.tab;
        });
    });

    // Menu lateral no celular
    if (toggle && sidebar) {
        toggle.addEventListener('click', () => {
            const open = !sidebar.classList.contains('is-open');
            sidebar.classList.toggle('is-open', open);
            if (backdrop) backdrop.hidden = !open;
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        if (backdrop) backdrop.addEventListener('click', closeSidebar);
        document.addEventListener('keydown', (event) => { if (event.key === 'Escape') closeSidebar(); });
    }

    // Filtros de pedidos por estado
    const list = document.querySelector('.orders-list');
    const cards = list ? Array.from(list.querySelectorAll('.order-card[data-status]')) : [];
    const dataEl = document.getElementById('dash-data');
    if (list && cards.length && dataEl) {
        let labels = {};
        try { labels = JSON.parse(dataEl.textContent).statusLabels || {}; } catch { labels = {}; }
        const counts = {};
        cards.forEach((card) => { counts[card.dataset.status] = (counts[card.dataset.status] || 0) + 1; });
        const bar = document.createElement('div');
        bar.className = 'order-filters';
        bar.setAttribute('role', 'group');
        bar.setAttribute('aria-label', 'Filtrar pedidos por estado');
        const make = (key, label, count) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.dataset.filter = key;
            button.append(document.createTextNode(label));
            const badge = document.createElement('b');
            badge.textContent = String(count);
            button.append(badge);
            return button;
        };
        bar.append(make('all', 'Todos', cards.length));
        Object.keys(labels).forEach((key) => { if (counts[key]) bar.append(make(key, labels[key], counts[key])); });
        bar.querySelector('button').classList.add('is-active');
        bar.addEventListener('click', (event) => {
            const button = event.target.closest('button[data-filter]');
            if (!button) return;
            bar.querySelectorAll('button').forEach((b) => b.classList.toggle('is-active', b === button));
            cards.forEach((card) => card.classList.toggle('is-filtered-out', button.dataset.filter !== 'all' && card.dataset.status !== button.dataset.filter));
        });
        list.parentNode.insertBefore(bar, list);
    }
})();

/* Interruptor das formas de pagamento: atualiza o texto e o aspeto do cartão */
document.querySelectorAll('.payment-admin-card .switch input').forEach((box) => {
    box.addEventListener('change', () => {
        const card = box.closest('.payment-admin-card');
        card.classList.toggle('is-off', !box.checked);
        card.querySelector('.switch-text').textContent = box.checked ? 'Disponível' : 'Desativada';
    });
});

/* Pesquisa rápida de produtos na home: resultados ao digitar e adicionar ao pedido com um clique. */
(() => {
    'use strict';

    const box = document.getElementById('quick-search');
    if (!box) return;
    const input = document.getElementById('qs-input');
    const list = document.getElementById('qs-results');
    const clear = document.getElementById('qs-clear');
    const status = document.getElementById('qs-status');

    const norm = (text) => String(text || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();
    const money = (n) => `Kz ${new Intl.NumberFormat('pt-AO', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(n)}`;

    const items = Array.from(document.querySelectorAll('.product-card')).map((card) => {
        const add = card.querySelector('.add-button');
        if (!add) return null;
        const name = add.dataset.productName || '';
        const weight = add.dataset.productWeight || '';
        const description = (card.querySelector('.product-info p') || {}).textContent || '';
        return {
            card, add, name, weight,
            price: Number(add.dataset.productPrice),
            stock: Number(add.dataset.stock),
            hay: norm(`${name} ${weight} ${description} ${add.dataset.productPrice}`),
        };
    }).filter(Boolean);

    let shown = [];
    let active = -1;

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function setActive(index) {
        const rows = list.querySelectorAll('.qs-item');
        active = rows.length ? (index + rows.length) % rows.length : -1;
        rows.forEach((row, i) => row.classList.toggle('is-active', i === active));
        if (rows[active]) rows[active].scrollIntoView({ block: 'nearest' });
    }

    function close() {
        list.hidden = true;
        input.setAttribute('aria-expanded', 'false');
    }

    function addItem(item, row) {
        if (item.stock < 1) return;
        item.add.click(); // reutiliza a lógica do carrinho (quantidade, aviso, total)
        if (row) {
            row.classList.add('is-added');
            const btn = row.querySelector('.qs-add');
            const old = btn.textContent;
            btn.textContent = '✓ Adicionado';
            window.setTimeout(() => { row.classList.remove('is-added'); btn.textContent = old; }, 1100);
        }
    }

    function render() {
        const terms = norm(input.value).split(/\s+/).filter(Boolean);
        clear.hidden = !input.value;
        list.replaceChildren();
        active = -1;
        if (!terms.length) { shown = []; close(); status.textContent = ''; return; }

        shown = items.filter((i) => terms.every((t) => i.hay.includes(t)));
        shown.sort((a, b) => (b.stock > 0) - (a.stock > 0));

        if (!shown.length) {
            list.appendChild(el('li', 'qs-empty', `Nenhum produto encontrado para “${input.value.trim()}”.`));
        }
        shown.forEach((item, index) => {
            const row = el('li', `qs-item${item.stock < 1 ? ' is-out' : ''}`);
            row.setAttribute('role', 'option');
            const info = el('div', 'qs-info');
            info.append(el('strong', '', item.name), el('small', '', `${item.weight} · ${item.stock > 0 ? `${item.stock} em estoque` : 'Indisponível'}`));
            const price = el('span', 'qs-price', money(item.price));
            const btn = el('button', 'qs-add', item.stock > 0 ? '+ Adicionar' : 'Esgotado');
            btn.type = 'button';
            btn.disabled = item.stock < 1;
            btn.addEventListener('click', (event) => { event.stopPropagation(); addItem(item, row); input.focus(); });
            const see = el('button', 'qs-see', 'Ver');
            see.type = 'button';
            see.setAttribute('aria-label', `Ver ${item.name} na lista`);
            see.addEventListener('click', (event) => { event.stopPropagation(); goTo(item); });
            row.addEventListener('mouseenter', () => setActive(index));
            row.append(info, price, see, btn);
            list.appendChild(row);
        });
        list.hidden = false;
        input.setAttribute('aria-expanded', 'true');
        status.textContent = shown.length ? `${shown.length} resultado(s)` : 'Sem resultados';
        if (shown.length) setActive(0);
    }

    function goTo(item) {
        close();
        item.card.scrollIntoView({ behavior: 'smooth', block: 'center' });
        item.card.classList.add('qs-highlight');
        window.setTimeout(() => item.card.classList.remove('qs-highlight'), 2200);
    }

    input.addEventListener('input', render);
    input.addEventListener('focus', () => { if (input.value) render(); });
    input.addEventListener('keydown', (event) => {
        if (event.key === 'ArrowDown') { event.preventDefault(); if (list.hidden) render(); else setActive(active + 1); }
        else if (event.key === 'ArrowUp') { event.preventDefault(); setActive(active - 1); }
        else if (event.key === 'Enter') {
            event.preventDefault();
            const rows = list.querySelectorAll('.qs-item');
            if (shown[active]) addItem(shown[active], rows[active]);
        } else if (event.key === 'Escape') { close(); }
    });
    clear.addEventListener('click', () => { input.value = ''; render(); input.focus(); });
    document.addEventListener('click', (event) => { if (!box.contains(event.target)) close(); });
    document.addEventListener('keydown', (event) => {
        const tag = (event.target.tagName || '').toLowerCase();
        if (event.key === '/' && !['input', 'textarea', 'select'].includes(tag)) { event.preventDefault(); input.focus(); input.select(); }
    });
})();

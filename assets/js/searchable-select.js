/* Seletores com pesquisa (Província → Município → Comuna). Só aceita valores da lista. */
(() => {
    'use strict';
    const dataEl = document.getElementById('angola-data');
    if (!dataEl) return;
    const provinces = JSON.parse(dataEl.textContent).provinces || [];
    const norm = (s) => String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();

    function create(root, placeholderEmpty) {
        const input = root.querySelector('.ss-input');
        const hidden = root.querySelector('input[type="hidden"]');
        const list = root.querySelector('.ss-list');
        let options = [];
        let active = -1;
        let onChange = () => {};

        const setValid = () => input.setCustomValidity(hidden.value ? '' : 'Selecione uma opção da lista.');
        function close() { list.hidden = true; input.setAttribute('aria-expanded', 'false'); active = -1; }
        function choose(value) {
            hidden.value = value;
            input.value = value;
            setValid();
            close();
            onChange(value);
        }
        function render() {
            const q = norm(input.value);
            const shown = options.filter((o) => !q || norm(o).includes(q));
            list.replaceChildren();
            if (!shown.length) {
                const none = document.createElement('li');
                none.className = 'ss-empty';
                none.textContent = 'Nenhum resultado';
                list.append(none);
            }
            shown.forEach((o, i) => {
                const li = document.createElement('li');
                li.setAttribute('role', 'option');
                li.className = 'ss-option' + (o === hidden.value ? ' is-selected' : '');
                li.textContent = o;
                li.addEventListener('mousedown', (e) => { e.preventDefault(); choose(o); });
                li.addEventListener('mouseenter', () => highlight(i));
                list.append(li);
            });
            list.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            highlight(shown.length ? 0 : -1);
        }
        function highlight(i) {
            const items = list.querySelectorAll('.ss-option');
            active = items.length ? (i + items.length) % items.length : -1;
            items.forEach((el, k) => el.classList.toggle('is-active', k === active));
            if (items[active]) items[active].scrollIntoView({ block: 'nearest' });
        }
        input.addEventListener('focus', () => { if (!input.disabled) { input.select(); render(); } });
        input.addEventListener('click', () => { if (!input.disabled && list.hidden) render(); });
        input.addEventListener('input', () => { hidden.value = ''; setValid(); render(); });
        input.addEventListener('keydown', (e) => {
            if (e.key === 'ArrowDown') { e.preventDefault(); if (list.hidden) render(); else highlight(active + 1); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); highlight(active - 1); }
            else if (e.key === 'Enter' && !list.hidden) { const el = list.querySelectorAll('.ss-option')[active]; if (el) { e.preventDefault(); choose(el.textContent); } }
            else if (e.key === 'Escape') { close(); }
        });
        input.addEventListener('blur', () => {
            close();
            const match = options.find((o) => norm(o) === norm(input.value));
            if (match && !hidden.value) choose(match); else if (!hidden.value) input.value = '';
        });
        return {
            set(opts) {
                options = opts;
                hidden.value = ''; input.value = '';
                input.disabled = !opts.length;
                input.placeholder = opts.length ? placeholderEmpty.ready : placeholderEmpty.wait;
                setValid();
            },
            reset() { options = []; hidden.value = ''; input.value = ''; input.disabled = true; input.placeholder = placeholderEmpty.wait; setValid(); },
            onChange(fn) { onChange = fn; },
        };
    }

    const pRoot = document.querySelector('[data-ss="province"]');
    const mRoot = document.querySelector('[data-ss="municipality"]');
    const cRoot = document.querySelector('[data-ss="commune"]');
    const province = create(pRoot, { ready: 'Selecione a província', wait: 'Selecione a província' });
    const municipality = create(mRoot, { ready: 'Selecione o município', wait: 'Primeiro escolha a província' });
    const commune = create(cRoot, { ready: 'Selecione a comuna', wait: 'Primeiro escolha o município' });
    province.set(provinces.map((p) => p.name));
    municipality.reset();
    commune.reset();

    province.onChange((name) => {
        const p = provinces.find((x) => x.name === name);
        municipality.set(p ? p.municipalities.map((m) => m.name) : []);
        commune.reset();
    });
    municipality.onChange((name) => {
        const p = provinces.find((x) => x.name === pRoot.querySelector('input[type="hidden"]').value);
        const m = p && p.municipalities.find((x) => x.name === name);
        commune.set(m ? m.communes : []);
        // município com uma única comuna: seleciona automaticamente
        if (m && m.communes.length === 1) {
            cRoot.querySelector('.ss-input').value = m.communes[0];
            cRoot.querySelector('input[type="hidden"]').value = m.communes[0];
            cRoot.querySelector('.ss-input').setCustomValidity('');
        }
    });
})();

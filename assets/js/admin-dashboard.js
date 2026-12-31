/* Dashboard: indicadores, gráficos em SVG/HTML, tooltips e visão em tabela. */
(() => {
    'use strict';

    const dataEl = document.getElementById('dash-data');
    if (!dataEl) return;
    let D;
    try { D = JSON.parse(dataEl.textContent); } catch { return; }

    /* ---------- formatação ---------- */
    const nf2 = new Intl.NumberFormat('pt-AO', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const nf0 = new Intl.NumberFormat('pt-AO', { maximumFractionDigits: 0 });
    const nf1 = new Intl.NumberFormat('pt-AO', { maximumFractionDigits: 1 });
    const kz = (n) => `Kz ${nf2.format(n)}`;
    const kzShort = (n) => (Math.abs(n) >= 1e6 ? `Kz ${nf1.format(n / 1e6)} mi` : Math.abs(n) >= 1e4 ? `Kz ${nf1.format(n / 1e3)} mil` : kz(n));
    const axisFmt = (max) => (max >= 1e6 ? (v) => `${nf1.format(v / 1e6)} mi` : max >= 1e4 ? (v) => `${nf1.format(v / 1e3)} mil` : (v) => nf0.format(v));
    const pad = (n) => String(n).padStart(2, '0');
    const iso = (date) => `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
    const parseIso = (text) => { const [y, m, d] = text.split('-').map(Number); return new Date(y, m - 1, d); };
    const shortDate = (text) => { const d = parseIso(text); return `${pad(d.getDate())}/${pad(d.getMonth() + 1)}`; };
    const longDate = (text) => new Intl.DateTimeFormat('pt-AO', { weekday: 'short', day: '2-digit', month: 'long', year: 'numeric' }).format(parseIso(text));

    // Degrau "redondo" (1, 2, 2,5, 5 × 10^n) para o eixo; devolve { step, max }
    function niceScale(value, ticks = 4) {
        if (value <= 0) return { step: 1, max: ticks };
        const raw = value / ticks;
        const exp = Math.pow(10, Math.floor(Math.log10(raw)));
        const frac = raw / exp;
        const step = (frac <= 1 ? 1 : frac <= 2 ? 2 : frac <= 2.5 ? 2.5 : frac <= 5 ? 5 : 10) * exp;
        return { step, max: Math.ceil(value / step) * step };
    }

    const $ = (id) => document.getElementById(id);
    const svgNS = 'http://www.w3.org/2000/svg';
    function svgEl(name, attrs = {}, text) {
        const el = document.createElementNS(svgNS, name);
        Object.entries(attrs).forEach(([k, v]) => el.setAttribute(k, String(v)));
        if (text !== undefined) el.textContent = text;
        return el;
    }
    function htmlEl(tag, className, text) {
        const el = document.createElement(tag);
        if (className) el.className = className;
        if (text !== undefined) el.textContent = text;
        return el;
    }

    /* ---------- tooltip único (somente textContent) ---------- */
    const tip = htmlEl('div', 'dash-tooltip');
    tip.setAttribute('role', 'tooltip');
    document.body.appendChild(tip);
    function showTip(x, y, lines) {
        tip.replaceChildren();
        lines.forEach((line, i) => tip.appendChild(htmlEl(i === 0 ? 'strong' : 'span', '', line)));
        tip.classList.add('is-visible');
        const w = tip.offsetWidth, h = tip.offsetHeight;
        let left = x + 14, top = y - h - 12;
        if (left + w > window.innerWidth - 8) left = x - w - 14;
        if (top < 8) top = y + 16;
        tip.style.left = `${Math.max(8, left)}px`;
        tip.style.top = `${top}px`;
    }
    const hideTip = () => tip.classList.remove('is-visible');

    /* ---------- dados ---------- */
    // Fontes de dados: padrão (últimos 180 dias, já na página) ou período personalizado (buscado na API)
    const base = { sales: new Map(D.sales.map((r) => [r.d, r])), products: D.products, payments: D.payments };
    let custom = null;
    const state = { mode: 'preset', range: 30, from: null, to: null };
    const source = () => (state.mode === 'custom' && custom ? custom : base);

    function daysBetween(fromIso, toIso) {
        const out = [];
        const end = parseIso(toIso);
        for (let d = parseIso(fromIso); d <= end; d.setDate(d.getDate() + 1)) out.push(iso(d));
        return out;
    }
    function lastDays(n, endOffset = 0) {
        const end = parseIso(D.today);
        end.setDate(end.getDate() - endOffset);
        const start = new Date(end);
        start.setDate(end.getDate() - (n - 1));
        return daysBetween(iso(start), iso(end));
    }
    const currentDays = () => (state.mode === 'custom' ? daysBetween(state.from, state.to) : lastDays(state.range));
    function previousDays(days) {
        const end = parseIso(days[0]);
        end.setDate(end.getDate() - 1);
        const start = new Date(end);
        start.setDate(end.getDate() - (days.length - 1));
        return daysBetween(iso(start), iso(end));
    }
    const sum = (arr, key) => arr.reduce((t, r) => t + (r[key] || 0), 0);

    /* ---------- gráfico de linha ---------- */
    function renderLine(host, points) {
        host.replaceChildren();
        const total = sum(points, 'revenue');
        if (total === 0) { host.appendChild(htmlEl('p', 'dash-empty', 'Sem vendas confirmadas neste período.')); return; }
        const width = Math.max(320, host.clientWidth || 640);
        const height = width < 480 ? 200 : 250;
        const m = { l: 52, r: 14, t: 12, b: 26 };
        const iw = width - m.l - m.r, ih = height - m.t - m.b;
        const scale = niceScale(Math.max(...points.map((p) => p.revenue)));
        const yMax = scale.max;
        const fmtAxis = axisFmt(yMax);
        const n = points.length;
        const x = (i) => m.l + (n === 1 ? iw / 2 : (i * iw) / (n - 1));
        const y = (v) => m.t + ih - (v / yMax) * ih;

        const svg = svgEl('svg', { class: 'dash-svg', viewBox: `0 0 ${width} ${height}`, role: 'img', tabindex: 0 });
        const peak = points.reduce((a, b) => (b.revenue > a.revenue ? b : a));
        svg.setAttribute('aria-label', `Receita por dia. Total ${kz(total)}; melhor dia ${longDate(peak.d)} com ${kz(peak.revenue)}. Use as setas para percorrer os dias.`);

        for (let v = 0; v <= yMax + scale.step / 2; v += scale.step) {
            svg.appendChild(svgEl('line', { class: 'dash-grid-line', x1: m.l, x2: width - m.r, y1: y(v), y2: y(v) }));
            svg.appendChild(svgEl('text', { x: m.l - 8, y: y(v) + 4, 'text-anchor': 'end' }, fmtAxis(v)));
        }
        const labelEvery = Math.max(1, Math.ceil(n / (width < 480 ? 4 : 7)));
        points.forEach((p, i) => {
            if (i % labelEvery === 0 || i === n - 1) {
                if (i === n - 1 || n - 1 - i >= labelEvery * 0.6) {
                    svg.appendChild(svgEl('text', { x: x(i), y: height - 6, 'text-anchor': i === 0 ? 'start' : i === n - 1 ? 'end' : 'middle' }, shortDate(p.d)));
                }
            }
        });

        const avg = total / n;
        svg.appendChild(svgEl('line', { class: 'dash-ref', x1: m.l, x2: width - m.r, y1: y(avg), y2: y(avg) }));
        const avgLabel = `Média ${kzShort(avg)}`;
        svg.appendChild(svgEl('text', { class: 'dash-ref-label', x: width - m.r, y: y(avg) - 6, 'text-anchor': 'end' }, avgLabel));

        const line = points.map((p, i) => `${i ? 'L' : 'M'}${x(i).toFixed(1)},${y(p.revenue).toFixed(1)}`).join('');
        svg.appendChild(svgEl('path', { class: 'dash-area', d: `${line}L${x(n - 1).toFixed(1)},${y(0)}L${x(0).toFixed(1)},${y(0)}Z` }));
        svg.appendChild(svgEl('path', { class: 'dash-line', d: line }));

        const cross = svgEl('line', { class: 'dash-cross', y1: m.t, y2: m.t + ih, visibility: 'hidden' });
        const dot = svgEl('circle', { class: 'dash-dot', r: 5, visibility: 'hidden' });
        const endDot = svgEl('circle', { class: 'dash-dot', r: 5, cx: x(n - 1), cy: y(points[n - 1].revenue) });
        svg.append(cross, endDot, dot);
        const hit = svgEl('rect', { x: m.l, y: m.t, width: iw, height: ih, fill: 'transparent' });
        svg.appendChild(hit);

        function focusIndex(i, clientX, clientY) {
            const p = points[i];
            cross.setAttribute('x1', x(i)); cross.setAttribute('x2', x(i)); cross.setAttribute('visibility', 'visible');
            dot.setAttribute('cx', x(i)); dot.setAttribute('cy', y(p.revenue)); dot.setAttribute('visibility', 'visible');
            let px = clientX, py = clientY;
            if (px === undefined) { const r = svg.getBoundingClientRect(); px = r.left + (x(i) / width) * r.width; py = r.top + (y(p.revenue) / height) * r.height; }
            showTip(px, py, [kz(p.revenue), longDate(p.d), `${nf0.format(p.orders)} ${p.orders === 1 ? 'venda' : 'vendas'}`]);
        }
        function clear() { cross.setAttribute('visibility', 'hidden'); dot.setAttribute('visibility', 'hidden'); hideTip(); }
        const indexAt = (clientX) => {
            const r = svg.getBoundingClientRect();
            const px = ((clientX - r.left) / r.width) * width;
            return Math.min(n - 1, Math.max(0, Math.round(((px - m.l) / iw) * (n - 1))));
        };
        hit.addEventListener('pointermove', (e) => focusIndex(indexAt(e.clientX), e.clientX, e.clientY));
        hit.addEventListener('pointerleave', clear);
        let kbIndex = n - 1;
        svg.addEventListener('focus', () => focusIndex(kbIndex));
        svg.addEventListener('blur', clear);
        svg.addEventListener('keydown', (e) => {
            if (e.key === 'ArrowLeft') kbIndex = Math.max(0, kbIndex - 1);
            else if (e.key === 'ArrowRight') kbIndex = Math.min(n - 1, kbIndex + 1);
            else if (e.key === 'Home') kbIndex = 0;
            else if (e.key === 'End') kbIndex = n - 1;
            else return;
            e.preventDefault();
            focusIndex(kbIndex);
        });
        host.appendChild(svg);
    }

    /* ---------- barras horizontais ---------- */
    function renderBars(host, rows, emptyText) {
        host.replaceChildren();
        if (!rows.length) { host.appendChild(htmlEl('p', 'dash-empty', emptyText)); return; }
        const max = Math.max(1, ...rows.map((r) => Math.max(r.value, r.marker || 0)));
        const wrap = htmlEl('div', 'dash-bars');
        rows.forEach((row) => {
            const el = htmlEl('div', 'dash-bar-row');
            el.tabIndex = 0;
            const label = htmlEl('div', 'dash-bar-label');
            if (row.low) label.appendChild(htmlEl('span', 'dash-flag', '▲ '));
            label.appendChild(document.createTextNode(row.label));
            if (row.sub) label.appendChild(htmlEl('small', '', row.sub));
            const track = htmlEl('div', 'dash-bar-track');
            const bar = htmlEl('div', `dash-bar${row.low ? ' is-low' : ''}`);
            bar.style.width = `${(row.value / max) * 100}%`;
            track.appendChild(bar);
            if (row.marker) { const mk = htmlEl('div', 'dash-marker'); mk.style.left = `${(row.marker / max) * 100}%`; track.appendChild(mk); }
            el.append(label, track, htmlEl('div', 'dash-bar-value', row.display));
            const show = (x, y) => showTip(x, y, row.tip);
            el.addEventListener('pointermove', (e) => show(e.clientX, e.clientY));
            el.addEventListener('pointerleave', hideTip);
            el.addEventListener('focus', () => { const r = el.getBoundingClientRect(); show(r.left + r.width / 2, r.top); });
            el.addEventListener('blur', hideTip);
            wrap.appendChild(el);
        });
        host.appendChild(wrap);
    }

    function renderTable(host, head, rows) {
        host.replaceChildren();
        const wrap = htmlEl('div', 'dash-table-wrap');
        const table = htmlEl('table', 'dash-table');
        const thead = document.createElement('thead');
        const tr = document.createElement('tr');
        head.forEach((h) => tr.appendChild(htmlEl('th', '', h)));
        thead.appendChild(tr);
        const tbody = document.createElement('tbody');
        rows.forEach((r) => { const row = document.createElement('tr'); r.forEach((c) => row.appendChild(htmlEl('td', '', c))); tbody.appendChild(row); });
        table.append(thead, tbody);
        wrap.appendChild(table);
        host.appendChild(wrap);
    }

    /* ---------- estado e renderização ---------- */
    const charts = {}; // nome -> { card, body, view, chart(), table() }

    function register(name, chart, table) {
        const card = document.querySelector(`.dash-card[data-chart="${name}"]`);
        if (!card) return;
        const entry = { card, body: card.querySelector('.dash-body'), view: 'chart', chart, table };
        charts[name] = entry;
        card.querySelectorAll('.dash-view-toggle button').forEach((button) => {
            button.addEventListener('click', () => {
                entry.view = button.dataset.view;
                card.querySelectorAll('.dash-view-toggle button').forEach((b) => b.classList.toggle('is-active', b === button));
                draw(entry);
            });
        });
    }
    function draw(entry) {
        if (entry.view === 'table') { const t = entry.table(); renderTable(entry.body, t.head, t.rows); } else { entry.chart(entry.body); }
    }

    function periodData() {
        const days = currentDays();
        const set = new Set(days);
        const src = source();
        const points = days.map((d) => { const r = src.sales.get(d); return { d, revenue: r ? r.revenue : 0, orders: r ? r.orders : 0 }; });
        const products = new Map();
        src.products.filter((r) => set.has(r.d)).forEach((r) => { const c = products.get(r.name) || { name: r.name, units: 0, revenue: 0 }; c.units += r.units; c.revenue += r.revenue; products.set(r.name, c); });
        const payments = new Map();
        src.payments.filter((r) => set.has(r.d)).forEach((r) => { const c = payments.get(r.method) || { method: r.method, orders: 0, revenue: 0 }; c.orders += r.orders; c.revenue += r.revenue; payments.set(r.method, c); });
        return {
            days,
            points,
            products: [...products.values()].sort((a, b) => b.units - a.units),
            payments: [...payments.values()].sort((a, b) => b.revenue - a.revenue),
        };
    }

    // Valor principal sempre legível: abrevia números muito grandes (o texto ainda é reduzido para caber)
    function heroMoney(n) {
        if (n < 1e7) return kz(n);
        if (n < 1e9) return `Kz ${nf0.format(n)}`;
        if (n < 1e12) return `Kz ${nf2.format(n / 1e9)} mil milhões`;
        return `Kz ${nf2.format(n / 1e12)} biliões`;
    }

    function updateKpis(p) {
        const revenue = sum(p.points, 'revenue');
        const orders = sum(p.points, 'orders');
        const units = sum(p.products, 'units');
        const heroEl = $('kpi-revenue');
        heroEl.textContent = heroMoney(revenue);
        heroEl.title = kz(revenue);
        $('kpi-orders').textContent = nf0.format(orders);
        $('kpi-ticket').textContent = orders ? kz(revenue / orders) : '—';
        $('kpi-units').textContent = nf0.format(units);
        const n = p.days.length;
        $('dash-range-text').textContent = state.mode === 'custom'
            ? `De ${shortDate(p.days[0])}/${parseIso(p.days[0]).getFullYear()} a ${shortDate(p.days[n - 1])}/${parseIso(p.days[n - 1]).getFullYear()} · ${n} ${n === 1 ? 'dia' : 'dias'}`
            : `Últimos ${n} dias · até ${shortDate(D.today)}`;
        const deltaEl = $('kpi-revenue-delta');
        deltaEl.replaceChildren();
        const prevDays = previousDays(p.days);
        const prev = sum(prevDays.map((d) => source().sales.get(d) || { revenue: 0 }), 'revenue');
        if (prev > 0) {
            const pct = ((revenue - prev) / prev) * 100;
            deltaEl.appendChild(htmlEl('i', pct >= 0 ? 'up' : 'down', pct >= 0 ? '▲' : '▼'));
            deltaEl.appendChild(document.createTextNode(`${pct >= 0 ? '+' : '−'}${nf1.format(Math.abs(pct))}% vs. ${n} ${n === 1 ? 'dia anterior' : 'dias anteriores'} (${kzShort(prev)})`));
        } else {
            deltaEl.textContent = 'Sem período anterior para comparar';
        }
    }

    function renderAll() {
        const p = periodData();
        updateKpis(p);
        charts.sales && (charts.sales.data = p, draw(charts.sales));
        charts.products && draw(charts.products);
        charts.payments && draw(charts.payments);
    }

    /* ---------- definição dos gráficos ---------- */
    register('sales',
        (host) => renderLine(host, periodData().points),
        () => { const pts = periodData().points; return { head: ['Dia', 'Vendas', 'Receita'], rows: pts.map((r) => [shortDate(r.d), nf0.format(r.orders), kz(r.revenue)]) }; });

    register('products',
        (host) => {
            const rows = periodData().products.slice(0, 6).map((r) => ({ label: r.name, value: r.units, display: nf0.format(r.units), tip: [`${nf0.format(r.units)} un.`, r.name, kz(r.revenue)] }));
            renderBars(host, rows, 'Sem vendas confirmadas neste período.');
        },
        () => ({ head: ['Produto', 'Unidades', 'Receita'], rows: periodData().products.map((r) => [r.name, nf0.format(r.units), kz(r.revenue)]) }));

    register('payments',
        (host) => {
            const rows = periodData().payments.map((r) => ({ label: D.paymentLabels[r.method] || r.method, value: r.revenue, display: kzShort(r.revenue), tip: [kz(r.revenue), D.paymentLabels[r.method] || r.method, `${nf0.format(r.orders)} ${r.orders === 1 ? 'venda' : 'vendas'}`] }));
            renderBars(host, rows, 'Sem vendas confirmadas neste período.');
        },
        () => ({ head: ['Forma de pagamento', 'Vendas', 'Receita'], rows: periodData().payments.map((r) => [D.paymentLabels[r.method] || r.method, nf0.format(r.orders), kz(r.revenue)]) }));

    register('status',
        (host) => {
            const rows = Object.keys(D.statusLabels).map((k) => ({ label: D.statusLabels[k], value: D.status[k] || 0, display: nf0.format(D.status[k] || 0), tip: [`${nf0.format(D.status[k] || 0)} ${(D.status[k] || 0) === 1 ? 'pedido' : 'pedidos'}`, D.statusLabels[k]] }));
            renderBars(host, rows.some((r) => r.value > 0) ? rows : [], 'Ainda não há pedidos.');
        },
        () => ({ head: ['Estado', 'Pedidos'], rows: Object.keys(D.statusLabels).map((k) => [D.statusLabels[k], nf0.format(D.status[k] || 0)]) }));

    register('stock',
        (host) => {
            const rows = D.stock.map((s) => {
                const low = s.quantity <= s.min;
                return { label: s.name, sub: low ? 'Abaixo do mínimo — repor' : '', low, value: s.quantity, marker: s.min, display: nf0.format(s.quantity), tip: [`${nf0.format(s.quantity)} un. em estoque`, s.name, `Mínimo para reposição: ${nf0.format(s.min)}${low ? ' · aprovisionamento necessário' : ''}`] };
            });
            renderBars(host, rows, 'Nenhum produto ativo.');
        },
        () => ({ head: ['Produto', 'Saldo', 'Mínimo', 'Situação'], rows: D.stock.map((s) => [s.name, nf0.format(s.quantity), nf0.format(s.min), s.quantity <= s.min ? 'Repor' : 'Suficiente']) }));

    /* ---------- interação ---------- */
    const rangeButtons = Array.from(document.querySelectorAll('.dash-range button'));
    const customForm = $('dash-custom');
    const customMsg = $('dash-custom-msg');
    const fromInput = $('dash-from');
    const toInput = $('dash-to');

    function markRange(activeButton) {
        rangeButtons.forEach((b) => { const on = b === activeButton; b.classList.toggle('is-active', on); b.setAttribute('aria-pressed', on ? 'true' : 'false'); });
    }
    function withLoading(work) {
        const loading = window.AdminLoading;
        if (loading) loading.start();
        Object.values(charts).forEach((c) => c.body.classList.add('is-loading'));
        return Promise.resolve(work()).finally(() => {
            Object.values(charts).forEach((c) => c.body.classList.remove('is-loading'));
            if (loading) loading.stop();
        });
    }
    const nextFrame = () => new Promise((resolve) => requestAnimationFrame(resolve));

    async function applyCustom(from, to) {
        customMsg.textContent = '';
        if (!from || !to) { customMsg.textContent = 'Escolha as duas datas.'; return; }
        if (from > to) { customMsg.textContent = 'A data inicial deve ser anterior à final.'; return; }
        if (to > D.today) { customMsg.textContent = 'A data final não pode estar no futuro.'; return; }
        if (daysBetween(from, to).length > 366) { customMsg.textContent = 'Escolha um período de até 366 dias.'; return; }
        await withLoading(async () => {
            try {
                const response = await fetch(`../api/admin-dashboard.php?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}`, { headers: { Accept: 'application/json' }, cache: 'no-store' });
                const result = await response.json().catch(() => ({}));
                if (!response.ok || !result.success) { customMsg.textContent = result.message || 'Não foi possível carregar o período.'; return; }
                custom = { sales: new Map(result.sales.map((r) => [r.d, r])), products: result.products, payments: result.payments };
                state.mode = 'custom'; state.from = from; state.to = to;
                markRange(rangeButtons.find((b) => b.dataset.range === 'custom'));
                await nextFrame();
                renderAll();
            } catch {
                customMsg.textContent = 'Falha de conexão. Tente novamente.';
            }
        });
    }

    rangeButtons.forEach((button) => {
        button.addEventListener('click', () => {
            if (button.dataset.range === 'custom') {
                const open = customForm.hidden;
                customForm.hidden = !open;
                button.setAttribute('aria-expanded', open ? 'true' : 'false');
                if (open && !fromInput.value) {
                    const days = lastDays(30);
                    fromInput.value = days[0]; toInput.value = days[days.length - 1];
                }
                if (open) fromInput.focus();
                return;
            }
            customForm.hidden = true;
            state.mode = 'preset'; state.range = Number(button.dataset.range);
            markRange(button);
            withLoading(async () => { await nextFrame(); renderAll(); });
        });
    });

    if (customForm) {
        fromInput.max = D.today; toInput.max = D.today;
        customForm.addEventListener('submit', (event) => { event.preventDefault(); applyCustom(fromInput.value, toInput.value); });
        customForm.querySelectorAll('[data-shortcut]').forEach((button) => {
            button.addEventListener('click', () => {
                const today = parseIso(D.today);
                let from; let to = new Date(today);
                if (button.dataset.shortcut === 'month') from = new Date(today.getFullYear(), today.getMonth(), 1);
                else if (button.dataset.shortcut === 'lastmonth') { from = new Date(today.getFullYear(), today.getMonth() - 1, 1); to = new Date(today.getFullYear(), today.getMonth(), 0); }
                else from = new Date(today.getFullYear(), 0, 1);
                fromInput.value = iso(from); toInput.value = iso(to);
                applyCustom(fromInput.value, toInput.value);
            });
        });
    }

    /* ---------- ajuste automático do tamanho dos números ---------- */
    const FIT_SELECTOR = '.dash-hero-value, .dash-tile strong, .dash-now .stat-card strong';
    function fit(el) {
        el.style.fontSize = '';
        const max = parseFloat(getComputedStyle(el).fontSize);
        let size = max;
        while (el.scrollWidth > el.clientWidth + 1 && size > 13) { size -= 1; el.style.fontSize = `${size}px`; }
    }
    function fitAll() { document.querySelectorAll(FIT_SELECTOR).forEach(fit); }
    if (window.MutationObserver) {
        const observer = new MutationObserver((mutations) => {
            const targets = new Set();
            mutations.forEach((m) => { const el = (m.target.nodeType === 3 ? m.target.parentElement : m.target).closest(FIT_SELECTOR); if (el) targets.add(el); });
            targets.forEach(fit);
        });
        document.querySelectorAll(FIT_SELECTOR).forEach((el) => observer.observe(el, { childList: true, characterData: true, subtree: true }));
    }

    function drawStatic() { ['stock', 'status'].forEach((k) => charts[k] && draw(charts[k])); }
    renderAll();
    drawStatic();
    fitAll();

    // Redesenha quando a aba do dashboard fica visível ou a largura muda (o SVG mede o contêiner)
    document.addEventListener('admin:tabchange', (event) => { if (event.detail.tab === 'dashboard') { renderAll(); drawStatic(); fitAll(); } });
    let lastWidth = window.innerWidth;
    window.addEventListener('resize', () => {
        if (window.innerWidth === lastWidth) return;
        lastWidth = window.innerWidth;
        if (charts.sales && document.getElementById('dashboard').classList.contains('is-active')) { draw(charts.sales); fitAll(); }
    });
})();

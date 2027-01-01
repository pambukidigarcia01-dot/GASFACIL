(() => {
    'use strict';

    const badge = document.getElementById('admin-notification');
    const countLabel = document.getElementById('admin-notification-count');
    if (!badge || !countLabel) return;

    let knownCount = Number(badge.dataset.count || 0);

    function updateSummary(summary) {
        if (!summary) return;
        const statMap = {
            total_orders: summary.total_orders,
            new_orders: summary.new_orders,
            realized_sales: summary.realized_sales,
        };
        Object.entries(statMap).forEach(([key, value]) => {
            const element = document.querySelector(`[data-admin-stat="${key}"] strong`);
            if (element) element.textContent = String(value);
        });
        const salesElement = document.querySelector('[data-admin-stat="sales_total"] strong');
        if (salesElement) salesElement.textContent = `Kz ${new Intl.NumberFormat('pt-AO', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(summary.sales_total)}`;
        const creditElement = document.querySelector('[data-admin-stat="credit_outstanding"] strong');
        if (creditElement) creditElement.textContent = `Kz ${new Intl.NumberFormat('pt-AO', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(summary.credit_outstanding)}`;
        [['pedidos', Number(summary.new_orders || 0) + Number(summary.proofs_pending || 0)], ['estoque', summary.low_stock]].forEach(([tab, value]) => {
            const navBadge = document.querySelector(`[data-nav-badge="${tab}"]`);
            if (!navBadge) return;
            navBadge.textContent = String(value);
            navBadge.classList.toggle('is-zero', Number(value) === 0);
        });
        const lowStockCard = document.querySelector('[data-admin-stat="low_stock"]');
        if (lowStockCard) {
            lowStockCard.querySelector('strong').textContent = String(summary.low_stock);
            lowStockCard.classList.toggle('stat-warning', summary.low_stock > 0);
        }
    }

    function updateStock(rows) {
        rows.forEach((row) => {
            const stockRow = document.querySelector(`.stock-row[data-product-id="${row.id}"]`);
            if (!stockRow) return;
            const quantity = Number(row.quantity) || 0;
            const reorderLevel = Number(row.reorder_level) || 0;
            const low = quantity <= reorderLevel;
            stockRow.dataset.stock = String(quantity);
            const balance = stockRow.querySelector('.stock-summary small b');
            if (balance) balance.textContent = String(quantity);
            const level = stockRow.querySelector('.stock-level');
            if (level) {
                level.textContent = low ? 'Aprovisionamento necessário' : 'Nível suficiente';
                level.className = `stock-level ${low ? 'is-low' : 'is-available'}`;
            }
        });
    }

    async function refreshNotifications() {
        const liveUpdate = document.getElementById('admin-live-update');
        if (liveUpdate) liveUpdate.classList.add('is-refreshing');
        if (window.AdminLoading) window.AdminLoading.quiet(true);
        try {
            const response = await fetch('../api/admin-notifications.php', {
                headers: { 'Accept': 'application/json' },
                cache: 'no-store',
            });
            if (!response.ok) return;
            const result = await response.json();
            if (!result.success) return;
            const count = Number(result.new_count) || 0;
            countLabel.textContent = String(count);
            badge.hidden = count === 0;
            badge.classList.toggle('has-new', count > knownCount);
            badge.dataset.count = String(count);
            knownCount = count;
            updateSummary(result.summary || null);
            updateStock(result.stock || []);
        } catch {
            return;
        } finally {
            if (window.AdminLoading) window.AdminLoading.quiet(false);
            const liveUpdate = document.getElementById('admin-live-update');
            if (liveUpdate) window.setTimeout(() => liveUpdate.classList.remove('is-refreshing'), 400);
        }
    }

    refreshNotifications();
    window.setInterval(refreshNotifications, 15000);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) refreshNotifications();
    });
})();
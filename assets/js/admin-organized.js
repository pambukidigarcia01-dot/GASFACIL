(() => {
    'use strict';

    const stockFilter = document.getElementById('stock-history-filter');
    if (stockFilter) {
        stockFilter.addEventListener('change', () => {
            const selected = stockFilter.value;
            document.querySelectorAll('.stock-history-row').forEach((row) => {
                row.classList.toggle('is-filtered-out', selected !== 'all' && row.dataset.movementType !== selected);
            });
        });
    }

    const customerSearch = document.getElementById('customer-search');
    if (customerSearch) {
        customerSearch.addEventListener('input', () => {
            const term = customerSearch.value.trim().toLowerCase();
            document.querySelectorAll('.customer-row').forEach((row) => {
                row.classList.toggle('is-filtered-out', term !== '' && !row.dataset.search.includes(term));
            });
        });
    }

    // delegação: continua a funcionar depois de a lista de pedidos ser atualizada
    document.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-copy-tracking]');
        if (!button) return;
        const code = button.dataset.copyTracking;
        try {
            await navigator.clipboard.writeText(code);
            button.textContent = 'Copiado';
            window.setTimeout(() => { button.textContent = 'Copiar'; }, 1800);
        } catch {
            button.textContent = code;
        }
    });
})();

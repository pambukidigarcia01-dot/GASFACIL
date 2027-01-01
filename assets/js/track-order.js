(() => {
    'use strict';

    const orderView = document.getElementById('tracking-order');
    if (!orderView) return;

    const code = orderView.dataset.trackingCode;
    const statusLabels = {
        new: 'Aguardando confirmação',
        confirmed: 'Pedido confirmado',
        delivering: 'Em entrega',
        completed: 'Entregue',
        cancelled: 'Cancelado',
    };
    const statusElement = document.getElementById('tracking-status');
    const alertElement = document.getElementById('tracking-alert');
    const timeline = document.getElementById('tracking-timeline');
    const updatedElement = document.getElementById('tracking-updated');
    let lastStatus = orderView.dataset.currentStatus;

    function updateTimeline(events) {
        timeline.replaceChildren();
        events.forEach((event, index) => {
            const item = document.createElement('li');
            item.className = index === events.length - 1 ? 'is-current' : 'is-past';
            const dot = document.createElement('span');
            dot.className = 'timeline-dot';
            const details = document.createElement('div');
            const title = document.createElement('strong');
            title.textContent = statusLabels[event.status] || 'Estado atualizado';
            const message = document.createElement('p');
            message.textContent = event.message;
            const time = document.createElement('time');
            time.textContent = new Intl.DateTimeFormat('pt-AO', { dateStyle: 'short', timeStyle: 'short' }).format(new Date(event.created_at));
            details.append(title, message, time);
            item.append(dot, details);
            timeline.append(item);
        });
    }

    // Atualiza rota, resumo, pagamento, comprovativo e endereço sem recarregar a página
    async function refreshPanels() {
        try {
            const response = await fetch(window.location.href, { cache: 'no-store', headers: { Accept: 'text/html' } });
            if (!response.ok) return;
            const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
            const freshAlert = doc.getElementById('tracking-alert');
            if (freshAlert && freshAlert.textContent !== alertElement.textContent) alertElement.textContent = freshAlert.textContent;
            ['tracking-route-slot', 'tracking-aside'].forEach((id) => {
                const fresh = doc.getElementById(id);
                const current = document.getElementById(id);
                if (!fresh || !current || fresh.innerHTML === current.innerHTML) return;
                // não interrompe quem está a escolher o ficheiro do comprovativo
                const fileInput = current.querySelector('#proof-file');
                if (id === 'tracking-aside' && fileInput && (fileInput.files.length || document.activeElement === fileInput)) return;
                current.innerHTML = fresh.innerHTML;
            });
        } catch {
            /* mantém o que está no ecrã */
        }
    }

    async function refreshOrder() {
        try {
            const response = await fetch('api/track-order.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                cache: 'no-store',
                body: JSON.stringify({ code }),
            });
            if (!response.ok) return;
            const result = await response.json();
            if (!result.success || !result.order) return;
            const order = result.order;
            statusElement.textContent = statusLabels[order.status] || 'Estado indisponível';
            statusElement.className = `tracking-status status-${order.status}`;
            const needsProof = order.status === 'confirmed' && ['awaiting_proof', 'rejected'].includes(order.payment_status);
            if (!needsProof) alertElement.textContent = trackingMessage(order.status);
            alertElement.classList.toggle('is-on-way', order.status === 'delivering');
            updatedElement.textContent = new Intl.DateTimeFormat('pt-AO', { dateStyle: 'short', timeStyle: 'short' }).format(new Date(order.updated_at));
            updateTimeline(order.history);
            if (order.status === 'delivering' && lastStatus !== 'delivering') {
                alertElement.focus();
                alertElement.classList.add('has-new-update');
            }
            orderView.dataset.paymentStatus = order.payment_status || orderView.dataset.paymentStatus;
            lastStatus = order.status;
            await refreshPanels();
            orderView.dataset.currentStatus = order.status;
        } catch {
            return;
        }
    }

    function trackingMessage(status) {
        return {
            new: 'Recebemos o seu pedido. Ele aguarda confirmação da equipa.',
            confirmed: 'A equipa confirmou o seu pedido.',
            delivering: 'Seu pedido está a caminho.',
            completed: 'O seu pedido foi entregue.',
            cancelled: 'Este pedido foi cancelado. Contacte a loja se precisar de ajuda.',
        }[status] || 'O estado do pedido foi atualizado.';
    }

    document.getElementById('copy-tracking-code').addEventListener('click', async (event) => {
        const button = event.currentTarget;
        try {
            await navigator.clipboard.writeText(code);
            button.textContent = 'Código copiado';
            window.setTimeout(() => { button.textContent = 'Copiar código'; }, 1800);
        } catch {
            button.textContent = code;
        }
    });

    document.addEventListener('submit', async (event) => {
        const proofForm = event.target;
        if (!(proofForm instanceof HTMLFormElement) || proofForm.id !== 'proof-form') return;
        {
            const feedback = document.getElementById('proof-feedback');
            const fileInput = document.getElementById('proof-file');
            event.preventDefault();
            feedback.textContent = '';
            feedback.classList.remove('is-error');
            const file = fileInput.files[0];
            if (!file) { feedback.textContent = 'Selecione o ficheiro.'; feedback.classList.add('is-error'); return; }
            if (file.size > 5 * 1024 * 1024) { feedback.textContent = 'O ficheiro deve ter até 5 MB.'; feedback.classList.add('is-error'); return; }
            const button = proofForm.querySelector('button[type="submit"]');
            button.disabled = true;
            feedback.textContent = 'A enviar…';
            if (window.SiteLoading) window.SiteLoading.start();
            const data = new FormData();
            data.append('tracking_code', code);
            data.append('proof', file);
            try {
                const response = await fetch('api/upload-proof.php', { method: 'POST', body: data, headers: { Accept: 'application/json' } });
                const result = await response.json().catch(() => ({}));
                if (!response.ok || !result.success) throw new Error(result.message || 'Não foi possível enviar o comprovativo.');
                window.location.reload();
            } catch (error) {
                if (window.SiteLoading) window.SiteLoading.stop();
                feedback.textContent = error.message || 'Falha de conexão. Tente novamente.';
                feedback.classList.add('is-error');
                button.disabled = false;
            }
        }
    });

    window.setInterval(refreshOrder, 15000);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) refreshOrder();
    });
})();

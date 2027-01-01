(() => {
    'use strict';

    const form = document.getElementById('dedicated-checkout-form');
    const itemContainer = document.getElementById('checkout-page-items');
    const couponInput = document.getElementById('checkout-coupon-code');
    const couponFeedback = document.getElementById('checkout-coupon-feedback');
    const feedback = document.getElementById('checkout-page-feedback');
    const actionBar = document.getElementById('checkout-page-action');
    const layout = document.getElementById('checkout-layout');
    const emptyState = document.getElementById('checkout-empty-state');
    const successState = document.getElementById('checkout-success-state');
    const cart = readCart();
    let coupon = null;

    const formatMoney = (amount) => `Kz ${new Intl.NumberFormat('pt-AO', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(amount)}`;
    const subtotal = () => cart.reduce((total, item) => total + item.price * item.quantity, 0);
    const discount = () => {
        if (!coupon) return 0;
        const amount = coupon.discount_type === 'percent' ? subtotal() * coupon.discount_value / 100 : coupon.discount_value;
        return Math.min(subtotal(), amount);
    };
    const interest = () => form.elements.payment_method.value === 'credit' ? (subtotal() - discount()) * 0.05 : 0;

    function readCart() {
        try {
            const parsed = JSON.parse(sessionStorage.getItem('gasfacil_checkout_items') || '[]');
            if (!Array.isArray(parsed)) return [];
            return parsed.filter((item) => item && Number.isInteger(Number(item.id)) && Number.isInteger(Number(item.quantity)) && Number(item.id) > 0 && Number(item.quantity) > 0 && Number(item.quantity) <= 20).map((item) => ({
                id: Number(item.id),
                name: String(item.name || 'Produto'),
                weight: String(item.weight || ''),
                price: Number(item.price),
                quantity: Number(item.quantity),
            })).filter((item) => Number.isFinite(item.price) && item.price >= 0);
        } catch {
            return [];
        }
    }

    function escapeHTML(value) {
        return String(value).replace(/[&<>"']/g, (character) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[character]);
    }

    function renderSummary() {
        const amount = subtotal();
        const discountAmount = discount();
        const interestAmount = interest();
        const total = amount - discountAmount + interestAmount;
        itemContainer.innerHTML = cart.map((item) => `
            <article class="checkout-summary-item">
                <span class="summary-item-qty">${item.quantity}×</span>
                <span class="summary-item-copy"><strong>${escapeHTML(item.name)}</strong><small>${escapeHTML(item.weight)}</small></span>
                <strong class="summary-item-price">${formatMoney(item.price * item.quantity)}</strong>
            </article>`).join('');
        document.getElementById('checkout-page-subtotal').textContent = formatMoney(amount);
        document.getElementById('checkout-page-discount').textContent = `− ${formatMoney(discountAmount)}`;
        document.getElementById('checkout-page-interest').textContent = formatMoney(interestAmount);
        document.getElementById('checkout-page-discount-row').hidden = discountAmount <= 0;
        document.getElementById('checkout-page-interest-row').hidden = interestAmount <= 0;
        document.getElementById('checkout-page-total').textContent = formatMoney(total);
        document.getElementById('checkout-page-sticky-total').textContent = formatMoney(total);
        document.getElementById('checkout-remove-coupon').hidden = !coupon;
        if (coupon) couponFeedback.textContent = `Cupom ${coupon.code}: desconto de ${formatMoney(discountAmount)}.`;
    }

    function setBusy(busy) {
        if (window.SiteLoading) { if (busy) window.SiteLoading.start(); else window.SiteLoading.stop(); }
        document.querySelectorAll('#dedicated-checkout-form button[type="submit"], #checkout-page-action button[type="submit"]').forEach((button) => {
            button.disabled = busy;
            button.classList.toggle('is-loading', busy);
            if (busy) button.dataset.originalText = button.textContent.trim();
            button.innerHTML = busy ? 'A enviar pedido…' : 'Finalizar pedido <span>→</span>';
        });
    }

    if (!cart.length) {
        layout.hidden = true;
        actionBar.hidden = true;
        emptyState.hidden = false;
        return;
    }

    actionBar.hidden = false;
    renderSummary();

    const phoneInput = form.elements.phone;
    const postalInput = form.elements.postal_code;
    postalInput.addEventListener('input', () => {
        // Só "+" no início, um "-" e números (no máximo 5 dígitos)
        let out = '';
        let digits = 0;
        let hyphen = false;
        [...postalInput.value].forEach((ch, index) => {
            if (ch === '+' && index === 0) out += ch;
            else if (ch === '-' && !hyphen && /\d$/.test(out)) { out += ch; hyphen = true; }
            else if (/\d/.test(ch) && digits < 5) { out += ch; digits += 1; }
        });
        postalInput.value = out;
    });

    phoneInput.addEventListener('input', () => {
        // Só números, começa por 9 e segue a máscara 9XX XXX XXX
        let digits = phoneInput.value.replace(/\D/g, '');
        if (digits.startsWith('244') && digits.length > 9) digits = digits.slice(3);
        digits = digits.replace(/^[^9]+/, '').slice(0, 9);
        phoneInput.value = digits.replace(/^(\d{1,3})(\d{0,3})(\d{0,3})$/, (_, a, b2, c) => [a, b2, c].filter(Boolean).join(' '));
    });

    const paymentRadios = form.elements.payment_method ? Array.from(form.querySelectorAll('input[name="payment_method"]')) : [];
    function showPaymentDetails() {
        const chosen = form.elements.payment_method.value;
        document.querySelectorAll('[data-payment-details]').forEach((box) => { box.hidden = box.dataset.paymentDetails !== chosen; });
        const needsProof = paymentRadios.some((radio) => radio.checked && radio.dataset.requiresProof === '1');
        const proofBox = document.getElementById('proof-upload');
        if (proofBox) {
            proofBox.hidden = !needsProof;
        }
    }
    paymentRadios.forEach((radio) => radio.addEventListener('change', () => { renderSummary(); showPaymentDetails(); }));

    document.getElementById('checkout-apply-coupon').addEventListener('click', async () => {
        const code = couponInput.value.trim();
        if (!code) {
            couponFeedback.textContent = 'Digite o código do cupom.';
            return;
        }
        const button = document.getElementById('checkout-apply-coupon');
        button.disabled = true;
        couponFeedback.textContent = 'A validar cupom…';
        try {
            const response = await fetch('api/validate-coupon.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({ code, subtotal: subtotal() }),
            });
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error(result.message || 'Cupom inválido.');
            coupon = { code: result.code, discount_type: result.discount_type, discount_value: result.discount_value };
            sessionStorage.setItem('gasfacil_checkout_coupon', coupon.code);
            couponFeedback.textContent = result.message;
            renderSummary();
        } catch (error) {
            coupon = null;
            sessionStorage.removeItem('gasfacil_checkout_coupon');
            renderSummary();
            couponFeedback.textContent = error.message || 'Não foi possível validar o cupom.';
        } finally {
            button.disabled = false;
        }
    });

    document.getElementById('checkout-remove-coupon').addEventListener('click', () => {
        coupon = null;
        couponInput.value = '';
        couponFeedback.textContent = 'Cupom removido.';
        sessionStorage.removeItem('gasfacil_checkout_coupon');
        renderSummary();
    });

    couponInput.addEventListener('input', () => {
        if (coupon && couponInput.value.trim().toUpperCase() !== coupon.code) {
            coupon = null;
            couponFeedback.textContent = '';
            sessionStorage.removeItem('gasfacil_checkout_coupon');
            renderSummary();
        }
    });

    const storedCoupon = sessionStorage.getItem('gasfacil_checkout_coupon');
    if (storedCoupon) {
        couponInput.value = storedCoupon;
        document.getElementById('checkout-apply-coupon').click();
    }

    const copyButton = document.getElementById('copy-tracking-code');
    if (copyButton) {
        copyButton.addEventListener('click', async () => {
            const text = document.getElementById('tracking-code-display').textContent.trim();
            const label = copyButton.querySelector('span');
            let ok = false;
            try { await navigator.clipboard.writeText(text); ok = true; } catch {
                const area = document.createElement('textarea');
                area.value = text; area.style.position = 'fixed'; area.style.opacity = '0';
                document.body.append(area); area.select();
                try { ok = document.execCommand('copy'); } catch { ok = false; }
                area.remove();
            }
            copyButton.classList.toggle('is-copied', ok);
            label.textContent = ok ? 'Copiado!' : 'Copie manualmente';
            window.setTimeout(() => { copyButton.classList.remove('is-copied'); label.textContent = 'Copiar'; }, 2000);
        });
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!cart.length) return;
        feedback.textContent = '';
        feedback.classList.remove('is-error', 'is-success');
        setBusy(true);
        const proofInput = document.getElementById('checkout-proof');
        const proofFile = proofInput && !proofInput.closest('[hidden]') ? proofInput.files[0] : null;
        if (proofFile && proofFile.size > 5 * 1024 * 1024) { feedback.classList.add('is-error'); feedback.textContent = 'O comprovativo deve ter até 5 MB.'; setBusy(false); return; }
        const payload = Object.fromEntries([...new FormData(form).entries()].filter(([key, value]) => typeof value === 'string'));
        payload.items = cart.map(({ id, quantity }) => ({ id, quantity }));
        payload.coupon_code = coupon ? coupon.code : '';
        payload.csrf_token = form.elements.csrf_token.value;

        try {
            const response = await fetch('api/create-order.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify(payload),
            });
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error(result.message || 'Não foi possível enviar o pedido.');
            let proofNote = '';
            if (proofFile) {
                try {
                    const data = new FormData();
                    data.append('tracking_code', result.tracking_code);
                    data.append('proof', proofFile);
                    const up = await fetch('api/upload-proof.php', { method: 'POST', body: data, headers: { Accept: 'application/json' } });
                    const upResult = await up.json().catch(() => ({}));
                    proofNote = up.ok && upResult.success ? ' Comprovativo enviado para análise.' : ' Não conseguimos enviar o comprovativo: abra o acompanhamento do pedido e anexe-o lá.';
                } catch {
                    proofNote = ' Não conseguimos enviar o comprovativo: abra o acompanhamento do pedido e anexe-o lá.';
                }
            } else if (result.payment_status === 'awaiting_proof') {
                proofNote = ' Assim que a equipa confirmar o pedido e o estoque, anexe o comprovativo de pagamento no acompanhamento do pedido: sem ele não há entrega.';
            }
            sessionStorage.removeItem('gasfacil_checkout_items');
            sessionStorage.removeItem('gasfacil_checkout_coupon');
            layout.hidden = true;
            actionBar.hidden = true;
            document.querySelectorAll('.checkout-progress, .checkout-page-heading').forEach((el) => { el.hidden = true; });
            successState.hidden = false;
            document.getElementById('checkout-success-message').textContent = `Pedido #${result.order_id} recebido. Total estimado: ${formatMoney(result.total)}.${result.points_used ? ` Usou ${result.points_used} pontos (−${formatMoney(result.points_discount)}).` : ''}${proofNote}`;
            document.getElementById('tracking-code-display').textContent = result.tracking_code;
            document.getElementById('tracking-link').href = `track-order.php?code=${encodeURIComponent(result.tracking_code)}`;
            window.scrollTo({ top: 0, behavior: 'smooth' });
        } catch (error) {
            feedback.classList.add('is-error');
            feedback.textContent = error.message || 'Falha de conexão. Verifique a internet e tente novamente.';
            feedback.scrollIntoView({ behavior: 'smooth', block: 'center' });
        } finally {
            setBusy(false);
        }
    });
})();

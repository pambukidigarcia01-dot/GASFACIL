(() => {
    'use strict';

    const cart = new Map();
    const cartCount = document.getElementById('cart-count');
    const drawerCount = document.getElementById('drawer-count');
    const cartItems = document.getElementById('cart-items');
    const drawerFooter = document.getElementById('drawer-footer');
    const subtotalElement = document.getElementById('cart-subtotal');
    const checkoutTotal = document.getElementById('checkout-total');
    const drawer = document.getElementById('cart-drawer');
    const modal = document.getElementById('checkout-modal');
    const overlay = document.getElementById('overlay');
    const toast = document.getElementById('toast');
    const form = document.getElementById('checkout-form');
    const feedback = document.getElementById('form-feedback');
    const couponInput = document.getElementById('coupon-code');
    const couponFeedback = document.getElementById('coupon-feedback');
    const checkoutActionBar = document.getElementById('checkout-action-bar');
    const checkoutSubmit = document.getElementById('sticky-checkout-submit');
    let coupon = null;
    let toastTimeout;

    const formatMoney = (amount) => `Kz ${new Intl.NumberFormat('pt-AO', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(amount)}`;
    const getQuantity = () => [...cart.values()].reduce((total, item) => total + item.quantity, 0);
    const getTotal = () => [...cart.values()].reduce((total, item) => total + item.price * item.quantity, 0);
    const getDiscount = () => {
        if (!coupon) return 0;
        const subtotal = getTotal();
        const discount = coupon.discount_type === 'percent' ? subtotal * coupon.discount_value / 100 : coupon.discount_value;
        return Math.min(subtotal, discount);
    };
    const getInterest = () => form.elements.payment_method.value === 'credit' ? (getTotal() - getDiscount()) * 0.05 : 0;

    function showToast(message) {
        toast.textContent = message;
        toast.classList.add('is-visible');
        window.clearTimeout(toastTimeout);
        toastTimeout = window.setTimeout(() => toast.classList.remove('is-visible'), 2300);
    }

    function updateCart() {
        const quantity = getQuantity();
        const subtotal = getTotal();
        const discount = getDiscount();
        const interest = getInterest();
        const total = subtotal - discount + interest;
        cartCount.textContent = String(quantity);
        drawerCount.textContent = `(${quantity})`;
        subtotalElement.textContent = formatMoney(total);
        document.querySelector('.subtotal-row span').textContent = 'Total estimado';
        checkoutTotal.textContent = formatMoney(total);
        document.getElementById('sticky-checkout-total').textContent = formatMoney(total);
        document.getElementById('checkout-subtotal').textContent = formatMoney(subtotal);
        document.getElementById('checkout-discount').textContent = `− ${formatMoney(discount)}`;
        document.getElementById('checkout-interest').textContent = formatMoney(interest);
        document.getElementById('checkout-discount-row').hidden = discount <= 0;
        document.getElementById('checkout-interest-row').hidden = interest <= 0;
        document.getElementById('remove-coupon').hidden = !coupon;
        if (coupon) couponFeedback.textContent = `Cupom ${coupon.code}: desconto de ${formatMoney(discount)}.`;
        document.querySelectorAll('.add-button').forEach((button) => {
            const item = cart.get(Number(button.dataset.productId));
            const stock = Number(button.dataset.stock);
            button.disabled = stock < 1 || Boolean(item && (item.quantity >= stock || item.quantity >= 20));
            button.title = item && item.quantity >= 20 ? 'Limite de 20 unidades por pedido' : button.disabled ? 'Limite de estoque atingido' : 'Adicionar ao pedido';
        });
        drawerFooter.hidden = quantity === 0;

        if (quantity === 0) {
            cartItems.innerHTML = '<div class="empty-cart"><span>▱</span><h3>Seu carrinho está vazio</h3><p>Escolha seus produtos para começar.</p><button class="button button-dark" id="continue-shopping" type="button">Ver produtos</button></div>';
            return;
        }

        cartItems.innerHTML = [...cart.values()].map((item) => `
            <article class="cart-line">
                <span class="mini-cylinder">GÁS<br>FACIL</span>
                <div><h3>${escapeHTML(item.name)}</h3><p>${escapeHTML(item.weight)} · ${formatMoney(item.price)}</p>
                    <div class="quantity-controls"><button type="button" data-action="decrease" data-id="${item.id}" aria-label="Diminuir quantidade">−</button><span>${item.quantity}</span><button type="button" data-action="increase" data-id="${item.id}" aria-label="Aumentar quantidade">+</button></div>
                </div>
                <div class="cart-line-price">${formatMoney(item.price * item.quantity)}<button class="remove-item" type="button" data-action="remove" data-id="${item.id}">Remover</button></div>
            </article>`).join('');
    }

    function escapeHTML(value) {
        return String(value).replace(/[&<>"']/g, (character) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[character]);
    }

    function updateOverlay() {
        const visible = drawer.classList.contains('is-open') || modal.classList.contains('is-open');
        overlay.classList.toggle('is-visible', visible);
        document.body.classList.toggle('no-scroll', visible);
    }

    function openDrawer() {
        drawer.classList.add('is-open');
        drawer.setAttribute('aria-hidden', 'false');
        updateOverlay();
    }

    function closeDrawer() {
        drawer.classList.remove('is-open');
        drawer.setAttribute('aria-hidden', 'true');
        updateOverlay();
    }

    function openModal() {
        if (cart.size === 0) return;
        const checkoutItems = [...cart.values()].map(({ id, name, weight, price, quantity }) => ({ id, name, weight, price, quantity }));
        sessionStorage.setItem('gasfacil_checkout_items', JSON.stringify(checkoutItems));
        if (coupon) sessionStorage.setItem('gasfacil_checkout_coupon', coupon.code);
        else sessionStorage.removeItem('gasfacil_checkout_coupon');
        window.location.assign('checkout.php');
    }

    function closeModal() {
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        checkoutActionBar.hidden = true;
        updateOverlay();
    }

    document.querySelectorAll('.add-button').forEach((button) => button.addEventListener('click', () => {
        const id = Number(button.dataset.productId);
        const existing = cart.get(id);
        if (existing) existing.quantity += 1;
        else cart.set(id, { id, name: button.dataset.productName, weight: button.dataset.productWeight, price: Number(button.dataset.productPrice), stock: Number(button.dataset.stock), quantity: 1 });
        updateCart();
        showToast(`${button.dataset.productName} adicionado ao pedido`);
    }));

    document.getElementById('open-cart').addEventListener('click', openDrawer);
    document.getElementById('close-cart').addEventListener('click', closeDrawer);
    document.getElementById('close-checkout').addEventListener('click', closeModal);
    document.getElementById('checkout-button').addEventListener('click', openModal);
    document.getElementById('checkout-button').innerHTML = 'Ir para entrega <span>→</span>';
    document.getElementById('checkout-title').textContent = 'Finalizar pedido';
    document.querySelector('#checkout-modal .eyebrow').textContent = 'ETAPA 2 · ENTREGA E PAGAMENTO';
    document.getElementById('continue-shopping').addEventListener('click', closeDrawer);
    overlay.addEventListener('click', () => { closeDrawer(); closeModal(); });
    document.getElementById('menu-toggle').addEventListener('click', () => document.querySelector('.main-nav').classList.toggle('is-open'));
    document.querySelectorAll('.main-nav a').forEach((link) => link.addEventListener('click', () => document.querySelector('.main-nav').classList.remove('is-open')));
    form.elements.payment_method.addEventListener('change', updateCart);

    document.getElementById('apply-coupon').addEventListener('click', async () => {
        const code = couponInput.value.trim();
        if (!code) {
            couponFeedback.textContent = 'Digite o código do cupom.';
            return;
        }
        const button = document.getElementById('apply-coupon');
        button.disabled = true;
        couponFeedback.textContent = 'Validando cupom…';
        try {
            const response = await fetch('api/validate-coupon.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({ code, subtotal: getTotal() }),
            });
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error(result.message || 'Cupom inválido.');
            coupon = { code: result.code, discount_type: result.discount_type, discount_value: result.discount_value };
            couponFeedback.textContent = result.message;
            updateCart();
        } catch (error) {
            coupon = null;
            updateCart();
            couponFeedback.textContent = error.message || 'Não foi possível validar o cupom.';
        } finally {
            button.disabled = false;
        }
    });
    document.getElementById('remove-coupon').addEventListener('click', () => {
        coupon = null;
        couponInput.value = '';
        couponFeedback.textContent = 'Cupom removido.';
        updateCart();
    });
    couponInput.addEventListener('input', () => {
        if (coupon && couponInput.value.trim().toUpperCase() !== coupon.code) {
            coupon = null;
            couponFeedback.textContent = '';
            updateCart();
        }
    });

    cartItems.addEventListener('click', (event) => {
        if (event.target.closest('#continue-shopping')) {
            closeDrawer();
            return;
        }
        const button = event.target.closest('[data-action]');
        if (!button) return;
        const id = Number(button.dataset.id);
        const item = cart.get(id);
        if (!item) return;
        if (button.dataset.action === 'increase' && item.quantity < item.stock && item.quantity < 20) item.quantity += 1;
        if (button.dataset.action === 'decrease') item.quantity -= 1;
        if (button.dataset.action === 'remove' || item.quantity <= 0) cart.delete(id);
        updateCart();
    });

    const phoneInput = form.elements.phone;
    phoneInput.addEventListener('input', () => {
        const digits = phoneInput.value.replace(/\D/g, '').slice(0, 12);
        const localNumber = digits.startsWith('244') ? digits.slice(3) : digits;
        const prefix = digits.startsWith('244') ? '+244 ' : '';
        phoneInput.value = prefix + localNumber.replace(/^(\d{3})(\d{0,3})(\d{0,3})$/, (_, first, second, third) => [first, second, third].filter(Boolean).join(' '));
    });
    const postalInput = form.elements.postal_code;
    postalInput.addEventListener('input', () => {
        postalInput.value = postalInput.value.slice(0, 30);
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        feedback.textContent = '';
        const submitButton = checkoutSubmit;
        submitButton.disabled = true;
        submitButton.innerHTML = 'Enviando pedido…';
        const payload = Object.fromEntries(new FormData(form).entries());
        payload.items = [...cart.values()].map(({ id, quantity }) => ({ id, quantity }));
        payload.coupon_code = coupon ? coupon.code : '';

        try {
            const response = await fetch('api/create-order.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify(payload),
            });
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error(result.message || 'Não foi possível concluir seu pedido.');
            feedback.classList.add('success');
            feedback.textContent = `Pedido #${result.order_id} registrado no total de ${formatMoney(result.total)}. A equipe confirmará a venda e a entrega.`;
            checkoutActionBar.hidden = true;
            cart.clear();
            coupon = null;
            updateCart();
            form.reset();
            couponFeedback.textContent = '';
            showToast('Pedido enviado; aguardando confirmação da equipe.');
            window.setTimeout(closeModal, 4200);
        } catch (error) {
            feedback.classList.remove('success');
            feedback.textContent = error.message || 'Falha de conexão. Tente novamente.';
        } finally {
            submitButton.disabled = false;
            submitButton.innerHTML = 'Confirmar pedido <span>→</span>';
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') { closeDrawer(); closeModal(); }
    });

    updateCart();
})();

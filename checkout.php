<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/payment_methods.php';
require_once __DIR__ . '/includes/angola_locations.php';

use App\Core\Session;

Session::start('gasfacil_checkout');
$checkoutCsrf = Session::token('checkout_csrf');
try {
    $paymentMethods = getPaymentMethods(getConnection(), true);
} catch (Throwable $exception) {
    $paymentMethods = [];
}
?>
<!doctype html>
<html lang="pt-AO">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f5f1e8">
    <meta name="description" content="Finalize o seu pedido GÁS FACIL.">
    <title>Finalizar pedido — GÁS FACIL</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>">
    <link rel="stylesheet" href="assets/css/brand.css?v=<?= filemtime(__DIR__ . '/assets/css/brand.css') ?>">
    <link rel="stylesheet" href="assets/css/checkout-extras.css?v=<?= filemtime(__DIR__ . '/assets/css/checkout-extras.css') ?>">
    <link rel="stylesheet" href="assets/css/checkout-page.css?v=<?= filemtime(__DIR__ . '/assets/css/checkout-page.css') ?>">
    <link rel="stylesheet" href="assets/css/lang.css?v=<?= filemtime(__DIR__ . '/assets/css/lang.css') ?>">
    <link rel="stylesheet" href="assets/css/searchable-select.css?v=<?= filemtime(__DIR__ . '/assets/css/searchable-select.css') ?>">
    <link rel="stylesheet" href="assets/css/site-loading.css?v=<?= filemtime(__DIR__ . '/assets/css/site-loading.css') ?>">
</head>
<body class="checkout-page-body">
<div id="google_translate_element" hidden></div><header class="checkout-page-header">
    <a translate="no" class="brand" href="index.php" aria-label="GÁS FACIL — voltar à loja"><span class="brand-mark" aria-hidden="true"><i></i></span><span>GÁS <span class="brand-accent">FACIL</span><small>FINALIZAÇÃO DO PEDIDO</small></span></a>
    <div class="header-right"><a class="checkout-back-link" href="index.php#produtos">← Voltar à loja</a></div>
</header>
<main class="checkout-page-main">
    <nav class="checkout-progress" aria-label="Etapas do pedido"><span class="is-done"><b>1</b> Produtos</span><i></i><span class="is-current"><b>2</b> Entrega e pagamento</span><i></i><span><b>3</b> Confirmação</span></nav>
    <div class="checkout-page-heading"><div><p class="eyebrow">ÚLTIMA ETAPA</p><h1>Finalize o seu pedido</h1><p>Informe o contacto e o endereço. O pedido só será enviado ao Admin depois de tocar em “Finalizar pedido”.</p></div></div>
    <div class="checkout-page-layout" id="checkout-layout">
        <section class="checkout-form-panel">
            <form id="dedicated-checkout-form">
                <section class="checkout-form-section"><div class="checkout-section-heading"><span>01</span><div><h2>Dados do cliente</h2><p>O telefone identifica o seu cadastro e o histórico de compras.</p></div></div>
                    <div class="checkout-fields"><label class="field field-full">Nome completo<input name="customer_name" type="text" autocomplete="name" maxlength="120" placeholder="Nome do cliente" required></label><label class="field">Código postal <span>(opcional)</span><input name="postal_code" type="text" autocomplete="postal-code" inputmode="tel" maxlength="12" pattern="\+?\d{1,5}(-\d{1,5})?" title="Até 5 números; pode começar com + ou ter um hífen (-)." value="+244" placeholder="Se disponível"></label><label class="field">Número de telefone<input name="phone" type="tel" autocomplete="tel" inputmode="tel" maxlength="11" pattern="9\d{2} \d{3} \d{3}" title="Número angolano: 9XX XXX XXX (só números)" placeholder="9XX XXX XXX" required></label></div>
                </section>
                <section class="checkout-form-section"><div class="checkout-section-heading"><span>02</span><div><h2>Local de entrega</h2><p>Preencha o endereço onde devemos entregar o gás.</p></div></div>
                    <div class="checkout-fields">
                        <div class="field ss-field" data-ss="province"><label for="ss-province">Província</label><div class="ss"><input id="ss-province" class="ss-input" type="text" autocomplete="off" placeholder="Selecione a província" role="combobox" aria-expanded="false" aria-controls="ss-province-list" required><input type="hidden" name="province"><ul translate="no" class="ss-list" id="ss-province-list" role="listbox" hidden></ul></div></div>
                        <div class="field ss-field" data-ss="municipality"><label for="ss-municipality">Município</label><div class="ss"><input id="ss-municipality" class="ss-input" type="text" autocomplete="off" placeholder="Primeiro escolha a província" role="combobox" aria-expanded="false" aria-controls="ss-municipality-list" required disabled><input type="hidden" name="municipality"><ul translate="no" class="ss-list" id="ss-municipality-list" role="listbox" hidden></ul></div></div>
                        <div class="field ss-field" data-ss="commune"><label for="ss-commune">Comuna</label><div class="ss"><input id="ss-commune" class="ss-input" type="text" autocomplete="off" placeholder="Primeiro escolha o município" role="combobox" aria-expanded="false" aria-controls="ss-commune-list" required disabled><input type="hidden" name="commune"><ul translate="no" class="ss-list" id="ss-commune-list" role="listbox" hidden></ul></div></div>
                        <label class="field">Bairro<input name="neighborhood" type="text" autocomplete="address-level3" maxlength="100" placeholder="Bairro" required></label>
                        <label class="field">Rua <span>(opcional)</span><input name="street" type="text" autocomplete="street-address" maxlength="180" placeholder="Ex.: Rua da Missão"></label>
                        <label class="field">Nº da casa <span>(opcional)</span><input name="street_number" type="text" maxlength="20" value="S/N" placeholder="S/N"></label>
                    </div>
                    <script type="application/json" id="angola-data"><?= json_encode(['provinces' => angolaLocations()], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
                </section>
                <section class="checkout-form-section"><div class="checkout-section-heading"><span>03</span><div><h2>Forma de pagamento</h2><p>Selecione como pretende pagar o pedido.</p></div></div>
                    <?php if (!$paymentMethods): ?><p class="payment-none">Nenhuma forma de pagamento disponível no momento. Fale com o atendimento.</p><?php else: ?><fieldset class="payment-options"><legend class="sr-only">Forma de pagamento</legend><?php foreach ($paymentMethods as $method): ?><label class="payment-option<?= $method['code'] === 'credit' ? ' payment-option-credit' : '' ?>"><input type="radio" name="payment_method" value="<?= h($method['code']) ?>"<?= (int)$method['requires_proof'] === 1 ? ' data-requires-proof="1"' : '' ?> required><span><strong><?= h($method['label']) ?></strong><small><?= h($method['description']) ?></small></span></label><?php endforeach; ?></fieldset>
                    <?php foreach ($paymentMethods as $method): if (trim((string)$method['details']) === '') continue; ?><div class="payment-details" data-payment-details="<?= h($method['code']) ?>" hidden><strong>Como pagar com <?= h($method['label']) ?></strong><p><?= h((string)$method['details']) ?></p></div><?php endforeach; ?><div class="proof-upload" id="proof-upload" hidden><label for="checkout-proof">Comprovativo de pagamento <span>(opcional agora · foto ou PDF · até 5 MB)</span></label><input id="checkout-proof" name="proof_file" type="file" accept="image/jpeg,image/png,image/webp,application/pdf"><small>Pode anexar já o comprovativo, ou depois de a equipa confirmar o pedido e a disponibilidade de estoque. Atenção: sem o pagamento aprovado não há entrega.</small></div><?php endif; ?>
                </section>
                <section class="checkout-form-section checkout-coupon-section"><div class="checkout-section-heading"><span>04</span><div><h2>Cupom e observações</h2><p>Use um código promocional se tiver.</p></div></div>
                    <div class="checkout-fields"><div class="field field-full coupon-field"><label for="checkout-coupon-code">Cupom de desconto</label><div class="coupon-controls"><input id="checkout-coupon-code" type="text" maxlength="40" placeholder="Digite o seu código"><button id="checkout-apply-coupon" class="small-button" type="button">Aplicar</button><button id="checkout-remove-coupon" class="small-button coupon-remove" type="button" hidden>Remover</button></div><small id="checkout-coupon-feedback" role="status"></small></div><label class="field field-full points-field"><span class="points-check"><input type="checkbox" name="use_points" value="1"> Usar os meus pontos neste pedido</span><small>Disponível a partir de 200 pontos · cada 10 pontos valem 100 Kz. Ganha 20 pontos por cada pedido entregue. O telefone acima identifica a sua conta de pontos.</small></label><label class="field field-full">Observações <span>(opcional)</span><textarea name="notes" rows="3" maxlength="500" placeholder="Instruções para localizar o endereço"></textarea></label></div>
                </section>
                <div class="checkout-page-feedback" id="checkout-page-feedback" role="alert" aria-live="polite"></div>
                <input type="hidden" name="csrf_token" value="<?= h($checkoutCsrf) ?>">
                <button class="button button-primary checkout-page-submit" type="submit">Finalizar pedido <span>→</span></button>
                <p class="checkout-submit-note">O pedido será enviado ao Admin para confirmação. O estoque só é baixado quando o Admin confirma a venda.</p>
            </form>
        </section>
        <aside class="checkout-summary-panel"><div class="summary-panel-heading"><div><p class="eyebrow">REVISÃO</p><h2>Resumo do pedido</h2></div><a href="index.php#produtos">Editar produtos</a></div><div id="checkout-page-items" class="checkout-page-items"></div><div class="checkout-summary-totals"><div><span>Produtos</span><strong id="checkout-page-subtotal">Kz 0,00</strong></div><div id="checkout-page-discount-row" hidden><span>Desconto</span><strong id="checkout-page-discount">− Kz 0,00</strong></div><div id="checkout-page-interest-row" hidden><span>Juros do crédito (5%)</span><strong id="checkout-page-interest">Kz 0,00</strong></div><div class="checkout-summary-grand"><span>Total estimado <small>Frete a combinar</small></span><strong id="checkout-page-total">Kz 0,00</strong></div></div><p class="checkout-admin-note"><span aria-hidden="true">✓</span> Ao finalizar, o pedido aparece no painel Admin para atendimento.</p></aside>
    </div>
    <section class="checkout-empty-state" id="checkout-empty-state" hidden><span>▱</span><h2>Seu carrinho está vazio</h2><p>Volte à loja e adicione um produto antes de finalizar.</p><a class="button button-dark" href="index.php#produtos">Voltar aos produtos</a></section>
    <section class="checkout-success-state" id="checkout-success-state" hidden><span class="success-check" aria-hidden="true">✓</span><p class="eyebrow">PEDIDO ENVIADO</p><h1>Recebemos o seu pedido.</h1><p id="checkout-success-message"></p><p>Guarde este código único para consultar os detalhes e o estado do pedido:</p><div class="tracking-code-row"><p class="tracking-code-display" id="tracking-code-display"></p><button type="button" class="copy-code-button" id="copy-tracking-code" aria-label="Copiar código de rastreio"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 012-2h9"/></svg><span>Copiar</span></button></div><a class="button button-primary" id="tracking-link" href="track-order.php">Acompanhar pedido <span>→</span></a><p>O pedido já está disponível no painel Admin, aguardando confirmação da equipa.</p><a class="checkout-store-link" href="index.php">Voltar à loja</a></section>
</main>
<div class="checkout-page-action" id="checkout-page-action" hidden><div><span>Total estimado</span><strong id="checkout-page-sticky-total">Kz 0,00</strong></div><button class="button button-primary" type="submit" form="dedicated-checkout-form">Finalizar pedido <span>→</span></button></div>
<script src="assets/js/searchable-select.js?v=<?= filemtime(__DIR__ . '/assets/js/searchable-select.js') ?>" defer></script>
<script src="assets/js/site-loading.js?v=<?= filemtime(__DIR__ . '/assets/js/site-loading.js') ?>" defer></script>
<script src="assets/js/checkout-page.js?v=<?= filemtime(__DIR__ . '/assets/js/checkout-page.js') ?>" defer></script>
<div class="lang-switcher" translate="no" role="group" aria-label="Idioma / Language / Langue / Lokota"><button type="button" class="lang-toggle" aria-label="Idioma / Language" aria-expanded="false"><svg class="lang-globe" viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M4.5 8.5h15M4.5 15.5h15"/><ellipse class="lang-meridian" cx="12" cy="12" rx="4.2" ry="9"/></svg></button><div class="lang-list"><button type="button" data-lang="pt" data-tip="Português" aria-label="Português">PT</button><button type="button" data-lang="en" data-tip="English" aria-label="English">EN</button><button type="button" data-lang="fr" data-tip="Français" aria-label="Français">FR</button><button type="button" data-lang="ln" data-tip="Lingála" aria-label="Lingála">LN</button><button type="button" data-lang="kg" data-tip="Kikongo" aria-label="Kikongo">KG</button></div></div>
<script src="assets/js/translate.js?v=<?= filemtime(__DIR__ . '/assets/js/translate.js') ?>" defer></script>
</body>
</html>

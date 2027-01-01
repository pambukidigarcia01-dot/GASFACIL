<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/order_tracking.php';
require_once __DIR__ . '/includes/store_rules.php';
require_once __DIR__ . '/includes/admin_operations.php';
require_once __DIR__ . '/includes/payment_methods.php';
require_once __DIR__ . '/includes/angola_locations.php';

$code = strtolower(trim((string)($_GET['code'] ?? '')));
$order = null;
$error = '';
$statusLabels = ['new' => 'Aguardando confirmação', 'confirmed' => 'Pedido confirmado', 'delivering' => 'Em entrega', 'completed' => 'Entregue', 'cancelled' => 'Cancelado'];
$paymentLabels = ['paypay' => 'PayPay', 'bank' => 'Pagamento via banco', 'express' => 'Pagamento Express', 'cash' => 'Pagamento em mão', 'credit' => 'Crédito de cliente'];

$paymentInfo = null;
if ($code !== '') {
    if (!preg_match('/^[a-f0-9]{32}$/', $code)) {
        $error = 'O código informado não tem o formato esperado.';
    } else {
        try {
            $pdo = getConnection();
            ensureOrderTrackingSchema($pdo);
            expireUnpaidOrders($pdo);
            $order = findOrderByTrackingCode($pdo, $code);
            if ($order) {
                $paymentInfo = getPaymentMethod($pdo, (string)$order['payment_method']);
                if ($paymentInfo) {
                    $paymentLabels[(string)$order['payment_method']] = (string)$paymentInfo['label'];
                }
            }
            if (!$order) {
                $error = 'Não encontramos um pedido com esse código. Confira os 32 caracteres e tente novamente.';
            }
        } catch (Throwable $exception) {
            error_log('Falha ao carregar página de rastreio: ' . $exception->getMessage());
            $error = 'Não foi possível consultar o pedido agora. Tente novamente mais tarde.';
        }
    }
}
?>
<!doctype html>
<html lang="pt-AO">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f5f1e8">
    <title>Rastrear pedido — GÁS FACIL</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>">
    <link rel="stylesheet" href="assets/css/brand.css?v=<?= filemtime(__DIR__ . '/assets/css/brand.css') ?>">
    <link rel="stylesheet" href="assets/css/order-tracking.css?v=<?= filemtime(__DIR__ . '/assets/css/order-tracking.css') ?>">
    <link rel="stylesheet" href="assets/css/lang.css?v=<?= filemtime(__DIR__ . '/assets/css/lang.css') ?>">
    <link rel="stylesheet" href="assets/css/site-loading.css?v=<?= filemtime(__DIR__ . '/assets/css/site-loading.css') ?>">
</head>
<body class="tracking-page-body">
<div id="google_translate_element" hidden></div><header class="tracking-header"><a translate="no" class="brand" href="index.php"><span class="brand-mark" aria-hidden="true"><i></i></span><span>GÁS <span class="brand-accent">FACIL</span><small>RASTREAMENTO DE PEDIDO</small></span></a><div class="header-right"><a href="index.php#produtos">Voltar à loja</a></div></header>
<main class="tracking-main">
    <?php if (!$order): ?>
        <section class="tracking-lookup"><p class="eyebrow">ÁREA DO CLIENTE</p><h1>Acompanhe o seu pedido</h1><p>Digite o código de rastreio que recebeu ao finalizar a compra.</p><?php if ($error !== ''): ?><div class="tracking-error" role="alert"><?= h($error) ?></div><?php endif; ?><form method="get" action="track-order.php"><label for="tracking-code-input">Código de rastreio</label><div class="tracking-lookup-row"><input id="tracking-code-input" name="code" type="text" minlength="32" maxlength="32" pattern="[a-fA-F0-9]{32}" autocomplete="off" placeholder="32 caracteres" required><button class="button button-primary" type="submit">Consultar pedido <span>→</span></button></div></form><small>O código é exclusivo do seu pedido. Guarde-o para consultar novamente.</small></section>
    <?php else: ?>
        <section class="tracking-order" id="tracking-order" data-tracking-code="<?= h($code) ?>" data-current-status="<?= h($order['status']) ?>" data-payment-status="<?= h((string)$order['payment_status']) ?>">
            <div class="tracking-title"><div><p class="eyebrow">ACOMPANHAMENTO EM TEMPO REAL</p><h1>Pedido #<?= (int)$order['id'] ?></h1><p>Código de rastreio <strong><?= h($order['tracking_code']) ?></strong></p></div><button class="copy-code-button" id="copy-tracking-code" type="button">Copiar código</button></div>
            <?php $needsProofNow = $order['status'] === 'confirmed' && in_array((string)$order['payment_status'], ['awaiting_proof', 'rejected'], true); ?>
            <?php $deadlineText = !empty($order['payment_deadline']) ? date('d/m/Y H:i', strtotime((string)$order['payment_deadline'])) : ''; ?>
            <div class="tracking-alert <?= $order['status'] === 'delivering' ? 'is-on-way' : '' ?>" id="tracking-alert" role="status" aria-live="polite" tabindex="-1"><?= h($needsProofNow ? 'Pedido confirmado e com estoque disponível! Anexe agora o comprovativo de pagamento: sem ele a entrega não sai.' . ($deadlineText !== '' ? ' Prazo: ' . $deadlineText . ' — depois disso o pedido é cancelado automaticamente.' : '') : trackingStatusMessage($order['status'])) ?></div>
            <div class="tracking-grid"><div class="tracking-right"><div id="tracking-route-slot"><?php if (!empty($order['route'])): $route = $order['route']; ?><section class="tracking-panel tracking-route-panel"><div class="tracking-route"><p class="eyebrow">ROTA DE ENTREGA</p><strong><?= h($route['route_name']) ?></strong><dl class="tracking-route-details"><div><dt>Estado da rota</dt><dd><?= h(['scheduled' => 'Planejada', 'in_progress' => 'Em andamento', 'completed' => 'Concluída'][$route['status']] ?? $route['status']) ?></dd></div><div><dt>Veículo</dt><dd><?= h($route['model']) ?> · <?= h($route['plate']) ?></dd></div><div><dt>Motorista</dt><dd><?= h($route['driver_name']) ?></dd></div><div><dt>Contacto</dt><dd><a href="tel:<?= h($route['driver_phone']) ?>"><?= h($route['driver_phone']) ?></a></dd></div></dl><?php if ($route['notes']): ?><p class="tracking-route-notes"><?= nl2br(h($route['notes'])) ?></p><?php endif; ?></div></section><?php endif; ?></div><section class="tracking-panel tracking-status-panel"><p class="eyebrow">ESTADO ATUAL</p><span class="tracking-status status-<?= h($order['status']) ?>" id="tracking-status"><?= h($statusLabels[$order['status']] ?? 'Indisponível') ?></span><p class="tracking-updated">Atualizado em <time id="tracking-updated"><?= h(date('d/m/Y H:i', strtotime($order['updated_at']))) ?></time></p><ol class="tracking-timeline" id="tracking-timeline"><?php foreach ($order['history'] as $event): ?><li class="<?= $event['status'] === $order['status'] ? 'is-current' : 'is-past' ?>"><span class="timeline-dot"></span><div><strong><?= h($statusLabels[$event['status']] ?? $event['status']) ?></strong><p><?= h($event['message']) ?></p><time><?= h(date('d/m/Y H:i', strtotime($event['created_at']))) ?></time></div></li><?php endforeach; ?></ol></section></div>
                <aside class="tracking-panel" id="tracking-aside"><div class="tracking-panel-heading"><p class="eyebrow">RESUMO DA COMPRA</p><strong><?= money((float)$order['total']) ?></strong></div><div class="tracking-items"><?php foreach ($order['items'] as $item): ?><div class="tracking-item"><span><?= (int)$item['quantity'] ?>× <?= h($item['product_name']) ?></span><strong><?= money((float)$item['line_total']) ?></strong></div><?php endforeach; ?></div><dl class="tracking-totals"><div><dt>Subtotal</dt><dd><?= money((float)$order['subtotal']) ?></dd></div><?php if ((float)$order['discount_amount'] > 0): ?><div><dt>Desconto<?= $order['coupon_code'] ? ' · ' . h($order['coupon_code']) : '' ?></dt><dd>− <?= money((float)$order['discount_amount']) ?></dd></div><?php endif; ?><?php if ((int)$order['points_used'] > 0): ?><div><dt>Pontos usados (<?= (int)$order['points_used'] ?>)</dt><dd>− <?= money(pointsToMoney((int)$order['points_used'])) ?></dd></div><?php endif; ?><?php if ((float)$order['interest_amount'] > 0): ?><div><dt>Juros (<?= h(number_format((float)$order['interest_rate'], 0)) ?>%)</dt><dd><?= money((float)$order['interest_amount']) ?></dd></div><?php endif; ?><div><dt>Pagamento</dt><dd><?= h($paymentLabels[$order['payment_method']] ?? $order['payment_method']) ?></dd></div></dl><div class="tracking-points"><span>Os seus pontos</span><strong><?= (int)$order['points_balance'] ?> pts</strong><small><?= (int)$order['points_balance'] >= POINTS_MIN_REDEEM ? 'Valem ' . money(pointsToMoney((int)$order['points_balance'])) . ' no próximo pedido' : 'Use a partir de ' . POINTS_MIN_REDEEM . ' pontos · 10 pts = 100 Kz' ?></small></div><?php if ($paymentInfo && trim((string)$paymentInfo['details']) !== ''): ?><div class="tracking-payment-info"><p class="eyebrow">DETALHES DO PAGAMENTO</p><p><?= h((string)$paymentInfo['details']) ?></p></div><?php endif; ?><?php if (($order['payment_status'] ?? 'not_required') !== 'not_required'): $ps = (string)$order['payment_status']; ?><div class="proof-panel proof-panel-<?= h($ps) ?><?= $needsProofNow ? ' is-urgent' : '' ?>" id="proof-panel"><p class="eyebrow">COMPROVATIVO DE PAGAMENTO</p><strong class="proof-state"><?= h(paymentStatusLabel($ps)) ?></strong>
                    <p class="proof-help"><?= h(['awaiting_proof' => $order['status'] === 'new' ? 'Assim que a equipa confirmar o pedido e o estoque, pague conforme os detalhes acima e anexe aqui o comprovativo (foto ou PDF). Pode anexá-lo já, se preferir. Sem pagamento aprovado não há entrega.' : 'Pague conforme os detalhes acima e anexe aqui a foto ou o PDF do comprovativo. O pedido só segue para entrega depois de aprovado pela equipa.', 'under_review' => 'Recebemos o seu comprovativo e a equipa está a analisá-lo. Não precisa de enviar mais nada: só poderá anexar outro se este for recusado.', 'approved' => 'Pagamento confirmado. O seu pedido pode seguir para entrega.', 'rejected' => 'O comprovativo não foi aceite. Veja o motivo abaixo e envie um novo ficheiro.'][$ps] ?? '') ?></p>
                    <?php if ($order['proofs']): ?><ul class="proof-list"><?php foreach ($order['proofs'] as $proof): ?><li><a href="api/payment-proof.php?id=<?= (int)$proof['id'] ?>&amp;code=<?= h($code) ?>" target="_blank" rel="noopener"><?= h($proof['original_name']) ?></a><span class="proof-tag proof-tag-<?= h($proof['status']) ?>"><?= ['pending' => 'Em análise', 'approved' => 'Aprovado', 'rejected' => 'Recusado'][$proof['status']] ?? '' ?></span><?php if ($proof['status'] === 'rejected' && $proof['review_note']): ?><small>Motivo: <?= h($proof['review_note']) ?></small><?php endif; ?></li><?php endforeach; ?></ul><?php endif; ?>
                    <?php if (in_array($ps, ['awaiting_proof', 'rejected'], true) && $order['status'] !== 'cancelled'): ?><form class="proof-form" id="proof-form" method="post"><label for="proof-file">Anexar comprovativo <span>(JPG, PNG, WebP ou PDF · até 5 MB)</span></label><input id="proof-file" name="proof" type="file" accept="image/jpeg,image/png,image/webp,application/pdf" required><button class="button button-primary" type="submit">Enviar comprovativo <span>↑</span></button><small class="proof-feedback" id="proof-feedback" role="alert"></small></form><?php endif; ?></div><?php endif; ?>
<div class="tracking-delivery"><p class="eyebrow">ENTREGA</p><strong><?= h($order['customer_name']) ?></strong><a href="tel:<?= h($order['phone']) ?>"><?= h($order['phone']) ?></a><dl class="address-list"><?php foreach (addressRows($order) as [$addrLabel, $addrValue]): ?><div><dt><?= h($addrLabel) ?></dt><dd><?= h($addrValue) ?></dd></div><?php endforeach; ?></dl><?php if ($order['notes']): ?><p><strong>Observação:</strong> <?= h($order['notes']) ?></p><?php endif; ?></div></aside></div>
            <p class="tracking-refresh-note">Esta página verifica atualizações automaticamente. Mantenha-a aberta para receber o aviso de que o pedido está a caminho.</p>
        </section>
    <?php endif; ?>
</main>
<script src="assets/js/site-loading.js?v=<?= filemtime(__DIR__ . '/assets/js/site-loading.js') ?>" defer></script>
<script src="assets/js/track-order.js?v=<?= filemtime(__DIR__ . '/assets/js/track-order.js') ?>" defer></script>
<div class="lang-switcher" translate="no" role="group" aria-label="Idioma / Language / Langue / Lokota"><button type="button" class="lang-toggle" aria-label="Idioma / Language" aria-expanded="false"><svg class="lang-globe" viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M4.5 8.5h15M4.5 15.5h15"/><ellipse class="lang-meridian" cx="12" cy="12" rx="4.2" ry="9"/></svg></button><div class="lang-list"><button type="button" data-lang="pt" data-tip="Português" aria-label="Português">PT</button><button type="button" data-lang="en" data-tip="English" aria-label="English">EN</button><button type="button" data-lang="fr" data-tip="Français" aria-label="Français">FR</button><button type="button" data-lang="ln" data-tip="Lingála" aria-label="Lingála">LN</button><button type="button" data-lang="kg" data-tip="Kikongo" aria-label="Kikongo">KG</button></div></div>
<script src="assets/js/translate.js?v=<?= filemtime(__DIR__ . '/assets/js/translate.js') ?>" defer></script>
</body>
</html>

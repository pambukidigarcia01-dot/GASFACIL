<?php
declare(strict_types=1);

require_once __DIR__ . '/payment_proofs.php';

function ensureLoyaltySchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $col = $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'orders' AND column_name = 'points_used'");
    if ((int)$col->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE orders ADD COLUMN points_used INT UNSIGNED NOT NULL DEFAULT 0');
    }
    $reason = (string)$pdo->query("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'loyalty_transactions' AND column_name = 'reason'")->fetchColumn();
    if ($reason !== '' && !str_contains($reason, "'redeem'")) {
        $pdo->exec("ALTER TABLE loyalty_transactions MODIFY reason ENUM('purchase', 'reversal', 'redeem') NOT NULL");
    }
    $pts = (string)$pdo->query("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'customers' AND column_name = 'loyalty_points'")->fetchColumn();
    if (str_contains($pts, 'unsigned')) {
        $pdo->exec('ALTER TABLE customers MODIFY loyalty_points INT NOT NULL DEFAULT 0');
    }
    $done = true;
}

function ensureOrderTrackingSchema(PDO $pdo): void
{
    $columnCheck = $pdo->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'orders' AND column_name = 'tracking_code'");
    $columnCheck->execute();
    if ((int)$columnCheck->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE orders ADD COLUMN tracking_code CHAR(32) NULL AFTER id');
    }

    $indexCheck = $pdo->prepare("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'orders' AND index_name = 'uq_orders_tracking_code'");
    $indexCheck->execute();
    if ((int)$indexCheck->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE orders ADD UNIQUE KEY uq_orders_tracking_code (tracking_code)');
    }

    $pdo->exec("UPDATE orders SET tracking_code = LOWER(REPLACE(UUID(), '-', '')) WHERE tracking_code IS NULL OR tracking_code = ''");
    ensurePaymentProofSchema($pdo);
    ensureLoyaltySchema($pdo);
    foreach (['province', 'municipality', 'commune'] as $locationColumn) {
        $exists = $pdo->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'orders' AND column_name = ?");
        $exists->execute([$locationColumn]);
        if ((int)$exists->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN {$locationColumn} VARCHAR(100) NULL");
        }
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS order_status_history (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, order_id BIGINT UNSIGNED NOT NULL, status ENUM('new', 'confirmed', 'delivering', 'completed', 'cancelled') NOT NULL, message VARCHAR(255) NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), INDEX idx_order_status_history (order_id, created_at), CONSTRAINT fk_order_status_history_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("INSERT INTO order_status_history (order_id, status, message, created_at) SELECT o.id, o.status, 'Estado atual do pedido registado.', o.updated_at FROM orders o WHERE NOT EXISTS (SELECT 1 FROM order_status_history h WHERE h.order_id = o.id)");
}

function trackingStatusLabel(string $status): string
{
    return ['new' => 'Aguardando confirmação', 'confirmed' => 'Pedido confirmado', 'delivering' => 'Em entrega', 'completed' => 'Entregue', 'cancelled' => 'Cancelado'][$status] ?? 'Estado indisponível';
}

function trackingStatusMessage(string $status): string
{
    return [
        'new' => 'Recebemos o seu pedido. Ele aguarda confirmação da equipa.',
        'confirmed' => 'A equipa confirmou o seu pedido.',
        'delivering' => 'Seu pedido está a caminho.',
        'completed' => 'O seu pedido foi entregue.',
        'cancelled' => 'Este pedido foi cancelado. Contacte a loja se precisar de ajuda.',
    ][$status] ?? 'O estado do pedido foi atualizado.';
}

function findOrderByTrackingCode(PDO $pdo, string $code): ?array
{
    $query = $pdo->prepare('SELECT o.id, o.tracking_code, o.customer_name, o.phone, o.postal_code, o.street, o.street_number, o.complement, o.neighborhood, o.city, o.province, o.municipality, o.commune, o.payment_method, o.payment_status, o.payment_deadline, o.points_used, o.notes, o.subtotal, o.total, o.status, o.created_at, o.updated_at, a.coupon_code, a.discount_amount, a.interest_rate, a.interest_amount FROM orders o LEFT JOIN order_adjustments a ON a.order_id = o.id WHERE o.tracking_code = ? LIMIT 1');
    $query->execute([strtolower(trim($code))]);
    $order = $query->fetch();
    if (!$order) {
        return null;
    }

    $items = $pdo->prepare('SELECT product_name, quantity, unit_price, line_total FROM order_items WHERE order_id = ? ORDER BY id');
    $items->execute([(int)$order['id']]);
    $order['items'] = $items->fetchAll();
    $order['proofs'] = getOrderProofs($pdo, (int)$order['id']);
    $bal = $pdo->prepare('SELECT loyalty_points FROM customers WHERE phone = ?');
    $bal->execute([$order['phone']]);
    $order['points_balance'] = (int)($bal->fetchColumn() ?: 0);

    $route = $pdo->prepare('SELECT r.route_name, r.route_date, r.status, r.notes, v.plate, v.model, v.driver_name, v.driver_phone FROM delivery_route_orders ro JOIN delivery_routes r ON r.id = ro.route_id JOIN fleet_vehicles v ON v.id = r.vehicle_id WHERE ro.order_id = ? LIMIT 1');
    $route->execute([(int)$order['id']]);
    $order['route'] = $route->fetch() ?: null;

    $history = $pdo->prepare('SELECT status, message, created_at FROM order_status_history WHERE order_id = ? ORDER BY created_at, id');
    $history->execute([(int)$order['id']]);
    $order['history'] = $history->fetchAll();
    return $order;
}

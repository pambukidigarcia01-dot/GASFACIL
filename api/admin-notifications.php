<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/order_tracking.php';
require_once __DIR__ . '/../includes/admin_operations.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método não permitido.']);
    exit;
}

if (!isAdminAuthenticated()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Autenticação necessária.']);
    exit;
}

try {
    $pdo = getConnection();
    ensureOrderTrackingSchema($pdo);
    expireUnpaidOrders($pdo);
    $orders = $pdo->query("SELECT COUNT(*) AS new_count, COALESCE(MAX(id), 0) AS latest_id FROM orders WHERE status = 'new'")->fetch();
    $summary = $pdo->query("SELECT COUNT(o.id) AS total_orders, COALESCE(SUM(o.status = 'new'), 0) AS new_orders, COALESCE(SUM(os.order_id IS NOT NULL AND os.reversed_at IS NULL AND o.payment_status IN ('not_required', 'approved')), 0) AS realized_sales, COALESCE(SUM(o.payment_status = 'under_review' AND o.status <> 'cancelled'), 0) AS proofs_pending, COALESCE(SUM(CASE WHEN os.order_id IS NOT NULL AND os.reversed_at IS NULL AND o.payment_status IN ('not_required', 'approved') THEN o.total ELSE 0 END), 0) AS sales_total, COALESCE(SUM(CASE WHEN o.payment_method = 'credit' AND o.status <> 'cancelled' AND os.order_id IS NOT NULL AND os.reversed_at IS NULL THEN GREATEST(o.total - COALESCE((SELECT SUM(cr.amount) FROM credit_repayments cr WHERE cr.order_id = o.id), 0), 0) ELSE 0 END), 0) AS credit_outstanding FROM orders o LEFT JOIN order_sales os ON os.order_id = o.id")->fetch();
    $ordersVersion = md5(implode('|', $pdo->query("SELECT COUNT(*), COALESCE(MAX(updated_at), ''), COALESCE(MAX(id), 0), (SELECT COUNT(*) FROM payment_proofs), (SELECT COUNT(*) FROM delivery_route_orders), (SELECT COALESCE(MAX(id), 0) FROM order_status_history) FROM orders")->fetch(PDO::FETCH_NUM)));
    $lowStock = (int)$pdo->query('SELECT COUNT(*) FROM products p LEFT JOIN product_inventory i ON i.product_id = p.id WHERE p.active = 1 AND COALESCE(i.quantity, 0) <= COALESCE(i.reorder_level, 5)')->fetchColumn();
    $stockRows = $pdo->query('SELECT p.id, COALESCE(i.quantity, 0) AS quantity, COALESCE(i.reorder_level, 5) AS reorder_level FROM products p LEFT JOIN product_inventory i ON i.product_id = p.id WHERE p.active = 1')->fetchAll();
    echo json_encode(['success' => true, 'orders_version' => $ordersVersion, 'new_count' => (int)$orders['new_count'], 'latest_id' => (int)$orders['latest_id'], 'summary' => ['total_orders' => (int)$summary['total_orders'], 'new_orders' => (int)$summary['new_orders'], 'realized_sales' => (int)$summary['realized_sales'], 'proofs_pending' => (int)$summary['proofs_pending'], 'sales_total' => (float)$summary['sales_total'], 'credit_outstanding' => (float)$summary['credit_outstanding'], 'low_stock' => $lowStock], 'stock' => $stockRows]);
} catch (Throwable $exception) {
    error_log('Falha ao consultar notificações do Admin: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Não foi possível consultar os novos pedidos.']);
}
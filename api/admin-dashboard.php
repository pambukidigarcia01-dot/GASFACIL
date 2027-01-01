<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/order_tracking.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function dashboardFail(int $status, string $message): never
{
    http_response_code($status);
    echo json_encode(['success' => false, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    dashboardFail(405, 'Método não permitido.');
}
if (!isAdminAuthenticated()) {
    dashboardFail(401, 'Autenticação necessária.');
}

$parse = static function (mixed $value): ?DateTimeImmutable {
    $text = is_string($value) ? trim($value) : '';
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $text);
    return $date && $date->format('Y-m-d') === $text ? $date : null;
};
$from = $parse($_GET['from'] ?? null);
$to = $parse($_GET['to'] ?? null);
$today = new DateTimeImmutable('today');
if (!$from || !$to) {
    dashboardFail(400, 'Informe as datas inicial e final.');
}
if ($from > $to) {
    dashboardFail(400, 'A data inicial deve ser anterior à final.');
}
if ($to > $today) {
    dashboardFail(400, 'A data final não pode estar no futuro.');
}
$days = (int)$from->diff($to)->days + 1;
if ($days > 366) {
    dashboardFail(400, 'Escolha um período de até 366 dias.');
}

// Janela atual + período anterior de mesmo tamanho (para comparação)
$start = $from->modify('-' . $days . ' days')->format('Y-m-d 00:00:00');
$end = $to->modify('+1 day')->format('Y-m-d 00:00:00');

try {
    $pdo = getConnection();
    ensureOrderTrackingSchema($pdo);
    $sales = $pdo->prepare('SELECT DATE(os.realized_at) AS d, COUNT(*) AS orders, COALESCE(SUM(o.total), 0) AS revenue FROM order_sales os JOIN orders o ON o.id = os.order_id WHERE os.reversed_at IS NULL AND o.payment_status IN (\'not_required\', \'approved\') AND os.realized_at >= ? AND os.realized_at < ? GROUP BY DATE(os.realized_at) ORDER BY d');
    $sales->execute([$start, $end]);
    $products = $pdo->prepare('SELECT DATE(os.realized_at) AS d, oi.product_name AS name, SUM(oi.quantity) AS units, COALESCE(SUM(oi.line_total), 0) AS revenue FROM order_sales os JOIN orders o ON o.id = os.order_id JOIN order_items oi ON oi.order_id = os.order_id WHERE os.reversed_at IS NULL AND o.payment_status IN (\'not_required\', \'approved\') AND os.realized_at >= ? AND os.realized_at < ? GROUP BY DATE(os.realized_at), oi.product_name');
    $products->execute([$start, $end]);
    $payments = $pdo->prepare('SELECT DATE(os.realized_at) AS d, o.payment_method AS method, COUNT(*) AS orders, COALESCE(SUM(o.total), 0) AS revenue FROM order_sales os JOIN orders o ON o.id = os.order_id WHERE os.reversed_at IS NULL AND o.payment_status IN (\'not_required\', \'approved\') AND os.realized_at >= ? AND os.realized_at < ? GROUP BY DATE(os.realized_at), o.payment_method');
    $payments->execute([$start, $end]);

    echo json_encode([
        'success' => true,
        'from' => $from->format('Y-m-d'),
        'to' => $to->format('Y-m-d'),
        'days' => $days,
        'sales' => array_map(static fn(array $r): array => ['d' => $r['d'], 'orders' => (int)$r['orders'], 'revenue' => (float)$r['revenue']], $sales->fetchAll()),
        'products' => array_map(static fn(array $r): array => ['d' => $r['d'], 'name' => $r['name'], 'units' => (int)$r['units'], 'revenue' => (float)$r['revenue']], $products->fetchAll()),
        'payments' => array_map(static fn(array $r): array => ['d' => $r['d'], 'method' => $r['method'], 'orders' => (int)$r['orders'], 'revenue' => (float)$r['revenue']], $payments->fetchAll()),
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    error_log('Falha no dashboard administrativo: ' . $exception->getMessage());
    dashboardFail(500, 'Não foi possível carregar os dados do período.');
}

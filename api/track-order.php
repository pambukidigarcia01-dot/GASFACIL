<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/order_tracking.php';
require_once __DIR__ . '/../includes/admin_operations.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function trackingResponse(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    trackingResponse(405, ['success' => false, 'message' => 'Método não permitido.']);
}

$input = json_decode(file_get_contents('php://input') ?: '', true);
$code = is_array($input) && isset($input['code']) && is_string($input['code']) ? strtolower(trim($input['code'])) : '';
if (!preg_match('/^[a-f0-9]{32}$/', $code)) {
    trackingResponse(422, ['success' => false, 'message' => 'Informe um código de rastreio válido.']);
}

try {
    $pdo = getConnection();
    ensureOrderTrackingSchema($pdo);
    expireUnpaidOrders($pdo);
    $order = findOrderByTrackingCode($pdo, $code);
    if (!$order) {
        trackingResponse(404, ['success' => false, 'message' => 'Não encontramos um pedido com esse código. Confira os caracteres e tente novamente.']);
    }
    trackingResponse(200, ['success' => true, 'order' => $order]);
} catch (Throwable $exception) {
    error_log('Falha ao consultar rastreio: ' . $exception->getMessage());
    trackingResponse(500, ['success' => false, 'message' => 'Não foi possível consultar o pedido agora. Tente novamente.']);
}

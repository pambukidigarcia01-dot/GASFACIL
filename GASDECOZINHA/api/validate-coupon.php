<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/store_rules.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function couponResponse(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    couponResponse(405, ['success' => false, 'message' => 'Método não permitido.']);
}

$input = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($input) || !isset($input['code'], $input['subtotal']) || !is_string($input['code']) || !is_numeric($input['subtotal'])) {
    couponResponse(422, ['success' => false, 'message' => 'Informe um cupom e o valor da compra.']);
}
$subtotal = (float)$input['subtotal'];
if ($subtotal <= 0 || $subtotal > 100000000) {
    couponResponse(422, ['success' => false, 'message' => 'Valor da compra inválido.']);
}

try {
    $coupon = findUsableCoupon(getConnection(), $input['code'], $subtotal);
    couponResponse(200, [
        'success' => true,
        'code' => $coupon['code'],
        'discount_type' => $coupon['discount_type'],
        'discount_value' => (float)$coupon['discount_value'],
        'discount' => $coupon['discount_amount'],
        'message' => 'Cupom aplicado. Desconto de ' . money($coupon['discount_amount']) . '.',
    ]);
} catch (DomainException $exception) {
    couponResponse(422, ['success' => false, 'message' => $exception->getMessage()]);
} catch (Throwable $exception) {
    error_log('Falha ao validar cupom: ' . $exception->getMessage());
    couponResponse(500, ['success' => false, 'message' => 'Não foi possível validar o cupom agora.']);
}
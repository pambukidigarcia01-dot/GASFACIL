<?php
declare(strict_types=1);

/** Entrega o ficheiro de um comprovativo: ao admin autenticado, ou ao cliente com o código de rastreio do pedido. */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/payment_proofs.php';

$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$code = strtolower(trim((string)($_GET['code'] ?? '')));
if (!$id) {
    http_response_code(404);
    exit;
}
try {
    $pdo = getConnection();
    ensurePaymentProofSchema($pdo);
    $q = $pdo->prepare('SELECT p.stored_name, p.original_name, p.mime, o.tracking_code FROM payment_proofs p JOIN orders o ON o.id = p.order_id WHERE p.id = ?');
    $q->execute([$id]);
    $proof = $q->fetch();
} catch (Throwable $e) {
    http_response_code(500);
    exit;
}
$allowed = $proof && (isAdminAuthenticated() || ($code !== '' && hash_equals((string)$proof['tracking_code'], $code)));
$path = $proof ? proofStorageDir() . '/' . basename((string)$proof['stored_name']) : '';
if (!$allowed || !is_file($path)) {
    http_response_code(404);
    exit;
}
header('Content-Type: ' . $proof['mime']);
header('Content-Length: ' . (string)filesize($path));
header('Content-Disposition: inline; filename="' . rawurlencode((string)$proof['original_name']) . '"');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox");
header('Cache-Control: private, no-store');
readfile($path);

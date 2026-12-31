<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/payment_methods.php';

use App\Core\Http;
use App\Security\ApiRateLimiter;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    Http::jsonResponse(405, ['success' => false, 'message' => 'Método não permitido.']);
}
if (!(new ApiRateLimiter())->allow('upload_proof', 20, 600)) {
    Http::jsonResponse(429, ['success' => false, 'message' => 'Muitas tentativas. Aguarde alguns minutos.']);
}
$code = strtolower(trim((string)($_POST['tracking_code'] ?? '')));
if (!preg_match('/^[a-f0-9]{32}$/', $code) || !isset($_FILES['proof'])) {
    Http::jsonResponse(422, ['success' => false, 'message' => 'Selecione o ficheiro do comprovativo.']);
}
try {
    $pdo = getConnection();
    ensurePaymentMethodsTable($pdo);
    storePaymentProof($pdo, $code, $_FILES['proof']);
    Http::jsonResponse(201, ['success' => true, 'message' => 'Comprovativo enviado. A equipa vai analisar em breve.']);
} catch (DomainException $exception) {
    Http::jsonResponse(422, ['success' => false, 'message' => $exception->getMessage()]);
} catch (Throwable $exception) {
    error_log('Falha ao guardar comprovativo: ' . $exception->getMessage());
    Http::jsonResponse(500, ['success' => false, 'message' => 'Não foi possível guardar o comprovativo agora. Tente novamente.']);
}

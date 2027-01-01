<?php
declare(strict_types=1);

/**
 * Comprovativos de pagamento.
 * orders.payment_status: not_required (pedidos antigos / formas sem comprovativo), awaiting_proof,
 * under_review, approved, rejected. O pedido só pode ir para "Em entrega" ou "Concluído" com
 * not_required ou approved.
 */

const PROOF_MAX_BYTES = 5 * 1024 * 1024;
const PROOF_MAX_PER_ORDER = 6;
const PROOF_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];

function proofStorageDir(): string
{
    $dir = __DIR__ . '/../storage/proofs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $guard = $dir . '/.htaccess';
    if (is_dir($dir) && !is_file($guard)) {
        @file_put_contents($guard, "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }
    return $dir;
}

const PAYMENT_DEADLINE_HOURS = 24;

function assertOrderStockAvailable(PDO $pdo, int $orderId): void
{
    $items = $pdo->prepare('SELECT product_id, quantity FROM order_items WHERE order_id = ? AND product_id IS NOT NULL');
    $items->execute([$orderId]);
    foreach ($items->fetchAll() as $item) {
        $inv = $pdo->prepare('SELECT quantity FROM product_inventory WHERE product_id = ?');
        $inv->execute([(int)$item['product_id']]);
        $qty = $inv->fetchColumn();
        if ($qty === false || (int)$qty < (int)$item['quantity']) {
            throw new DomainException('Estoque insuficiente para confirmar este pedido. Ajuste o estoque antes de confirmar.');
        }
    }
}

/** Baixa o estoque e regista a venda (chamar dentro de transação). */
function realizeOrderSale(PDO $pdo, int $orderId): void
{
    $items = $pdo->prepare('SELECT product_id, quantity FROM order_items WHERE order_id = ? AND product_id IS NOT NULL');
    $items->execute([$orderId]);
    foreach ($items->fetchAll() as $item) {
        $inv = $pdo->prepare('SELECT quantity FROM product_inventory WHERE product_id = ? FOR UPDATE');
        $inv->execute([(int)$item['product_id']]);
        $row = $inv->fetch();
        if (!$row || (int)$row['quantity'] < (int)$item['quantity']) {
            throw new DomainException('Estoque insuficiente para confirmar este pedido. Ajuste o estoque antes de confirmar.');
        }
        $pdo->prepare('UPDATE product_inventory SET quantity = quantity - ? WHERE product_id = ?')->execute([(int)$item['quantity'], (int)$item['product_id']]);
        $pdo->prepare("INSERT INTO stock_movements (product_id, order_id, quantity_change, reason, note) VALUES (?, ?, ?, 'sale', ?)")->execute([(int)$item['product_id'], $orderId, -(int)$item['quantity'], 'Venda confirmada']);
    }
    $pdo->prepare('INSERT INTO order_sales (order_id, realized_at, reversed_at) VALUES (?, CURRENT_TIMESTAMP, NULL) ON DUPLICATE KEY UPDATE realized_at = CURRENT_TIMESTAMP, reversed_at = NULL')->execute([$orderId]);
}

function reverseOrderSale(PDO $pdo, int $orderId): void
{
    $items = $pdo->prepare('SELECT product_id, quantity FROM order_items WHERE order_id = ? AND product_id IS NOT NULL');
    $items->execute([$orderId]);
    foreach ($items->fetchAll() as $item) {
        $pdo->prepare('UPDATE product_inventory SET quantity = quantity + ? WHERE product_id = ?')->execute([(int)$item['quantity'], (int)$item['product_id']]);
        $pdo->prepare("INSERT INTO stock_movements (product_id, order_id, quantity_change, reason, note) VALUES (?, ?, ?, 'sale_reversal', ?)")->execute([(int)$item['product_id'], $orderId, (int)$item['quantity'], 'Venda cancelada ou reaberta']);
    }
    $pdo->prepare('UPDATE order_sales SET reversed_at = CURRENT_TIMESTAMP WHERE order_id = ?')->execute([$orderId]);
}

/** Cancela pedidos confirmados cujo prazo de pagamento expirou (sem comprovativo em análise). */
function expireUnpaidOrders(PDO $pdo): int
{
    ensurePaymentProofSchema($pdo);
    $ids = $pdo->query("SELECT id FROM orders WHERE status = 'confirmed' AND payment_status IN ('awaiting_proof', 'rejected') AND payment_deadline IS NOT NULL AND payment_deadline < NOW()")->fetchAll(PDO::FETCH_COLUMN);
    $n = 0;
    foreach ($ids as $id) {
        try {
            changeOrderStatus($pdo, (int)$id, 'cancelled', 'Cancelado automaticamente: prazo de pagamento expirado.');
            $n++;
        } catch (Throwable $e) {
        }
    }
    return $n;
}

function ensurePaymentProofSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $col = $pdo->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?");
    $col->execute(['orders', 'payment_status']);
    if ((int)$col->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE orders ADD COLUMN payment_status ENUM('not_required', 'awaiting_proof', 'under_review', 'approved', 'rejected') NOT NULL DEFAULT 'not_required'");
    }
    $dl = $pdo->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'orders' AND column_name = 'payment_deadline'");
    $dl->execute();
    if ((int)$dl->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE orders ADD COLUMN payment_deadline DATETIME NULL');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS payment_proofs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        order_id BIGINT UNSIGNED NOT NULL,
        stored_name VARCHAR(80) NOT NULL,
        original_name VARCHAR(160) NOT NULL,
        mime VARCHAR(60) NOT NULL,
        size_bytes INT UNSIGNED NOT NULL,
        status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
        review_note VARCHAR(255) NULL,
        reviewed_at TIMESTAMP NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        INDEX idx_payment_proofs_order (order_id, created_at),
        CONSTRAINT fk_payment_proofs_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $done = true;
}

function paymentStatusLabel(string $status): string
{
    return [
        'not_required' => 'Sem comprovativo',
        'awaiting_proof' => 'Aguardando comprovativo',
        'under_review' => 'Comprovativo em análise',
        'approved' => 'Pagamento aprovado',
        'rejected' => 'Comprovativo recusado',
    ][$status] ?? 'Pagamento';
}

function paymentAllowsDelivery(string $paymentStatus): bool
{
    return in_array($paymentStatus, ['not_required', 'approved'], true);
}

function methodRequiresProof(PDO $pdo, string $code): bool
{
    $q = $pdo->prepare('SELECT requires_proof FROM payment_methods WHERE code = ? AND enabled = 1');
    $q->execute([$code]);
    return (int)$q->fetchColumn() === 1;
}

/** @return array<int, array<string, mixed>> */
function getOrderProofs(PDO $pdo, int $orderId): array
{
    $q = $pdo->prepare('SELECT id, original_name, mime, size_bytes, status, review_note, created_at FROM payment_proofs WHERE order_id = ? ORDER BY id DESC');
    $q->execute([$orderId]);
    return $q->fetchAll();
}

/** Guarda um ficheiro enviado pelo cliente. Lança DomainException com mensagem para o utilizador. */
function storePaymentProof(PDO $pdo, string $trackingCode, array $file): int
{
    ensurePaymentProofSchema($pdo);
    $order = $pdo->prepare('SELECT id, status, payment_status FROM orders WHERE tracking_code = ?');
    $order->execute([$trackingCode]);
    $row = $order->fetch();
    if (!$row) {
        throw new DomainException('Pedido não encontrado.');
    }
    if ($row['status'] === 'cancelled') {
        throw new DomainException('Este pedido foi cancelado.');
    }
    if ($row['payment_status'] === 'not_required') {
        throw new DomainException('Este pedido não exige comprovativo.');
    }
    if ($row['payment_status'] === 'approved') {
        throw new DomainException('O pagamento deste pedido já foi aprovado.');
    }
    if ($row['payment_status'] === 'under_review') {
        throw new DomainException('O seu comprovativo já foi enviado e está em análise. Aguarde a resposta da equipa.');
    }
    $orderId = (int)$row['id'];

    $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        throw new DomainException('O ficheiro é demasiado grande (máximo 5 MB).');
    }
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
        throw new DomainException('Selecione o ficheiro do comprovativo.');
    }
    $size = (int)$file['size'];
    if ($size < 1 || $size > PROOF_MAX_BYTES) {
        throw new DomainException('O ficheiro deve ter até 5 MB.');
    }
    $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset(PROOF_TYPES[$mime])) {
        throw new DomainException('Envie uma foto (JPG, PNG, WebP) ou um PDF.');
    }
    $count = $pdo->prepare('SELECT COUNT(*) FROM payment_proofs WHERE order_id = ?');
    $count->execute([$orderId]);
    if ((int)$count->fetchColumn() >= PROOF_MAX_PER_ORDER) {
        throw new DomainException('Limite de comprovativos atingido. Fale com o atendimento.');
    }

    $stored = bin2hex(random_bytes(20)) . '.' . PROOF_TYPES[$mime];
    if (!move_uploaded_file($file['tmp_name'], proofStorageDir() . '/' . $stored)) {
        throw new RuntimeException('Não foi possível guardar o ficheiro.');
    }
    $original = mb_substr(preg_replace('/[^\p{L}\p{N}._ -]+/u', '_', basename((string)($file['name'] ?? 'comprovativo'))) ?: 'comprovativo', 0, 160);

    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare('INSERT INTO payment_proofs (order_id, stored_name, original_name, mime, size_bytes) VALUES (?, ?, ?, ?, ?)');
        $ins->execute([$orderId, $stored, $original, $mime, $size]);
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare("UPDATE orders SET payment_status = 'under_review' WHERE id = ?")->execute([$orderId]);
        $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        $pdo->rollBack();
        @unlink(proofStorageDir() . '/' . $stored);
        throw $e;
    }
}

/** Operador aprova/recusa um comprovativo. */
function reviewPaymentProof(PDO $pdo, int $proofId, string $decision, string $note): string
{
    if (!in_array($decision, ['approve', 'reject'], true)) {
        throw new DomainException('Decisão inválida.');
    }
    $note = trim($note);
    if ($decision === 'reject' && $note === '') {
        throw new DomainException('Explique ao cliente o motivo da recusa.');
    }
    if (mb_strlen($note) > 255) {
        throw new DomainException('A observação pode ter até 255 caracteres.');
    }
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT p.id, p.order_id, p.status FROM payment_proofs p JOIN orders o ON o.id = p.order_id WHERE p.id = ? FOR UPDATE');
        $q->execute([$proofId]);
        $proof = $q->fetch();
        if (!$proof) {
            throw new DomainException('Comprovativo não encontrado.');
        }
        $newStatus = $decision === 'approve' ? 'approved' : 'rejected';
        $pdo->prepare('UPDATE payment_proofs SET status = ?, review_note = ?, reviewed_at = NOW() WHERE id = ?')->execute([$newStatus, $note === '' ? null : $note, $proofId]);
        if ($decision === 'approve') {
            $pdo->prepare("UPDATE orders SET payment_status = 'approved', payment_deadline = NULL WHERE id = ?")->execute([(int)$proof['order_id']]);
            $ord = $pdo->prepare('SELECT status FROM orders WHERE id = ?');
            $ord->execute([(int)$proof['order_id']]);
            $sale = $pdo->prepare('SELECT reversed_at FROM order_sales WHERE order_id = ? FOR UPDATE');
            $sale->execute([(int)$proof['order_id']]);
            $saleRow = $sale->fetch();
            if (in_array($ord->fetchColumn(), ['confirmed', 'delivering', 'completed'], true) && (!$saleRow || $saleRow['reversed_at'] !== null)) {
                realizeOrderSale($pdo, (int)$proof['order_id']);
            }
        } else {
            $pending = $pdo->prepare("SELECT COUNT(*) FROM payment_proofs WHERE order_id = ? AND status = 'pending'");
            $pending->execute([(int)$proof['order_id']]);
            if ((int)$pending->fetchColumn() === 0) {
                $pdo->prepare("UPDATE orders SET payment_status = 'rejected' WHERE id = ? AND payment_status <> 'approved'")->execute([(int)$proof['order_id']]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return $decision === 'approve' ? 'Comprovativo aprovado. O pedido já pode seguir para entrega.' : 'Comprovativo recusado. O cliente poderá enviar outro.';
}

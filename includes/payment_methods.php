<?php
declare(strict_types=1);

require_once __DIR__ . '/payment_proofs.php';

/** Formas de pagamento configuráveis no admin (ativar/desativar, texto e detalhes para o cliente). */

function paymentMethodDefaults(): array
{
    return [
        ['paypay', 'PayPay', 'Pagamento via PayPay', 1],
        ['bank', 'Via banco', 'Transferência bancária', 2],
        ['express', 'Express', 'Pagamento Express', 3],
        ['cash', 'Em mão', 'Pagamento na entrega', 4],
        ['credit', 'Crédito de cliente', 'Disponível após 10 compras e 200 pontos · juros de 5%', 5],
    ];
}

function ensurePaymentMethodsTable(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS payment_methods (
        code VARCHAR(20) NOT NULL PRIMARY KEY,
        label VARCHAR(60) NOT NULL,
        description VARCHAR(160) NOT NULL DEFAULT '',
        details TEXT NULL,
        enabled TINYINT(1) NOT NULL DEFAULT 1,
        requires_proof TINYINT(1) NOT NULL DEFAULT 0,
        sort_order SMALLINT NOT NULL DEFAULT 0,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $col = $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'payment_methods' AND column_name = 'requires_proof'");
    if ((int)$col->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE payment_methods ADD COLUMN requires_proof TINYINT(1) NOT NULL DEFAULT 0 AFTER enabled');
        $pdo->exec("UPDATE payment_methods SET requires_proof = 1 WHERE code IN ('paypay', 'bank', 'express')");
    }
    $insert = $pdo->prepare('INSERT IGNORE INTO payment_methods (code, label, description, enabled, sort_order) VALUES (?, ?, ?, 1, ?)');
    foreach (paymentMethodDefaults() as [$code, $label, $description, $order]) {
        $insert->execute([$code, $label, $description, $order]);
        if ($insert->rowCount() === 1 && in_array($code, ['paypay', 'bank', 'express'], true)) {
            $pdo->prepare('UPDATE payment_methods SET requires_proof = 1 WHERE code = ?')->execute([$code]);
        }
    }
    ensurePaymentProofSchema($pdo);
}

/** @return array<int, array<string, mixed>> */
function getPaymentMethods(PDO $pdo, bool $onlyEnabled = false): array
{
    ensurePaymentMethodsTable($pdo);
    $sql = 'SELECT code, label, description, details, enabled, requires_proof, sort_order FROM payment_methods' . ($onlyEnabled ? ' WHERE enabled = 1' : '') . ' ORDER BY sort_order, code';
    return $pdo->query($sql)->fetchAll();
}

function getPaymentMethod(PDO $pdo, string $code): ?array
{
    ensurePaymentMethodsTable($pdo);
    $query = $pdo->prepare('SELECT code, label, description, details, enabled, requires_proof FROM payment_methods WHERE code = ?');
    $query->execute([$code]);
    return $query->fetch() ?: null;
}

/** Grava as formas de pagamento enviadas pelo formulário do admin. */
function savePaymentMethods(PDO $pdo, array $input): void
{
    ensurePaymentMethodsTable($pdo);
    $known = array_column(paymentMethodDefaults(), 0);
    $update = $pdo->prepare('UPDATE payment_methods SET label = ?, description = ?, details = ?, enabled = ?, requires_proof = ? WHERE code = ?');
    $enabledCount = 0;
    $rows = [];
    foreach ($known as $code) {
        $row = $input[$code] ?? null;
        if (!is_array($row)) {
            continue;
        }
        $label = trim((string)($row['label'] ?? ''));
        $description = trim((string)($row['description'] ?? ''));
        $details = trim(str_replace("\r\n", "\n", (string)($row['details'] ?? '')));
        if ($label === '' || mb_strlen($label) > 60 || mb_strlen($description) > 160 || mb_strlen($details) > 2000) {
            throw new DomainException('Confira os textos das formas de pagamento (nome obrigatório, detalhes até 2000 caracteres).');
        }
        $enabled = !empty($row['enabled']) ? 1 : 0;
        $enabledCount += $enabled;
        $rows[] = [$label, $description, $details === '' ? null : $details, $enabled, !empty($row['requires_proof']) ? 1 : 0, $code];
    }
    if ($enabledCount < 1) {
        throw new DomainException('Mantenha pelo menos uma forma de pagamento ativa.');
    }
    $pdo->beginTransaction();
    try {
        foreach ($rows as $params) {
            $update->execute($params);
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

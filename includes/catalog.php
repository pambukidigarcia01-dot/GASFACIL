<?php
declare(strict_types=1);

/** Garante a coluna que guarda a cor (hex) dos botijões cadastrados pelo painel. */
function ensureProductColorColumn(PDO $pdo): void
{
    $check = $pdo->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'products' AND column_name = 'color_hex'");
    $check->execute();
    if ((int)$check->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE products ADD COLUMN color_hex CHAR(7) NULL AFTER badge');
    }
}

/** Devolve a cor no formato #rrggbb em minúsculas, ou null se for inválida. */
function normalizeHexColor(?string $value): ?string
{
    $value = trim((string)$value);
    return preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1 ? strtolower($value) : null;
}

/** 13 => "13 kg"; 12.5 => "12,5 kg". */
function formatWeightKg(float $kg): string
{
    return rtrim(rtrim(number_format($kg, 2, ',', ''), '0'), ',') . ' kg';
}

/** Converte "3.500,50", "3500.5" etc. em float; devolve null se não for número. */
function parseDecimal(mixed $value): ?float
{
    if (!is_string($value) && !is_int($value) && !is_float($value)) {
        return null;
    }
    $text = trim((string)$value);
    if ($text === '') {
        return null;
    }
    if (str_contains($text, ',')) {
        $text = str_replace(['.', ' '], '', $text);
        $text = str_replace(',', '.', $text);
    }
    return is_numeric($text) ? (float)$text : null;
}

function createProduct(PDO $pdo, array $input): string
{
    $name = trim((string)($input['name'] ?? ''));
    $description = trim((string)($input['description'] ?? ''));
    $colorName = trim((string)($input['color_name'] ?? ''));
    $colorHex = normalizeHexColor($input['color_hex'] ?? null);
    $price = parseDecimal($input['price'] ?? null);
    $weight = parseDecimal($input['weight_kg'] ?? null);
    $stockInput = trim((string)($input['initial_stock'] ?? ''));
    $stock = $stockInput === '' ? 0 : filter_var($stockInput, FILTER_VALIDATE_INT);

    if ($name === '' || mb_strlen($name) > 120) {
        throw new DomainException('Informe o nome do botijão (até 120 caracteres).');
    }
    if ($colorName === '' || mb_strlen($colorName) > 60) {
        throw new DomainException('Informe o nome da cor (até 60 caracteres).');
    }
    if ($colorHex === null) {
        throw new DomainException('Escolha a cor do botijão.');
    }
    if ($description === '' || mb_strlen($description) > 255) {
        throw new DomainException('Informe a descrição (até 255 caracteres).');
    }
    if ($price === null || $price < 0 || $price > 10000000) {
        throw new DomainException('Informe um preço entre 0 e 10.000.000 Kz.');
    }
    if ($weight === null || $weight <= 0 || $weight > 1000) {
        throw new DomainException('Informe o peso em kg (maior que 0 e até 1000).');
    }
    if ($stock === false || $stock < 0 || $stock > 1000000) {
        throw new DomainException('O estoque inicial deve ser um número inteiro entre 0 e 1.000.000.');
    }

    $exists = $pdo->prepare('SELECT id FROM products WHERE LOWER(name) = LOWER(?) LIMIT 1');
    $exists->execute([$name]);
    if ($exists->fetch()) {
        throw new DomainException('Já existe um produto com esse nome.');
    }

    $pdo->beginTransaction();
    try {
        $sortOrder = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM products')->fetchColumn();
        $pdo->prepare('INSERT INTO products (name, description, weight, price, badge, color_hex, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$name, $description, formatWeightKg($weight), number_format($price, 2, '.', ''), $colorName, $colorHex, $sortOrder]);
        $productId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO product_inventory (product_id, quantity, reorder_level) VALUES (?, ?, 5)')->execute([$productId, $stock]);
        if ($stock > 0) {
            $pdo->prepare("INSERT INTO stock_movements (product_id, quantity_change, reason, note) VALUES (?, ?, 'restock', 'Estoque inicial')")->execute([$productId, $stock]);
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
    return 'Botijão "' . $name . '" cadastrado.' . ($stock === 0 ? ' Dê entrada no estoque para ele ficar disponível na loja.' : '');
}

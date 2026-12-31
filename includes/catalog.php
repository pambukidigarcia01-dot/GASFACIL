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

/** Cor aproximada dos botijões criados antes do cadastro por cor livre. */
function legacyColorHex(string $name): string
{
    $word = strtolower(substr(strrchr($name, ' ') ?: ' ' . $name, 1));
    return ['azul' => '#3979c2', 'amarelo' => '#d4a82f', 'laranja' => '#dc6938', 'verde' => '#3c8b5d', 'cinzento' => '#7d848c'][$word] ?? '#6b4fa3';
}

/** "12,5 kg" => 12.5 (para preencher o campo numérico). */
function weightToNumber(string $weight): string
{
    return preg_match('/\d+(?:[.,]\d+)?/', $weight, $m) ? str_replace(',', '.', $m[0]) : '';
}

/** Valida e normaliza os campos do formulário de produto. */
function validateProductInput(array $input): array
{
    $name = trim((string)($input['name'] ?? ''));
    $description = trim((string)($input['description'] ?? ''));
    $colorName = trim((string)($input['color_name'] ?? ''));
    $colorHex = normalizeHexColor($input['color_hex'] ?? null);
    $price = parseDecimal($input['price'] ?? null);
    $weight = parseDecimal($input['weight_kg'] ?? null);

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
    return [
        'name' => $name,
        'description' => $description,
        'color_name' => $colorName,
        'color_hex' => $colorHex,
        'price' => number_format($price, 2, '.', ''),
        'weight' => formatWeightKg($weight),
    ];
}

function assertProductNameAvailable(PDO $pdo, string $name, int $exceptId = 0): void
{
    $exists = $pdo->prepare('SELECT id FROM products WHERE LOWER(name) = LOWER(?) AND id <> ? LIMIT 1');
    $exists->execute([$name, $exceptId]);
    if ($exists->fetch()) {
        throw new DomainException('Já existe um produto com esse nome.');
    }
}

function createProduct(PDO $pdo, array $input): string
{
    $data = validateProductInput($input);
    $stockInput = trim((string)($input['initial_stock'] ?? ''));
    $stock = $stockInput === '' ? 0 : filter_var($stockInput, FILTER_VALIDATE_INT);
    if ($stock === false || $stock < 0 || $stock > 1000000) {
        throw new DomainException('O estoque inicial deve ser um número inteiro entre 0 e 1.000.000.');
    }
    assertProductNameAvailable($pdo, $data['name']);

    $pdo->beginTransaction();
    try {
        $sortOrder = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM products')->fetchColumn();
        $pdo->prepare('INSERT INTO products (name, description, weight, price, badge, color_hex, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$data['name'], $data['description'], $data['weight'], $data['price'], $data['color_name'], $data['color_hex'], $sortOrder]);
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
    return 'Botijão "' . $data['name'] . '" cadastrado.' . ($stock === 0 ? ' Dê entrada no estoque para ele ficar disponível na loja.' : '');
}

function updateProduct(PDO $pdo, array $input): string
{
    $productId = filter_var($input['product_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$productId) {
        throw new DomainException('Produto inválido.');
    }
    $data = validateProductInput($input);
    $current = $pdo->prepare('SELECT color_hex FROM products WHERE id = ?');
    $current->execute([$productId]);
    $row = $current->fetch();
    if (!$row) {
        throw new DomainException('Produto não encontrado.');
    }
    assertProductNameAvailable($pdo, $data['name'], $productId);

    // Botijões antigos (sem cor livre) mantêm o visual original se a cor não foi alterada
    $colorHex = $data['color_hex'];
    if ($row['color_hex'] === null && normalizeHexColor($input['color_hex_original'] ?? null) === $colorHex) {
        $colorHex = null;
    }
    $pdo->prepare('UPDATE products SET name = ?, description = ?, weight = ?, price = ?, badge = ?, color_hex = ? WHERE id = ?')
        ->execute([$data['name'], $data['description'], $data['weight'], $data['price'], $data['color_name'], $colorHex, $productId]);
    return 'Produto "' . $data['name'] . '" atualizado.';
}

function toggleProduct(PDO $pdo, mixed $rawId): string
{
    $productId = filter_var($rawId, FILTER_VALIDATE_INT);
    if (!$productId) {
        throw new DomainException('Produto inválido.');
    }
    $query = $pdo->prepare('SELECT name, active FROM products WHERE id = ?');
    $query->execute([$productId]);
    $product = $query->fetch();
    if (!$product) {
        throw new DomainException('Produto não encontrado.');
    }
    if ((int)$product['active'] === 1) {
        $others = $pdo->prepare('SELECT COUNT(*) FROM products WHERE active = 1 AND id <> ?');
        $others->execute([$productId]);
        if ((int)$others->fetchColumn() === 0) {
            throw new DomainException('Mantenha pelo menos um produto ativo na loja.');
        }
    }
    $pdo->prepare('UPDATE products SET active = 1 - active WHERE id = ?')->execute([$productId]);
    return (int)$product['active'] === 1
        ? 'Produto "' . $product['name'] . '" retirado da loja. Os pedidos anteriores continuam no histórico.'
        : 'Produto "' . $product['name'] . '" voltou para a loja.';
}

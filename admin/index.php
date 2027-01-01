<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/admin_operations.php';
require_once __DIR__ . '/../includes/order_tracking.php';
require_once __DIR__ . '/../includes/catalog.php';
require_once __DIR__ . '/../includes/payment_methods.php';
require_once __DIR__ . '/../includes/payment_proofs.php';
require_once __DIR__ . '/../includes/angola_locations.php';
requireAdmin();

$pdo = getConnection();
ensureOrderTrackingSchema($pdo);
expireUnpaidOrders($pdo);
ensureProductColorColumn($pdo);
ensurePaymentMethodsTable($pdo);
$reorderColumnCheck = $pdo->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'product_inventory' AND column_name = 'reorder_level'");
$reorderColumnCheck->execute();
if ((int)$reorderColumnCheck->fetchColumn() === 0) {
    $pdo->exec('ALTER TABLE product_inventory ADD COLUMN reorder_level INT UNSIGNED NOT NULL DEFAULT 5 AFTER quantity');
}
$notice = '';
$noticeType = 'success';
$validStatuses = ['new', 'confirmed', 'delivering', 'completed', 'cancelled'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyAdminCsrf()) {
        http_response_code(400);
        $notice = 'A sessão expirou. Atualize a página e tente novamente.';
        $noticeType = 'error';
    } else {
        $action = $_POST['action'] ?? '';
        try {
            if ($action === 'save_prices') {
                $prices = $_POST['prices'] ?? [];
                $activeProducts = (int)$pdo->query('SELECT COUNT(*) FROM products WHERE active = 1')->fetchColumn();
                if (!is_array($prices) || $activeProducts < 1 || count($prices) !== $activeProducts) {
                    throw new DomainException('Confira os preços de todos os produtos antes de salvar.');
                }
                $validatedPrices = [];
                foreach ($prices as $id => $value) {
                    $productId = filter_var($id, FILTER_VALIDATE_INT);
                    $normalizedPrice = is_string($value) ? str_replace(',', '.', trim($value)) : '';
                    if (!$productId || !is_numeric($normalizedPrice) || (float)$normalizedPrice < 0 || (float)$normalizedPrice > 10000000) {
                        throw new DomainException('Informe preços válidos entre 0 e 10.000.000 Kz.');
                    }
                    $validatedPrices[$productId] = number_format((float)$normalizedPrice, 2, '.', '');
                }
                $pdo->beginTransaction();
                $updatePrice = $pdo->prepare('UPDATE products SET price = ? WHERE id = ? AND active = 1');
                foreach ($validatedPrices as $productId => $price) {
                    $updatePrice->execute([$price, $productId]);
                    $exists = $pdo->prepare('SELECT id FROM products WHERE id = ? AND active = 1');
                    $exists->execute([$productId]);
                    if (!$exists->fetch()) {
                        throw new DomainException('Um produto não foi encontrado. Atualize a página.');
                    }
                }
                $pdo->commit();
                $notice = 'Preços atualizados com sucesso.';
            } elseif ($action === 'review_proof') {
                $proofId = filter_var($_POST['proof_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$proofId) {
                    throw new DomainException('Comprovativo inválido.');
                }
                $notice = reviewPaymentProof($pdo, $proofId, (string)($_POST['decision'] ?? ''), (string)($_POST['review_note'] ?? ''));
            } elseif ($action === 'save_payment_methods') {
                savePaymentMethods($pdo, (array)($_POST['pm'] ?? []));
                $notice = 'Formas de pagamento atualizadas. As alterações já valem na loja.';
            } elseif ($action === 'create_product') {
                $notice = createProduct($pdo, $_POST);
            } elseif ($action === 'update_product') {
                $notice = updateProduct($pdo, $_POST);
            } elseif ($action === 'toggle_product') {
                $notice = toggleProduct($pdo, $_POST['product_id'] ?? null);
            } elseif ($action === 'save_order') {
                $orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT);
                $status = $_POST['status'] ?? '';
                $routeId = filter_var($_POST['route_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$orderId || !in_array($status, $validStatuses, true) || $routeId === false || $routeId < 0) {
                    throw new DomainException('Pedido, estado ou rota inválido.');
                }
                $currentQuery = $pdo->prepare('SELECT o.status, COALESCE(ro.route_id, 0) AS route_id FROM orders o LEFT JOIN delivery_route_orders ro ON ro.order_id = o.id WHERE o.id = ?');
                $currentQuery->execute([$orderId]);
                $current = $currentQuery->fetch();
                if (!$current) {
                    throw new DomainException('Pedido não encontrado.');
                }
                $statusChanged = $status !== $current['status'];
                $routeChanged = $routeId !== (int)$current['route_id'];
                if ($routeChanged && $routeId > 0) {
                    if ($status === 'cancelled') {
                        throw new DomainException('Um pedido cancelado não pode ser atribuído a uma rota.');
                    }
                    if (!routeIsAssignable($pdo, $routeId)) {
                        throw new DomainException('Rota indisponível.');
                    }
                }
                $messages = [];
                if ($statusChanged) {
                    $messages[] = changeOrderStatus($pdo, $orderId, $status);
                }
                if ($routeChanged) {
                    $messages[] = assignOrderToRoute($pdo, $orderId, $routeId);
                }
                $notice = $messages ? implode(' ', $messages) : 'Nenhuma alteração para salvar.';
            } elseif ($action === 'save_stock') {
                $productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
                $reorderLevel = filter_var($_POST['reorder_level'] ?? null, FILTER_VALIDATE_INT);
                $changeInput = trim((string)($_POST['quantity_change'] ?? ''));
                $change = $changeInput === '' ? 0 : filter_var($changeInput, FILTER_VALIDATE_INT);
                if (!$productId || $change === false) {
                    throw new DomainException('Produto ou quantidade inválida.');
                }
                if ($reorderLevel === false || $reorderLevel < 0 || $reorderLevel > 1000000) {
                    throw new DomainException('Informe um nível mínimo entre 0 e 1.000.000.');
                }
                $levelQuery = $pdo->prepare('SELECT reorder_level FROM product_inventory WHERE product_id = ?');
                $levelQuery->execute([$productId]);
                $currentLevel = $levelQuery->fetchColumn();
                if ($currentLevel === false) {
                    throw new DomainException('Registro de estoque não encontrado.');
                }
                $messages = [];
                if ($change !== 0) {
                    adjustProductStock($pdo, $productId, $change, trim((string)($_POST['stock_note'] ?? '')));
                    $messages[] = 'Estoque atualizado e movimentação registrada.';
                }
                if ($reorderLevel !== (int)$currentLevel) {
                    $pdo->prepare('UPDATE product_inventory SET reorder_level = ? WHERE product_id = ?')->execute([$reorderLevel, $productId]);
                    $messages[] = 'Nível mínimo de reposição atualizado.';
                }
                $notice = $messages ? implode(' ', $messages) : 'Nenhuma alteração para salvar.';
            } elseif ($action === 'record_credit_payment') {
                $orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT);
                $amount = filter_var($_POST['amount'] ?? null, FILTER_VALIDATE_FLOAT);
                if (!$orderId || $amount === false) {
                    throw new DomainException('Pedido ou valor de pagamento inválido.');
                }
                recordCreditPayment($pdo, $orderId, (float)$amount, trim((string)($_POST['payment_note'] ?? '')));
                $notice = 'Pagamento do crédito registrado.';
            } elseif ($action === 'create_coupon') {
                $code = strtoupper(trim((string)($_POST['code'] ?? '')));
                $type = $_POST['discount_type'] ?? '';
                $value = filter_var($_POST['discount_value'] ?? null, FILTER_VALIDATE_FLOAT);
                $minimum = filter_var($_POST['min_subtotal'] ?? '0', FILTER_VALIDATE_FLOAT);
                $maxUsesInput = trim((string)($_POST['max_uses'] ?? ''));
                $maxUses = $maxUsesInput === '' ? null : filter_var($maxUsesInput, FILTER_VALIDATE_INT);
                $validFrom = trim((string)($_POST['valid_from'] ?? '')) ?: null;
                $validUntil = trim((string)($_POST['valid_until'] ?? '')) ?: null;
                if (!preg_match('/^[A-Z0-9_-]{3,40}$/', $code) || !in_array($type, ['percent', 'fixed'], true) || $value === false || $value <= 0 || ($type === 'percent' && $value > 100) || $minimum === false || $minimum < 0 || ($maxUsesInput !== '' && (!$maxUses || $maxUses < 1))) {
                    throw new DomainException('Confira o código, tipo, valor e limites do cupom.');
                }
                $validFrom = $validFrom ? (new DateTimeImmutable($validFrom))->format('Y-m-d H:i:s') : null;
                $validUntil = $validUntil ? (new DateTimeImmutable($validUntil))->format('Y-m-d H:i:s') : null;
                if ($validFrom && $validUntil && new DateTimeImmutable($validFrom) > new DateTimeImmutable($validUntil)) {
                    throw new DomainException('A validade final precisa ser posterior à inicial.');
                }
                $insertCoupon = $pdo->prepare('INSERT INTO coupons (code, discount_type, discount_value, min_subtotal, max_uses, valid_from, valid_until) VALUES (?, ?, ?, ?, ?, ?, ?)');
                $insertCoupon->execute([$code, $type, $value, $minimum, $maxUses, $validFrom, $validUntil]);
                $notice = 'Cupom criado com sucesso.';
            } elseif ($action === 'toggle_coupon') {
                $couponId = filter_var($_POST['coupon_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$couponId) {
                    throw new DomainException('Cupom inválido.');
                }
                $pdo->prepare('UPDATE coupons SET active = 1 - active WHERE id = ?')->execute([$couponId]);
                $notice = 'Estado do cupom atualizado.';
            } elseif ($action === 'add_vehicle') {
                $plate = strtoupper(trim((string)($_POST['plate'] ?? '')));
                $model = trim((string)($_POST['model'] ?? ''));
                $driver = trim((string)($_POST['driver_name'] ?? ''));
                $driverPhone = preg_replace('/\D+/', '', (string)($_POST['driver_phone'] ?? ''));
                if ($plate === '' || mb_strlen($plate) > 20 || $model === '' || mb_strlen($model) > 100 || $driver === '' || mb_strlen($driver) > 120 || mb_strlen($driverPhone) < 9 || mb_strlen($driverPhone) > 20) {
                    throw new DomainException('Confira matrícula, modelo e dados do motorista.');
                }
                $pdo->prepare('INSERT INTO fleet_vehicles (plate, model, driver_name, driver_phone) VALUES (?, ?, ?, ?)')->execute([$plate, $model, $driver, $driverPhone]);
                $notice = 'Veículo cadastrado na frota.';
            } elseif ($action === 'toggle_vehicle') {
                $vehicleId = filter_var($_POST['vehicle_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$vehicleId) {
                    throw new DomainException('Veículo inválido.');
                }
                $pdo->prepare('UPDATE fleet_vehicles SET active = 1 - active WHERE id = ?')->execute([$vehicleId]);
                $notice = 'Disponibilidade do veículo atualizada.';
            } elseif ($action === 'create_route') {
                $vehicleId = filter_var($_POST['vehicle_id'] ?? null, FILTER_VALIDATE_INT);
                $routeName = trim((string)($_POST['route_name'] ?? ''));
                $routeDate = trim((string)($_POST['route_date'] ?? ''));
                $routeNotes = trim((string)($_POST['route_notes'] ?? ''));
                if (!$vehicleId || $routeName === '' || mb_strlen($routeName) > 120 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $routeDate) || mb_strlen($routeNotes) > 255) {
                    throw new DomainException('Confira o nome, veículo e data da rota.');
                }
                $createRoute = $pdo->prepare('INSERT INTO delivery_routes (vehicle_id, route_name, route_date, notes) SELECT id, ?, ?, ? FROM fleet_vehicles WHERE id = ? AND active = 1');
                $createRoute->execute([$routeName, $routeDate, $routeNotes ?: null, $vehicleId]);
                if ($createRoute->rowCount() !== 1) {
                    throw new DomainException('Selecione um veículo ativo.');
                }
                $notice = 'Rota criada.';
            } elseif ($action === 'update_route') {
                $routeId = filter_var($_POST['route_id'] ?? null, FILTER_VALIDATE_INT);
                $routeStatus = $_POST['route_status'] ?? '';
                $routeNotes = trim((string)($_POST['route_notes'] ?? ''));
                if (!$routeId || !in_array($routeStatus, ['scheduled', 'in_progress', 'completed'], true) || mb_strlen($routeNotes) > 255) {
                    throw new DomainException('Rota, estado ou observação inválidos.');
                }
                if (in_array($routeStatus, ['in_progress', 'completed'], true)) {
                    assertRouteCanDepart($pdo, $routeId);
                }
                $pdo->prepare('UPDATE delivery_routes SET status = ?, notes = ? WHERE id = ?')->execute([$routeStatus, $routeNotes ?: null, $routeId]);
                $notice = 'Rota atualizada.';
            }
        } catch (DomainException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $notice = $exception->getMessage();
            $noticeType = 'error';
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Falha no painel administrativo: ' . $exception->getMessage());
            $notice = 'Não foi possível salvar as alterações. Verifique a configuração do banco.';
            $noticeType = 'error';
        }
    }
}

$products = $pdo->query('SELECT p.id, p.name, p.description, p.price, p.active, COALESCE(i.quantity, 0) AS stock, COALESCE(i.reorder_level, 5) AS reorder_level FROM products p LEFT JOIN product_inventory i ON i.product_id = p.id WHERE p.active = 1 ORDER BY p.sort_order, p.id')->fetchAll();
$catalogProducts = $pdo->query('SELECT id, name, description, price, weight, badge, color_hex, active FROM products ORDER BY active DESC, sort_order, id')->fetchAll();
$stats = $pdo->query("SELECT COUNT(o.id) AS total_orders, COALESCE(SUM(o.status = 'new'), 0) AS new_orders, COALESCE(SUM(os.order_id IS NOT NULL AND os.reversed_at IS NULL AND o.payment_status IN ('not_required', 'approved')), 0) AS realized_sales, COALESCE(SUM(o.payment_status = 'under_review' AND o.status <> 'cancelled'), 0) AS proofs_pending, COALESCE(SUM(CASE WHEN os.order_id IS NOT NULL AND os.reversed_at IS NULL AND o.payment_status IN ('not_required', 'approved') THEN o.total ELSE 0 END), 0) AS sales_total, COALESCE(SUM(CASE WHEN o.payment_method = 'credit' AND o.status <> 'cancelled' AND os.order_id IS NOT NULL AND os.reversed_at IS NULL THEN GREATEST(o.total - COALESCE((SELECT SUM(cr.amount) FROM credit_repayments cr WHERE cr.order_id = o.id), 0), 0) ELSE 0 END), 0) AS credit_outstanding FROM orders o LEFT JOIN order_sales os ON os.order_id = o.id")->fetch();
$stats['low_stock'] = (int)$pdo->query('SELECT COUNT(*) FROM products p LEFT JOIN product_inventory i ON i.product_id = p.id WHERE p.active = 1 AND COALESCE(i.quantity, 0) <= COALESCE(i.reorder_level, 5)')->fetchColumn();
$orders = $pdo->query("SELECT o.id, o.tracking_code, o.customer_name, o.phone, o.postal_code, o.street, o.street_number, o.complement, o.neighborhood, o.city, o.province, o.municipality, o.commune, o.payment_method, o.payment_status, o.payment_deadline, o.points_used, o.notes, o.total, o.status, o.created_at, COALESCE(c.loyalty_points, 0) AS loyalty_points, (SELECT COUNT(*) FROM orders history WHERE history.phone = o.phone AND history.status = 'completed') AS completed_purchases, a.coupon_code, a.discount_amount, a.interest_amount, COALESCE((SELECT SUM(cr.amount) FROM credit_repayments cr WHERE cr.order_id = o.id), 0) AS credit_paid FROM orders o LEFT JOIN customers c ON c.phone = o.phone LEFT JOIN order_adjustments a ON a.order_id = o.id ORDER BY o.created_at DESC LIMIT 100")->fetchAll();
$proofQuery = $pdo->prepare('SELECT id, original_name, mime, size_bytes, status, review_note, created_at FROM payment_proofs WHERE order_id = ? ORDER BY id DESC');
$itemQuery = $pdo->prepare('SELECT product_name, quantity, unit_price FROM order_items WHERE order_id = ? ORDER BY id');
$repaymentsQuery = $pdo->prepare('SELECT amount, note, created_at FROM credit_repayments WHERE order_id = ? ORDER BY created_at DESC');
$orderRouteQuery = $pdo->prepare('SELECT route_id FROM delivery_route_orders WHERE order_id = ?');
$coupons = $pdo->query('SELECT id, code, discount_type, discount_value, used_count, max_uses, active, valid_until FROM coupons ORDER BY created_at DESC')->fetchAll();
$vehicles = $pdo->query('SELECT id, plate, model, driver_name, driver_phone, active FROM fleet_vehicles ORDER BY active DESC, plate')->fetchAll();
$stockMovements = $pdo->query('SELECT m.id, m.order_id, m.quantity_change, m.reason, m.note, m.created_at, p.name AS product_name FROM stock_movements m JOIN products p ON p.id = m.product_id ORDER BY m.id DESC LIMIT 20')->fetchAll();
$routes = $pdo->query("SELECT r.id, r.route_name, r.route_date, r.status, r.notes, v.plate, v.model, v.driver_name, v.driver_phone, COUNT(ro.order_id) AS stop_count FROM delivery_routes r JOIN fleet_vehicles v ON v.id = r.vehicle_id LEFT JOIN delivery_route_orders ro ON ro.route_id = r.id GROUP BY r.id ORDER BY r.route_date DESC, r.id DESC")->fetchAll();
$customers = $pdo->query("SELECT c.id, c.name, c.phone, c.loyalty_points, COUNT(DISTINCT o.id) AS order_count, COUNT(DISTINCT CASE WHEN o.status = 'completed' THEN o.id END) AS completed_count, MAX(o.created_at) AS last_order FROM customers c LEFT JOIN orders o ON o.phone = c.phone GROUP BY c.id ORDER BY last_order DESC, c.name")->fetchAll();
$routeStopsQuery = $pdo->prepare('SELECT o.id, o.customer_name, o.phone, o.street, o.street_number, o.neighborhood, o.city, o.status FROM delivery_route_orders ro JOIN orders o ON o.id = ro.order_id WHERE ro.route_id = ? ORDER BY ro.stop_order');
$csrfToken = adminCsrfToken();
$paymentLabels = ['paypay' => 'PayPay', 'bank' => 'Pagamento via banco', 'express' => 'Pagamento Express', 'cash' => 'Pagamento em mão', 'credit' => 'Crédito (5% juros)'];
foreach (getPaymentMethods($pdo) as $pmLabelRow) {
    $paymentLabels[(string)$pmLabelRow['code']] = (string)$pmLabelRow['label'] . ($pmLabelRow['code'] === 'credit' ? ' (5% juros)' : '');
}
$stockReasonLabels = ['restock' => 'Reposição', 'adjustment' => 'Ajuste', 'sale' => 'Venda', 'sale_reversal' => 'Estorno de venda'];

// ---------- Dashboard ----------
$validTabs = ['dashboard', 'pedidos', 'estoque', 'catalogo', 'clientes', 'cupons', 'pagamentos', 'frota'];
$requestedTab = (string)($_POST['tab'] ?? $_GET['tab'] ?? '');
$activeTab = in_array($requestedTab, $validTabs, true) ? $requestedTab : 'dashboard';
$tabTitles = ['dashboard' => 'Visão geral', 'pedidos' => 'Pedidos', 'estoque' => 'Estoque', 'catalogo' => 'Catálogo', 'clientes' => 'Clientes', 'cupons' => 'Cupons', 'pagamentos' => 'Pagamentos', 'frota' => 'Frota e rotas'];

$dashSince = (new DateTimeImmutable('today'))->modify('-179 days')->format('Y-m-d');
$dashSalesQuery = $pdo->prepare('SELECT DATE(os.realized_at) AS d, COUNT(*) AS orders, COALESCE(SUM(o.total), 0) AS revenue FROM order_sales os JOIN orders o ON o.id = os.order_id WHERE os.reversed_at IS NULL AND o.payment_status IN (\'not_required\', \'approved\') AND os.realized_at >= ? GROUP BY DATE(os.realized_at) ORDER BY d');
$dashSalesQuery->execute([$dashSince]);
$dashProductsQuery = $pdo->prepare('SELECT DATE(os.realized_at) AS d, oi.product_name AS name, SUM(oi.quantity) AS units, COALESCE(SUM(oi.line_total), 0) AS revenue FROM order_sales os JOIN orders o ON o.id = os.order_id JOIN order_items oi ON oi.order_id = os.order_id WHERE os.reversed_at IS NULL AND o.payment_status IN (\'not_required\', \'approved\') AND os.realized_at >= ? GROUP BY DATE(os.realized_at), oi.product_name');
$dashProductsQuery->execute([$dashSince]);
$dashPaymentsQuery = $pdo->prepare('SELECT DATE(os.realized_at) AS d, o.payment_method AS method, COUNT(*) AS orders, COALESCE(SUM(o.total), 0) AS revenue FROM order_sales os JOIN orders o ON o.id = os.order_id WHERE os.reversed_at IS NULL AND o.payment_status IN (\'not_required\', \'approved\') AND os.realized_at >= ? GROUP BY DATE(os.realized_at), o.payment_method');
$dashPaymentsQuery->execute([$dashSince]);
$dashStatusCounts = array_fill_keys($validStatuses, 0);
foreach ($pdo->query('SELECT status, COUNT(*) AS total FROM orders GROUP BY status')->fetchAll() as $row) {
    $dashStatusCounts[$row['status']] = (int)$row['total'];
}
$dashCustomerCount = (int)$pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn();
$dashUnitsInStock = 0;
$dashStock = [];
foreach ($products as $product) {
    $dashUnitsInStock += (int)$product['stock'];
    $dashStock[] = ['name' => $product['name'], 'quantity' => (int)$product['stock'], 'min' => (int)$product['reorder_level']];
}
$dashLowStock = array_values(array_filter($dashStock, static fn(array $item): bool => $item['quantity'] <= $item['min']));
$dashNewOrders = array_slice(array_values(array_filter($orders, static fn(array $order): bool => $order['status'] === 'new')), 0, 5);
$statusLabelMap = [];
foreach ($validStatuses as $statusKey) {
    $statusLabelMap[$statusKey] = adminStatusLabel($statusKey);
}
$dashPayload = [
    'today' => (new DateTimeImmutable('today'))->format('Y-m-d'),
    'sales' => array_map(static fn(array $r): array => ['d' => $r['d'], 'orders' => (int)$r['orders'], 'revenue' => (float)$r['revenue']], $dashSalesQuery->fetchAll()),
    'products' => array_map(static fn(array $r): array => ['d' => $r['d'], 'name' => $r['name'], 'units' => (int)$r['units'], 'revenue' => (float)$r['revenue']], $dashProductsQuery->fetchAll()),
    'payments' => array_map(static fn(array $r): array => ['d' => $r['d'], 'method' => $r['method'], 'orders' => (int)$r['orders'], 'revenue' => (float)$r['revenue']], $dashPaymentsQuery->fetchAll()),
    'status' => $dashStatusCounts,
    'statusLabels' => $statusLabelMap,
    'paymentLabels' => $paymentLabels,
    'stock' => $dashStock,
];
$dashJson = json_encode($dashPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}';
$navIcons = [
    'dashboard' => '<path d="M3 3h8v8H3zM13 3h8v5h-8zM13 10h8v11h-8zM3 13h8v8H3z"/>',
    'pedidos' => '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>',
    'estoque' => '<path d="M3 7l9-4 9 4-9 4z"/><path d="M3 7v10l9 4 9-4V7"/><path d="M12 11v10"/>',
    'catalogo' => '<path d="M3 12V3h9l9 9-9 9z"/><circle cx="7.5" cy="7.5" r="1.2"/>',
    'clientes' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.6-3.6 3.2-5.5 6.5-5.5s5.9 1.9 6.5 5.5"/><path d="M16 4.5a3.5 3.5 0 010 7M18 14.8c2 .6 3.2 2.3 3.5 5.2"/>',
    'cupons' => '<path d="M4 7h16v3a2 2 0 000 4v3H4v-3a2 2 0 000-4z"/><path d="M14 7v10"/>',
    'pagamentos' => '<rect x="2.5" y="5" width="19" height="14" rx="2.5"/><path d="M2.5 10h19M6.5 15h4"/>',
    'frota' => '<path d="M2 6h12v10H2zM14 10h4l4 3v3h-8z"/><circle cx="6" cy="18" r="1.8"/><circle cx="17" cy="18" r="1.8"/>',
];
$navBadges = ['pedidos' => (int)$stats['new_orders'] + (int)$stats['proofs_pending'], 'estoque' => (int)$stats['low_stock']];
$paymentMethodRows = getPaymentMethods($pdo);
$tabClass = static fn(string $tab): string => $tab === $GLOBALS['activeTab'] ? ' is-active' : '';
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Painel Admin — GÁS FACIL</title>
    <link rel="stylesheet" href="../assets/css/admin.css?v=<?= filemtime(__DIR__ . '/../assets/css/admin.css') ?>">
    <link rel="stylesheet" href="../assets/css/admin-extras.css?v=<?= filemtime(__DIR__ . '/../assets/css/admin-extras.css') ?>">
    <link rel="stylesheet" href="../assets/css/admin-stock.css?v=<?= filemtime(__DIR__ . '/../assets/css/admin-stock.css') ?>">
    <link rel="stylesheet" href="../assets/css/admin-credit.css?v=<?= filemtime(__DIR__ . '/../assets/css/admin-credit.css') ?>">
    <link rel="stylesheet" href="../assets/css/brand.css?v=<?= filemtime(__DIR__ . '/../assets/css/brand.css') ?>">
    <link rel="stylesheet" href="../assets/css/admin-procurement.css?v=<?= filemtime(__DIR__ . '/../assets/css/admin-procurement.css') ?>">
    <link rel="stylesheet" href="../assets/css/admin-notifications.css?v=<?= filemtime(__DIR__ . '/../assets/css/admin-notifications.css') ?>">
    <link rel="stylesheet" href="../assets/css/admin-organized.css?v=<?= filemtime(__DIR__ . '/../assets/css/admin-organized.css') ?>">
    <link rel="stylesheet" href="../assets/css/admin-unified-forms.css?v=<?= filemtime(__DIR__ . '/../assets/css/admin-unified-forms.css') ?>">
    <link rel="stylesheet" href="../assets/css/admin-layout.css?v=<?= filemtime(__DIR__ . '/../assets/css/admin-layout.css') ?>">
</head>
<body class="dashboard-page is-booting">
<div class="admin-shell">
<aside class="admin-sidebar" id="admin-sidebar" aria-label="Navegação do painel">
    <a class="sidebar-brand" href="?tab=dashboard"><span class="gas-logo" aria-hidden="true"><i></i></span><span class="admin-brand-name">GÁS <strong>FACIL</strong></span></a>
    <nav class="sidebar-nav">
        <?php foreach ($tabTitles as $tabKey => $tabLabel): ?>
        <a class="sidebar-link<?= $tabClass($tabKey) ?>" href="?tab=<?= h($tabKey) ?>" data-tab-link="<?= h($tabKey) ?>"<?= $tabKey === $activeTab ? ' aria-current="page"' : '' ?>><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?= $navIcons[$tabKey] ?></svg><span><?= h($tabLabel) ?></span><?php if (isset($navBadges[$tabKey])): ?><b class="sidebar-badge<?= $navBadges[$tabKey] > 0 ? '' : ' is-zero' ?><?= $tabKey === 'estoque' ? ' is-warning' : '' ?>" data-nav-badge="<?= h($tabKey) ?>"><?= (int)$navBadges[$tabKey] ?></b><?php endif; ?></a>
        <?php endforeach; ?>
    </nav>
    <div class="sidebar-foot"><a href="../index.php" target="_blank" rel="noopener">Abrir loja ↗</a><a href="logout.php">Sair</a><small>Sessão protegida por inatividade após 30 minutos.</small></div>
</aside>
<div class="sidebar-backdrop" id="sidebar-backdrop" hidden></div>
<div class="admin-content">
<header class="admin-topbar"><button class="sidebar-toggle" id="sidebar-toggle" type="button" aria-label="Abrir menu" aria-controls="admin-sidebar" aria-expanded="false"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg></button><h1 id="admin-page-title"><?= h($tabTitles[$activeTab]) ?></h1><div class="topbar-actions"><span class="admin-live-update" id="admin-live-update">Atualização automática ativa</span><a class="admin-notification" id="admin-notification" href="?tab=pedidos" data-tab-link="pedidos" data-count="<?= (int)$stats['new_orders'] ?>" <?= (int)$stats['new_orders'] === 0 ? 'hidden' : '' ?> aria-live="polite">Pedidos por confirmar: <strong id="admin-notification-count"><?= (int)$stats['new_orders'] ?></strong></a></div></header>
<main class="admin-main">
    <?php if ($notice !== ''): ?><div class="admin-alert <?= $noticeType === 'error' ? 'is-error' : '' ?>" role="status"><?= h($notice) ?></div><?php endif; ?>
    <section class="admin-tab dash<?= $tabClass('dashboard') ?>" id="dashboard" data-tab="dashboard" aria-label="Indicadores da loja">
        <div class="dash-toolbar"><div><p class="admin-kicker">INDICADORES</p><p class="muted dash-range-text" id="dash-range-text">Últimos 30 dias</p></div><div class="dash-range" role="group" aria-label="Período"><button type="button" data-range="7">7 dias</button><button type="button" data-range="14">14 dias</button><button type="button" data-range="30" class="is-active" aria-pressed="true">30 dias</button><button type="button" data-range="90">90 dias</button><button type="button" data-range="custom" aria-expanded="false" aria-controls="dash-custom">Personalizado</button></div></div>
        <form class="dash-custom" id="dash-custom" hidden novalidate><label>De<input type="date" id="dash-from" required></label><label>Até<input type="date" id="dash-to" required></label><button class="small-button" type="submit">Aplicar</button><span class="dash-custom-shortcuts"><button type="button" class="dash-chip" data-shortcut="month">Este mês</button><button type="button" class="dash-chip" data-shortcut="lastmonth">Mês passado</button><button type="button" class="dash-chip" data-shortcut="year">Este ano</button></span><span class="dash-custom-msg" id="dash-custom-msg" role="alert"></span></form>
        <div class="dash-kpis">
            <article class="dash-hero"><span class="dash-label">Receita no período</span><strong class="dash-hero-value" id="kpi-revenue">—</strong><span class="dash-delta" id="kpi-revenue-delta"></span></article>
            <article class="dash-tile"><span class="dash-label">Vendas realizadas</span><strong id="kpi-orders">—</strong><small>no período</small></article>
            <article class="dash-tile"><span class="dash-label">Ticket médio</span><strong id="kpi-ticket">—</strong><small>por venda</small></article>
            <article class="dash-tile"><span class="dash-label">Unidades vendidas</span><strong id="kpi-units">—</strong><small>no período</small></article>
        </div>
        <p class="dash-section-title">Situação atual</p>
        <section class="stats-grid dash-now" aria-label="Resumo da loja"><article class="stat-card" data-admin-stat="total_orders"><span>Pedidos recebidos</span><strong><?= (int)$stats['total_orders'] ?></strong></article><article class="stat-card <?= (int)$stats['new_orders'] > 0 ? 'stat-attention' : '' ?>" data-admin-stat="new_orders"><span>Aguardando confirmação</span><strong><?= (int)$stats['new_orders'] ?></strong></article><article class="stat-card" data-admin-stat="realized_sales"><span>Vendas realizadas (total)</span><strong><?= (int)$stats['realized_sales'] ?></strong></article><article class="stat-card" data-admin-stat="sales_total"><span>Total vendido</span><strong><?= money((float)$stats['sales_total']) ?></strong></article><article class="stat-card" data-admin-stat="credit_outstanding"><span>Crédito em aberto</span><strong><?= money((float)$stats['credit_outstanding']) ?></strong></article><article class="stat-card <?= $stats['low_stock'] > 0 ? 'stat-warning' : '' ?>" data-admin-stat="low_stock"><span>Produtos para aprovisionar</span><strong><?= (int)$stats['low_stock'] ?></strong></article><article class="stat-card"><span>Unidades em estoque</span><strong><?= (int)$dashUnitsInStock ?></strong></article><article class="stat-card"><span>Clientes cadastrados</span><strong><?= (int)$dashCustomerCount ?></strong></article></section>
        <div class="dash-grid">
            <article class="dash-card dash-card-wide" data-chart="sales"><header><div><h3>Receita por dia</h3><p>Vendas pagas · linha tracejada = média diária</p></div><div class="dash-view-toggle" role="group" aria-label="Forma de exibição"><button type="button" class="is-active" data-view="chart">Gráfico</button><button type="button" data-view="table">Tabela</button></div></header><div class="dash-body"><p class="dash-loading">Em Processamento...</p></div></article>
            <article class="dash-card" data-chart="stock"><header><div><h3>Estoque por produto</h3><p>Saldo atual · marca = mínimo para reposição</p></div><div class="dash-view-toggle" role="group" aria-label="Forma de exibição"><button type="button" class="is-active" data-view="chart">Gráfico</button><button type="button" data-view="table">Tabela</button></div></header><div class="dash-body"><p class="dash-loading">Em Processamento...</p></div></article>
            <article class="dash-card" data-chart="status"><header><div><h3>Pedidos por estado</h3><p>Todos os pedidos registados</p></div><div class="dash-view-toggle" role="group" aria-label="Forma de exibição"><button type="button" class="is-active" data-view="chart">Gráfico</button><button type="button" data-view="table">Tabela</button></div></header><div class="dash-body"><p class="dash-loading">Em Processamento...</p></div></article>
            <article class="dash-card" data-chart="products"><header><div><h3>Produtos mais vendidos</h3><p>Unidades no período</p></div><div class="dash-view-toggle" role="group" aria-label="Forma de exibição"><button type="button" class="is-active" data-view="chart">Gráfico</button><button type="button" data-view="table">Tabela</button></div></header><div class="dash-body"><p class="dash-loading">Em Processamento...</p></div></article>
            <article class="dash-card" data-chart="payments"><header><div><h3>Receita por forma de pagamento</h3><p>Vendas pagas no período</p></div><div class="dash-view-toggle" role="group" aria-label="Forma de exibição"><button type="button" class="is-active" data-view="chart">Gráfico</button><button type="button" data-view="table">Tabela</button></div></header><div class="dash-body"><p class="dash-loading">Em Processamento...</p></div></article>
            <article class="dash-card dash-attention"><header><div><h3>Precisa da sua atenção</h3><p>O que fazer agora</p></div></header>
                <?php if (!$dashNewOrders && !$dashLowStock): ?><p class="dash-empty">Tudo em dia: nenhum pedido novo e nenhum produto abaixo do mínimo.</p><?php endif; ?>
                <?php if ($dashNewOrders): ?><h4>Pedidos aguardando confirmação (<?= (int)$stats['new_orders'] ?>)</h4><ul class="dash-list"><?php foreach ($dashNewOrders as $newOrder): ?><li><span><strong>#<?= (int)$newOrder['id'] ?></strong> · <?= h($newOrder['customer_name']) ?></span><span><?= money((float)$newOrder['total']) ?></span></li><?php endforeach; ?></ul><a class="dash-link" href="?tab=pedidos" data-tab-link="pedidos">Ver pedidos →</a><?php endif; ?>
                <?php if ($dashLowStock): ?><h4>Estoque no mínimo ou abaixo</h4><ul class="dash-list"><?php foreach ($dashLowStock as $low): ?><li><span><span class="dash-flag" aria-hidden="true">▲</span> <strong><?= h($low['name']) ?></strong></span><span><?= (int)$low['quantity'] ?> un. (mín. <?= (int)$low['min'] ?>)</span></li><?php endforeach; ?></ul><a class="dash-link" href="?tab=estoque" data-tab-link="estoque">Dar entrada no estoque →</a><?php endif; ?>
            </article>
        </div>
        <script type="application/json" id="dash-data"><?= $dashJson ?></script>
    </section>
    <section class="admin-panel admin-tab<?= $tabClass('estoque') ?>" id="estoque" data-tab="estoque"><div class="panel-heading"><div><p class="admin-kicker">OPERAÇÃO</p><h2>Estoque disponível</h2><p class="muted">Ajustes positivos registram entrada; negativos registram perdas ou correções. Confirmações de venda baixam o saldo automaticamente.</p></div></div><div class="stock-list">
        <?php foreach ($products as $product): $isLowStock = (int)$product['stock'] <= (int)$product['reorder_level']; ?><article class="stock-row" data-product-id="<?= (int)$product['id'] ?>" data-stock="<?= (int)$product['stock'] ?>"><div class="stock-summary"><strong><?= h($product['name']) ?></strong><small>Saldo atual: <b><?= (int)$product['stock'] ?></b> unidades · mínimo: <?= (int)$product['reorder_level'] ?></small><span class="stock-level <?= $isLowStock ? 'is-low' : 'is-available' ?>"><?= $isLowStock ? 'Aprovisionamento necessário' : 'Nível suficiente' ?></span></div><form method="post" class="stock-unified-form"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="save_stock"><input type="hidden" name="product_id" value="<?= (int)$product['id'] ?>"><label class="sr-only" for="stock-change-<?= (int)$product['id'] ?>">Variação de estoque para <?= h($product['name']) ?></label><input id="stock-change-<?= (int)$product['id'] ?>" name="quantity_change" type="number" step="1" min="-100000" max="100000" placeholder="+/- qtd"><input name="stock_note" maxlength="255" placeholder="Motivo, opcional"><label class="reorder-field" for="reorder-level-<?= (int)$product['id'] ?>">Mínimo para reposição</label><input id="reorder-level-<?= (int)$product['id'] ?>" name="reorder_level" type="number" min="0" max="1000000" value="<?= (int)$product['reorder_level'] ?>" required><button class="small-button" type="submit">Salvar</button></form></article><?php endforeach; ?>
    </div><?php if ($stockMovements): ?><div class="stock-history"><div class="admin-toolbar"><h3>Movimentações recentes</h3><div class="stock-history-toolbar"><select id="stock-history-filter" aria-label="Filtrar movimentações de stock"><option value="all">Todas as movimentações</option><option value="restock">Reposições</option><option value="adjustment">Ajustes</option><option value="sale">Vendas</option><option value="sale_reversal">Estornos</option></select></div></div><?php foreach ($stockMovements as $movement): ?><div class="stock-history-row" data-movement-type="<?= h($movement['reason']) ?>"><span class="movement-quantity <?= (int)$movement['quantity_change'] < 0 ? 'is-negative' : 'is-positive' ?>"><?= (int)$movement['quantity_change'] > 0 ? '+' : '' ?><?= (int)$movement['quantity_change'] ?></span><span><strong><?= h($movement['product_name']) ?></strong><small><?= h($stockReasonLabels[$movement['reason']] ?? $movement['reason']) ?><?= $movement['order_id'] ? ' · Pedido #' . (int)$movement['order_id'] : '' ?><?= $movement['note'] ? ' · ' . h($movement['note']) : '' ?></small></span><time><?= h(date('d/m/Y H:i', strtotime($movement['created_at']))) ?></time></div><?php endforeach; ?></div><?php endif; ?></section>
    <section class="admin-panel admin-tab<?= $tabClass('catalogo') ?>" id="novo-produto" data-tab="catalogo"><div class="panel-heading"><div><p class="admin-kicker">CATÁLOGO</p><h2>Cadastrar novo botijão</h2><p class="muted">Defina nome, cor, preço, descrição e peso. O botijão aparece na loja assim que houver estoque.</p></div></div>
        <form method="post" class="admin-form-grid product-create-form"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="create_product"><label>Nome do produto<input name="name" maxlength="120" placeholder="Ex.: Botijão Roxo" required></label><label>Nome da cor<input name="color_name" maxlength="60" placeholder="Ex.: Roxo" required></label><label>Cor do botijão<input name="color_hex" type="color" value="#6b4fa3" required></label><label>Preço (Kz)<input name="price" type="number" min="0" max="10000000" step="0.01" placeholder="3500" required></label><label>Peso (kg)<input name="weight_kg" type="number" min="0.1" max="1000" step="0.1" value="13" required></label><label>Estoque inicial (opcional)<input name="initial_stock" type="number" min="0" max="1000000" step="1" value="0"></label><label class="field-wide">Descrição<input name="description" maxlength="255" placeholder="Ex.: Botijão de gás roxo para sua casa." required></label><button class="admin-button" type="submit">Cadastrar botijão <span>+</span></button></form>
        <div class="product-manage-list"><h3>Produtos cadastrados <span class="count-pill"><?= count($catalogProducts) ?></span></h3>
            <?php foreach ($catalogProducts as $item): $itemHex = normalizeHexColor($item['color_hex']) ?? legacyColorHex($item['name']); ?>
            <details class="product-manage-item <?= $item['active'] ? '' : 'is-inactive' ?>"><summary><span class="product-swatch" style="background:<?= h($itemHex) ?>"></span><strong><?= h($item['name']) ?></strong><small><?= h($item['weight']) ?> · <?= money((float)$item['price']) ?><?= $item['active'] ? '' : ' · Fora da loja' ?></small></summary>
                <form method="post" class="admin-form-grid product-create-form"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="update_product"><input type="hidden" name="product_id" value="<?= (int)$item['id'] ?>"><input type="hidden" name="color_hex_original" value="<?= h($itemHex) ?>"><label>Nome do produto<input name="name" maxlength="120" value="<?= h($item['name']) ?>" required></label><label>Nome da cor<input name="color_name" maxlength="60" value="<?= h($item['badge']) ?>" required></label><label>Cor do botijão<input name="color_hex" type="color" value="<?= h($itemHex) ?>" required></label><label>Preço (Kz)<input name="price" type="number" min="0" max="10000000" step="0.01" value="<?= h((string)$item['price']) ?>" required></label><label>Peso (kg)<input name="weight_kg" type="number" min="0.1" max="1000" step="0.1" value="<?= h(weightToNumber($item['weight'])) ?>" required></label><label class="field-wide">Descrição<input name="description" maxlength="255" value="<?= h($item['description']) ?>" required></label><button class="admin-button" type="submit">Salvar alterações <span>✓</span></button></form>
                <form method="post" class="product-toggle-form"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="toggle_product"><input type="hidden" name="product_id" value="<?= (int)$item['id'] ?>"><button class="small-button" type="submit"><?= $item['active'] ? 'Retirar da loja' : 'Voltar para a loja' ?></button><small>O histórico de pedidos é preservado.</small></form>
            </details>
            <?php endforeach; ?>
        </div></section>
    <section class="admin-panel admin-tab<?= $tabClass('catalogo') ?>" id="precos" data-tab="catalogo"><div class="panel-heading"><div><p class="admin-kicker">CATÁLOGO</p><h2>Preços dos botijões</h2><p class="muted">Atualize os valores em Kz. As alterações aparecem imediatamente na loja.</p></div></div>
        <?php if (!$products): ?><p class="empty-state">Nenhum produto ativo. Importe o banco de dados e cadastre os produtos.</p><?php else: ?>
        <form method="post" class="prices-form"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="save_prices"><div class="price-grid">
            <?php foreach ($products as $product): $color = strtolower(substr(strrchr($product['name'], ' ') ?: $product['name'], 1)); ?><label class="price-card"><span class="price-color color-<?= h($color) ?>"></span><span class="price-details"><strong><?= h($product['name']) ?></strong><small><?= h($product['description']) ?></small></span><span class="price-input-wrap"><input aria-label="Preço de <?= h($product['name']) ?> em Kz" name="prices[<?= (int)$product['id'] ?>]" type="number" min="0" max="10000000" step="0.01" value="<?= h(number_format((float)$product['price'], 2, '.', '')) ?>" required><span>Kz</span></span></label><?php endforeach; ?>
        </div><button class="admin-button save-prices" type="submit">Salvar preços <span>✓</span></button></form><?php endif; ?>
    </section>
    <section class="admin-panel admin-tab<?= $tabClass('cupons') ?>" id="cupons" data-tab="cupons"><div class="panel-heading"><div><p class="admin-kicker">PROMOÇÕES</p><h2>Cupons de desconto</h2><p class="muted">Crie códigos percentuais ou de valor fixo, com limite e validade opcionais.</p></div></div>
        <form method="post" class="admin-form-grid"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="create_coupon"><label>Código<input name="code" maxlength="40" pattern="[A-Za-z0-9_-]{3,40}" placeholder="BEMVINDO" required></label><label>Desconto<select name="discount_type"><option value="percent">Percentual (%)</option><option value="fixed">Valor fixo (Kz)</option></select></label><label>Valor<input name="discount_value" type="number" min="0.01" max="10000000" step="0.01" required></label><label>Compra mínima (Kz)<input name="min_subtotal" type="number" min="0" step="0.01" value="0"></label><label>Limite de usos<input name="max_uses" type="number" min="1" placeholder="Sem limite"></label><label>Válido a partir de<input name="valid_from" type="datetime-local"></label><label>Válido até<input name="valid_until" type="datetime-local"></label><button class="admin-button" type="submit">Criar cupom <span>+</span></button></form>
        <?php if ($coupons): ?><div class="coupon-list"><?php foreach ($coupons as $coupon): ?><article class="coupon-row"><div><strong><?= h($coupon['code']) ?></strong><small><?= $coupon['discount_type'] === 'percent' ? h(number_format((float)$coupon['discount_value'], 2, ',', '.') . '%') : money((float)$coupon['discount_value']) ?> · <?= (int)$coupon['used_count'] ?><?= $coupon['max_uses'] !== null ? ' / ' . (int)$coupon['max_uses'] : '' ?> usos<?= $coupon['valid_until'] ? ' · até ' . h(date('d/m/Y', strtotime($coupon['valid_until']))) : '' ?></small></div><form method="post"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="toggle_coupon"><input type="hidden" name="coupon_id" value="<?= (int)$coupon['id'] ?>"><button class="small-button" type="submit"><?= $coupon['active'] ? 'Pausar' : 'Ativar' ?></button></form></article><?php endforeach; ?></div><?php endif; ?>
    </section>
    <section class="admin-panel admin-tab<?= $tabClass('pagamentos') ?>" id="pagamentos" data-tab="pagamentos"><div class="panel-heading"><div><p class="admin-kicker">LOJA</p><h2>Formas de pagamento</h2><p class="muted">Ative ou desative cada forma e escreva os detalhes (IBAN, número, instruções). O cliente vê os detalhes ao escolher a forma de pagamento.</p></div></div>
        <form method="post" class="payment-admin-form"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="save_payment_methods"><div class="payment-admin-list">
            <?php foreach ($paymentMethodRows as $pm): $code = (string)$pm['code']; ?><article class="payment-admin-card<?= (int)$pm['enabled'] === 1 ? '' : ' is-off' ?>">
                <header><div><strong><?= h((string)$pm['label']) ?></strong><small>código: <?= h($code) ?></small></div><label class="switch"><input type="checkbox" name="pm[<?= h($code) ?>][enabled]" value="1"<?= (int)$pm['enabled'] === 1 ? ' checked' : '' ?>><span class="switch-track" aria-hidden="true"></span><span class="switch-text"><?= (int)$pm['enabled'] === 1 ? 'Disponível' : 'Desativada' ?></span></label></header>
                <div class="payment-admin-fields"><label>Nome exibido<input name="pm[<?= h($code) ?>][label]" maxlength="60" value="<?= h((string)$pm['label']) ?>" required></label><label>Descrição curta<input name="pm[<?= h($code) ?>][description]" maxlength="160" value="<?= h((string)$pm['description']) ?>"></label><label class="proof-toggle field-wide"><input type="checkbox" name="pm[<?= h($code) ?>][requires_proof]" value="1"<?= (int)($pm['requires_proof'] ?? 0) === 1 ? ' checked' : '' ?>> <span>Exigir comprovativo de pagamento (foto ou PDF) antes da entrega</span></label><label class="field-wide">Detalhes para o cliente <span>(IBAN, titular, número de telefone, instruções…)</span><textarea name="pm[<?= h($code) ?>][details]" rows="4" maxlength="2000" placeholder="Ex.: Banco BAI · IBAN AO06 0000 0000 0000 0000 0 · Titular: Nome. Envie o comprovativo no WhatsApp."><?= h((string)($pm['details'] ?? '')) ?></textarea></label></div>
            </article><?php endforeach; ?>
        </div><button class="admin-button" type="submit">Salvar formas de pagamento <span>✓</span></button></form>
    </section>
    <section class="admin-panel admin-tab<?= $tabClass('frota') ?>" id="frota" data-tab="frota"><div class="panel-heading"><div><p class="admin-kicker">ENTREGAS</p><h2>Frota e rotas</h2><p class="muted">Cadastre veículos e organize os pedidos em rotas com data e motorista.</p></div></div>
        <div class="fleet-forms"><form method="post" class="admin-form-grid"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="add_vehicle"><h3>Cadastrar veículo</h3><label>Matrícula<input name="plate" maxlength="20" required></label><label>Modelo<input name="model" maxlength="100" required></label><label>Motorista<input name="driver_name" maxlength="120" required></label><label>Telefone do motorista<input name="driver_phone" type="tel" maxlength="20" required></label><button class="admin-button" type="submit">Adicionar à frota <span>+</span></button></form>
            <form method="post" class="admin-form-grid"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="create_route"><h3>Criar rota de entrega</h3><label>Nome da rota<input name="route_name" maxlength="120" placeholder="Centro — manhã" required></label><label>Data<input name="route_date" type="date" value="<?= h(date('Y-m-d')) ?>" required></label><label>Veículo<select name="vehicle_id" required><option value="">Selecione um veículo ativo</option><?php foreach ($vehicles as $vehicle): if ($vehicle['active']): ?><option value="<?= (int)$vehicle['id'] ?>"><?= h($vehicle['plate'] . ' · ' . $vehicle['model'] . ' · ' . $vehicle['driver_name']) ?></option><?php endif; endforeach; ?></select></label><label>Observação / frete (visível ao cliente)<input name="route_notes" maxlength="255" placeholder="Ex.: Frete Kz 1.500 — entrega até 18h"></label><button class="admin-button" type="submit" <?= !array_filter($vehicles, static fn(array $vehicle): bool => (bool)$vehicle['active']) ? 'disabled' : '' ?>>Criar rota <span>→</span></button></form></div>
        <?php if ($vehicles): ?><div class="vehicle-list"><?php foreach ($vehicles as $vehicle): ?><article class="vehicle-row"><div><strong><?= h($vehicle['plate']) ?> · <?= h($vehicle['model']) ?></strong><small>Motorista: <?= h($vehicle['driver_name']) ?> · <?= h($vehicle['driver_phone']) ?><?= !$vehicle['active'] ? ' · Indisponível' : '' ?></small></div><form method="post"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="toggle_vehicle"><input type="hidden" name="vehicle_id" value="<?= (int)$vehicle['id'] ?>"><button class="small-button" type="submit"><?= $vehicle['active'] ? 'Desativar' : 'Ativar' ?></button></form></article><?php endforeach; ?></div><?php endif; ?>
        <?php if ($routes): ?><div class="route-list"><h3>Rotas cadastradas</h3><?php foreach ($routes as $route): $routeStopsQuery->execute([(int)$route['id']]); $routeStops = $routeStopsQuery->fetchAll(); ?><article class="route-card"><div class="route-card-head"><div><strong><?= h($route['route_name']) ?></strong><small><?= h(date('d/m/Y', strtotime($route['route_date']))) ?> · <?= h($route['plate']) ?> · <?= h($route['driver_name']) ?> · <?= (int)$route['stop_count'] ?> paradas</small></div><form method="post"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="update_route"><input type="hidden" name="route_id" value="<?= (int)$route['id'] ?>"><select name="route_status"><option value="scheduled" <?= $route['status'] === 'scheduled' ? 'selected' : '' ?>>Planejada</option><option value="in_progress" <?= $route['status'] === 'in_progress' ? 'selected' : '' ?>>Em andamento</option><option value="completed" <?= $route['status'] === 'completed' ? 'selected' : '' ?>>Concluída</option></select><input name="route_notes" maxlength="255" value="<?= h((string)$route['notes']) ?>" placeholder="Observação / frete (visível ao cliente)" aria-label="Observação da rota"><button class="small-button" type="submit">Salvar</button></form></div><?php if ($routeStops): ?><ol class="route-stops"><?php foreach ($routeStops as $stop): ?><li><strong>#<?= (int)$stop['id'] ?> <?= h($stop['customer_name']) ?></strong><span><?= h($stop['street']) ?><?= trim((string)($stop['street_number'] ?? '')) !== '' ? ', ' . h($stop['street_number']) : '' ?> · <?= h($stop['neighborhood']) ?>, <?= h($stop['city']) ?> · <?= h(adminStatusLabel($stop['status'])) ?></span></li><?php endforeach; ?></ol><?php else: ?><p class="empty-state">Nenhum pedido atribuído a esta rota.</p><?php endif; ?></article><?php endforeach; ?></div><?php endif; ?>
    </section>
    <section class="admin-panel admin-tab<?= $tabClass('clientes') ?>" id="clientes" data-tab="clientes"><div class="panel-heading"><div><p class="admin-kicker">CADASTRO DE CLIENTES</p><h2>Clientes <span class="count-pill"><?= count($customers) ?></span></h2><p class="muted">O telefone identifica o cadastro; nome e contacto são recolhidos no checkout e o histórico acompanha esse número.</p></div><div class="customer-toolbar"><input id="customer-search" type="search" placeholder="Pesquisar nome ou telefone" aria-label="Pesquisar clientes"></div></div><?php if (!$customers): ?><div class="empty-state">Os clientes serão cadastrados ao enviarem o primeiro pedido.</div><?php else: ?><div class="customer-list"><?php foreach ($customers as $customer): ?><article class="customer-row" data-search="<?= h(strtolower($customer['name'] . ' ' . $customer['phone'])) ?>"><div class="customer-identity"><strong><?= h($customer['name']) ?></strong><a href="tel:<?= h($customer['phone']) ?>"><?= h($customer['phone']) ?></a></div><div><span><?= (int)$customer['order_count'] ?> pedidos · <?= (int)$customer['completed_count'] ?> concluídos</span><small><?= $customer['last_order'] ? 'Último pedido: ' . h(date('d/m/Y', strtotime($customer['last_order']))) : 'Sem pedidos' ?></small></div><div class="customer-points"><strong><?= (int)$customer['loyalty_points'] ?> pontos</strong><small>≈ <?= money(pointsToMoney(max(0, (int)$customer['loyalty_points']))) ?> em pontos · <?= (int)$customer['completed_count'] >= 10 && (int)$customer['loyalty_points'] >= 200 ? 'Crédito disponível' : 'Crédito após 10 compras e 200 pontos' ?></small></div></article><?php endforeach; ?></div><?php endif; ?></section>
    <section class="admin-panel admin-tab orders-panel<?= $tabClass('pedidos') ?>" id="pedidos" data-tab="pedidos"><div class="panel-heading"><div><p class="admin-kicker">ACOMPANHAMENTO</p><h2>Pedidos recentes <span class="count-pill"><?= count($orders) ?></span></h2><p class="muted">Exibindo os 100 pedidos mais recentes. Atualize o estado conforme o atendimento.</p></div></div>
        <?php if (!$orders): ?><div class="empty-state">Ainda não há pedidos. Os novos pedidos aparecerão aqui.</div><?php else: ?><div class="orders-list">
            <?php foreach ($orders as $order): $itemQuery->execute([(int)$order['id']]); $orderItems = $itemQuery->fetchAll(); $proofQuery->execute([(int)$order['id']]); $orderProofs = $proofQuery->fetchAll(); $payStatus = (string)($order['payment_status'] ?? 'not_required'); $deliveryBlocked = !paymentAllowsDelivery($payStatus); $orderRouteQuery->execute([(int)$order['id']]); $assignedRouteId = (int)($orderRouteQuery->fetchColumn() ?: 0); $creditOutstanding = round((float)$order['total'] - (float)$order['credit_paid'], 2); if ($order['payment_method'] === 'credit') { $repaymentsQuery->execute([(int)$order['id']]); $repayments = $repaymentsQuery->fetchAll(); } else { $repayments = []; } ?>
            <article class="order-card" data-status="<?= h($order['status']) ?>"><div class="order-top"><div><span class="order-number">Pedido #<?= (int)$order['id'] ?></span><span class="order-date"><?= h(date('d/m/Y H:i', strtotime($order['created_at']))) ?></span><div class="order-tracking-row"><span>Rastreio: <?= h($order['tracking_code']) ?></span><button type="button" data-copy-tracking="<?= h($order['tracking_code']) ?>">Copiar</button><a href="../track-order.php?code=<?= h($order['tracking_code']) ?>" target="_blank" rel="noopener">Abrir rastreio</a></div></div><span class="status-badge status-<?= h($order['status']) ?>"><?= h(adminStatusLabel($order['status'])) ?></span></div>
                <div class="order-content"><div class="order-customer"><h3><?= h($order['customer_name']) ?></h3><dl class="address-list"><?php foreach (addressRows($order) as [$addrLabel, $addrValue]): ?><div><dt><?= h($addrLabel) ?></dt><dd><?= h($addrValue) ?></dd></div><?php endforeach; ?><div><dt>Contacto</dt><dd><a href="tel:<?= h(preg_replace('/\s+/', '', contactLabel($order))) ?>"><?= h(contactLabel($order)) ?></a></dd></div></dl><p class="customer-loyalty">Histórico: <?= (int)$order['completed_purchases'] ?> compras concluídas · <?= (int)$order['loyalty_points'] ?> pontos<?= (int)$order['completed_purchases'] >= 10 && (int)$order['loyalty_points'] >= 200 ? ' · Crédito disponível' : '' ?></p><?php if ($order['notes']): ?><p class="order-notes"><strong>Observação:</strong> <?= h($order['notes']) ?></p><?php endif; ?></div><div class="order-details"><strong><?= money((float)$order['total']) ?></strong><span>Pagamento: <?= h($paymentLabels[$order['payment_method']] ?? $order['payment_method']) ?></span><?php if ($order['coupon_code']): ?><span>Cupom <?= h($order['coupon_code']) ?> · desconto <?= money((float)$order['discount_amount']) ?></span><?php endif; ?><?php if ((float)$order['interest_amount'] > 0): ?><span>Juros: <?= money((float)$order['interest_amount']) ?></span><?php endif; ?><?php if ((int)$order['points_used'] > 0): ?><span>Pontos usados: <?= (int)$order['points_used'] ?> (− <?= money(pointsToMoney((int)$order['points_used'])) ?>)</span><?php endif; ?><ul><?php foreach ($orderItems as $item): ?><li><?= (int)$item['quantity'] ?>× <?= h($item['product_name']) ?> <small>(<?= money((float)$item['unit_price']) ?>)</small></li><?php endforeach; ?></ul></div></div>
                <?php if ($order['payment_method'] === 'credit'): ?><div class="credit-account"><div><strong>Saldo do crédito: <?= money(max(0, $creditOutstanding)) ?></strong><small>Recebido: <?= money((float)$order['credit_paid']) ?> de <?= money((float)$order['total']) ?></small></div><?php if ($repayments): ?><ul><?php foreach ($repayments as $repayment): ?><li><?= money((float)$repayment['amount']) ?> · <?= h(date('d/m/Y H:i', strtotime($repayment['created_at']))) ?><?= $repayment['note'] ? ' · ' . h($repayment['note']) : '' ?></li><?php endforeach; ?></ul><?php endif; ?><?php if ($creditOutstanding > 0 && !in_array($order['status'], ['new', 'cancelled'], true)): ?><form method="post" class="credit-payment-form"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="record_credit_payment"><input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>"><label class="sr-only" for="credit-amount-<?= (int)$order['id'] ?>">Valor recebido para o pedido <?= (int)$order['id'] ?></label><input id="credit-amount-<?= (int)$order['id'] ?>" name="amount" type="number" min="0.01" max="<?= h(number_format($creditOutstanding, 2, '.', '')) ?>" step="0.01" placeholder="Valor recebido (Kz)" required><input name="payment_note" maxlength="255" placeholder="Observação, opcional"><button class="small-button" type="submit">Registrar pagamento</button></form><?php endif; ?></div><?php endif; ?>
                <?php if ($payStatus !== 'not_required'): ?><?php if (!empty($order['payment_deadline']) && $order['status'] === 'confirmed' && $deliveryBlocked): $deadlineExpired = strtotime((string)$order['payment_deadline']) < time(); ?><p class="payment-deadline<?= $deadlineExpired ? ' is-expired' : '' ?>">Prazo de pagamento: <strong><?= h(date('d/m/Y H:i', strtotime((string)$order['payment_deadline']))) ?></strong> · o estoque só é reservado após a aprovação do comprovativo.</p><?php endif; ?>
                <div class="proof-box proof-<?= h($payStatus) ?>"><div class="proof-head"><strong>Comprovativo de pagamento</strong><span class="proof-chip proof-chip-<?= h($payStatus) ?>"><?= h(paymentStatusLabel($payStatus)) ?></span></div>
                    <?php if (!$orderProofs): ?><p class="proof-empty">O cliente ainda não enviou o comprovativo. O pedido não poderá ir para entrega/concluído até o pagamento ser aprovado.</p><?php endif; ?>
                    <?php foreach ($orderProofs as $proof): ?><div class="proof-item"><div class="proof-file"><a href="../api/payment-proof.php?id=<?= (int)$proof['id'] ?>" target="_blank" rel="noopener"><?= $proof['mime'] === 'application/pdf' ? '📄' : '🖼️' ?> <?= h($proof['original_name']) ?></a><small><?= h(date('d/m/Y H:i', strtotime($proof['created_at']))) ?> · <?= h(number_format((int)$proof['size_bytes'] / 1024, 0, ',', '.')) ?> KB · <?= ['pending' => 'Por analisar', 'approved' => 'Aprovado', 'rejected' => 'Recusado'][$proof['status']] ?? '' ?><?= $proof['review_note'] ? ' · ' . h($proof['review_note']) : '' ?></small></div>
                        <?php if ($proof['status'] === 'pending'): ?><form method="post" class="proof-review"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="review_proof"><input type="hidden" name="proof_id" value="<?= (int)$proof['id'] ?>"><input name="review_note" maxlength="255" placeholder="Motivo (obrigatório se recusar)" aria-label="Observação sobre o comprovativo"><button type="submit" name="decision" value="approve" class="small-button proof-approve">Aprovar</button><button type="submit" name="decision" value="reject" class="small-button proof-reject">Recusar</button></form><?php endif; ?></div><?php endforeach; ?>
                </div><?php endif; ?>
                <form method="post" class="order-update-form"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="save_order"><input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>"><div class="order-update-field"><label for="status-<?= (int)$order['id'] ?>">Estado do pedido</label><select id="status-<?= (int)$order['id'] ?>" name="status"><?php foreach ($validStatuses as $status): ?><option value="<?= h($status) ?>" <?= $order['status'] === $status ? 'selected' : '' ?><?= $deliveryBlocked && in_array($status, ['delivering', 'completed'], true) && $order['status'] !== $status ? ' disabled' : '' ?>><?= h(adminStatusLabel($status)) ?><?= $deliveryBlocked && in_array($status, ['delivering', 'completed'], true) && $order['status'] !== $status ? ' (exige comprovativo aprovado)' : '' ?></option><?php endforeach; ?></select></div><div class="order-update-field"><label for="order-route-<?= (int)$order['id'] ?>">Rota da frota</label><select id="order-route-<?= (int)$order['id'] ?>" name="route_id"><option value="0">Sem rota atribuída</option><?php foreach ($routes as $route): if ($route['status'] !== 'completed' || $assignedRouteId === (int)$route['id']): ?><option value="<?= (int)$route['id'] ?>" <?= $assignedRouteId === (int)$route['id'] ? 'selected' : '' ?>><?= h($route['route_name'] . ' · ' . date('d/m', strtotime($route['route_date'])) . ' · ' . $route['plate']) ?></option><?php endif; endforeach; ?></select></div><button type="submit" class="small-button">Salvar alterações</button></form>
            </article><?php endforeach; ?>
        </div><?php endif; ?>
    </section>
</main>
</div>
</div>
<script src="../assets/js/admin-loading.js?v=<?= filemtime(__DIR__ . '/../assets/js/admin-loading.js') ?>" defer></script>
<script src="../assets/js/admin-organized.js?v=<?= filemtime(__DIR__ . '/../assets/js/admin-organized.js') ?>" defer></script>
<script src="../assets/js/admin-layout.js?v=<?= filemtime(__DIR__ . '/../assets/js/admin-layout.js') ?>" defer></script>
<script src="../assets/js/admin-dashboard.js?v=<?= filemtime(__DIR__ . '/../assets/js/admin-dashboard.js') ?>" defer></script>
<script src="../assets/js/admin-notifications.js?v=<?= filemtime(__DIR__ . '/../assets/js/admin-notifications.js') ?>" defer></script>
</body>
</html>
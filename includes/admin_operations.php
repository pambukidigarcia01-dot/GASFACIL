<?php
declare(strict_types=1);

require_once __DIR__ . '/order_tracking.php';
require_once __DIR__ . '/payment_proofs.php';
require_once __DIR__ . '/store_rules.php';

function changeOrderStatus(PDO $pdo, int $orderId, string $status, ?string $historyMessage = null): string
{
    ensurePaymentProofSchema($pdo);
    $validStatuses = ['new', 'confirmed', 'delivering', 'completed', 'cancelled'];
    if (!in_array($status, $validStatuses, true)) {
        throw new DomainException('Estado do pedido inválido.');
    }
    $pdo->beginTransaction();
    try {
        $orderQuery = $pdo->prepare('SELECT id, customer_name, phone, status, payment_status, payment_deadline, points_used FROM orders WHERE id = ? FOR UPDATE');
        $orderQuery->execute([$orderId]);
        $order = $orderQuery->fetch();
        if (!$order) {
            throw new DomainException('Pedido não encontrado.');
        }

        if (in_array($status, ['delivering', 'completed'], true) && !paymentAllowsDelivery((string)$order['payment_status'])) {
            throw new DomainException('Este pedido só pode ir para entrega/concluído depois de o comprovativo de pagamento ser enviado e aprovado.');
        }

        $saleQuery = $pdo->prepare('SELECT reversed_at FROM order_sales WHERE order_id = ? FOR UPDATE');
        $saleQuery->execute([$orderId]);
        $sale = $saleQuery->fetch();
        $saleActive = $sale && $sale['reversed_at'] === null;
        $paymentCleared = paymentAllowsDelivery((string)$order['payment_status']);
        $requiresSale = in_array($status, ['confirmed', 'delivering', 'completed'], true) && $paymentCleared;
        $awaitingPayment = $status === 'confirmed' && !$paymentCleared;

        if ($requiresSale && !$saleActive) {
            realizeOrderSale($pdo, $orderId);
            $saleActive = true;
        } elseif ($awaitingPayment) {
            // estoque só é reservado depois do pagamento aprovado: aqui só se verifica a disponibilidade
            assertOrderStockAvailable($pdo, $orderId);
        }
        if (!$requiresSale && $saleActive) {
            reverseOrderSale($pdo, $orderId);
            $saleActive = false;
        }

        $pdo->prepare('INSERT INTO customers (name, phone) VALUES (?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name)')->execute([$order['customer_name'], $order['phone']]);
        $purchaseQuery = $pdo->prepare("SELECT id FROM loyalty_transactions WHERE order_id = ? AND reason = 'purchase'");
        $purchaseQuery->execute([$orderId]);
        $hasPurchasePoints = (bool)$purchaseQuery->fetch();
        if ($status === 'completed') {
            $pdo->prepare("INSERT INTO loyalty_transactions (order_id, phone, points, reason) VALUES (?, ?, 20, 'purchase') ON DUPLICATE KEY UPDATE points = 20")->execute([$orderId, $order['phone']]);
            $pdo->prepare("INSERT INTO loyalty_transactions (order_id, phone, points, reason) VALUES (?, ?, 0, 'reversal') ON DUPLICATE KEY UPDATE points = 0")->execute([$orderId, $order['phone']]);
        } elseif ($hasPurchasePoints) {
            $pdo->prepare("INSERT INTO loyalty_transactions (order_id, phone, points, reason) VALUES (?, ?, -20, 'reversal') ON DUPLICATE KEY UPDATE points = -20")->execute([$orderId, $order['phone']]);
        }
        $pointsUsed = (int)$order['points_used'];
        if ($pointsUsed > 0) {
            if ($status === 'cancelled' && $order['status'] !== 'cancelled') {
                // pedido cancelado devolve os pontos usados
                $pdo->prepare("UPDATE loyalty_transactions SET points = 0 WHERE order_id = ? AND reason = 'redeem'")->execute([$orderId]);
            } elseif ($status !== 'cancelled' && $order['status'] === 'cancelled') {
                $bal = $pdo->prepare('SELECT COALESCE(SUM(points), 0) FROM loyalty_transactions WHERE phone = ?');
                $bal->execute([$order['phone']]);
                if ((int)$bal->fetchColumn() < $pointsUsed) {
                    throw new DomainException('O cliente já não tem pontos suficientes para reabrir este pedido (usou ' . $pointsUsed . ' pontos).');
                }
                $pdo->prepare("UPDATE loyalty_transactions SET points = ? WHERE order_id = ? AND reason = 'redeem'")->execute([-$pointsUsed, $orderId]);
            }
        }
        $pdo->prepare('UPDATE customers SET loyalty_points = (SELECT COALESCE(SUM(points), 0) FROM loyalty_transactions WHERE phone = ?) WHERE phone = ?')->execute([$order['phone'], $order['phone']]);
        if ($status === 'cancelled' && $order['status'] !== 'cancelled') {
            // pedido cancelado devolve a utilização do cupom
            $pdo->prepare('UPDATE coupons c JOIN order_adjustments a ON a.coupon_id = c.id SET c.used_count = GREATEST(c.used_count - 1, 0) WHERE a.order_id = ?')->execute([$orderId]);
        } elseif ($status !== 'cancelled' && $order['status'] === 'cancelled') {
            $pdo->prepare('UPDATE coupons c JOIN order_adjustments a ON a.coupon_id = c.id SET c.used_count = c.used_count + 1 WHERE a.order_id = ?')->execute([$orderId]);
        }
        $pdo->prepare('UPDATE orders SET status = ? WHERE id = ?')->execute([$status, $orderId]);
        if ($awaitingPayment) {
            if ($order['status'] !== 'confirmed' || $order['payment_deadline'] === null) {
                $pdo->prepare('UPDATE orders SET payment_deadline = DATE_ADD(NOW(), INTERVAL ' . PAYMENT_DEADLINE_HOURS . ' HOUR) WHERE id = ?')->execute([$orderId]);
            }
        } else {
            $pdo->prepare('UPDATE orders SET payment_deadline = NULL WHERE id = ?')->execute([$orderId]);
        }
        if ($order['status'] !== $status) {
            $pdo->prepare('INSERT INTO order_status_history (order_id, status, message) VALUES (?, ?, ?)')->execute([$orderId, $status, $historyMessage ?? trackingStatusMessage($status)]);
        }
        $pdo->commit();
        if ($awaitingPayment) {
            return 'Pedido confirmado. O estoque será reservado quando o pagamento for aprovado (prazo: ' . PAYMENT_DEADLINE_HOURS . ' horas).';
        }
        return $saleActive ? 'Venda confirmada e estoque atualizado.' : 'Estado do pedido atualizado.';
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function adjustProductStock(PDO $pdo, int $productId, int $change, string $note): void
{
    if ($productId < 1 || $change === 0 || abs($change) > 100000) {
        throw new DomainException('Informe uma quantidade de ajuste válida.');
    }
    $pdo->beginTransaction();
    try {
        $query = $pdo->prepare('SELECT quantity FROM product_inventory WHERE product_id = ? FOR UPDATE');
        $query->execute([$productId]);
        $stock = $query->fetch();
        if (!$stock) {
            throw new DomainException('Produto sem registro de estoque. Reimporte o esquema do banco.');
        }
        $newQuantity = (int)$stock['quantity'] + $change;
        if ($newQuantity < 0) {
            throw new DomainException('O ajuste deixaria o estoque negativo.');
        }
        $pdo->prepare('UPDATE product_inventory SET quantity = ? WHERE product_id = ?')->execute([$newQuantity, $productId]);
        $reason = $change > 0 ? 'restock' : 'adjustment';
        $pdo->prepare('INSERT INTO stock_movements (product_id, quantity_change, reason, note) VALUES (?, ?, ?, ?)')->execute([$productId, $change, $reason, $note ?: null]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function recordCreditPayment(PDO $pdo, int $orderId, float $amount, string $note): void
{
    if ($orderId < 1 || $amount <= 0 || $amount > 100000000 || mb_strlen($note) > 255) {
        throw new DomainException('Informe um valor de pagamento válido.');
    }
    $amount = round($amount, 2);
    $pdo->beginTransaction();
    try {
        $orderQuery = $pdo->prepare("SELECT o.total, o.payment_method, o.status, os.order_id AS sale_id, os.reversed_at FROM orders o LEFT JOIN order_sales os ON os.order_id = o.id WHERE o.id = ? FOR UPDATE");
        $orderQuery->execute([$orderId]);
        $order = $orderQuery->fetch();
        if (!$order || $order['payment_method'] !== 'credit' || $order['status'] === 'cancelled' || !$order['sale_id'] || $order['reversed_at'] !== null) {
            throw new DomainException('Este pedido não possui crédito ativo para pagamento.');
        }
        $paidQuery = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM credit_repayments WHERE order_id = ?');
        $paidQuery->execute([$orderId]);
        $outstanding = round((float)$order['total'] - (float)$paidQuery->fetchColumn(), 2);
        if ($amount > $outstanding) {
            throw new DomainException('O pagamento ultrapassa o saldo devedor de ' . money($outstanding) . '.');
        }
        $pdo->prepare('INSERT INTO credit_repayments (order_id, amount, note) VALUES (?, ?, ?)')->execute([$orderId, number_format($amount, 2, '.', ''), $note ?: null]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function routeIsAssignable(PDO $pdo, int $routeId): bool
{
    $query = $pdo->prepare("SELECT id FROM delivery_routes WHERE id = ? AND status <> 'completed'");
    $query->execute([$routeId]);
    return (bool)$query->fetch();
}

/** A rota só pode sair/concluir se todos os pedidos (não cancelados) tiverem pagamento aprovado ou dispensado. */
function assertRouteCanDepart(PDO $pdo, int $routeId): void
{
    $q = $pdo->prepare("SELECT o.id FROM delivery_route_orders ro JOIN orders o ON o.id = ro.order_id WHERE ro.route_id = ? AND o.status <> 'cancelled' AND o.payment_status NOT IN ('not_required', 'approved') ORDER BY o.id");
    $q->execute([$routeId]);
    $ids = $q->fetchAll(PDO::FETCH_COLUMN);
    if ($ids) {
        throw new DomainException('A rota não pode sair: os pedidos #' . implode(', #', $ids) . ' ainda não têm o pagamento aprovado. Retire-os da rota ou aguarde a aprovação.');
    }
}

function assignOrderToRoute(PDO $pdo, int $orderId, int $routeId): string
{
    if ($routeId === 0) {
        $pdo->prepare('DELETE FROM delivery_route_orders WHERE order_id = ?')->execute([$orderId]);
        return 'Pedido removido das rotas.';
    }
    $check = $pdo->prepare("SELECT id, payment_status FROM orders WHERE id = ? AND status <> 'cancelled'");
    $check->execute([$orderId]);
    $orderRow = $check->fetch();
    if (!$orderRow || !routeIsAssignable($pdo, $routeId)) {
        throw new DomainException('Pedido cancelado ou rota indisponível.');
    }
    $routeState = $pdo->prepare('SELECT status FROM delivery_routes WHERE id = ?');
    $routeState->execute([$routeId]);
    if ($routeState->fetchColumn() === 'in_progress' && !paymentAllowsDelivery((string)$orderRow['payment_status'])) {
        throw new DomainException('Esta rota já está em andamento e o pedido ainda não tem o pagamento aprovado.');
    }
    $pdo->prepare('INSERT INTO delivery_route_orders (route_id, order_id, stop_order) VALUES (?, ?, (SELECT COALESCE(MAX(stop_order), 0) + 1 FROM (SELECT stop_order FROM delivery_route_orders WHERE route_id = ?) AS route_stops)) ON DUPLICATE KEY UPDATE route_id = VALUES(route_id)')->execute([$routeId, $orderId, $routeId]);
    return 'Pedido atribuído à rota.';
}

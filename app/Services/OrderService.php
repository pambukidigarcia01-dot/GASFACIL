<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\OrderRepository;
use DomainException;
use PDO;

require_once __DIR__ . '/../../includes/store_rules.php';
require_once __DIR__ . '/../../includes/order_tracking.php';
require_once __DIR__ . '/../../includes/payment_methods.php';
require_once __DIR__ . '/../../includes/payment_proofs.php';
require_once __DIR__ . '/../../includes/angola_locations.php';

final class OrderService
{
    public function __construct(private readonly OrderRepository $repository) {}

    public function create(array $input): array
    {
        $this->validateRequiredFields($input);
        $customerName = trim((string)$input['customer_name']);
        $phone = preg_replace('/\D+/', '', (string)$input['phone']) ?: '';
        if (str_starts_with($phone, '244')) {
            $phone = substr($phone, 3);
        }
        $postalCode = trim((string)($input['postal_code'] ?? ''));
        $street = trim((string)($input['street'] ?? ''));
        $streetNumber = trim((string)($input['street_number'] ?? ''));
        $complement = trim((string)($input['complement'] ?? ''));
        $neighborhood = trim((string)$input['neighborhood']);
        $province = trim((string)($input['province'] ?? ''));
        $municipality = trim((string)($input['municipality'] ?? ''));
        $commune = trim((string)($input['commune'] ?? ''));
        $city = $municipality;
        $notes = trim((string)($input['notes'] ?? ''));
        $paymentMethod = (string)$input['payment_method'];

        if ($postalCode !== '' && (!preg_match('/^\+?\d+(-\d+)?$/', $postalCode) || preg_match_all('/\d/', $postalCode) > 5)) {
            throw new DomainException('O código postal aceita só números (até 5), um + no início ou um hífen.', 422);
        }
        if (mb_strlen($customerName) < 2 || mb_strlen($customerName) > 120 || !preg_match('/^9\d{8}$/', $phone) || mb_strlen($postalCode) > 30) {
            throw new DomainException('Confira seu nome, celular e código postal.', 422);
        }
        if (!isValidAngolaLocation($province, $municipality, $commune)) {
            throw new DomainException('Selecione a província, o município e a comuna da lista.', 422);
        }
        if (!in_array($paymentMethod, ['paypay', 'bank', 'express', 'cash', 'credit'], true)) {
            throw new DomainException('Selecione uma forma de pagamento válida.', 422);
        }
        foreach ([[$street, 180], [$streetNumber, 20], [$complement, 100], [$neighborhood, 100], [$city, 100], [$notes, 500]] as [$value, $maxLength]) {
            if (mb_strlen((string)$value) > $maxLength) {
                throw new DomainException('Um dos campos ultrapassou o limite permitido.', 422);
            }
        }

        $quantities = $this->resolveQuantities($input['items'] ?? null);
        $pdo = $this->repository->connection();
        $chosenMethod = getPaymentMethod($pdo, $paymentMethod);
        if ($chosenMethod === null || (int)$chosenMethod['enabled'] !== 1) {
            throw new DomainException('Esta forma de pagamento não está disponível no momento. Escolha outra.', 422);
        }
        $paymentEnumQuery = $pdo->prepare("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'orders' AND column_name = 'payment_method'");
        $paymentEnumQuery->execute();
        $paymentEnum = (string)$paymentEnumQuery->fetchColumn();
        if (!str_contains($paymentEnum, "'paypay'")) {
            $pdo->exec("ALTER TABLE orders MODIFY payment_method ENUM('pix', 'cash', 'card', 'credit', 'paypay', 'bank', 'express') NOT NULL");
            $paymentEnum = "enum('pix','cash','card','credit','paypay','bank','express')";
        }
        // formas antigas (pix/cartão): removidas do ENUM quando nenhum pedido antigo as usa
        if (str_contains($paymentEnum, "'pix'") || str_contains($paymentEnum, "'card'")) {
            $legacyUsed = (int)$pdo->query("SELECT COUNT(*) FROM orders WHERE payment_method IN ('pix', 'card')")->fetchColumn();
            if ($legacyUsed === 0) {
                $pdo->exec("ALTER TABLE orders MODIFY payment_method ENUM('cash', 'credit', 'paypay', 'bank', 'express') NOT NULL");
            }
        }
        ensureOrderTrackingSchema($pdo);
        $pdo->beginTransaction();

        try {
            $resolvedItems = [];
            $subtotal = 0.0;
            foreach ($quantities as $productId => $quantity) {
                $product = $this->repository->findActiveProduct($pdo, $productId);
                if (!$product) {
                    throw new DomainException('Um produto do pedido não está mais disponível. Atualize a página e tente novamente.', 422);
                }
                if ((int)$product['stock'] < $quantity) {
                    throw new DomainException('Estoque insuficiente para ' . $product['name'] . '. Disponíveis: ' . (int)$product['stock'] . '.', 422);
                }
                $price = (float)$product['price'];
                $lineTotal = round($price * $quantity, 2);
                $subtotal = round($subtotal + $lineTotal, 2);
                $resolvedItems[] = ['id' => (int)$product['id'], 'name' => $product['name'], 'price' => $price, 'quantity' => $quantity, 'total' => $lineTotal];
            }

            $coupon = null;
            $discount = 0.0;
            $couponCode = trim((string)($input['coupon_code'] ?? ''));
            if ($couponCode !== '') {
                $coupon = findUsableCoupon($pdo, $couponCode, $subtotal, true);
                $discount = (float)$coupon['discount_amount'];
            }

            $this->repository->upsertCustomer($pdo, $customerName, $phone);
            $balanceQuery = $pdo->prepare('SELECT loyalty_points FROM customers WHERE phone = ? FOR UPDATE');
            $balanceQuery->execute([$phone]);
            $balance = (int)$balanceQuery->fetchColumn();
            $pointsUsed = 0;
            $pointsDiscount = 0.0;
            if (!empty($input['use_points'])) {
                $pointsUsed = redeemablePoints($balance, round($subtotal - $discount, 2));
                if ($pointsUsed === 0) {
                    throw new DomainException('Para usar pontos é preciso ter pelo menos ' . POINTS_MIN_REDEEM . ' pontos (cada ' . POINTS_STEP . ' pontos valem ' . number_format(POINTS_STEP_VALUE, 0, ',', ' ') . ' Kz). Desmarque a opção ou continue sem pontos.', 422);
                }
                $pointsDiscount = pointsToMoney($pointsUsed);
            }
            $interestRate = 0.0;
            $interest = 0.0;
            if ($paymentMethod === 'credit') {
                $eligibility = customerCreditEligibility($pdo, $phone, true);
                if (!$eligibility['eligible']) {
                    throw new DomainException('Compra a crédito disponível após 10 compras concluídas e 200 pontos. Seu histórico: ' . $eligibility['completed_purchases'] . ' compras e ' . $eligibility['points'] . ' pontos.', 422);
                }
                $interestRate = 5.0;
                $interest = round(($subtotal - $discount - $pointsDiscount) * $interestRate / 100, 2);
            }

            $total = round($subtotal - $discount - $pointsDiscount + $interest, 2);
            $trackingCode = bin2hex(random_bytes(16));
            $orderId = $this->repository->insertOrder($pdo, [
                'tracking_code' => $trackingCode,
                'customer_name' => $customerName,
                'phone' => $phone,
                'postal_code' => $postalCode,
                'street' => $street,
                'street_number' => $streetNumber,
                'complement' => $complement ?: null,
                'neighborhood' => $neighborhood,
                'city' => $city,
                'province' => $province,
                'municipality' => $municipality,
                'commune' => $commune,
                'payment_method' => $paymentMethod,
                'notes' => $notes ?: null,
                'subtotal' => $subtotal,
                'total' => $total,
                'payment_status' => ($chosenMethod !== null && (int)$chosenMethod['requires_proof'] === 1) ? 'awaiting_proof' : 'not_required',
            ]);

            $this->repository->insertStatusHistory($pdo, $orderId, 'new', trackingStatusMessage('new'));
            foreach ($resolvedItems as $item) {
                $this->repository->insertItem($pdo, $orderId, $item);
            }
            if ($pointsUsed > 0) {
                $pdo->prepare('UPDATE orders SET points_used = ? WHERE id = ?')->execute([$pointsUsed, $orderId]);
                $pdo->prepare("INSERT INTO loyalty_transactions (order_id, phone, points, reason) VALUES (?, ?, ?, 'redeem')")->execute([$orderId, $phone, -$pointsUsed]);
                $pdo->prepare('UPDATE customers SET loyalty_points = (SELECT COALESCE(SUM(points), 0) FROM loyalty_transactions WHERE phone = ?) WHERE phone = ?')->execute([$phone, $phone]);
            }
            $this->repository->insertAdjustment($pdo, $orderId, $coupon, $discount, $interestRate, $interest);

            if ($coupon) {
                $useCoupon = $pdo->prepare('UPDATE coupons SET used_count = used_count + 1 WHERE id = ? AND active = 1 AND (max_uses IS NULL OR used_count < max_uses)');
                $useCoupon->execute([(int)$coupon['id']]);
                if ($useCoupon->rowCount() !== 1) {
                    throw new DomainException('O cupom acabou de atingir o limite. Tente outro cupom.', 422);
                }
            }

            $pdo->commit();
            return ['order_id' => $orderId, 'payment_status' => ($chosenMethod !== null && (int)$chosenMethod['requires_proof'] === 1) ? 'awaiting_proof' : 'not_required', 'tracking_code' => $trackingCode, 'subtotal' => $subtotal, 'discount' => $discount, 'points_used' => $pointsUsed, 'points_discount' => $pointsDiscount, 'interest' => $interest, 'total' => $total];
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function validateRequiredFields(array $input): void
    {
        foreach (['customer_name', 'phone', 'neighborhood', 'province', 'municipality', 'commune', 'payment_method'] as $field) {
            if (!isset($input[$field]) || !is_string($input[$field]) || trim($input[$field]) === '') {
                throw new DomainException('Preencha todos os campos obrigatórios.', 422);
            }
        }
    }

    private function resolveQuantities(mixed $items): array
    {
        if (!is_array($items) || count($items) < 1 || count($items) > 20) {
            throw new DomainException('Adicione pelo menos um produto ao pedido.', 422);
        }
        $quantities = [];
        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['id'], $item['quantity']) || !is_numeric($item['id']) || !is_numeric($item['quantity'])) {
                throw new DomainException('Os produtos do pedido são inválidos.', 422);
            }
            $id = filter_var($item['id'], FILTER_VALIDATE_INT);
            $quantity = filter_var($item['quantity'], FILTER_VALIDATE_INT);
            if (!$id || !$quantity || $id < 1 || $quantity < 1 || $quantity > 20) {
                throw new DomainException('Confira a quantidade dos produtos.', 422);
            }
            $quantities[$id] = ($quantities[$id] ?? 0) + $quantity;
            if ($quantities[$id] > 20) {
                throw new DomainException('O limite é de 20 unidades por produto.', 422);
            }
        }
        return $quantities;
    }
}

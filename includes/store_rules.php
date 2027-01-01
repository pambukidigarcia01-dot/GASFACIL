<?php
declare(strict_types=1);

function normalizedCouponCode(string $code): string
{
    return strtoupper(trim($code));
}

function couponDiscount(array $coupon, float $subtotal): float
{
    if ($subtotal < (float)$coupon['min_subtotal']) {
        throw new DomainException('O valor mínimo para usar este cupom é ' . money((float)$coupon['min_subtotal']) . '.');
    }
    $discount = $coupon['discount_type'] === 'percent'
        ? $subtotal * (float)$coupon['discount_value'] / 100
        : (float)$coupon['discount_value'];
    return round(min($subtotal, $discount), 2);
}

function findUsableCoupon(PDO $pdo, string $code, float $subtotal, bool $lock = false): array
{
    $sql = 'SELECT * FROM coupons WHERE code = ? AND active = 1';
    if ($lock) {
        $sql .= ' FOR UPDATE';
    }
    $query = $pdo->prepare($sql);
    $query->execute([normalizedCouponCode($code)]);
    $coupon = $query->fetch();
    if (!$coupon) {
        throw new DomainException('Cupom não encontrado ou inativo.');
    }
    $now = new DateTimeImmutable();
    if (($coupon['valid_from'] && $now < new DateTimeImmutable($coupon['valid_from'])) || ($coupon['valid_until'] && $now > new DateTimeImmutable($coupon['valid_until']))) {
        throw new DomainException('Este cupom ainda não é válido ou já expirou.');
    }
    if ($coupon['max_uses'] !== null && (int)$coupon['used_count'] >= (int)$coupon['max_uses']) {
        throw new DomainException('Este cupom atingiu o limite de utilizações.');
    }
    $coupon['discount_amount'] = couponDiscount($coupon, $subtotal);
    return $coupon;
}

function customerCreditEligibility(PDO $pdo, string $phone, bool $lock = false): array
{
    $suffix = $lock ? ' FOR UPDATE' : '';
    $customerQuery = $pdo->prepare('SELECT loyalty_points FROM customers WHERE phone = ?' . $suffix);
    $customerQuery->execute([$phone]);
    $customer = $customerQuery->fetch();
    $purchaseQuery = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE phone = ? AND status = 'completed'");
    $purchaseQuery->execute([$phone]);
    $completedPurchases = (int)$purchaseQuery->fetchColumn();
    $points = (int)($customer['loyalty_points'] ?? 0);
    return [
        'eligible' => $completedPurchases >= 10 && $points >= 200,
        'completed_purchases' => $completedPurchases,
        'points' => $points,
    ];
}

const POINTS_MIN_REDEEM = 200;
const POINTS_STEP = 10;
const POINTS_STEP_VALUE = 100.0; // cada 10 pontos valem 100 Kz

function pointsToMoney(int $points): float
{
    return round(intdiv($points, POINTS_STEP) * POINTS_STEP_VALUE, 2);
}

/** Pontos que podem ser usados: saldo >= mínimo, múltiplos de 10, sem ultrapassar o valor a pagar. */
function redeemablePoints(int $balance, float $payable): int
{
    if ($balance < POINTS_MIN_REDEEM || $payable <= 0) {
        return 0;
    }
    $bySteps = intdiv($balance, POINTS_STEP);
    $byAmount = (int)floor($payable / POINTS_STEP_VALUE);
    return min($bySteps, $byAmount) * POINTS_STEP;
}

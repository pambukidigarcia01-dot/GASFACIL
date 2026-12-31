<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use PDO;

final class OrderRepository
{
    public function connection(): PDO
    {
        return Database::connection();
    }

    public function findActiveProduct(PDO $pdo, int $productId): ?array
    {
        $query = $pdo->prepare('SELECT p.id, p.name, p.price, COALESCE(i.quantity, 0) AS stock FROM products p LEFT JOIN product_inventory i ON i.product_id = p.id WHERE p.id = ? AND p.active = 1');
        $query->execute([$productId]);
        $product = $query->fetch();
        return $product ?: null;
    }

    public function insertOrder(PDO $pdo, array $order): int
    {
        $statement = $pdo->prepare('INSERT INTO orders (tracking_code, customer_name, phone, postal_code, street, street_number, complement, neighborhood, city, province, municipality, commune, payment_method, notes, subtotal, total, status, payment_status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $statement->execute([
            $order['tracking_code'], $order['customer_name'], $order['phone'], $order['postal_code'],
            $order['street'], $order['street_number'], $order['complement'], $order['neighborhood'],
            $order['city'], $order['province'], $order['municipality'], $order['commune'], $order['payment_method'], $order['notes'], $order['subtotal'],
            $order['total'], 'new', $order['payment_status'] ?? 'not_required',
        ]);
        return (int)$pdo->lastInsertId();
    }

    public function insertItem(PDO $pdo, int $orderId, array $item): void
    {
        $statement = $pdo->prepare('INSERT INTO order_items (order_id, product_id, product_name, unit_price, quantity, line_total) VALUES (?, ?, ?, ?, ?, ?)');
        $statement->execute([$orderId, $item['id'], $item['name'], $item['price'], $item['quantity'], $item['total']]);
    }

    public function insertAdjustment(PDO $pdo, int $orderId, ?array $coupon, float $discount, float $interestRate, float $interest): void
    {
        $statement = $pdo->prepare('INSERT INTO order_adjustments (order_id, coupon_id, coupon_code, discount_amount, interest_rate, interest_amount) VALUES (?, ?, ?, ?, ?, ?)');
        $statement->execute([$orderId, $coupon ? (int)$coupon['id'] : null, $coupon ? $coupon['code'] : null, $discount, $interestRate, $interest]);
    }

    public function upsertCustomer(PDO $pdo, string $name, string $phone): void
    {
        $statement = $pdo->prepare('INSERT INTO customers (name, phone) VALUES (?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name)');
        $statement->execute([$name, $phone]);
    }

    public function insertStatusHistory(PDO $pdo, int $orderId, string $status, string $message): void
    {
        $statement = $pdo->prepare('INSERT INTO order_status_history (order_id, status, message) VALUES (?, ?, ?)');
        $statement->execute([$orderId, $status, $message]);
    }
}

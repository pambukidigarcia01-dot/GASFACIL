SET NAMES utf8mb4;
CREATE DATABASE IF NOT EXISTS chama_gas CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE chama_gas;

CREATE TABLE IF NOT EXISTS products (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(120) NOT NULL,
    description VARCHAR(255) NOT NULL,
    weight VARCHAR(30) NOT NULL,
    price DECIMAL(10, 2) NOT NULL,
    badge VARCHAR(60) NOT NULL DEFAULT 'Qualidade garantida',
    color_hex CHAR(7) NULL,
    icon VARCHAR(20) NOT NULL DEFAULT '🔥',
    active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    CONSTRAINT chk_products_price CHECK (price >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tracking_code CHAR(32) NULL,
    customer_name VARCHAR(120) NOT NULL,
    phone VARCHAR(20) NOT NULL,
    postal_code VARCHAR(30) NOT NULL DEFAULT '',
    street VARCHAR(180) NOT NULL,
    street_number VARCHAR(20) NOT NULL,
    complement VARCHAR(100) NULL,
    neighborhood VARCHAR(100) NOT NULL,
    city VARCHAR(100) NOT NULL,
    province VARCHAR(100) NULL,
    municipality VARCHAR(100) NULL,
    commune VARCHAR(100) NULL,
    payment_method ENUM('cash', 'credit', 'paypay', 'bank', 'express') NOT NULL,
    notes VARCHAR(500) NULL,
    subtotal DECIMAL(10, 2) NOT NULL,
    total DECIMAL(10, 2) NOT NULL,
    status ENUM('new', 'confirmed', 'delivering', 'completed', 'cancelled') NOT NULL DEFAULT 'new',
    payment_status ENUM('not_required', 'awaiting_proof', 'under_review', 'approved', 'rejected') NOT NULL DEFAULT 'not_required',
    payment_deadline DATETIME NULL,
    points_used INT UNSIGNED NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_orders_tracking_code (tracking_code),
    INDEX idx_orders_status_created (status, created_at),
    CONSTRAINT chk_orders_amounts CHECK (subtotal >= 0 AND total >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE orders MODIFY phone VARCHAR(20) NOT NULL, MODIFY postal_code VARCHAR(30) NOT NULL DEFAULT '';
ALTER TABLE orders MODIFY payment_method ENUM('cash', 'credit', 'paypay', 'bank', 'express') NOT NULL;
SET @add_order_tracking_code = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'orders' AND column_name = 'tracking_code') = 0, 'ALTER TABLE orders ADD COLUMN tracking_code CHAR(32) NULL AFTER id', 'SELECT 1');
PREPARE add_order_tracking_code_stmt FROM @add_order_tracking_code;
EXECUTE add_order_tracking_code_stmt;
DEALLOCATE PREPARE add_order_tracking_code_stmt;
SET @add_order_tracking_index = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'orders' AND index_name = 'uq_orders_tracking_code') = 0, 'ALTER TABLE orders ADD UNIQUE KEY uq_orders_tracking_code (tracking_code)', 'SELECT 1');
PREPARE add_order_tracking_index_stmt FROM @add_order_tracking_index;
EXECUTE add_order_tracking_index_stmt;
DEALLOCATE PREPARE add_order_tracking_index_stmt;
UPDATE orders SET tracking_code = LOWER(REPLACE(UUID(), '-', '')) WHERE tracking_code IS NULL OR tracking_code = '';
SET @drop_order_amount_check = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = 'orders' AND constraint_name = 'chk_orders_amounts') > 0, 'ALTER TABLE orders DROP CONSTRAINT chk_orders_amounts', 'SELECT 1');
PREPARE drop_order_amount_check_stmt FROM @drop_order_amount_check;
EXECUTE drop_order_amount_check_stmt;
DEALLOCATE PREPARE drop_order_amount_check_stmt;
ALTER TABLE orders ADD CONSTRAINT chk_orders_amounts CHECK (subtotal >= 0 AND total >= 0);

CREATE TABLE IF NOT EXISTS order_status_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    status ENUM('new', 'confirmed', 'delivering', 'completed', 'cancelled') NOT NULL,
    message VARCHAR(255) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_order_status_history (order_id, created_at),
    CONSTRAINT fk_order_status_history_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO order_status_history (order_id, status, message, created_at)
SELECT o.id, o.status, 'Estado atual do pedido registado.', o.updated_at FROM orders o
WHERE NOT EXISTS (SELECT 1 FROM order_status_history h WHERE h.order_id = o.id);

CREATE TABLE IF NOT EXISTS order_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NULL,
    product_name VARCHAR(120) NOT NULL,
    unit_price DECIMAL(10, 2) NOT NULL,
    quantity SMALLINT UNSIGNED NOT NULL,
    line_total DECIMAL(10, 2) NOT NULL,
    PRIMARY KEY (id),
    INDEX idx_order_items_product (product_id),
    CONSTRAINT fk_order_items_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_order_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL,
    CONSTRAINT chk_order_items_quantity CHECK (quantity > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(120) NOT NULL,
    phone VARCHAR(20) NOT NULL,
    loyalty_points INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_customers_phone (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS loyalty_transactions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    phone VARCHAR(20) NOT NULL,
    points INT NOT NULL,
    reason ENUM('purchase', 'reversal', 'redeem') NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_loyalty_order_reason (order_id, reason),
    INDEX idx_loyalty_phone (phone),
    CONSTRAINT fk_loyalty_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO customers (name, phone, loyalty_points)
SELECT MAX(customer_name), phone, SUM(CASE WHEN status = 'completed' THEN 20 ELSE 0 END)
FROM orders GROUP BY phone
ON DUPLICATE KEY UPDATE name = VALUES(name);

INSERT IGNORE INTO loyalty_transactions (order_id, phone, points, reason)
SELECT id, phone, 20, 'purchase' FROM orders WHERE status = 'completed';
UPDATE loyalty_transactions points_entry JOIN orders o ON o.id = points_entry.order_id
SET points_entry.points = 20 WHERE points_entry.reason = 'purchase' AND o.status = 'completed';
INSERT INTO loyalty_transactions (order_id, phone, points, reason)
SELECT points_entry.order_id, points_entry.phone, -20, 'reversal'
FROM loyalty_transactions points_entry JOIN orders o ON o.id = points_entry.order_id
WHERE points_entry.reason = 'purchase' AND o.status <> 'completed'
ON DUPLICATE KEY UPDATE points = -20;
UPDATE loyalty_transactions reversal_entry JOIN orders o ON o.id = reversal_entry.order_id
SET reversal_entry.points = 0 WHERE reversal_entry.reason = 'reversal' AND o.status = 'completed';
UPDATE customers c SET c.loyalty_points = (SELECT COALESCE(SUM(points), 0) FROM loyalty_transactions WHERE phone = c.phone);

CREATE TABLE IF NOT EXISTS coupons (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(40) NOT NULL,
    discount_type ENUM('percent', 'fixed') NOT NULL,
    discount_value DECIMAL(10, 2) NOT NULL,
    min_subtotal DECIMAL(10, 2) NOT NULL DEFAULT 0,
    max_uses INT UNSIGNED NULL,
    used_count INT UNSIGNED NOT NULL DEFAULT 0,
    valid_from DATETIME NULL,
    valid_until DATETIME NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_coupons_code (code),
    CONSTRAINT chk_coupon_value CHECK (discount_value > 0),
    CONSTRAINT chk_coupon_minimum CHECK (min_subtotal >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_adjustments (
    order_id BIGINT UNSIGNED NOT NULL,
    coupon_id BIGINT UNSIGNED NULL,
    coupon_code VARCHAR(40) NULL,
    discount_amount DECIMAL(10, 2) NOT NULL DEFAULT 0,
    interest_rate DECIMAL(5, 2) NOT NULL DEFAULT 0,
    interest_amount DECIMAL(10, 2) NOT NULL DEFAULT 0,
    PRIMARY KEY (order_id),
    CONSTRAINT fk_adjustment_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_adjustment_coupon FOREIGN KEY (coupon_id) REFERENCES coupons(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS credit_repayments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(10, 2) NOT NULL,
    note VARCHAR(255) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_credit_repayments_order (order_id, created_at),
    CONSTRAINT fk_credit_repayment_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT chk_credit_repayment_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS product_inventory (
    product_id BIGINT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL DEFAULT 0,
    reorder_level INT UNSIGNED NOT NULL DEFAULT 5,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (product_id),
    CONSTRAINT fk_inventory_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @add_inventory_reorder_level = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'product_inventory' AND column_name = 'reorder_level') = 0, 'ALTER TABLE product_inventory ADD COLUMN reorder_level INT UNSIGNED NOT NULL DEFAULT 5 AFTER quantity', 'SELECT 1');
PREPARE add_inventory_reorder_level_stmt FROM @add_inventory_reorder_level;
EXECUTE add_inventory_reorder_level_stmt;
DEALLOCATE PREPARE add_inventory_reorder_level_stmt;

CREATE TABLE IF NOT EXISTS stock_movements (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id BIGINT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NULL,
    quantity_change INT NOT NULL,
    reason ENUM('restock', 'adjustment', 'sale', 'sale_reversal') NOT NULL,
    note VARCHAR(255) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_stock_movement_product (product_id, created_at),
    INDEX idx_stock_movement_order (order_id),
    CONSTRAINT fk_stock_movement_product FOREIGN KEY (product_id) REFERENCES products(id),
    CONSTRAINT fk_stock_movement_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_sales (
    order_id BIGINT UNSIGNED NOT NULL,
    realized_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reversed_at TIMESTAMP NULL,
    PRIMARY KEY (order_id),
    CONSTRAINT fk_sale_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_vehicles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    plate VARCHAR(20) NOT NULL,
    model VARCHAR(100) NOT NULL,
    driver_name VARCHAR(120) NOT NULL,
    driver_phone VARCHAR(20) NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_plate (plate)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS delivery_routes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    route_name VARCHAR(120) NOT NULL,
    route_date DATE NOT NULL,
    status ENUM('scheduled', 'in_progress', 'completed') NOT NULL DEFAULT 'scheduled',
    notes VARCHAR(255) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_routes_date_status (route_date, status),
    CONSTRAINT fk_route_vehicle FOREIGN KEY (vehicle_id) REFERENCES fleet_vehicles(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS delivery_route_orders (
    route_id BIGINT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    stop_order SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (route_id, order_id),
    UNIQUE KEY uq_delivery_order (order_id),
    CONSTRAINT fk_route_order_route FOREIGN KEY (route_id) REFERENCES delivery_routes(id) ON DELETE CASCADE,
    CONSTRAINT fk_route_order_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

UPDATE products SET active = 0 WHERE name IN ('Botijão P13', 'Botijão P20', 'Botijão P45');

INSERT INTO products (name, description, weight, price, badge, sort_order)
SELECT 'Botijão Azul', 'Botijão de gás azul para sua casa.', '13 kg', 3000.00, 'Azul', 1
WHERE NOT EXISTS (SELECT 1 FROM products WHERE name = 'Botijão Azul');

INSERT INTO products (name, description, weight, price, badge, sort_order)
SELECT 'Botijão Amarelo', 'Botijão de gás amarelo para sua casa.', '13 kg', 2500.00, 'Amarelo', 2
WHERE NOT EXISTS (SELECT 1 FROM products WHERE name = 'Botijão Amarelo');

INSERT INTO products (name, description, weight, price, badge, sort_order)
SELECT 'Botijão Laranja', 'Botijão de gás laranja para sua casa.', '13 kg', 2000.00, 'Laranja', 3
WHERE NOT EXISTS (SELECT 1 FROM products WHERE name = 'Botijão Laranja');

INSERT INTO products (name, description, weight, price, badge, sort_order)
SELECT 'Botijão Verde', 'Botijão de gás verde para sua casa.', '13 kg', 2000.00, 'Verde', 4
WHERE NOT EXISTS (SELECT 1 FROM products WHERE name = 'Botijão Verde');

INSERT INTO products (name, description, weight, price, badge, sort_order)
SELECT 'Botijão Cinzento', 'Botijão de gás cinzento para sua casa.', '13 kg', 3500.00, 'Cinzento', 5
WHERE NOT EXISTS (SELECT 1 FROM products WHERE name = 'Botijão Cinzento');

INSERT IGNORE INTO product_inventory (product_id, quantity, reorder_level)
SELECT id, 0, 5 FROM products;

CREATE TABLE IF NOT EXISTS payment_methods (
    code VARCHAR(20) NOT NULL PRIMARY KEY,
    label VARCHAR(60) NOT NULL,
    description VARCHAR(160) NOT NULL DEFAULT '',
    details TEXT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    requires_proof TINYINT(1) NOT NULL DEFAULT 0,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO payment_methods (code, label, description, enabled, requires_proof, sort_order) VALUES
('paypay', 'PayPay', 'Pagamento via PayPay', 1, 1, 1),
('bank', 'Via banco', 'Transferência bancária', 1, 1, 2),
('express', 'Express', 'Pagamento Express', 1, 1, 3),
('cash', 'Em mão', 'Pagamento na entrega', 1, 0, 4),
('credit', 'Crédito de cliente', 'Disponível após 10 compras e 200 pontos · juros de 5%', 1, 0, 5);

CREATE TABLE IF NOT EXISTS payment_proofs (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

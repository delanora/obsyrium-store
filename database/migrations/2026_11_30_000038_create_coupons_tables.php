<?php

declare(strict_types=1);

/*
 * Cupons de desconto.
 *
 * O cupom guarda a regra inteira (tipo, valor, mínimo, janela, limite de usos e
 * primeira compra) e o pedido guarda uma cópia do código e do desconto: assim o
 * histórico continua legível mesmo se o cupom for apagado depois.
 *
 * `coupon_redemptions` é a fonte do limite de usos e da regra de um cupom por
 * pedido — a chave única em `order_id` impede o mesmo pedido contar duas vezes,
 * e a contagem por cliente fecha a porta de usar o mesmo cupom em vários
 * pedidos quando a regra é de primeira compra.
 */

return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS coupons (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            code VARCHAR(40) NOT NULL,
            kind ENUM('percent', 'fixed') NOT NULL,
            value INT UNSIGNED NOT NULL,
            min_subtotal_cents INT UNSIGNED NOT NULL DEFAULT 0,
            max_uses INT UNSIGNED NULL,
            first_order_only TINYINT(1) NOT NULL DEFAULT 0,
            starts_at DATETIME NULL,
            ends_at DATETIME NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY coupons_code_unique (code),
            KEY coupons_active (is_active)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS coupon_redemptions (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            coupon_id INT UNSIGNED NOT NULL,
            order_id INT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY coupon_redemptions_order_unique (order_id),
            KEY coupon_redemptions_coupon (coupon_id),
            KEY coupon_redemptions_user (user_id),
            CONSTRAINT coupon_redemptions_coupon_fk FOREIGN KEY (coupon_id) REFERENCES coupons (id) ON DELETE CASCADE,
            CONSTRAINT coupon_redemptions_order_fk FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE,
            CONSTRAINT coupon_redemptions_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'coupon_id'")->fetch()) {
        $pdo->exec('ALTER TABLE orders ADD COLUMN coupon_id INT UNSIGNED NULL AFTER shipping_cents');
    }

    if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'coupon_code'")->fetch()) {
        $pdo->exec('ALTER TABLE orders ADD COLUMN coupon_code VARCHAR(40) NULL AFTER coupon_id');
    }

    if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'discount_cents'")->fetch()) {
        $pdo->exec('ALTER TABLE orders ADD COLUMN discount_cents INT UNSIGNED NOT NULL DEFAULT 0 AFTER coupon_code');
    }

    $temFk = $pdo->query(
        "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders'
            AND CONSTRAINT_NAME = 'orders_coupon_fk'"
    )->fetch();

    if (!$temFk) {
        $pdo->exec(
            'ALTER TABLE orders ADD CONSTRAINT orders_coupon_fk
                FOREIGN KEY (coupon_id) REFERENCES coupons (id) ON DELETE SET NULL'
        );
    }
};

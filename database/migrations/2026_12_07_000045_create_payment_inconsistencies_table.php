<?php

declare(strict_types=1);

/*
 * Divergências financeiras para conciliação futura.
 *
 * Pagamento externo sem cobrança local, valor diferente do contratado,
 * cobrança duplicada e aprovação depois de cancelamento/expiração entram aqui
 * — sem apagar o registro externo e sem confirmar o pedido automaticamente.
 * A chave única evita que o mesmo evento repetido abra duas ocorrências.
 */

return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE payment_inconsistencies (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            provider VARCHAR(30) NOT NULL,
            kind VARCHAR(40) NOT NULL,
            order_id INT UNSIGNED NULL,
            payment_id INT UNSIGNED NULL,
            external_id VARCHAR(120) NULL,
            amount_cents INT UNSIGNED NULL,
            currency CHAR(3) NULL,
            details JSON NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'aberta',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            resolved_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY payment_inconsistencies_dedup_unique (provider, kind, external_id),
            KEY payment_inconsistencies_status_index (status, created_at),
            KEY payment_inconsistencies_order_index (order_id),
            CONSTRAINT payment_inconsistencies_order_foreign FOREIGN KEY (order_id)
                REFERENCES orders (id) ON UPDATE CASCADE ON DELETE RESTRICT,
            CONSTRAINT payment_inconsistencies_payment_foreign FOREIGN KEY (payment_id)
                REFERENCES payments (id) ON UPDATE CASCADE ON DELETE RESTRICT,
            CONSTRAINT payment_inconsistencies_status_check
                CHECK (status IN ('aberta', 'resolvida'))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};

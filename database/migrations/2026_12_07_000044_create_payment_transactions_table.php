<?php

declare(strict_types=1);

/*
 * Histórico financeiro: só acréscimo, sem `updated_at`.
 *
 * Cada criação, transição, tentativa e reembolso vira uma linha com o estado
 * anterior e o novo, valor, moeda, origem e identificador externo quando
 * houver. É a trilha que permite reconstruir o que aconteceu mesmo que a
 * linha principal mude de estado. Nenhuma linha é apagada em cascata.
 */

return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE payment_transactions (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            payment_id INT UNSIGNED NOT NULL,
            attempt_id INT UNSIGNED NULL,
            refund_id INT UNSIGNED NULL,
            type VARCHAR(40) NOT NULL,
            from_status VARCHAR(20) NULL,
            to_status VARCHAR(20) NULL,
            amount_cents INT UNSIGNED NOT NULL DEFAULT 0,
            currency CHAR(3) NOT NULL DEFAULT 'BRL',
            origin VARCHAR(20) NOT NULL,
            external_id VARCHAR(120) NULL,
            actor VARCHAR(80) NULL,
            note VARCHAR(255) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY payment_transactions_payment_index (payment_id, created_at),
            KEY payment_transactions_type_index (type),
            KEY payment_transactions_external_index (external_id),
            CONSTRAINT payment_transactions_payment_foreign FOREIGN KEY (payment_id)
                REFERENCES payments (id) ON UPDATE CASCADE ON DELETE RESTRICT,
            CONSTRAINT payment_transactions_attempt_foreign FOREIGN KEY (attempt_id)
                REFERENCES payment_attempts (id) ON UPDATE CASCADE ON DELETE RESTRICT,
            CONSTRAINT payment_transactions_refund_foreign FOREIGN KEY (refund_id)
                REFERENCES payment_refunds (id) ON UPDATE CASCADE ON DELETE RESTRICT,
            CONSTRAINT payment_transactions_origin_check
                CHECK (origin IN ('gateway', 'loja', 'sistema', 'cliente'))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};

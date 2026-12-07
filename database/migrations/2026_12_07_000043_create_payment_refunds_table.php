<?php

declare(strict_types=1);

/*
 * Reembolsos totais e parciais de uma cobrança aprovada.
 *
 * O limite (soma dos reembolsos não cancelados nunca acima do valor aprovado)
 * é conferido no serviço, com a cobrança travada. A chave de idempotência e o
 * identificador externo impedem que a repetição de um pedido de estorno crie
 * dois reembolsos.
 */

return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE payment_refunds (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            payment_id INT UNSIGNED NOT NULL,
            provider VARCHAR(30) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pendente',
            amount_cents INT UNSIGNED NOT NULL,
            currency CHAR(3) NOT NULL DEFAULT 'BRL',
            reason VARCHAR(200) NOT NULL,
            idempotency_key VARCHAR(120) NOT NULL,
            external_id VARCHAR(120) NULL,
            requested_by VARCHAR(20) NOT NULL DEFAULT 'loja',
            actor VARCHAR(80) NULL,
            confirmed_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY payment_refunds_idempotency_unique (idempotency_key),
            UNIQUE KEY payment_refunds_provider_unique (provider, external_id),
            KEY payment_refunds_payment_index (payment_id, status),
            CONSTRAINT payment_refunds_payment_foreign FOREIGN KEY (payment_id)
                REFERENCES payments (id) ON UPDATE CASCADE ON DELETE RESTRICT,
            CONSTRAINT payment_refunds_status_check
                CHECK (status IN ('pendente', 'processando', 'confirmado', 'recusado', 'cancelado')),
            CONSTRAINT payment_refunds_amount_check CHECK (amount_cents > 0)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};

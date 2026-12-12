<?php

declare(strict_types=1);

/*
 * Cada tentativa de cobrança de uma cobrança.
 *
 * A chave de idempotência é única: repetir a mesma chamada devolve a tentativa
 * existente em vez de criar outra. O identificador do provedor também é único
 * por provedor, para que o mesmo evento externo não vire duas tentativas.
 * `result` guarda só o resultado sanitizado — nunca PAN, CVV, token de cartão
 * ou credencial.
 */

return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE payment_attempts (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            payment_id INT UNSIGNED NOT NULL,
            provider VARCHAR(30) NOT NULL,
            method VARCHAR(30) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pendente',
            amount_cents INT UNSIGNED NOT NULL,
            installments TINYINT UNSIGNED NOT NULL DEFAULT 1,
            idempotency_key VARCHAR(120) NOT NULL,
            provider_attempt_id VARCHAR(120) NULL,
            result JSON NULL,
            error_code VARCHAR(60) NULL,
            error_message VARCHAR(255) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY payment_attempts_idempotency_unique (idempotency_key),
            UNIQUE KEY payment_attempts_provider_unique (provider, provider_attempt_id),
            KEY payment_attempts_payment_index (payment_id, created_at),
            CONSTRAINT payment_attempts_payment_foreign FOREIGN KEY (payment_id)
                REFERENCES payments (id) ON UPDATE CASCADE ON DELETE RESTRICT,
            CONSTRAINT payment_attempts_status_check
                CHECK (status IN ('pendente', 'processando', 'aprovada', 'recusada', 'incerta', 'cancelada', 'expirada')),
            CONSTRAINT payment_attempts_amount_check CHECK (amount_cents > 0)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};

<?php

declare(strict_types=1);

/*
 * Tentativas de cupom no checkout.
 *
 * Sem limite, o formulário de cupom vira um oráculo: quem manda código aleatório
 * descobre pelos erros quais existem, se estão ativos, o mínimo de compra e se
 * são de primeira compra. Oito erros por conta + IP em quinze minutos travam o
 * formulário; acertar limpa o contador.
 */

return static function (PDO $pdo): void {
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS coupon_attempts (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NULL,
            ip VARCHAR(45) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY coupon_attempts_pair (user_id, ip, created_at),
            KEY coupon_attempts_created (created_at),
            CONSTRAINT coupon_attempts_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
};

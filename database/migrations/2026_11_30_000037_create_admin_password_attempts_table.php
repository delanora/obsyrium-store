<?php

declare(strict_types=1);

/*
 * Tentativas de senha atual na tela Minha conta.
 *
 * Fica em tabela própria em vez de reaproveitar `login_attempts`: o contador de
 * login já mistura conta e IP de todas as contas, e uma sessão sequestrada não
 * pode transformar as próprias tentativas erradas em bloqueio de login de outra
 * pessoa. Aqui o par é conta + IP, e só a senha atual conta.
 */

return static function (PDO $pdo): void {
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS admin_password_attempts (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            admin_id INT UNSIGNED NOT NULL,
            ip VARCHAR(45) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY admin_password_attempts_pair (admin_id, ip, created_at),
            KEY admin_password_attempts_created (created_at),
            CONSTRAINT admin_password_attempts_admin_fk FOREIGN KEY (admin_id) REFERENCES admins (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
};

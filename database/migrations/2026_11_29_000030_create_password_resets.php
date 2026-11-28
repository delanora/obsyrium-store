<?php

declare(strict_types=1);

/*
 * Links de redefinição de senha.
 *
 * O token que viaja no e-mail nunca é guardado como veio: a coluna guarda o
 * SHA-256 dele, então um vazamento da tabela não permite redefinir senha
 * nenhuma. Cada linha vale uma vez (`used_at`) e por tempo limitado
 * (`expires_at`); pedir um link novo apaga os anteriores do mesmo cliente.
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS password_resets (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY password_resets_token_unique (token_hash),
            KEY password_resets_user_index (user_id, created_at),
            CONSTRAINT password_resets_user_foreign FOREIGN KEY (user_id)
                REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
};

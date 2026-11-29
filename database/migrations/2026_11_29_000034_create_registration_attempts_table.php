<?php

declare(strict_types=1);

/*
 * Cadastros por origem, base do limite de taxa do formulário de criação de
 * conta.
 *
 * Guarda só o IP e o momento: nenhum dado do formulário (nome, e-mail, CPF) é
 * registrado aqui. As linhas com mais de um dia são apagadas a cada novo
 * cadastro, como já acontece com `login_attempts`.
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        'CREATE TABLE registration_attempts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ip VARCHAR(45) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY registration_attempts_ip_index (ip, created_at),
            KEY registration_attempts_created_index (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
};

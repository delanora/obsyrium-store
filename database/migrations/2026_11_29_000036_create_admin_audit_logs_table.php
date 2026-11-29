<?php

declare(strict_types=1);

/*
 * Auditoria das ações do painel: quem fez, o que fez, em qual registro, de qual
 * IP e quando.
 *
 * O e-mail fica copiado na linha: se a conta de administração for apagada, o
 * histórico continua legível (a FK só zera o `admin_id`).
 */

return static function (PDO $pdo): void {
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS admin_audit_logs (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            admin_id INT UNSIGNED NULL,
            admin_email VARCHAR(190) NOT NULL,
            action VARCHAR(60) NOT NULL,
            target_type VARCHAR(30) NULL,
            target_id INT UNSIGNED NULL,
            description VARCHAR(255) NOT NULL,
            ip VARCHAR(45) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY admin_audit_logs_created (created_at),
            KEY admin_audit_logs_action (action),
            KEY admin_audit_logs_admin (admin_id),
            CONSTRAINT admin_audit_logs_admin_fk FOREIGN KEY (admin_id) REFERENCES admins (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
};

<?php

declare(strict_types=1);

/*
 * Histórico do pedido.
 *
 * Cada troca de situação vira uma linha: de onde veio, para onde foi, quem
 * mudou (cliente ou loja, com o nome de quem estava no painel) e o motivo
 * digitado. O primeiro uso é o cancelamento: o cliente conta por que desistiu
 * e a loja lê isso no detalhe do pedido, junto das demais mudanças.
 *
 * `from_status` aceita nulo porque a primeira situação não tem anterior. O
 * evento cai junto com o pedido (CASCADE), mas o nome do administrador fica
 * como texto — se a conta de administração for removida, o histórico continua
 * dizendo quem mudou.
 *
 * O motivo é texto livre aparado, de 3 a 200 caracteres, conferido no serviço.
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS order_events (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            order_id INT UNSIGNED NOT NULL,
            from_status VARCHAR(20) NULL,
            to_status VARCHAR(20) NOT NULL,
            actor VARCHAR(10) NOT NULL,
            actor_name VARCHAR(80) NULL,
            reason VARCHAR(200) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY order_events_order_index (order_id, created_at),
            KEY order_events_status_index (to_status, created_at),
            CONSTRAINT order_events_order_foreign FOREIGN KEY (order_id)
                REFERENCES orders (id) ON UPDATE CASCADE ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
};

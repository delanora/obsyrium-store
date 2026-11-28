<?php

declare(strict_types=1);

/*
 * Histórico de estoque: cada linha é uma mudança de saldo, com o saldo que
 * ficou depois dela. Venda e cancelamento apontam para o pedido; o ajuste
 * manual guarda o motivo digitado no painel. `actor` diz quem mexeu (loja,
 * cliente ou sistema) e `actor_name` guarda o nome do administrador.
 *
 * A variação é ON DELETE CASCADE (o histórico da peça some com a peça) e o
 * pedido é ON DELETE SET NULL (o movimento continua existindo, só perde o
 * vínculo) — pedidos não são apagados em uso normal, mas o histórico não pode
 * impedir uma limpeza futura.
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        'CREATE TABLE stock_movements (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            variant_id INT UNSIGNED NOT NULL,
            order_id INT UNSIGNED NULL,
            type VARCHAR(20) NOT NULL,
            quantity_delta INT NOT NULL,
            balance_after INT UNSIGNED NOT NULL,
            reason VARCHAR(200) NULL,
            actor VARCHAR(20) NOT NULL,
            actor_name VARCHAR(80) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY stock_movements_variant_index (variant_id, created_at),
            KEY stock_movements_order_index (order_id),
            CONSTRAINT stock_movements_variant_foreign FOREIGN KEY (variant_id)
                REFERENCES product_variants (id) ON UPDATE CASCADE ON DELETE CASCADE,
            CONSTRAINT stock_movements_order_foreign FOREIGN KEY (order_id)
                REFERENCES orders (id) ON UPDATE CASCADE ON DELETE SET NULL,
            CONSTRAINT stock_movements_type_check CHECK (type IN (\'venda\', \'cancelamento\', \'ajuste\')),
            CONSTRAINT stock_movements_delta_check CHECK (quantity_delta <> 0)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
};

<?php

declare(strict_types=1);

/*
 * O pedido é registro comercial e não pode desaparecer junto com o cliente.
 *
 * A FK de `orders.user_id` nasceu com ON DELETE CASCADE, o que apagaria o
 * histórico de vendas no dia em que uma conta fosse removida do banco. A
 * exclusão pela loja agora é lógica (o cliente é anonimizado e mantém a linha
 * em `users`), e o RESTRICT fica como trava: nenhum DELETE físico de cliente
 * consegue levar pedidos junto por acidente.
 *
 * A migration confere a regra antes de mexer, para poder rodar duas vezes sem
 * erro.
 */
return static function (PDO $pdo): void {
    $consulta = $pdo->query(
        "SELECT DELETE_RULE
           FROM information_schema.REFERENTIAL_CONSTRAINTS
          WHERE CONSTRAINT_SCHEMA = DATABASE()
            AND TABLE_NAME = 'orders'
            AND REFERENCED_TABLE_NAME = 'users'
          LIMIT 1"
    );

    $regra = $consulta->fetchColumn();

    if ($regra === false || strtoupper((string) $regra) === 'RESTRICT') {
        return;
    }

    $pdo->exec('ALTER TABLE orders DROP FOREIGN KEY orders_user_foreign');
    $pdo->exec(
        'ALTER TABLE orders
            ADD CONSTRAINT orders_user_foreign FOREIGN KEY (user_id)
                REFERENCES users (id) ON UPDATE CASCADE ON DELETE RESTRICT'
    );
};

<?php

declare(strict_types=1);

/*
 * A cobrança deixa de ser um rascunho e vira registro financeiro.
 *
 * Moeda, parcelas, vencimento e o retrato comercial contratado passam a morar
 * na própria linha: mudar a configuração da loja depois não reescreve o que o
 * cliente aceitou. `paid_at` continua sendo o instante da aprovação.
 *
 * A chave única em `approved_order_id` garante, no banco, no máximo uma
 * cobrança aprovada por pedido. A coluna fica nula fora da aprovação e recebe
 * o id do pedido dentro da transação que aprova (e volta a nula no reembolso
 * total) — o serviço mantém a coluna, o índice único impede a corrida. A FK
 * do pedido deixa de apagar em cascata: histórico financeiro não desaparece
 * junto com o pedido.
 *
 * Linhas legadas (a tabela nasceu vazia, mas podem existir em instalações
 * antigas) são preservadas: as colunas novas entram com padrão e o retrato
 * fica nulo até a primeira cobrança criada pelo domínio.
 */

return static function (PDO $pdo): void {
    $pdo->exec(
        "ALTER TABLE payments
            ADD COLUMN currency CHAR(3) NOT NULL DEFAULT 'BRL' AFTER amount_cents,
            ADD COLUMN installments TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER currency,
            ADD COLUMN expires_at DATETIME NULL AFTER external_id,
            ADD COLUMN commercial_snapshot JSON NULL AFTER paid_at,
            ADD COLUMN approved_order_id INT UNSIGNED NULL AFTER commercial_snapshot,
            ADD UNIQUE KEY payments_approved_order_unique (approved_order_id),
            ADD KEY payments_order_status_index (order_id, status),
            ADD KEY payments_status_expiry_index (status, expires_at)"
    );

    $pdo->exec('ALTER TABLE payments DROP FOREIGN KEY payments_order_foreign');
    $pdo->exec(
        'ALTER TABLE payments
            ADD CONSTRAINT payments_order_foreign FOREIGN KEY (order_id)
                REFERENCES orders (id) ON UPDATE CASCADE ON DELETE RESTRICT'
    );
};

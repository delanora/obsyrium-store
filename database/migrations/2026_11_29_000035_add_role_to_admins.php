<?php

declare(strict_types=1);

/*
 * Papel do administrador. `admin` continua com acesso a tudo; `operador` cuida
 * do dia a dia (pedidos, estoque, mensagens e a leitura de clientes) sem mexer
 * em catálogo, conteúdo, frete, equipe ou auditoria.
 *
 * Contas que já existiam viram `admin`, para ninguém perder acesso no deploy.
 */

return static function (PDO $pdo): void {
    $pdo->exec("ALTER TABLE admins ADD COLUMN role VARCHAR(20) NOT NULL DEFAULT 'admin' AFTER email");
};

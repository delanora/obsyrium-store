<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Conta desativada ou excluída no meio da sessão: a próxima requisição já
 * encontra o visitante sem login, sem esperar o cookie expirar.
 */
final class AccountSessionHttpTest extends HttpTestCase
{
    public function testDeactivatedCustomerIsLoggedOutOnTheNextRequest(): void
    {
        Fixtures::user($this->pdo);

        $cookie = $this->loginAsCustomer();

        $this->pdo->exec('UPDATE users SET is_active = 0');

        $primeira = $this->request('GET', '/conta', [], [], $cookie);

        $this->assertSame(303, $primeira['status']);
        $this->assertSame('/login', $primeira['location']);

        $segunda = $this->request('GET', '/conta', [], [], $primeira['cookie']);

        $this->assertSame(303, $segunda['status']);
        $this->assertSame('/login', $segunda['location'], 'A sessão encerrada não pode voltar a valer.');
    }

    public function testDeletedCustomerLosesAccessToTheAccount(): void
    {
        $id = Fixtures::user($this->pdo);

        $cookie = $this->loginAsCustomer();

        $this->pdo
            ->prepare('UPDATE users SET deleted_at = NOW() WHERE id = :id')
            ->execute([':id' => $id]);

        $resposta = $this->request('GET', '/conta/compras', [], [], $cookie);

        $this->assertSame(303, $resposta['status']);
        $this->assertSame('/login', $resposta['location']);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Repositories\AddressRepository;
use App\Repositories\CartRepository;
use App\Repositories\LoginAttemptRepository;
use App\Repositories\UserRepository;
use App\Services\LoginThrottle;
use App\Services\OrderService;
use App\Services\PrivacyService;
use Tests\Support\Fixtures;
use Tests\Support\TestCase;

final class PrivacyTest extends TestCase
{
    private PrivacyService $privacidade;

    protected function setUp(): void
    {
        parent::setUp();

        $this->privacidade = new PrivacyService(
            $this->pdo,
            new UserRepository($this->pdo),
            new AddressRepository($this->pdo),
            new CartRepository($this->pdo),
            new LoginThrottle(new LoginAttemptRepository($this->pdo)),
            new OrderService($this->pdo)
        );
    }

    public function testExportBringsAccountAddressesAndOrdersWithoutThePasswordHash(): void
    {
        [$usuario, $pedido] = $this->cenario();

        $dados = $this->privacidade->export($usuario);

        $this->assertNotNull($dados);
        $this->assertSame('cliente@obsyrium.test', $dados['account']['email']);
        $this->assertCount(1, $dados['addresses']);
        $this->assertSame('Casa', $dados['addresses'][0]['label']);
        $this->assertCount(1, $dados['orders']);
        $this->assertSame($pedido, $dados['orders'][0]['number']);
        $this->assertSame('Camiseta Teste 1', $dados['orders'][0]['items'][0]['name']);

        $json = (string) json_encode($dados);

        $this->assertStringNotContainsString('"password"', $json);
        $this->assertStringNotContainsString((string) $this->pdo->query('SELECT password FROM users LIMIT 1')->fetchColumn(), $json);
        $this->assertNull($this->privacidade->export($usuario + 999));
    }

    public function testDeleteNeedsPasswordAndTheConfirmationWord(): void
    {
        $usuario = Fixtures::user($this->pdo);

        $semSenha = $this->privacidade->delete($usuario, ['delete_password' => '', 'confirmation' => 'EXCLUIR']);
        $this->assertArrayHasKey('delete_password', $semSenha);

        $senhaErrada = $this->privacidade->delete($usuario, ['delete_password' => 'errada', 'confirmation' => 'EXCLUIR']);
        $this->assertArrayHasKey('delete_password', $senhaErrada);

        $semPalavra = $this->privacidade->delete($usuario, [
            'delete_password' => Fixtures::PASSWORD,
            'confirmation' => 'APAGAR',
        ]);
        $this->assertArrayHasKey('confirmation', $semPalavra);

        $this->assertSame('Cliente Teste', (new UserRepository($this->pdo))->findById($usuario)['name']);
    }

    public function testOpenOrderBlocksDeletionAndKeepsTheAccount(): void
    {
        [$usuario] = $this->cenario();

        $erros = $this->privacidade->delete($usuario, [
            'delete_password' => Fixtures::PASSWORD,
            'confirmation' => 'excluir',
        ]);

        $this->assertArrayHasKey('delete_account', $erros);
        $this->assertStringContainsString('pedido em andamento', $erros['delete_account']);
        $this->assertStringContainsString('aguardando pagamento', $erros['delete_account']);

        $this->assertSame('cliente@obsyrium.test', (new UserRepository($this->pdo))->findById($usuario)['email']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM addresses')->fetchColumn());
        $this->assertSame('aguardando_pagamento', (string) $this->pdo->query('SELECT status FROM orders')->fetchColumn());
    }

    public function testDeleteAnonymizesTheCustomerAndKeepsTheClosedOrderRecord(): void
    {
        [$usuario, $pedido] = $this->cenario();

        $this->pdo->exec("UPDATE orders SET status = 'entregue'");

        $erros = $this->privacidade->delete($usuario, [
            'delete_password' => Fixtures::PASSWORD,
            'confirmation' => 'excluir',
        ]);

        $this->assertSame([], $erros);

        $linha = $this->pdo->query('SELECT * FROM users WHERE id = ' . $usuario)->fetch();

        $this->assertSame('Cliente removido', $linha['name']);
        $this->assertStringStartsWith('removido-', (string) $linha['email']);
        $this->assertStringEndsWith('@obsyrium.invalid', (string) $linha['email']);
        $this->assertNull($linha['phone_encrypted']);
        $this->assertSame(0, (int) $linha['is_active']);
        $this->assertNotNull($linha['deleted_at']);
        $this->assertFalse(password_verify(Fixtures::PASSWORD, (string) $linha['password']));

        $usuarioDepois = (new UserRepository($this->pdo))->findSensitiveById($usuario);

        $this->assertSame('', $usuarioDepois['cpf']);
        $this->assertSame('', $usuarioDepois['phone']);

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM addresses')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM carts')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM cart_items')->fetchColumn());

        $pedidoDepois = $this->pdo->query('SELECT * FROM orders WHERE number = ' . $this->pdo->quote($pedido))->fetch();

        $this->assertNotFalse($pedidoDepois);
        $this->assertSame('Endereço removido', $pedidoDepois['ship_label']);
        $this->assertSame('00000000', $pedidoDepois['ship_postal_code']);
        $this->assertGreaterThan(0, (int) $this->pdo->query('SELECT COUNT(*) FROM order_items')->fetchColumn());
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function cenario(): array
    {
        $usuario = Fixtures::user($this->pdo);
        $endereco = Fixtures::address($this->pdo, $usuario);
        $variantId = Fixtures::product($this->pdo, 5)['variant_id'];

        Fixtures::cartItem($this->pdo, $usuario, $variantId, 1);

        $pedido = (new OrderService($this->pdo))->place($usuario, $endereco);

        $this->assertArrayNotHasKey('error', $pedido);

        return [$usuario, (string) $pedido['number']];
    }
}

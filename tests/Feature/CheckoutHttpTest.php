<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\OrderService;
use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Checkout pela pilha HTTP inteira: carrinho, login, CSRF, fechamento do
 * pedido, confirmação restrita ao dono e o aviso por e-mail saindo pelo SMTP
 * local depois da resposta.
 */
final class CheckoutHttpTest extends HttpTestCase
{
    public function testGuestWithoutItemsGoesToTheCartAndWithItemsToTheGate(): void
    {
        $produto = Fixtures::product($this->pdo, 5);

        $vazio = $this->request('GET', '/checkout');

        $this->assertSame(303, $vazio['status']);
        $this->assertSame('/carrinho', $vazio['location']);

        $pagina = $this->page('/produto/camiseta-teste-1');

        $adicao = $this->request('POST', '/carrinho/adicionar', [
            'variant_id' => (string) $produto['variant_id'],
            'quantity' => '1',
            'slug' => 'camiseta-teste-1',
            '_token' => $pagina['csrf'],
        ], [], $pagina['cookie']);

        $this->assertSame(303, $adicao['status']);

        $checkout = $this->request('GET', '/checkout', [], [], $adicao['cookie']);

        $this->assertSame(303, $checkout['status'], 'Visitante com item deveria cair na porta do checkout.');
        $this->assertSame('/login?compra=1', $checkout['location']);
    }

    public function testPostWithoutCsrfIsForbiddenAndKeepsTheCart(): void
    {
        [, $endereco] = $this->scenario();

        $cookie = $this->loginAsCustomer();

        $semToken = $this->request('POST', '/checkout', [
            'address_id' => (string) $endereco,
        ], [], $cookie);

        $this->assertSame(403, $semToken['status']);

        $tokenErrado = $this->request('POST', '/checkout', [
            'address_id' => (string) $endereco,
            '_token' => str_repeat('a', 64),
        ], [], $cookie);

        $this->assertSame(403, $tokenErrado['status']);
        $this->assertSame(0, $this->quantidade('orders'));
        $this->assertSame(10, $this->saldo());
        $this->assertSame(1, $this->quantidade('cart_items'), 'O carrinho não pode ser esvaziado sem pedido.');
    }

    public function testPlaceCreatesOrderSendsTheEmailAndClearsTheCart(): void
    {
        [, $endereco, $variantId] = $this->scenario(10, 2);

        $cookie = $this->loginAsCustomer();
        $checkout = $this->page('/checkout', $cookie);

        $this->assertStringContainsString('Camiseta Teste 1', $checkout['body']);
        $this->assertStringContainsString('Rua Teste', $checkout['body']);

        $resposta = $this->request('POST', '/checkout', [
            'address_id' => (string) $endereco,
            'shipping' => '',
            '_token' => $checkout['csrf'],
        ], [], $cookie);

        $this->assertSame(303, $resposta['status'], 'O checkout deveria fechar o pedido. ' . $resposta['body']);
        $this->assertSame(1, preg_match('#^/pedido/(OBS-\d{6})/confirmacao$#', $resposta['location'], $achado));

        $numero = $achado[1];

        $pedido = $this->pdo->query('SELECT * FROM orders ORDER BY id LIMIT 1')->fetch();

        $this->assertSame($numero, (string) $pedido['number']);
        $this->assertSame('aguardando_pagamento', (string) $pedido['status']);
        $this->assertSame(2, (int) $pedido['pieces']);
        $this->assertSame(19800, (int) $pedido['total_cents']);
        $this->assertSame(8, $this->saldo());
        $this->assertSame(0, $this->quantidade('cart_items'));
        $this->assertSame(-2, (int) $this->pdo->query('SELECT quantity_delta FROM stock_movements ORDER BY id LIMIT 1')->fetchColumn());

        $confirmacao = $this->request('GET', $resposta['location'], [], [], $resposta['cookie']);

        $this->assertSame(200, $confirmacao['status']);
        $this->assertStringContainsString($numero, $confirmacao['body']);
        $this->assertStringContainsString('Camiseta Teste 1', $confirmacao['body']);

        $mensagem = $this->lastMessage();

        $this->assertStringContainsString($numero, $mensagem['subject']);
        $this->assertStringContainsString($numero, $mensagem['body']);
        $this->assertStringContainsString('Camiseta Teste 1', $mensagem['body']);
        $this->assertStringContainsString('/conta/compras', $mensagem['body']);
    }

    public function testConfirmationIsRestrictedToTheOrderOwner(): void
    {
        [$cliente, $endereco] = $this->scenario();

        $outro = Fixtures::user($this->pdo, 'outro@obsyrium.test', true, '11144477735', 'Outro Cliente');

        $pedido = (new OrderService($this->pdo))->place($cliente, $endereco);
        $numero = (string) $pedido['number'];

        $dono = $this->loginAsCustomer();
        $doDono = $this->request('GET', '/pedido/' . $numero . '/confirmacao', [], [], $dono);

        $this->assertSame(200, $doDono['status']);

        $this->assertGreaterThan(0, $outro);

        $intruso = $this->loginAsCustomer('outro@obsyrium.test');
        $doIntruso = $this->request('GET', '/pedido/' . $numero . '/confirmacao', [], [], $intruso);

        $this->assertSame(404, $doIntruso['status']);
        $this->assertStringNotContainsString($numero, $doIntruso['body']);

        $anonimo = $this->request('GET', '/pedido/' . $numero . '/confirmacao');

        $this->assertSame(303, $anonimo['status']);
        $this->assertSame('/login', $anonimo['location']);
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function scenario(int $stock = 10, int $quantity = 2): array
    {
        $usuario = Fixtures::user($this->pdo);
        $endereco = Fixtures::address($this->pdo, $usuario);
        $variantId = Fixtures::product($this->pdo, $stock)['variant_id'];

        Fixtures::cartItem($this->pdo, $usuario, $variantId, $quantity);

        return [$usuario, $endereco, $variantId];
    }

    private function quantidade(string $tabela): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $tabela)->fetchColumn();
    }

    private function saldo(): int
    {
        return (int) $this->pdo->query('SELECT quantity FROM stock WHERE variant_id = 1')->fetchColumn();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\OrderService;
use Tests\Support\Fixtures;
use Tests\Support\TestCase;

final class OrderTest extends TestCase
{
    private OrderService $pedidos;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pedidos = new OrderService($this->pdo);
    }

    public function testPlaceCreatesOrderDebitsStockAndClearsCart(): void
    {
        [$usuario, $endereco, $variantId] = $this->scenario();

        $resultado = $this->pedidos->place($usuario, $endereco);

        $this->assertArrayNotHasKey('error', $resultado);
        $this->assertMatchesRegularExpression('/^OBS-\d{6}$/', (string) $resultado['number']);
        $this->assertSame(8, $this->saldo());

        $pedido = $this->pdo->query('SELECT * FROM orders ORDER BY id LIMIT 1')->fetch();

        $this->assertSame('aguardando_pagamento', $pedido['status']);
        $this->assertSame(2, (int) $pedido['pieces']);
        $this->assertSame(19800, (int) $pedido['subtotal_cents']);
        $this->assertSame(0, (int) $pedido['shipping_cents']);
        $this->assertSame(19800, (int) $pedido['total_cents']);

        $movimento = $this->pdo->query('SELECT * FROM stock_movements ORDER BY id LIMIT 1')->fetch();

        $this->assertSame('venda', $movimento['type']);
        $this->assertSame(-2, (int) $movimento['quantity_delta']);
        $this->assertSame(8, (int) $movimento['balance_after']);
        $this->assertSame((int) $pedido['id'], (int) $movimento['order_id']);
        $this->assertSame('Pedido ' . $resultado['number'], $movimento['reason']);
        $this->assertSame('cliente', $movimento['actor']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM cart_items')->fetchColumn());
    }

    public function testPlaceRefusesInsufficientStock(): void
    {
        [$usuario, $endereco] = $this->scenario(1, 2);

        $resultado = $this->pedidos->place($usuario, $endereco);

        $this->assertArrayHasKey('error', $resultado);
        $this->assertStringContainsString('Resta 1 unidade', (string) $resultado['error']);
        $this->assertSame(1, $this->saldo());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn());
    }

    public function testPlaceRefusesProductOutsideTheStore(): void
    {
        [$usuario, $endereco] = $this->scenario();

        $this->pdo->exec('UPDATE products SET is_active = 0');

        $resultado = $this->pedidos->place($usuario, $endereco);

        $this->assertArrayHasKey('error', $resultado);
        $this->assertStringContainsString('saiu da loja', (string) $resultado['error']);
        $this->assertSame(10, $this->saldo());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn());
    }

    public function testCustomerCancellationReturnsStockAndRecordsHistory(): void
    {
        [$usuario, $endereco] = $this->scenario();

        $pedido = $this->pedidos->place($usuario, $endereco);

        $erro = $this->pedidos->cancelForUser($usuario, (string) $pedido['number'], 'Desisti da compra');

        $this->assertNull($erro);
        $this->assertSame(10, $this->saldo());
        $this->assertSame('cancelado', $this->orderStatus());

        $movimento = $this->pdo->query("SELECT * FROM stock_movements WHERE type = 'cancelamento'")->fetch();

        $this->assertSame(2, (int) $movimento['quantity_delta']);
        $this->assertSame(10, (int) $movimento['balance_after']);
        $this->assertSame('Pedido cancelado: Desisti da compra', $movimento['reason']);
        $this->assertSame('cliente', $movimento['actor']);

        $evento = $this->pdo->query("SELECT * FROM order_events WHERE to_status = 'cancelado'")->fetch();

        $this->assertSame('Desisti da compra', $evento['reason']);
    }

    public function testCustomerCancellationRefusesOrderPastPayment(): void
    {
        [$usuario, $endereco] = $this->scenario();

        $pedido = $this->pedidos->place($usuario, $endereco);
        $this->assertNull($this->pedidos->changeStatus((string) $pedido['number'], 'pago', 'Pagamento aprovado'));

        $erro = $this->pedidos->cancelForUser($usuario, (string) $pedido['number'], 'Desisti da compra');

        $this->assertStringContainsString('já saiu do aguardando pagamento', (string) $erro);
        $this->assertSame('pago', $this->orderStatus());
        $this->assertSame(8, $this->saldo());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM stock_movements WHERE type = 'cancelamento'")->fetchColumn());
    }

    public function testAdminCancellationReturnsStockWithAdminName(): void
    {
        [$usuario, $endereco] = $this->scenario();

        $pedido = $this->pedidos->place($usuario, $endereco);

        $erro = $this->pedidos->changeStatus(
            (string) $pedido['number'],
            'cancelado',
            'Cliente pediu pelo atendimento',
            'Felipe Delanora'
        );

        $this->assertNull($erro);
        $this->assertSame(10, $this->saldo());

        $movimento = $this->pdo->query("SELECT * FROM stock_movements WHERE type = 'cancelamento'")->fetch();

        $this->assertSame('loja', $movimento['actor']);
        $this->assertSame('Felipe Delanora', $movimento['actor_name']);
        $this->assertStringContainsString('Cliente pediu pelo atendimento', (string) $movimento['reason']);
    }

    public function testInvalidStatusTransitionIsRejected(): void
    {
        [$usuario, $endereco] = $this->scenario();

        $pedido = $this->pedidos->place($usuario, $endereco);

        $erro = $this->pedidos->changeStatus((string) $pedido['number'], 'entregue');

        $this->assertSame('Não é possível passar de aguardando pagamento para entregue.', $erro);
        $this->assertSame('aguardando_pagamento', $this->orderStatus());
        $this->assertSame(8, $this->saldo());
    }

    public function testTrackingCodeIsValidatedAndSaved(): void
    {
        [$usuario, $endereco] = $this->scenario();

        $pedido = $this->pedidos->place($usuario, $endereco);
        $numero = (string) $pedido['number'];

        $this->assertSame(
            'Código de rastreio: use letras, números, ponto, hífen ou espaço.',
            $this->pedidos->saveTracking($numero, 'AB@123')
        );
        $this->assertSame(
            'Código de rastreio: até 60 caracteres.',
            $this->pedidos->saveTracking($numero, str_repeat('A', 61))
        );
        $this->assertSame('Pedido não encontrado.', $this->pedidos->saveTracking('OBS-999999', 'AB123'));
        $this->assertNull($this->pedidos->saveTracking($numero, ' AB123456789BR '));

        $this->assertSame(
            'AB123456789BR',
            (string) $this->pdo->query('SELECT tracking_code FROM orders WHERE number = ' . $this->pdo->quote($numero))->fetchColumn()
        );
    }

    public function testOrdersAreScopedToTheirCustomer(): void
    {
        [$usuario, $endereco] = $this->scenario();
        $outro = Fixtures::user($this->pdo, 'outro@obsyrium.test', true, '11144477735', 'Outro Cliente');

        $pedido = $this->pedidos->place($usuario, $endereco);
        $numero = (string) $pedido['number'];

        $this->assertCount(1, $this->pedidos->ordersForUser($usuario));
        $this->assertSame([], $this->pedidos->ordersForUser($outro));
        $this->assertNotNull($this->pedidos->orderForUser($usuario, $numero));
        $this->assertNull($this->pedidos->orderForUser($outro, $numero));
        $this->assertSame([], $this->pedidos->exportForUser($outro));
    }

    public function testOpenStatusesDropClosedOrders(): void
    {
        [$usuario, $endereco] = $this->scenario();

        $pedido = $this->pedidos->place($usuario, $endereco);
        $numero = (string) $pedido['number'];

        $this->assertSame(['aguardando_pagamento' => 1], $this->pedidos->openStatusesForUser($usuario));

        $this->assertNull($this->pedidos->changeStatus($numero, 'pago'));
        $this->assertSame(['pago' => 1], $this->pedidos->openStatusesForUser($usuario));

        $this->pdo->exec("UPDATE orders SET status = 'entregue'");

        $this->assertSame([], $this->pedidos->openStatusesForUser($usuario));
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

    private function saldo(): int
    {
        return (int) $this->pdo->query('SELECT quantity FROM stock WHERE variant_id = 1')->fetchColumn();
    }

    private function orderStatus(): string
    {
        return (string) $this->pdo->query('SELECT status FROM orders ORDER BY id LIMIT 1')->fetchColumn();
    }
}

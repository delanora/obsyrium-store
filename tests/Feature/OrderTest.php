<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Repositories\AddressRepository;
use App\Services\CouponService;
use App\Services\OrderService;
use App\Support\Price;
use Tests\Support\Fixtures;
use Tests\Support\RecordingPdo;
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

    public function testExpiredQuoteIsRejectedWithoutTouchingTheOrder(): void
    {
        [$usuario, $endereco] = $this->scenario();
        $this->taxa('SP', 2500, 3, 7);

        $cotacao = $this->cotacao($usuario, $endereco);
        $cotacao['expires_at'] = time() - 1;

        $resultado = $this->pedidos->place($usuario, $endereco, '', '', $cotacao);

        $this->assertStringContainsString('expirou', (string) ($resultado['error'] ?? ''));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn());
        $this->assertSame(10, $this->saldo());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM cart_items')->fetchColumn());
    }

    public function testQuoteFromAnotherCartQuantityIsRejected(): void
    {
        [$usuario, $endereco] = $this->scenario();
        $cotacao = $this->cotacao($usuario, $endereco);

        $this->pdo->exec('UPDATE cart_items SET quantity = 3');

        $this->assertRevisaoRecusada($this->pedidos->place($usuario, $endereco, '', '', $cotacao));
    }

    public function testQuoteFromAnotherPriceIsRejected(): void
    {
        [$usuario, $endereco] = $this->scenario();
        $cotacao = $this->cotacao($usuario, $endereco);

        $this->pdo->exec('UPDATE products SET price_cents = 12000');

        $this->assertRevisaoRecusada($this->pedidos->place($usuario, $endereco, '', '', $cotacao));
    }

    public function testQuoteFromAnotherWeightIsRejected(): void
    {
        [$usuario, $endereco] = $this->scenario();
        $cotacao = $this->cotacao($usuario, $endereco);

        $this->pdo->exec('UPDATE products SET weight_grams = 900');

        $this->assertRevisaoRecusada($this->pedidos->place($usuario, $endereco, '', '', $cotacao));
    }

    public function testQuoteFromAnotherAddressIsRejected(): void
    {
        [$usuario, $endereco] = $this->scenario();
        $cotacao = $this->cotacao($usuario, $endereco);

        $this->pdo->exec("UPDATE addresses SET postal_code = '20040000', state = 'RJ'");

        $this->assertRevisaoRecusada($this->pedidos->place($usuario, $endereco, '', '', $cotacao));
    }

    public function testQuoteFromAnotherShippingConfigurationIsRejected(): void
    {
        [$usuario, $endereco] = $this->scenario();
        $cotacao = $this->cotacao($usuario, $endereco);

        $this->configuracao('shipping_free_from_cents', '5000');

        $resultado = $this->pedidos->place($usuario, $endereco, '', '', $cotacao);

        $this->assertStringContainsString('configuração do frete mudou', (string) ($resultado['error'] ?? ''));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn());
        $this->assertSame(10, $this->saldo());
    }

    public function testInvalidShippingKeyIsRejectedWithoutCreatingAnOrder(): void
    {
        [$usuario, $endereco] = $this->scenario();
        $this->taxa('SP', 2500, 3, 7);

        $resultado = $this->pedidos->place($usuario, $endereco, 'inexistente');

        $this->assertStringContainsString('não vale para este endereço', (string) ($resultado['error'] ?? ''));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn());
        $this->assertSame(10, $this->saldo());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM cart_items')->fetchColumn());
    }

    public function testRejectedCheckoutDoesNotRedeemTheCoupon(): void
    {
        [$usuario, $endereco] = $this->scenario();

        (new CouponService($this->pdo))->create([
            'code' => 'TESTE10',
            'kind' => 'percent',
            'value' => '10',
        ]);

        $cotacao = $this->cotacao($usuario, $endereco);
        $cotacao['expires_at'] = time() - 1;

        $resultado = $this->pedidos->place($usuario, $endereco, '', 'TESTE10', $cotacao);

        $this->assertStringContainsString('expirou', (string) ($resultado['error'] ?? ''));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM coupon_redemptions')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn());
        $this->assertSame(10, $this->saldo());
    }

    public function testInvalidQuoteSnapshotIsRejectedWithNoPersistentEffect(): void
    {
        [$usuario, $endereco] = $this->scenario();
        $this->taxa('SP', 2500, 3, 7);

        (new CouponService($this->pdo))->create([
            'code' => 'TESTE10',
            'kind' => 'percent',
            'value' => '10',
        ]);

        // Retrato enviado, mas sem os campos que a conferência exige: não pode
        // virar cotação nova, nem fechar pedido.
        $resultado = $this->pedidos->place(
            $usuario,
            $endereco,
            'entrega',
            'TESTE10',
            ['expires_at' => time() + 3600]
        );

        $this->assertStringContainsString('não confere com este checkout', (string) ($resultado['error'] ?? ''));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM coupon_redemptions')->fetchColumn());
        $this->assertSame(10, $this->saldo());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM cart_items')->fetchColumn());
    }

    public function testPersistedTotalsAndItemsMatchWhatWasPresented(): void
    {
        [$usuario, $endereco] = $this->scenario();
        $this->taxa('SP', 2590, 2, 6);
        $this->configuracao('shipping_pickup_enabled', '1');

        (new CouponService($this->pdo))->create([
            'code' => 'DEZ',
            'kind' => 'percent',
            'value' => '10',
        ]);

        $cotacao = $this->cotacao($usuario, $endereco, ['code' => 'DEZ', 'discount_cents' => 1980]);

        // O retrato traz o total de cada modalidade exatamente como na tela:
        // entrega paga 180,00 + 25,90; retirada paga só as peças.
        $this->assertSame(2590, $cotacao['shipping']['entrega']['price_cents']);
        $this->assertSame(20410, $cotacao['shipping']['entrega']['total_cents']);
        $this->assertSame(0, $cotacao['shipping']['retirada']['price_cents']);
        $this->assertSame(17820, $cotacao['shipping']['retirada']['total_cents']);

        $pedido = $this->pedidos->place($usuario, $endereco, 'entrega', 'DEZ', $cotacao, $cotacao['token']);

        $this->assertArrayNotHasKey('error', $pedido, (string) ($pedido['error'] ?? ''));

        $linha = $this->pdo->query(
            'SELECT subtotal_cents, discount_cents, shipping_cents, total_cents FROM orders LIMIT 1'
        )->fetch();

        $this->assertIsArray($linha);
        $this->assertSame(19800, (int) $linha['subtotal_cents']);
        $this->assertSame(1980, (int) $linha['discount_cents']);
        $this->assertSame(2590, (int) $linha['shipping_cents']);
        $this->assertSame(20410, (int) $linha['total_cents']);
        $this->assertSame(
            Price::total((int) $linha['subtotal_cents'], (int) $linha['discount_cents'], (int) $linha['shipping_cents']),
            (int) $linha['total_cents']
        );
        $this->assertSame(
            (int) $linha['subtotal_cents'],
            (int) $this->pdo->query('SELECT SUM(line_total_cents) FROM order_items')->fetchColumn(),
            'A soma dos itens persistidos tem de ser o subtotal.'
        );
    }

    public function testDiscountChangedBetweenPresentationAndConfirmationIsRejected(): void
    {
        [$usuario, $endereco] = $this->scenario();

        (new CouponService($this->pdo))->create([
            'code' => 'DEZ',
            'kind' => 'percent',
            'value' => '10',
        ]);

        $cotacao = $this->cotacao($usuario, $endereco, ['code' => 'DEZ', 'discount_cents' => 1980]);

        $this->pdo->exec("UPDATE coupons SET value = 50 WHERE code = 'DEZ'");

        $resultado = $this->pedidos->place($usuario, $endereco, '', 'DEZ', $cotacao, $cotacao['token']);

        $this->assertStringContainsString('desconto do pedido mudou', (string) ($resultado['error'] ?? ''));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM coupon_redemptions')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn());
        $this->assertSame(10, $this->saldo());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM cart_items')->fetchColumn());
    }

    public function testPresentedTotalDivergenceIsRejected(): void
    {
        [$usuario, $endereco] = $this->scenario();
        $this->taxa('SP', 2590, 2, 6);

        $cotacao = $this->cotacao($usuario, $endereco);

        // Um total diferente do que o cliente viu não pode ser gravado.
        $cotacao['shipping']['entrega']['total_cents'] -= 100;

        $resultado = $this->pedidos->place($usuario, $endereco, 'entrega', '', $cotacao, $cotacao['token']);

        $this->assertStringContainsString('total do pedido mudou', (string) ($resultado['error'] ?? ''));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn());
        $this->assertSame(10, $this->saldo());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM cart_items')->fetchColumn());
    }

    public function testFormFromAnotherRenderizationIsRejected(): void
    {
        [$usuario, $endereco] = $this->scenario();

        $cotacao = $this->cotacao($usuario, $endereco);

        $resultado = $this->pedidos->place($usuario, $endereco, '', '', $cotacao, 'id-de-outra-pagina');

        $this->assertStringContainsString('checkout está desatualizado', (string) ($resultado['error'] ?? ''));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn());
        $this->assertSame(10, $this->saldo());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM cart_items')->fetchColumn());
    }

    public function testSelectedDeliveryKeepsTheQuotedPrice(): void
    {
        [$usuario, $endereco] = $this->scenario();
        $this->taxa('SP', 2500, 3, 7);
        $this->configuracao('shipping_pickup_enabled', '1');

        $pedido = $this->pedidos->place($usuario, $endereco, 'entrega');

        $this->assertArrayNotHasKey('error', $pedido);

        $linha = $this->pdo->query('SELECT shipping_cents, shipping_label, total_cents FROM orders')->fetch();

        $this->assertSame(2500, (int) $linha['shipping_cents']);
        $this->assertStringStartsWith('Entrega · SP', (string) $linha['shipping_label']);
        $this->assertSame(22300, (int) $linha['total_cents']);
    }

    public function testPickupIsKeptWithZeroShipping(): void
    {
        [$usuario, $endereco] = $this->scenario();
        $this->taxa('SP', 2500, 3, 7);
        $this->configuracao('shipping_pickup_enabled', '1');

        $pedido = $this->pedidos->place($usuario, $endereco, 'retirada');

        $this->assertArrayNotHasKey('error', $pedido);

        $linha = $this->pdo->query('SELECT shipping_cents, shipping_label FROM orders')->fetch();

        $this->assertSame(0, (int) $linha['shipping_cents']);
        $this->assertSame('Retirada na loja', (string) $linha['shipping_label']);
    }

    public function testFreeShippingKeepsTheFirstOptionWithoutCharge(): void
    {
        [$usuario, $endereco] = $this->scenario();
        $this->taxa('SP', 2500, 3, 7);
        $this->configuracao('shipping_free_from_cents', '15000');

        $pedido = $this->pedidos->place($usuario, $endereco);

        $this->assertArrayNotHasKey('error', $pedido);
        $this->assertSame(0, (int) $this->pdo->query('SELECT shipping_cents FROM orders')->fetchColumn());
    }

    public function testMelhorEnvioModeQuotesBeforeOpeningTheTransaction(): void
    {
        [$usuario, $endereco] = $this->scenario();
        $this->taxa('SP', 1900, 2, 5);
        $this->configuracao('shipping_mode', 'melhorenvio');
        $this->configuracao('shipping_origin_postal_code', '88343722');

        // Sem conta conectada, o Melhor Envio devolve vazio e a tabela por estado
        // assume. A cotação acontece antes do BEGIN: cotar dentro da transação
        // faria o ShippingService lançar.
        $pedido = $this->pedidos->place($usuario, $endereco);

        $this->assertArrayNotHasKey('error', $pedido);
        $this->assertSame(1900, (int) $this->pdo->query('SELECT shipping_cents FROM orders')->fetchColumn());
        $this->assertSame(8, $this->saldo());
    }

    public function testQuoteCacheIsNeverTouchedInsideTheTransaction(): void
    {
        [$usuario, $endereco] = $this->scenario();
        $this->taxa('SP', 1900, 2, 5);
        $this->configuracao('shipping_mode', 'melhorenvio');
        $this->configuracao('shipping_origin_postal_code', '88343722');

        $pdo = RecordingPdo::forTestDatabase();

        $resultado = (new OrderService($pdo))->place($usuario, $endereco);

        $this->assertArrayNotHasKey('error', $resultado);

        $cache = array_values(array_filter(
            $pdo->statements(),
            static fn (array $linha): bool => str_contains($linha['sql'], 'shipping_quotes')
        ));

        $this->assertNotSame([], $cache, 'A cotação deveria ter consultado o cache do Melhor Envio.');

        foreach ($cache as $linha) {
            $this->assertFalse(
                $linha['inTransaction'],
                'O cache de cotações não pode ser consultado dentro da transação: ' . $linha['sql']
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function cotacao(int $usuario, int $endereco, ?array $cupom = null): array
    {
        $dados = (new AddressRepository($this->pdo))->findForUser($endereco, $usuario);

        $this->assertIsArray($dados);

        return $this->pedidos->quoteForCheckout(
            $usuario,
            $endereco,
            $dados,
            $this->itensDoCarrinho(),
            $cupom
        )['quote'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function itensDoCarrinho(): array
    {
        return $this->pdo->query(
            'SELECT ci.variant_id, ci.quantity, p.price_cents, p.weight_grams
               FROM cart_items ci
               INNER JOIN product_variants v ON v.id = ci.variant_id
               INNER JOIN products p ON p.id = v.product_id
              ORDER BY ci.variant_id'
        )->fetchAll();
    }

    /**
     * @param array<string, mixed> $resultado
     */
    private function assertRevisaoRecusada(array $resultado): void
    {
        $this->assertStringContainsString('mudaram desde a cotação', (string) ($resultado['error'] ?? ''));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn());
        $this->assertSame(10, $this->saldo());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM cart_items')->fetchColumn());
    }

    private function taxa(string $estado, int $preco, int $minimo, int $maximo): void
    {
        $consulta = $this->pdo->prepare(
            'INSERT INTO shipping_rates (state, price_cents, min_days, max_days)
             VALUES (:estado, :preco, :minimo, :maximo)
             ON DUPLICATE KEY UPDATE price_cents = :preco2, min_days = :minimo2, max_days = :maximo2'
        );

        $consulta->execute([
            ':estado' => $estado,
            ':preco' => $preco,
            ':minimo' => $minimo,
            ':maximo' => $maximo,
            ':preco2' => $preco,
            ':minimo2' => $minimo,
            ':maximo2' => $maximo,
        ]);
    }

    private function configuracao(string $nome, string $valor): void
    {
        $consulta = $this->pdo->prepare(
            'INSERT INTO settings (name, value) VALUES (:nome, :valor)
             ON DUPLICATE KEY UPDATE value = :novo'
        );

        $consulta->execute([':nome' => $nome, ':valor' => $valor, ':novo' => $valor]);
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

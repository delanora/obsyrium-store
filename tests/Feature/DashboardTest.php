<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\DashboardService;
use App\Services\OrderService;
use App\Services\StockService;
use App\Support\Price;
use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;
use Tests\Support\StorefrontFixtures;

/**
 * Indicadores do painel: só pedido pago, enviado ou entregue conta como venda;
 * meses sem venda entram zerados; o alerta de estoque usa o disponível e ignora
 * produto fora de linha.
 */
final class DashboardTest extends HttpTestCase
{
    private int $variantId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Fixtures::admin($this->pdo);
        $this->variantId = Fixtures::product($this->pdo, 50)['variant_id'];
    }

    public function testOnlyPaidShippedAndDeliveredCountAsSales(): void
    {
        $this->pedido('aguardando@obsyrium.test', '52998224725', 'Aguardando', 1, 'aguardando_pagamento');
        $this->pedido('pago@obsyrium.test', '11144477735', 'Pago', 2, 'pago');
        $this->pedido('enviado@obsyrium.test', '12345678909', 'Enviado', 1, 'enviado');
        $this->pedido('cancelado@obsyrium.test', '39053344705', 'Cancelado', 3, 'cancelado');

        Fixtures::user($this->pdo, 'inativo@obsyrium.test', false, '16899535009', 'Inativo');

        $resumo = (new DashboardService($this->pdo))->summary();

        $esperado = (int) $this->pdo->query(
            "SELECT COALESCE(SUM(total_cents), 0) FROM orders WHERE status IN ('pago', 'enviado', 'entregue')"
        )->fetchColumn();

        $this->assertSame(2, $resumo['pedidos'], 'Aguardando e cancelado ficam fora da conta.');
        $this->assertSame(3, $resumo['pecas']);
        $this->assertSame($esperado, $resumo['faturamento']);
        $this->assertSame(Price::format($esperado), $resumo['faturamento_label']);
        $this->assertSame(4, $resumo['clientes'], 'Conta inativa não é cliente ativo.');
        $this->assertCount(6, $resumo['meses']);

        $mesAtual = $resumo['meses'][5];

        $this->assertSame(2, $mesAtual['pedidos']);
        $this->assertSame($esperado, $mesAtual['faturamento']);
    }

    public function testWindowKeepsEmptyMonthsAtZeroAndTotalsStayAllTime(): void
    {
        $this->pedido('antigo@obsyrium.test', '52998224725', 'Antigo', 1, 'pago');

        $this->pdo->exec("UPDATE orders SET created_at = DATE_SUB(NOW(), INTERVAL 8 MONTH)");

        $resumo = (new DashboardService($this->pdo))->summary(3);

        $this->assertCount(3, $resumo['meses']);

        foreach ($resumo['meses'] as $mes) {
            $this->assertSame(0, $mes['pedidos']);
            $this->assertSame(0, $mes['faturamento']);
            $this->assertSame(Price::format(0), $mes['faturamento_label']);
        }

        $this->assertSame(1, $resumo['pedidos'], 'O total não é limitado pela janela do gráfico.');
        $this->assertGreaterThan(0, $resumo['faturamento']);
    }

    public function testStockAlertsUseAvailableStockAndIgnoreInactiveProducts(): void
    {
        $categoria = StorefrontFixtures::category($this->pdo, 'Camisetas', 'camisetas');

        StorefrontFixtures::product($this->pdo, [
            'name' => 'Camiseta Baixa',
            'slug' => 'camiseta-baixa',
            'category' => $categoria,
            'sizes' => ['P' => 2, 'M' => 0],
        ]);

        StorefrontFixtures::product($this->pdo, [
            'name' => 'Camiseta Fora',
            'slug' => 'camiseta-fora',
            'category' => $categoria,
            'sizes' => ['G' => 5],
            'active' => false,
        ]);

        $reservada = StorefrontFixtures::product($this->pdo, [
            'name' => 'Camiseta Reservada',
            'slug' => 'camiseta-reservada',
            'category' => $categoria,
            'sizes' => ['G' => 5],
        ]);

        $this->pdo->exec('UPDATE stock SET reserved = 4 WHERE variant_id IN (SELECT id FROM product_variants WHERE product_id = ' . $reservada . ')');

        $estoque = (new DashboardService($this->pdo))->summary()['estoque'];

        $this->assertSame(StockService::LOW_STOCK, $estoque['limite']);
        $this->assertSame(2, $estoque['baixo']['contagem'], 'Baixa (P=2) e reservada (5-4=1) contam; a inativa não.');
        $this->assertSame(1, $estoque['esgotados']['contagem']);
        $this->assertSame('Camiseta Reservada', $estoque['baixo']['itens'][0]['produto']);
        $this->assertSame(1, $estoque['baixo']['itens'][0]['disponivel']);
        $this->assertSame('M', $estoque['esgotados']['itens'][0]['tamanho']);
        $this->assertSame(0, $estoque['esgotados']['itens'][0]['disponivel']);
    }

    public function testDashboardPageShowsTheFormattedSummary(): void
    {
        $this->pedido('cliente@obsyrium.test', '52998224725', 'Cliente', 2, 'pago');

        $resumo = (new DashboardService($this->pdo))->summary();
        $cookie = $this->loginAsAdmin();

        $pagina = $this->request('GET', '/admin', [], [], $cookie);

        $this->assertSame(200, $pagina['status']);
        $this->assertStringContainsString($resumo['faturamento_label'], $pagina['body']);
        $this->assertStringContainsString('1 pedido', $pagina['body']);
    }

    private function pedido(
        string $email,
        string $cpf,
        string $nome,
        int $quantidade,
        string $status
    ): string {
        $usuario = Fixtures::user($this->pdo, $email, true, $cpf, $nome);
        $endereco = Fixtures::address($this->pdo, $usuario);

        Fixtures::cartItem($this->pdo, $usuario, $this->variantId, $quantidade);

        $servico = new OrderService($this->pdo);
        $pedido = $servico->place($usuario, $endereco);
        $numero = (string) $pedido['number'];

        if ($status === 'enviado' || $status === 'entregue') {
            $this->assertNull($servico->changeStatus($numero, 'pago'));
        }

        if ($status !== 'aguardando_pagamento') {
            $motivo = $status === 'cancelado' ? 'Pedido de teste' : '';

            $this->assertNull($servico->changeStatus($numero, $status, $motivo));
        }

        return $numero;
    }
}

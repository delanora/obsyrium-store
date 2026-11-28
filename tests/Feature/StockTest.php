<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Repositories\StockMovementRepository;
use App\Services\StockService;
use InvalidArgumentException;
use Tests\Support\Fixtures;
use Tests\Support\TestCase;

final class StockTest extends TestCase
{
    private StockService $estoque;

    private int $variantId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->estoque = new StockService($this->pdo);
        $this->variantId = Fixtures::product($this->pdo, 10)['variant_id'];
    }

    public function testAdjustmentChangesBalanceAndRecordsMovement(): void
    {
        $erro = $this->estoque->update($this->variantId, 12, 10, 'Inventário do mês', 'Felipe Delanora');

        $this->assertNull($erro);

        $movimento = $this->pdo->query('SELECT * FROM stock_movements ORDER BY id LIMIT 1')->fetch();

        $this->assertSame('ajuste', $movimento['type']);
        $this->assertSame(2, (int) $movimento['quantity_delta']);
        $this->assertSame(12, (int) $movimento['balance_after']);
        $this->assertSame('Inventário do mês', $movimento['reason']);
        $this->assertSame('loja', $movimento['actor']);
        $this->assertSame('Felipe Delanora', $movimento['actor_name']);
        $this->assertSame(12, $this->saldo());
    }

    public function testSameBalanceDoesNotRecordMovement(): void
    {
        $this->assertNull($this->estoque->update($this->variantId, 10, 10, 'Sem mudança', 'Felipe'));

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn());
    }

    public function testBalanceCannotGoBelowReserved(): void
    {
        $this->pdo->exec('UPDATE stock SET reserved = 3 WHERE variant_id = 1');

        $erro = $this->estoque->update($this->variantId, 2, 10, 'Inventário', 'Felipe');

        $this->assertNotNull($erro);
        $this->assertStringContainsString('reservada', $erro);
        $this->assertSame(10, $this->saldo());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn());
    }

    public function testNegativeAndAboveMaximumAreRejected(): void
    {
        $this->assertStringContainsString('negativo', (string) $this->estoque->update($this->variantId, -1, 10));

        $erro = $this->estoque->update($this->variantId, StockService::MAX_QUANTITY + 1, 10);

        $this->assertNotNull($erro);
        $this->assertStringContainsString('máximo', $erro);
        $this->assertSame(10, $this->saldo());
    }

    public function testStaleBalanceIsRejected(): void
    {
        $erro = $this->estoque->update($this->variantId, 12, 9, 'Inventário', 'Felipe');

        $this->assertSame('O saldo mudou enquanto você editava. Recarregue a página e tente de novo.', $erro);
        $this->assertSame(10, $this->saldo());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn());
    }

    public function testHistoryIsNewestFirstAndPaginated(): void
    {
        $repositorio = new StockMovementRepository($this->pdo);

        for ($indice = 1; $indice <= 25; $indice++) {
            $repositorio->record(
                $this->variantId,
                StockMovementRepository::ADJUSTMENT,
                1,
                10 + $indice,
                null,
                'Carga ' . $indice,
                'loja',
                'Felipe'
            );
        }

        $primeira = $repositorio->page(1);
        $segunda = $repositorio->page(2);
        $fora = $repositorio->page(999);

        $this->assertSame(25, $primeira['total']);
        $this->assertCount(20, $primeira['itens']);
        $this->assertSame(2, $primeira['paginas']);
        $this->assertSame(1, $primeira['inicio']);
        $this->assertSame(20, $primeira['fim']);
        $this->assertCount(5, $segunda['itens']);
        $this->assertSame(21, $segunda['inicio']);
        $this->assertSame(25, $segunda['fim']);
        $this->assertSame(2, $fora['pagina']);
        $this->assertSame('Carga 25', $primeira['itens'][0]['reason']);
        $this->assertSame('Carga 1', $segunda['itens'][4]['reason']);
    }

    public function testUnknownMovementTypeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new StockMovementRepository($this->pdo))->record(
            $this->variantId,
            'transferencia',
            1,
            11,
            null,
            'Teste'
        );
    }

    private function saldo(): int
    {
        return (int) $this->pdo
            ->query('SELECT quantity FROM stock WHERE variant_id = 1')
            ->fetchColumn();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\OrderService;
use App\Services\PaymentService;
use PDO;
use PDOException;
use Tests\Support\Fixtures;
use Tests\Support\TestCase;

final class PaymentSchemaTest extends TestCase
{
    /**
     * Tabelas financeiras na ordem em que podem ser apagadas (dependentes
     * primeiro). `payments` fica por último.
     */
    private const FINANCIAL_TABLES = [
        'payment_inconsistencies',
        'payment_transactions',
        'payment_refunds',
        'payment_attempts',
        'payments',
    ];

    private bool $rebuildLegacy = false;

    protected function tearDown(): void
    {
        if ($this->rebuildLegacy) {
            foreach (self::FINANCIAL_TABLES as $tabela) {
                $this->pdo->exec('DROP TABLE IF EXISTS ' . $tabela);
            }

            $this->pdo->exec(self::legacyPaymentsSql());
            $this->runFinancialMigrations();
            $this->rebuildLegacy = false;
        }

        parent::tearDown();
    }

    public function testSchemaTemTabelasColunasIndicesEChavesEstrangeiras(): void
    {
        $this->assertSame(
            ['payments', 'payment_attempts', 'payment_inconsistencies', 'payment_refunds', 'payment_transactions'],
            $this->tabelasFinanceiras()
        );

        $colunas = $this->colunas('payments');
        $this->assertContains('currency', $colunas);
        $this->assertContains('installments', $colunas);
        $this->assertContains('expires_at', $colunas);
        $this->assertContains('commercial_snapshot', $colunas);
        $this->assertContains('approved_order_id', $colunas);

        $this->assertSame('RESTRICT', $this->deleteRule('payments', 'payments_order_foreign'));
        $this->assertSame('RESTRICT', $this->deleteRule('payment_attempts', 'payment_attempts_payment_foreign'));
        $this->assertSame('RESTRICT', $this->deleteRule('payment_transactions', 'payment_transactions_payment_foreign'));
        $this->assertSame('RESTRICT', $this->deleteRule('payment_refunds', 'payment_refunds_payment_foreign'));

        $this->assertTrue($this->hasIndex('payments', 'payments_approved_order_unique'));
        $this->assertTrue($this->hasIndex('payment_attempts', 'payment_attempts_idempotency_unique'));
        $this->assertTrue($this->hasIndex('payment_attempts', 'payment_attempts_provider_unique'));
        $this->assertTrue($this->hasIndex('payment_refunds', 'payment_refunds_idempotency_unique'));
        $this->assertTrue($this->hasIndex('payment_refunds', 'payment_refunds_provider_unique'));
        $this->assertTrue($this->hasIndex('payment_inconsistencies', 'payment_inconsistencies_dedup_unique'));
        $this->assertTrue($this->hasIndex('payment_transactions', 'payment_transactions_payment_index'));
    }

    public function testAtualizacaoPreservaPagamentoLegado(): void
    {
        [$orderId] = $this->pedido();
        $this->rebuildLegacy = true;

        foreach (self::FINANCIAL_TABLES as $tabela) {
            $this->pdo->exec('DROP TABLE IF EXISTS ' . $tabela);
        }

        $this->pdo->exec(self::legacyPaymentsSql());

        $this->pdo->prepare(
            "INSERT INTO payments (order_id, provider, method, status, amount_cents, external_id)
             VALUES (:pedido, 'mercadopago', 'pix', 'pendente', 19800, 'LEGADO-1')"
        )->execute([':pedido' => $orderId]);

        $legadoId = (int) $this->pdo->lastInsertId();

        $this->runFinancialMigrations();

        $legado = $this->pdo->query('SELECT * FROM payments WHERE id = ' . $legadoId)->fetch();

        $this->assertSame(19800, (int) $legado['amount_cents']);
        $this->assertSame('LEGADO-1', $legado['external_id']);
        $this->assertSame('BRL', $legado['currency']);
        $this->assertSame(1, (int) $legado['installments']);
        $this->assertNull($legado['commercial_snapshot']);
        $this->assertNull($legado['approved_order_id']);
        $this->assertSame('RESTRICT', $this->deleteRule('payments', 'payments_order_foreign'));

        $this->assertSame(
            ['payments', 'payment_attempts', 'payment_inconsistencies', 'payment_refunds', 'payment_transactions'],
            $this->tabelasFinanceiras()
        );
    }

    public function testExclusaoDePedidoComCobrancaERecusada(): void
    {
        [$orderId, $numero] = $this->pedido();
        $cobranca = (new PaymentService($this->pdo))->open([
            'order_number' => $numero,
            'method' => 'card',
            'installments' => 1,
            'idempotency_key' => 'teste-cascata-' . bin2hex(random_bytes(6)),
        ])['charge'];

        try {
            $this->pdo->exec('DELETE FROM orders WHERE id = ' . $orderId);
            $this->fail('A exclusão em cascata deveria ter sido recusada.');
        } catch (PDOException $erro) {
            $this->assertSame('23000', $erro->getCode());
        }

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn());
        $this->assertSame((int) $cobranca['id'], (int) $this->pdo->query('SELECT id FROM payments')->fetchColumn());
    }

    private static function legacyPaymentsSql(): string
    {
        return "CREATE TABLE payments (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            order_id INT UNSIGNED NOT NULL,
            provider VARCHAR(30) NOT NULL,
            method VARCHAR(30) NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pendente',
            amount_cents INT UNSIGNED NOT NULL,
            external_id VARCHAR(120) NULL,
            paid_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY payments_external_unique (provider, external_id),
            KEY payments_order_index (order_id),
            CONSTRAINT payments_order_foreign FOREIGN KEY (order_id)
                REFERENCES orders (id) ON UPDATE CASCADE ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    }

    private function runFinancialMigrations(): void
    {
        $arquivos = glob(dirname(__DIR__, 2) . '/database/migrations/2026_12_07_0000*.php');
        sort($arquivos);

        foreach ($arquivos as $arquivo) {
            $migration = require $arquivo;
            $migration($this->pdo);
        }
    }

    /**
     * @return list<string>
     */
    private function tabelasFinanceiras(): array
    {
        $consulta = $this->pdo->prepare(
            "SELECT table_name
               FROM information_schema.tables
              WHERE table_schema = DATABASE()
                AND table_name LIKE 'payment%'
              ORDER BY table_name"
        );
        $consulta->execute();

        return array_map('strval', $consulta->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @return list<string>
     */
    private function colunas(string $tabela): array
    {
        $consulta = $this->pdo->prepare(
            'SELECT column_name FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = :tabela
              ORDER BY ordinal_position'
        );
        $consulta->execute([':tabela' => $tabela]);

        return array_map('strval', $consulta->fetchAll(PDO::FETCH_COLUMN));
    }

    private function deleteRule(string $tabela, string $constraint): string
    {
        $consulta = $this->pdo->prepare(
            'SELECT delete_rule FROM information_schema.referential_constraints
              WHERE constraint_schema = DATABASE()
                AND table_name = :tabela
                AND constraint_name = :constraint'
        );
        $consulta->execute([':tabela' => $tabela, ':constraint' => $constraint]);

        return (string) $consulta->fetchColumn();
    }

    private function hasIndex(string $tabela, string $indice): bool
    {
        $consulta = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.statistics
              WHERE table_schema = DATABASE() AND table_name = :tabela AND index_name = :indice'
        );
        $consulta->execute([':tabela' => $tabela, ':indice' => $indice]);

        return (int) $consulta->fetchColumn() > 0;
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function pedido(): array
    {
        $usuario = Fixtures::user($this->pdo);
        $endereco = Fixtures::address($this->pdo, $usuario);
        $variantId = Fixtures::product($this->pdo)['variant_id'];

        Fixtures::cartItem($this->pdo, $usuario, $variantId, 2);

        $pedido = (new OrderService($this->pdo))->place($usuario, $endereco);

        $this->assertArrayNotHasKey('error', $pedido);

        return [(int) $pedido['id'], (string) $pedido['number']];
    }
}
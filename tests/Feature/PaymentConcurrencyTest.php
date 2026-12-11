<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\OrderService;
use App\Services\PaymentRefundService;
use App\Services\PaymentService;
use PDOException;
use Tests\Support\Fixtures;
use Tests\Support\SecondConnection;
use Tests\Support\TestCase;

/**
 * Concorrência financeira com conexões reais ao MariaDB.
 *
 * A segunda conexão segura o bloqueio da cobrança e a conexão da operação
 * espera — com `innodb_lock_wait_timeout` curto, a espera vira erro
 * determinístico em vez de teste lento. O que se prova é a serialização: a
 * operação concorrente não lê um estado parcial nem passa por cima do
 * bloqueio.
 */
final class PaymentConcurrencyTest extends TestCase
{
    public function testAprovacaoConcorrenteEsperaOBloqueioDaCobranca(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero);
        $id = (int) $cobranca['id'];

        $bloqueio = SecondConnection::open(1);
        $bloqueio->beginTransaction();
        $bloqueio->query('SELECT id FROM payments WHERE id = ' . $id . ' FOR UPDATE')->fetchAll();

        $operacao = SecondConnection::open(1);
        $servico = new PaymentService($operacao);

        $resultado = $servico->approve($id, [
            'external_id' => 'MP-CONCORRENTE-1',
            'amount_cents' => 19800,
            'currency' => 'BRL',
        ]);

        $this->assertSame(PaymentService::LOCK_ERROR, $resultado['error']);
        $this->assertSame('pendente', (string) $this->pdo->query('SELECT status FROM payments WHERE id = ' . $id)->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE type = 'cobranca.aprovada'")->fetchColumn());

        $bloqueio->commit();

        $segunda = $servico->approve($id, [
            'external_id' => 'MP-CONCORRENTE-1',
            'amount_cents' => 19800,
            'currency' => 'BRL',
        ]);

        $this->assertArrayNotHasKey('error', $segunda);
        $this->assertSame('aprovado', $segunda['charge']['status']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE type = 'cobranca.aprovada'")->fetchColumn());
    }

    public function testLimiteDeReembolsoEsperaOBloqueioDaCobranca(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero);
        $id = (int) $cobranca['id'];

        $this->assertArrayNotHasKey('error', (new PaymentService($this->pdo))->approve($id, [
            'external_id' => 'MP-CONCORRENTE-REFUND',
            'amount_cents' => 19800,
            'currency' => 'BRL',
        ]));

        $bloqueio = SecondConnection::open(1);
        $bloqueio->beginTransaction();
        $bloqueio->query('SELECT id FROM payments WHERE id = ' . $id . ' FOR UPDATE')->fetchAll();

        $operacao = SecondConnection::open(1);
        $servico = new PaymentRefundService($operacao);

        $resultado = $servico->request($id, [
            'amount_cents' => 10000,
            'reason' => 'Reembolso concorrente',
            'idempotency_key' => 'concorrente-refund-' . bin2hex(random_bytes(5)),
        ]);

        $this->assertSame(PaymentRefundService::LOCK_ERROR, $resultado['error']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM payment_refunds')->fetchColumn());

        $bloqueio->commit();

        $segunda = $servico->request($id, [
            'amount_cents' => 10000,
            'reason' => 'Reembolso concorrente',
            'idempotency_key' => 'concorrente-refund-' . bin2hex(random_bytes(5)),
        ]);

        $this->assertArrayNotHasKey('error', $segunda);
        $this->assertSame(10000, (int) $segunda['refund']['amount_cents']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM payment_refunds')->fetchColumn());
    }

    public function testIndiceUnicoImpedeDuasCobrancasAprovadasNoMesmoPedido(): void
    {
        [$orderId, $numero] = $this->pedido();
        $primeira = $this->abrir($numero);

        $this->assertArrayNotHasKey('error', (new PaymentService($this->pdo))->approve((int) $primeira['id'], [
            'external_id' => 'MP-UNICA-1',
            'amount_cents' => 19800,
            'currency' => 'BRL',
        ]));

        $segundaId = $this->inserirCobrancaPendente($orderId);

        try {
            $this->pdo->exec(
                "UPDATE payments SET status = 'aprovado', approved_order_id = {$orderId} WHERE id = {$segundaId}"
            );
            $this->fail('O índice único deveria ter recusado a segunda aprovação.');
        } catch (PDOException $erro) {
            $this->assertSame('23000', $erro->getCode());
        }

        $this->assertSame('pendente', (string) $this->pdo->query('SELECT status FROM payments WHERE id = ' . $segundaId)->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM payments WHERE status = 'aprovado'")->fetchColumn());
    }

    public function testSolicitacoesSequenciaisNaoPassamDoValorAprovado(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero);
        $id = (int) $cobranca['id'];

        (new PaymentService($this->pdo))->approve($id, [
            'external_id' => 'MP-SOMA-1',
            'amount_cents' => 19800,
            'currency' => 'BRL',
        ]);

        $reembolsos = new PaymentRefundService($this->pdo);

        $this->assertArrayNotHasKey('error', $reembolsos->request($id, [
            'amount_cents' => 12000,
            'reason' => 'Primeira devolução',
            'idempotency_key' => 'soma-refund-1-' . bin2hex(random_bytes(5)),
        ]));

        $excedente = $reembolsos->request($id, [
            'amount_cents' => 8000,
            'reason' => 'Segunda devolução',
            'idempotency_key' => 'soma-refund-2-' . bin2hex(random_bytes(5)),
        ]);

        $this->assertSame(PaymentRefundService::EXCEEDS_APPROVED, $excedente['error']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM payment_refunds')->fetchColumn());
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

    /**
     * @return array<string, mixed>
     */
    private function abrir(string $numero): array
    {
        $resultado = (new PaymentService($this->pdo))->open([
            'order_number' => $numero,
            'method' => 'card',
            'installments' => 1,
            'idempotency_key' => 'concorrencia-' . bin2hex(random_bytes(6)),
        ]);

        $this->assertArrayNotHasKey('error', $resultado);

        return $resultado['charge'];
    }

    private function inserirCobrancaPendente(int $orderId): int
    {
        $this->pdo->prepare(
            "INSERT INTO payments (order_id, provider, method, status, amount_cents, currency, installments)
             VALUES (:pedido, 'mercadopago', 'card', 'pendente', 19800, 'BRL', 1)"
        )->execute([':pedido' => $orderId]);

        return (int) $this->pdo->lastInsertId();
    }
}
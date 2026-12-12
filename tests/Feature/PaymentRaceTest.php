<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\OrderService;
use App\Services\PaymentRefundService;
use App\Services\PaymentService;
use Tests\Support\Fixtures;
use Tests\Support\TestCase;

/**
 * Corridas financeiras em processos separados, com barreira determinística:
 * os dois processos abrem a transação, fazem as leituras anteriores e só então
 * disputam a trava do pedido. Não é espera por timeout — é a corrida de
 * verdade, com conexões reais ao MariaDB.
 *
 * Cobre as invariantes críticas da revisão: uma cobrança por pedido, uma
 * aprovação por pedido e uma única transição para `reembolsado` quando duas
 * confirmações parciais somam o valor aprovado.
 */
final class PaymentRaceTest extends TestCase
{
    public function testDuasCobrancasSimultaneasComChavesDistintasCriamUmaSo(): void
    {
        $this->exigirProcessos();

        $pasta = $this->pasta();
        $processos = [];

        try {
            [, $numero] = $this->pedido();

            $processos[] = $this->iniciar($pasta, 'open', [
                'order_number' => $numero,
                'method' => 'card',
                'installments' => 1,
                'idempotency_key' => 'corrida-a-' . bin2hex(random_bytes(6)),
            ], 'a');
            $processos[] = $this->iniciar($pasta, 'open', [
                'order_number' => $numero,
                'method' => 'card',
                'installments' => 1,
                'idempotency_key' => 'corrida-b-' . bin2hex(random_bytes(6)),
            ], 'b');

            $this->soltar($processos, $pasta);
            $resultados = $this->colher($processos);

            $sucessos = array_values(array_filter(
                $resultados,
                static fn (array $dados): bool => isset($dados['result']['charge']['id'])
            ));
            $falhas = array_values(array_filter(
                $resultados,
                static fn (array $dados): bool => !isset($dados['result']['charge']['id'])
            ));

            $this->assertCount(1, $sucessos, 'Só uma cobrança pode nascer para o pedido.');
            $this->assertCount(1, $falhas);
            $this->assertSame(PaymentService::CHARGE_EXISTS, $falhas[0]['result']['error'] ?? null);
            $this->assertSame(1, $this->contar('payments'));
            $this->assertSame(1, $this->contar('payment_attempts'));
            $this->assertSame(1, $this->contar('payment_transactions'));
        } finally {
            $this->limpar($pasta, $processos);
        }
    }

    public function testAprovacoesConcorrentesDeCobrancasDiferentesAprovamUmaSo(): void
    {
        $this->exigirProcessos();

        $pasta = $this->pasta();
        $processos = [];

        try {
            [$orderId, $numero] = $this->pedido();
            $primeira = (new PaymentService($this->pdo))->open([
                'order_number' => $numero,
                'method' => 'card',
                'installments' => 1,
                'idempotency_key' => 'corrida-aprova-a-' . bin2hex(random_bytes(6)),
            ])['charge'];

            $segundaId = $this->inserirCobrancaPendente($orderId);

            $processos[] = $this->iniciar($pasta, 'approve', [
                'charge_id' => (int) $primeira['id'],
                'external_id' => 'MP-CORRIDA-A',
                'amount_cents' => 19800,
                'currency' => 'BRL',
            ], 'a');
            $processos[] = $this->iniciar($pasta, 'approve', [
                'charge_id' => $segundaId,
                'external_id' => 'MP-CORRIDA-B',
                'amount_cents' => 19800,
                'currency' => 'BRL',
            ], 'b');

            $this->soltar($processos, $pasta);
            $resultados = $this->colher($processos);

            $sucessos = array_values(array_filter(
                $resultados,
                static fn (array $dados): bool => isset($dados['result']['charge']['id'])
            ));
            $falhas = array_values(array_filter(
                $resultados,
                static fn (array $dados): bool => !isset($dados['result']['charge']['id'])
            ));

            $this->assertCount(1, $sucessos, 'Só uma cobrança do pedido pode ser aprovada.');
            $this->assertCount(1, $falhas);
            $this->assertSame(PaymentService::DUPLICATE_CHARGE, $falhas[0]['result']['error'] ?? null);
            $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM payments WHERE status = 'aprovado'")->fetchColumn());
            $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM payment_inconsistencies WHERE kind = 'cobranca_duplicada'")->fetchColumn());
            $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE type = 'cobranca.aprovada'")->fetchColumn());
        } finally {
            $this->limpar($pasta, $processos);
        }
    }

    public function testConfirmacoesConcorrentesDeReembolsoParcialTransicionamUmaVez(): void
    {
        $this->exigirProcessos();

        $pasta = $this->pasta();
        $processos = [];

        try {
            [$orderId, $numero] = $this->pedido();
            $cobranca = (new PaymentService($this->pdo))->open([
                'order_number' => $numero,
                'method' => 'card',
                'installments' => 1,
                'idempotency_key' => 'corrida-refund-' . bin2hex(random_bytes(6)),
            ])['charge'];
            $chargeId = (int) $cobranca['id'];

            $this->assertArrayNotHasKey('error', (new PaymentService($this->pdo))->approve($chargeId, [
                'external_id' => 'MP-CORRIDA-REFUND',
                'amount_cents' => 19800,
                'currency' => 'BRL',
            ]));

            $servico = new PaymentRefundService($this->pdo);
            $primeiro = $servico->request($chargeId, [
                'amount_cents' => 10000,
                'reason' => 'Primeira parte',
                'idempotency_key' => 'corrida-refund-1-' . bin2hex(random_bytes(5)),
            ]);
            $segundo = $servico->request($chargeId, [
                'amount_cents' => 9800,
                'reason' => 'Segunda parte',
                'idempotency_key' => 'corrida-refund-2-' . bin2hex(random_bytes(5)),
            ]);

            $processos[] = $this->iniciar($pasta, 'confirm', [
                'refund_id' => (int) $primeiro['refund']['id'],
                'external_id' => 'MP-PARTE-1',
                'amount_cents' => 10000,
                'currency' => 'BRL',
            ], 'a');
            $processos[] = $this->iniciar($pasta, 'confirm', [
                'refund_id' => (int) $segundo['refund']['id'],
                'external_id' => 'MP-PARTE-2',
                'amount_cents' => 9800,
                'currency' => 'BRL',
            ], 'b');

            $this->soltar($processos, $pasta);
            $resultados = $this->colher($processos);

            foreach ($resultados as $dados) {
                $this->assertSame('confirmado', $dados['result']['refund']['status'] ?? null);
            }

            $final = (new PaymentService($this->pdo))->charge($chargeId);

            $this->assertSame('reembolsado', $final['status']);
            $this->assertSame($orderId, (int) $final['approved_order_id']);
            $this->assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM payment_refunds WHERE status = 'confirmado'")->fetchColumn());
            $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE type = 'cobranca.reembolsada'")->fetchColumn());
        } finally {
            $this->limpar($pasta, $processos);
        }
    }

    public function testProcessamentosSimultaneosPromovemUmaVezSo(): void
    {
        $this->exigirProcessos();

        $pasta = $this->pasta();
        $processos = [];

        try {
            [, $numero] = $this->pedido();
            $cobranca = (new PaymentService($this->pdo))->open([
                'order_number' => $numero,
                'method' => 'card',
                'installments' => 1,
                'idempotency_key' => 'corrida-inicio-' . bin2hex(random_bytes(6)),
            ])['charge'];
            $chargeId = (int) $cobranca['id'];

            $processos[] = $this->iniciar($pasta, 'start', ['charge_id' => $chargeId], 'a');
            $processos[] = $this->iniciar($pasta, 'start', ['charge_id' => $chargeId], 'b');

            $this->soltar($processos, $pasta);
            $resultados = $this->colher($processos);

            $replays = array_filter(
                $resultados,
                static fn (array $dados): bool => ($dados['result']['replayed'] ?? null) === true
            );
            $novos = array_filter(
                $resultados,
                static fn (array $dados): bool => ($dados['result']['replayed'] ?? null) === false
            );

            $this->assertCount(1, $novos, 'Só uma chamada pode iniciar o processamento.');
            $this->assertCount(1, $replays, 'A outra chamada precisa ser replay.');
            $this->assertSame('processando', (new PaymentService($this->pdo))->charge($chargeId)['status']);
            $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE type = 'cobranca.processando'")->fetchColumn());
            $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM payment_attempts WHERE status = 'processando'")->fetchColumn());
        } finally {
            $this->limpar($pasta, $processos);
        }
    }

    private function exigirProcessos(): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open indisponível neste PHP.');
        }
    }

    private function pasta(): string
    {
        $pasta = sys_get_temp_dir() . '/obsyrium-pagamento-' . bin2hex(random_bytes(6));

        $this->assertTrue(mkdir($pasta, 0700), 'Não foi possível criar a pasta temporária do teste.');

        return $pasta;
    }

    /**
     * @param array<string, mixed> $dados
     *
     * @return array{0: resource, 1: string}
     */
    private function iniciar(string $pasta, string $acao, array $dados, string $nome): array
    {
        $worker = dirname(__DIR__) . '/Support/payment-worker.php';
        $saida = $pasta . '/' . $nome . '.json';
        $descritores = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $saida . '.log', 'a'],
            2 => ['file', $saida . '.log', 'a'],
        ];

        $processo = proc_open(
            [
                PHP_BINARY,
                $worker,
                $acao,
                $pasta,
                $pasta . '/largada',
                $saida,
                json_encode($dados, JSON_UNESCAPED_UNICODE),
            ],
            $descritores,
            $tubos
        );

        $this->assertIsResource($processo, 'Não foi possível abrir o processo de pagamento.');

        return [$processo, $saida];
    }

    /**
     * Libera os dois processos só depois que ambos chegaram à trava do pedido.
     *
     * @param list<array{0: resource, 1: string}> $processos
     */
    private function soltar(array $processos, string $pasta): void
    {
        $limite = microtime(true) + 15;

        foreach ($processos as [, $saida]) {
            while (!is_file($saida . '.ready') && microtime(true) < $limite) {
                usleep(5000);
            }

            $this->assertFileExists($saida . '.ready', 'O processo não ficou pronto. ' . $this->log($saida));
        }

        file_put_contents($pasta . '/largada', 'vai');

        $limite = microtime(true) + 15;

        while (count(glob($pasta . '/chegou-*') ?: []) < 2 && microtime(true) < $limite) {
            usleep(5000);
        }

        $this->assertCount(
            2,
            glob($pasta . '/chegou-*') ?: [],
            'Os dois processos precisam estar dentro da transação antes da trava do pedido. ' . $this->log($processos[0][1])
        );

        file_put_contents($pasta . '/liberar', '1');
    }

    /**
     * @param list<array{0: resource, 1: string}> $processos
     *
     * @return list<array<string, mixed>>
     */
    private function colher(array $processos): array
    {
        $resultados = [];

        foreach ($processos as [$processo, $saida]) {
            $codigo = proc_close($processo);

            $this->assertSame(0, $codigo, 'O processo de pagamento terminou com erro. ' . $this->log($saida));

            $conteudo = (string) @file_get_contents($saida);

            $this->assertNotSame('', $conteudo, 'Processo sem resultado. ' . $this->log($saida));

            $dados = json_decode($conteudo, true);

            $this->assertIsArray($dados, 'Resultado inválido: ' . $conteudo);
            $this->assertArrayNotHasKey('exception', $dados, 'O processo lançou exceção: ' . (string) ($dados['exception'] ?? ''));

            $resultados[] = $dados;
        }

        return $resultados;
    }

    private function log(string $saida): string
    {
        $arquivo = $saida . '.log';

        return is_file($arquivo) ? 'Log: ' . trim((string) file_get_contents($arquivo)) : '';
    }

    /**
     * @param list<array{0: resource, 1: string}> $processos
     */
    private function limpar(string $pasta, array $processos): void
    {
        foreach ($processos as [$processo]) {
            if (is_resource($processo)) {
                proc_terminate($processo);
                proc_close($processo);
            }
        }

        foreach (glob($pasta . '/*') ?: [] as $arquivo) {
            @unlink($arquivo);
        }

        @rmdir($pasta);
    }

    private function inserirCobrancaPendente(int $orderId): int
    {
        $this->pdo->prepare(
            "INSERT INTO payments (order_id, provider, method, status, amount_cents, currency, installments)
             VALUES (:pedido, 'mercadopago', 'card', 'pendente', 19800, 'BRL', 1)"
        )->execute([':pedido' => $orderId]);

        return (int) $this->pdo->lastInsertId();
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

    private function contar(string $tabela): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $tabela)->fetchColumn();
    }
}

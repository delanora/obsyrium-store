<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CouponService;
use Tests\Support\Database;
use Tests\Support\Fixtures;
use Tests\Support\TestCase;

/**
 * Dois clientes compram a última peça ao mesmo tempo, em processos separados.
 * Só um pedido pode fechar e o estoque não pode ficar negativo nem receber duas
 * baixas. O teste repete a corrida algumas vezes para não depender do azar de
 * um escalonamento específico.
 */
final class ConcurrentCheckoutTest extends TestCase
{
    private const RODADAS = 3;

    public function testOnlyOneCheckoutClosesForTheLastItem(): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open indisponível neste PHP.');
        }

        $worker = dirname(__DIR__) . '/Support/checkout-worker.php';
        $pasta = sys_get_temp_dir() . '/obsyrium-checkout-' . bin2hex(random_bytes(6));

        $this->assertTrue(mkdir($pasta, 0700), 'Não foi possível criar a pasta temporária do teste.');

        try {
            for ($rodada = 1; $rodada <= self::RODADAS; $rodada++) {
                $this->corrida($worker, $pasta, $rodada);
            }
        } finally {
            $this->limparPasta($pasta);
        }
    }

    private function corrida(string $worker, string $pasta, int $rodada): void
    {
        Database::resetData();

        $primeiro = Fixtures::user($this->pdo, 'primeiro@obsyrium.test', cpf: '52998224725', name: 'Cliente Um');
        $segundo = Fixtures::user($this->pdo, 'segundo@obsyrium.test', cpf: '11144477735', name: 'Cliente Dois');

        $enderecoPrimeiro = Fixtures::address($this->pdo, $primeiro);
        $enderecoSegundo = Fixtures::address($this->pdo, $segundo);

        $variantId = Fixtures::product($this->pdo, 1)['variant_id'];

        Fixtures::cartItem($this->pdo, $primeiro, $variantId, 1);
        Fixtures::cartItem($this->pdo, $segundo, $variantId, 1);

        $largada = $pasta . '/largada-' . $rodada;
        $saidaPrimeiro = $pasta . '/primeiro-' . $rodada . '.json';
        $saidaSegundo = $pasta . '/segundo-' . $rodada . '.json';

        $processoPrimeiro = $this->abrirWorker($worker, $primeiro, $enderecoPrimeiro, $largada, $saidaPrimeiro);
        $processoSegundo = $this->abrirWorker($worker, $segundo, $enderecoSegundo, $largada, $saidaSegundo);

        $limite = microtime(true) + 15;

        while (
            (!is_file($saidaPrimeiro . '.ready') || !is_file($saidaSegundo . '.ready'))
            && microtime(true) < $limite
        ) {
            usleep(5000);
        }

        $this->assertFileExists($saidaPrimeiro . '.ready', 'O primeiro checkout não ficou pronto. ' . $this->log($saidaPrimeiro));
        $this->assertFileExists($saidaSegundo . '.ready', 'O segundo checkout não ficou pronto. ' . $this->log($saidaSegundo));

        file_put_contents($largada, 'vai');

        $this->fecharWorker($processoPrimeiro, $saidaPrimeiro);
        $this->fecharWorker($processoSegundo, $saidaSegundo);

        $resultados = [
            $this->resultado($saidaPrimeiro, $rodada),
            $this->resultado($saidaSegundo, $rodada),
        ];

        $sucessos = array_values(array_filter(
            $resultados,
            static fn (array $dados): bool => isset($dados['result']['number'])
        ));

        $falhas = array_values(array_filter(
            $resultados,
            static fn (array $dados): bool => !isset($dados['result']['number'])
        ));

        $this->assertCount(1, $sucessos, sprintf('Rodada %d: deveria fechar exatamente um pedido.', $rodada));
        $this->assertCount(1, $falhas, sprintf('Rodada %d: o outro checkout deveria falhar.', $rodada));
        $this->assertTrue(
            isset($falhas[0]['result']['error']) || isset($falhas[0]['exception']),
            sprintf('Rodada %d: a falha veio vazia: %s', $rodada, json_encode($falhas[0]))
        );

        $motivo = (string) ($falhas[0]['result']['error'] ?? $falhas[0]['exception']);

        $this->assertMatchesRegularExpression(
            '/esgotou|estoque mudou|Restam?/',
            $motivo,
            sprintf('Rodada %d: a falha deveria ser de estoque, veio: %s', $rodada, $motivo)
        );

        $this->assertSame(1, $this->contar('orders'), sprintf('Rodada %d: mais de um pedido fechou.', $rodada));
        $this->assertSame(1, $this->contar('order_items'));
        $this->assertSame(0, $this->saldo());
        $this->assertSame(1, $this->contar('stock_movements'));

        $movimento = $this->pdo->query('SELECT * FROM stock_movements LIMIT 1')->fetch();

        $this->assertSame('venda', $movimento['type']);
        $this->assertSame(-1, (int) $movimento['quantity_delta']);
        $this->assertSame(0, (int) $movimento['balance_after']);

        // O carrinho do vencedor fica vazio; o do perdedor continua com a peça.
        $comprador = (int) $this->pdo->query('SELECT user_id FROM orders LIMIT 1')->fetchColumn();
        $this->assertContains($comprador, [$primeiro, $segundo]);
        $this->assertSame(0, $this->contarCarrinho($comprador));
        $this->assertSame(1, $this->contarCarrinho($comprador === $primeiro ? $segundo : $primeiro));
    }

    public function testOnlyOneCheckoutRedeemsTheLastCouponUse(): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open indisponível neste PHP.');
        }

        $worker = dirname(__DIR__) . '/Support/checkout-worker.php';
        $pasta = sys_get_temp_dir() . '/obsyrium-cupom-' . bin2hex(random_bytes(6));

        $this->assertTrue(mkdir($pasta, 0700), 'Não foi possível criar a pasta temporária do teste.');

        try {
            Database::resetData();

            $primeiro = Fixtures::user($this->pdo, 'primeiro@obsyrium.test', cpf: '52998224725', name: 'Cliente Um');
            $segundo = Fixtures::user($this->pdo, 'segundo@obsyrium.test', cpf: '11144477735', name: 'Cliente Dois');

            $enderecoPrimeiro = Fixtures::address($this->pdo, $primeiro);
            $enderecoSegundo = Fixtures::address($this->pdo, $segundo);

            // Produtos e variantes diferentes, com estoques independentes: o
            // estoque de um não trava a linha do outro, então o cupom é o único
            // recurso disputado pelos dois checkouts.
            $variantePrimeiro = Fixtures::product($this->pdo, 5, 9900, true, '1')['variant_id'];
            $varianteSegundo = Fixtures::product($this->pdo, 5, 8900, true, '2')['variant_id'];

            $this->assertNotSame($variantePrimeiro, $varianteSegundo);

            Fixtures::cartItem($this->pdo, $primeiro, $variantePrimeiro, 1);
            Fixtures::cartItem($this->pdo, $segundo, $varianteSegundo, 1);

            (new CouponService($this->pdo))->create([
                'code' => 'UNICO',
                'kind' => 'percent',
                'value' => '10',
                'max_uses' => '1',
            ]);

            $largada = $pasta . '/largada';
            $saidaPrimeiro = $pasta . '/primeiro.json';
            $saidaSegundo = $pasta . '/segundo.json';

            $processoPrimeiro = $this->abrirWorker($worker, $primeiro, $enderecoPrimeiro, $largada, $saidaPrimeiro, 'UNICO', $pasta);
            $processoSegundo = $this->abrirWorker($worker, $segundo, $enderecoSegundo, $largada, $saidaSegundo, 'UNICO', $pasta);

            $limite = microtime(true) + 15;

            while (
                (!is_file($saidaPrimeiro . '.ready') || !is_file($saidaSegundo . '.ready'))
                && microtime(true) < $limite
            ) {
                usleep(5000);
            }

            $this->assertFileExists($saidaPrimeiro . '.ready', 'O primeiro checkout não ficou pronto. ' . $this->log($saidaPrimeiro));
            $this->assertFileExists($saidaSegundo . '.ready', 'O segundo checkout não ficou pronto. ' . $this->log($saidaSegundo));

            file_put_contents($largada, 'vai');

            // Cada checkout avisa quando chega à leitura travada do cupom, já
            // dentro da própria transação; só então os dois seguem juntos.
            $this->esperarChegada($pasta, 2);
            file_put_contents($pasta . '/liberar', '1');

            $this->fecharWorker($processoPrimeiro, $saidaPrimeiro);
            $this->fecharWorker($processoSegundo, $saidaSegundo);

            $resultados = [
                $this->resultado($saidaPrimeiro, 1),
                $this->resultado($saidaSegundo, 1),
            ];

            $sucessos = array_values(array_filter(
                $resultados,
                static fn (array $dados): bool => isset($dados['result']['number'])
            ));

            $falhas = array_values(array_filter(
                $resultados,
                static fn (array $dados): bool => !isset($dados['result']['number'])
            ));

            $this->assertCount(1, $sucessos, 'Só um pedido pode usar o último uso do cupom.');
            $this->assertCount(1, $falhas);
            $this->assertStringContainsString(
                'número máximo',
                (string) ($falhas[0]['result']['error'] ?? $falhas[0]['exception'] ?? ''),
                'A falha do perdedor precisa ser a do limite de usos do cupom.'
            );

            $this->assertSame(1, $this->contar('orders'));
            $this->assertSame(1, $this->contar('coupon_redemptions'));
            $this->assertSame(1, $this->contar('stock_movements'));

            $comprador = (int) $this->pdo->query('SELECT user_id FROM orders LIMIT 1')->fetchColumn();
            $rejeitado = $comprador === $primeiro ? $segundo : $primeiro;
            $varianteComprada = $comprador === $primeiro ? $variantePrimeiro : $varianteSegundo;
            $varianteIntacta = $comprador === $primeiro ? $varianteSegundo : $variantePrimeiro;

            $this->assertContains($comprador, [$primeiro, $segundo]);
            $this->assertSame(4, $this->saldoDe($varianteComprada), 'Só a peça vendida sai do estoque.');
            $this->assertSame(5, $this->saldoDe($varianteIntacta), 'O estoque de quem foi recusado não pode ser tocado.');
            $this->assertSame(0, $this->contarCarrinho($comprador));
            $this->assertSame(1, $this->contarCarrinho($rejeitado), 'O carrinho de quem foi recusado fica intacto.');
        } finally {
            $this->limparPasta($pasta);
        }
    }

    /**
     * Espera os processos chegarem à leitura travada do cupom.
     */
    private function esperarChegada(string $pasta, int $quantidade): void
    {
        $limite = microtime(true) + 15;

        while (count(glob($pasta . '/chegou-*') ?: []) < $quantidade && microtime(true) < $limite) {
            usleep(5000);
        }

        $this->assertCount(
            $quantidade,
            glob($pasta . '/chegou-*') ?: [],
            'Os dois checkouts precisam estar dentro da transação antes de o cupom ser travado.'
        );
    }

    private function saldoDe(int $variantId): int
    {
        $consulta = $this->pdo->prepare('SELECT quantity FROM stock WHERE variant_id = :variant');
        $consulta->execute([':variant' => $variantId]);

        return (int) $consulta->fetchColumn();
    }

    /**
     * @return resource
     */
    private function abrirWorker(
        string $worker,
        int $usuario,
        int $endereco,
        string $largada,
        string $saida,
        string $cupom = '',
        string $barreira = ''
    ) {
        $descritores = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $saida . '.log', 'a'],
            2 => ['file', $saida . '.log', 'a'],
        ];

        $processo = proc_open(
            [PHP_BINARY, $worker, (string) $usuario, (string) $endereco, $largada, $saida, $cupom, $barreira],
            $descritores,
            $tubos
        );

        $this->assertIsResource($processo, 'Não foi possível abrir o processo do checkout.');

        return $processo;
    }

    /**
     * @param resource $processo
     */
    private function fecharWorker($processo, string $saida): void
    {
        $codigo = proc_close($processo);

        $this->assertSame(0, $codigo, 'O processo do checkout terminou com erro. ' . $this->log($saida));
    }

    /**
     * @return array<string, mixed>
     */
    private function resultado(string $arquivo, int $rodada): array
    {
        $conteudo = (string) @file_get_contents($arquivo);

        $this->assertNotSame('', $conteudo, sprintf('Rodada %d: checkout sem resultado. %s', $rodada, $this->log($arquivo)));

        $dados = json_decode($conteudo, true);

        $this->assertIsArray($dados, sprintf('Rodada %d: resultado inválido: %s', $rodada, $conteudo));

        return $dados;
    }

    private function log(string $arquivo): string
    {
        $caminho = $arquivo !== '' ? $arquivo . '.log' : '';

        if ($caminho === '' || !is_file($caminho)) {
            return '';
        }

        return 'Log: ' . trim((string) file_get_contents($caminho));
    }

    private function contar(string $tabela): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $tabela)->fetchColumn();
    }

    private function saldo(): int
    {
        return (int) $this->pdo->query('SELECT quantity FROM stock WHERE variant_id = 1')->fetchColumn();
    }

    private function contarCarrinho(int $userId): int
    {
        $consulta = $this->pdo->prepare(
            'SELECT COUNT(*)
               FROM cart_items ci
               INNER JOIN carts c ON c.id = ci.cart_id
              WHERE c.user_id = :user'
        );

        $consulta->execute([':user' => $userId]);

        return (int) $consulta->fetchColumn();
    }

    private function limparPasta(string $pasta): void
    {
        foreach (glob($pasta . '/*') ?: [] as $arquivo) {
            @unlink($arquivo);
        }

        @rmdir($pasta);
    }
}

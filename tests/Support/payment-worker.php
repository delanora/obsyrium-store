<?php

declare(strict_types=1);

/*
 * Processo usado pelos testes de corrida financeira.
 *
 * Espera o arquivo de largada, executa uma operação do domínio de pagamentos
 * numa conexão própria e grava o resultado em JSON. A conexão `BarrierPdo`
 * para na primeira leitura travada de `orders` dentro da transação e avisa o
 * teste, que só libera as duas operações quando ambas já estão com a transação
 * aberta e as leituras anteriores feitas — a corrida que interessa.
 *
 * Uso: php payment-worker.php <ação> <pasta-da-barreira> <arquivo-de-largada> <arquivo-de-saída> <json>
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use App\Services\PaymentRefundService;
use App\Services\PaymentService;
use Config\Env;
use Tests\Support\BarrierPdo;
use Tests\Support\Database;

Env::load(dirname(__DIR__, 2) . '/.env');

$acao = (string) ($argv[1] ?? '');
$barreira = (string) ($argv[2] ?? '');
$largada = (string) ($argv[3] ?? '');
$saida = (string) ($argv[4] ?? '');
$dados = json_decode((string) ($argv[5] ?? ''), true);
$dados = is_array($dados) ? $dados : [];

$registrar = static function (array $resultado) use ($saida): void {
    file_put_contents($saida, json_encode($resultado, JSON_UNESCAPED_UNICODE));
};

try {
    $pdo = $barreira === '' ? Database::pdo() : BarrierPdo::forTestDatabase($barreira, 'orders');
} catch (Throwable $erro) {
    $registrar(['exception' => $erro->getMessage()]);
    exit(1);
}

file_put_contents($saida . '.ready', '1');

$limite = microtime(true) + 10;

while (!is_file($largada)) {
    if (microtime(true) > $limite) {
        $registrar(['exception' => 'Tempo esgotado esperando a largada.']);
        exit(1);
    }

    usleep(1000);
}

try {
    $resultado = match ($acao) {
        'open' => (new PaymentService($pdo))->open($dados),
        'approve' => (new PaymentService($pdo))->approve((int) ($dados['charge_id'] ?? 0), $dados),
        'start' => (new PaymentService($pdo))->startProcessing((int) ($dados['charge_id'] ?? 0), $dados),
        'confirm' => (new PaymentRefundService($pdo))->confirm((int) ($dados['refund_id'] ?? 0), $dados),
        default => ['error' => 'Ação desconhecida.'],
    };

    $registrar(['result' => $resultado]);
} catch (Throwable $erro) {
    $registrar(['exception' => $erro->getMessage()]);
}

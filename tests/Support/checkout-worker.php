<?php

declare(strict_types=1);

/*
 * Processo usado pelo teste de checkout concorrente.
 *
 * Espera o arquivo de largada para começar junto com o outro processo e grava
 * o resultado em JSON. Cada processo abre a própria conexão PDO: o teste roda
 * dois checkouts em paralelo, sem compartilhar transação.
 *
 * Uso: php checkout-worker.php <user_id> <address_id> <arquivo-de-largada> <arquivo-de-saída> [cupom] [pasta-de-sincronização]
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use App\Services\OrderService;
use Config\Env;
use Tests\Support\BarrierPdo;
use Tests\Support\Database;

Env::load(dirname(__DIR__, 2) . '/.env');

$usuario = (int) ($argv[1] ?? 0);
$endereco = (int) ($argv[2] ?? 0);
$largada = (string) ($argv[3] ?? '');
$saida = (string) ($argv[4] ?? '');
$cupom = (string) ($argv[5] ?? '');
$barreira = (string) ($argv[6] ?? '');

$registrar = static function (array $dados) use ($saida): void {
    file_put_contents($saida, json_encode($dados, JSON_UNESCAPED_UNICODE));
};

try {
    $pdo = $barreira === '' ? Database::pdo() : BarrierPdo::forTestDatabase($barreira);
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
    $resultado = (new OrderService($pdo))->place($usuario, $endereco, '', $cupom);
    $registrar(['result' => $resultado]);
} catch (Throwable $erro) {
    $registrar(['exception' => $erro->getMessage()]);
}

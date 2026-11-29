<?php

declare(strict_types=1);

/*
 * Confere se um arquivo de ambiente está pronto para produção.
 *
 *   php bin/check-env.php
 *   php bin/check-env.php --env=/var/www/html/obsyrium-store/.env
 *
 * Roda antes de cada deploy. Sai com 1 se algum item obrigatório falhar e com 0
 * quando o ambiente passou (avisos não derrubam o comando).
 */

use App\Support\Crypto;
use Config\Env;

require dirname(__DIR__) . '/vendor/autoload.php';

$opcoes = getopt('', ['env::']);
$arquivo = is_string($opcoes['env'] ?? null) && $opcoes['env'] !== ''
    ? $opcoes['env']
    : dirname(__DIR__) . '/.env';

if (!is_file($arquivo)) {
    fwrite(STDERR, 'Arquivo de ambiente não encontrado: ' . $arquivo . PHP_EOL);
    exit(1);
}

Env::load($arquivo);

$falhas = 0;
$avisos = 0;

$checar = static function (bool $ok, string $mensagem, string $detalhe = '') use (&$falhas): void {
    if ($ok) {
        fwrite(STDOUT, '  ok    ' . $mensagem . PHP_EOL);

        return;
    }

    $falhas++;
    fwrite(STDOUT, '  FALHA ' . $mensagem . ($detalhe !== '' ? ' — ' . $detalhe : '') . PHP_EOL);
};

$avisar = static function (bool $ok, string $mensagem) use (&$avisos): void {
    if ($ok) {
        fwrite(STDOUT, '  ok    ' . $mensagem . PHP_EOL);

        return;
    }

    $avisos++;
    fwrite(STDOUT, '  aviso ' . $mensagem . PHP_EOL);
};

$valor = static fn (string $chave): string => (string) Env::get($chave, '');

$app = $valor('APP_ENV');
$url = $valor('APP_URL');
$chave = $valor('APP_KEY');
$indice = $valor('APP_INDEX_KEY');

fwrite(STDOUT, 'Ambiente: ' . $arquivo . PHP_EOL);

$checar($app === 'production', 'APP_ENV=production', 'valor atual: ' . ($app !== '' ? $app : '(vazio)'));
$checar(!Env::bool('APP_DEBUG', false), 'APP_DEBUG desligado');
$checar(str_starts_with($url, 'https://'), 'APP_URL em https', $url !== '' ? $url : '(vazio)');
$checar(Crypto::decodeKey($chave) !== null, 'APP_KEY válida (base64, 32 bytes)');
$checar(Crypto::decodeKey($indice) !== null, 'APP_INDEX_KEY válida (base64, 32 bytes)');
$checar($chave !== '' && $chave !== $indice, 'APP_KEY e APP_INDEX_KEY diferentes');

$banco = $valor('DB_DATABASE');
$usuario = $valor('DB_USERNAME');
$migrador = $valor('DB_MIGRATION_USERNAME');
$backup = $valor('DB_BACKUP_USERNAME');

$checar($banco !== '', 'DB_DATABASE preenchido');
$checar($usuario !== '' && $valor('DB_PASSWORD') !== '', 'credenciais da aplicação preenchidas');
$checar(
    $migrador !== '' && $migrador !== $usuario,
    'usuário de migrations separado do da aplicação',
    $migrador === '' ? 'DB_MIGRATION_USERNAME vazio' : 'igual a DB_USERNAME'
);
$checar($valor('DB_MIGRATION_PASSWORD') !== '', 'senha do usuário de migrations preenchida');
$checar(
    $backup !== '' && $backup !== $usuario && $backup !== $migrador,
    'usuário de backup separado dos outros dois',
    $backup === '' ? 'DB_BACKUP_USERNAME vazio' : 'repetido'
);

$checar($valor('MAIL_HOST') !== '', 'MAIL_HOST preenchido');
$checar($valor('MAIL_USERNAME') !== '' && $valor('MAIL_PASSWORD') !== '', 'credenciais de e-mail preenchidas');
$checar($valor('MAIL_FROM_ADDRESS') !== '', 'MAIL_FROM_ADDRESS preenchido');

$avisar($valor('BACKUP_REMOTE_COMMAND') !== '', 'BACKUP_REMOTE_COMMAND definido (a cópia sai do servidor)');
$avisar($valor('PAYMENT_PROVIDER') === '', 'PAYMENT_PROVIDER vazio (pagamento ainda não ligado)');

fwrite(STDOUT, PHP_EOL);

if ($falhas > 0) {
    fwrite(STDERR, sprintf('%d item(ns) obrigatório(s) falhou(aram).', $falhas) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, $avisos > 0
    ? sprintf('Ambiente pronto para produção, com %d aviso(s).', $avisos) . PHP_EOL
    : 'Ambiente pronto para produção.' . PHP_EOL);

exit(0);

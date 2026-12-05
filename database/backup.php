<?php

declare(strict_types=1);

/*
 * Backup do banco da loja em SQL comprimido.
 *
 *   php database/backup.php
 *   php database/backup.php --output=/var/backups/obsyrium --keep=14
 *   php database/backup.php --database=obsyrium_store_test
 *
 * Usa o usuário de backup (`DB_BACKUP_USERNAME`, só leitura) e entrega a senha
 * ao `mysqldump` por um arquivo temporário com permissão 600 — ela não aparece
 * na linha de comando nem no `ps`. Grava `storage/backups/<banco>_<data>.sql.gz`
 * e apaga os arquivos mais antigos além do limite de retenção.
 *
 * Depois de gravar, se `BACKUP_REMOTE_COMMAND` estiver definida no `.env`, roda
 * esse comando com `{file}` trocado pelo caminho do arquivo — é por ali que a
 * cópia sai do servidor (rclone, aws-cli, rsync). A falha do envio interrompe o
 * comando com código 1, para o cron registrar e ninguém descobrir depois que o
 * backup nunca saía daqui.
 *
 * O restore é feito por `database/restore.php`.
 */

use Config\Database as DatabaseConfig;
use Config\Env;

require dirname(__DIR__) . '/vendor/autoload.php';

Env::load(dirname(__DIR__) . '/.env');

const BACKUP_DEFAULT_KEEP = 7;

/**
 * @param array<string, mixed> $opcoes
 */
function backupOption(array $opcoes, string $nome): ?string
{
    $valor = $opcoes[$nome] ?? null;

    return is_string($valor) && $valor !== '' ? $valor : null;
}

function backupFail(string $mensagem): never
{
    fwrite(STDERR, $mensagem . PHP_EOL);
    exit(1);
}

/**
 * Arquivo de credenciais do cliente MySQL: a senha fica fora da linha de
 * comando e do histórico do shell.
 */
function backupCredentials(string $host, string $port, string $user, string $password): string
{
    $arquivo = tempnam(sys_get_temp_dir(), 'obsyrium-db-');

    if ($arquivo === false) {
        backupFail('Não foi possível criar o arquivo temporário de credenciais.');
    }

    $escapar = static fn (string $valor): string => str_replace(['\\', '"'], ['\\\\', '\\"'], $valor);

    // O cliente MariaDB 10.10+ tenta TLS por padrão; o banco local não usa TLS.
    $conteudo = "[client]\n"
        . 'host="' . $escapar($host) . '"' . PHP_EOL
        . 'port=' . (int) $port . PHP_EOL
        . 'user="' . $escapar($user) . '"' . PHP_EOL
        . 'password="' . $escapar($password) . '"' . PHP_EOL
        . 'ssl=0' . PHP_EOL;

    if (file_put_contents($arquivo, $conteudo) === false) {
        backupFail('Não foi possível gravar o arquivo temporário de credenciais.');
    }

    chmod($arquivo, 0600);

    return $arquivo;
}

/**
 * @param list<string> $comando
 * @param resource|string $saida destino do stdout
 *
 * @return array{status: int, erro: string}
 */
function backupRun(array $comando, mixed $saida): array
{
    $descritores = [
        0 => ['file', '/dev/null', 'r'],
        1 => $saida,
        2 => ['pipe', 'w'],
    ];

    $processo = proc_open($comando, $descritores, $tubos, null, null);

    if (!is_resource($processo)) {
        return ['status' => 1, 'erro' => 'Não foi possível executar ' . $comando[0] . '.'];
    }

    $erro = '';

    if (isset($tubos[2]) && is_resource($tubos[2])) {
        $erro = (string) stream_get_contents($tubos[2]);
        fclose($tubos[2]);
    }

    return ['status' => proc_close($processo), 'erro' => trim($erro)];
}

$opcoes = getopt('', ['output::', 'keep::', 'database::', 'help']);

if (isset($opcoes['help'])) {
    fwrite(STDOUT, 'Uso: php database/backup.php [--output=DIR] [--keep=7] [--database=NOME]' . PHP_EOL);
    exit(0);
}

$banco = backupOption($opcoes, 'database') ?? (string) Env::get('DB_DATABASE', '');

if ($banco === '') {
    backupFail('Banco não definido: passe --database ou preencha DB_DATABASE no .env.');
}

if (preg_match('/^[A-Za-z0-9_]+$/', $banco) !== 1) {
    backupFail('Nome de banco inválido: ' . $banco);
}

$manter = (int) (backupOption($opcoes, 'keep') ?? (string) BACKUP_DEFAULT_KEEP);

if ($manter < 1) {
    backupFail('--keep precisa ser 1 ou mais.');
}

$diretorio = rtrim(backupOption($opcoes, 'output') ?? dirname(__DIR__) . '/storage/backups', '/');

if (!is_dir($diretorio) && !mkdir($diretorio, 0750, true) && !is_dir($diretorio)) {
    backupFail('Não foi possível criar o diretório de backup: ' . $diretorio);
}

$arquivo = sprintf('%s/%s_%s.sql.gz', $diretorio, $banco, date('Ymd_His'));
$sufixo = 1;

// Dois backups no mesmo segundo não se sobrescrevem.
while (is_file($arquivo)) {
    $arquivo = sprintf('%s/%s_%s_%d.sql.gz', $diretorio, $banco, date('Ymd_His'), ++$sufixo);
}

$credenciais = backupCredentials(
    (string) Env::get('DB_HOST', '127.0.0.1'),
    (string) Env::get('DB_PORT', '3306'),
    DatabaseConfig::backupUsername(),
    DatabaseConfig::backupPassword()
);

$temporario = $arquivo . '.tmp.sql';

try {
    $despejo = backupRun([
        'mysqldump',
        '--defaults-extra-file=' . $credenciais,
        '--single-transaction',
        '--quick',
        '--routines',
        '--triggers',
        '--default-character-set=utf8mb4',
        $banco,
    ], ['file', $temporario, 'w']);

    if ($despejo['status'] !== 0) {
        backupFail('mysqldump falhou: ' . ($despejo['erro'] !== '' ? $despejo['erro'] : 'código ' . $despejo['status']));
    }

    if (!is_file($temporario) || filesize($temporario) === 0) {
        backupFail('O mysqldump não gerou conteúdo.');
    }

    $origem = gzopen($temporario, 'rb');
    $destino = gzopen($arquivo, 'wb9');

    if ($origem === false || $destino === false) {
        backupFail('Não foi possível comprimir o backup.');
    }

    while (!gzeof($origem)) {
        $bloco = gzread($origem, 1024 * 1024);

        if ($bloco === false) {
            break;
        }

        gzwrite($destino, $bloco);
    }

    gzclose($origem);
    gzclose($destino);
} finally {
    @unlink($temporario);
    @unlink($credenciais);
}

chmod($arquivo, 0640);

$tamanho = (int) filesize($arquivo);

printf(
    'Backup gravado: %s (%.1f KB)' . PHP_EOL,
    $arquivo,
    $tamanho / 1024
);

// Retenção: os mais novos ficam, os antigos saem. O nome carrega a data, então
// a ordenação por nome já é cronológica.
$antigos = glob($diretorio . '/' . $banco . '_*.sql.gz') ?: [];

usort($antigos, static fn (string $a, string $b): int => strcmp($b, $a));

foreach (array_slice($antigos, $manter) as $excluir) {
    if (@unlink($excluir)) {
        printf('Removido pela retenção: %s' . PHP_EOL, basename($excluir));
    }
}

printf('Retenção: %d arquivo(s) de %s em %s' . PHP_EOL, min(count($antigos), $manter), $banco, $diretorio);

$remoto = trim((string) Env::get('BACKUP_REMOTE_COMMAND', ''));

if ($remoto !== '') {
    $comando = str_replace('{file}', escapeshellarg($arquivo), $remoto);
    $envio = backupRun(['sh', '-c', $comando], ['file', '/dev/null', 'w']);

    if ($envio['status'] !== 0) {
        fwrite(STDERR, sprintf(
            'Envio para fora do servidor falhou (%s). O arquivo continua em %s.' . PHP_EOL,
            $envio['erro'] !== '' ? $envio['erro'] : 'código ' . $envio['status'],
            $arquivo
        ));
        exit(1);
    }

    echo 'Backup copiado para fora do servidor.' . PHP_EOL;
}

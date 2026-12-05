<?php

declare(strict_types=1);

/*
 * Restaura um backup gerado por `database/backup.php`.
 *
 *   php database/restore.php storage/backups/obsyrium_store_20261129_030000.sql.gz
 *   php database/restore.php backup.sql.gz --database=obsyrium_store_restore
 *
 * O destino padrão é o banco do `.env`. Restaurar sobre o banco da loja exige
 * `--force`, e o mesmo vale para um nome que não termina em `_test` nem em
 * `_restore`: restaurar apaga as tabelas existentes, então o caminho errado
 * tem de ser uma decisão explícita.
 *
 * Usa o usuário das migrations: restaurar recria tabelas, privilégio que a
 * aplicação não tem. Depois de restaurar, confere que o banco abre e conta as
 * tabelas criadas.
 */

use Config\Database as DatabaseConfig;
use Config\Env;

require dirname(__DIR__) . '/vendor/autoload.php';

Env::load(dirname(__DIR__) . '/.env');

function restoreFail(string $mensagem): never
{
    fwrite(STDERR, $mensagem . PHP_EOL);
    exit(1);
}

/*
 * As opções são lidas à mão porque o `getopt` do PHP para na primeira
 * posição: `restore arquivo.sql --force` perderia o `--force`, e o caminho do
 * arquivo vem antes por ser o uso natural do comando.
 */
$arquivo = '';
$destinoInformado = null;
$forcar = false;
$ajuda = false;

foreach (array_slice($argv, 1) as $argumento) {
    if ($argumento === '--help' || $argumento === '-h') {
        $ajuda = true;

        continue;
    }

    if ($argumento === '--force') {
        $forcar = true;

        continue;
    }

    if (str_starts_with($argumento, '--database=')) {
        $destinoInformado = substr($argumento, strlen('--database='));

        continue;
    }

    if (str_starts_with($argumento, '--')) {
        restoreFail('Opção desconhecida: ' . $argumento);
    }

    if ($arquivo !== '') {
        restoreFail('Argumento inesperado: ' . $argumento);
    }

    $arquivo = $argumento;
}

if ($ajuda || $arquivo === '') {
    fwrite(
        STDOUT,
        'Uso: php database/restore.php ARQUIVO.sql[.gz] [--database=NOME] [--force]' . PHP_EOL
    );
    exit($ajuda ? 0 : 1);
}

if ($arquivo === '' || !is_file($arquivo)) {
    restoreFail('Arquivo de backup não encontrado: ' . $arquivo);
}

$extensao = str_ends_with($arquivo, '.gz') ? 'gz' : 'plain';

if ($extensao === 'plain' && !str_ends_with($arquivo, '.sql')) {
    restoreFail('Esperado um arquivo .sql ou .sql.gz.');
}

$destino = $destinoInformado !== null && $destinoInformado !== ''
    ? $destinoInformado
    : (string) Env::get('DB_DATABASE', '');

if ($destino === '') {
    restoreFail('Banco de destino não definido: passe --database ou preencha DB_DATABASE no .env.');
}

if (preg_match('/^[A-Za-z0-9_]+$/', $destino) !== 1) {
    restoreFail('Nome de banco inválido: ' . $destino);
}

$producao = (string) Env::get('DB_DATABASE', '');

if ($destino === $producao && !$forcar) {
    restoreFail(sprintf(
        'Recusado: %s é o banco da loja. Para restaurar de propósito, repita com --force.',
        $destino
    ));
}

if (!$forcar && !str_ends_with($destino, '_test') && !str_ends_with($destino, '_restore')) {
    restoreFail(sprintf(
        'Recusado: %s não termina em _test nem em _restore. Use um banco de ensaio ou repita com --force.',
        $destino
    ));
}

$credenciais = tempnam(sys_get_temp_dir(), 'obsyrium-db-');

if ($credenciais === false) {
    restoreFail('Não foi possível criar o arquivo temporário de credenciais.');
}

$escapar = static fn (string $valor): string => str_replace(['\\', '"'], ['\\\\', '\\"'], $valor);

// O cliente MariaDB 10.10+ tenta TLS por padrão; o banco local não usa TLS.
file_put_contents($credenciais, "[client]\n"
    . 'host="' . $escapar((string) Env::get('DB_HOST', '127.0.0.1')) . '"' . PHP_EOL
    . 'port=' . (int) Env::get('DB_PORT', '3306') . PHP_EOL
    . 'user="' . $escapar(DatabaseConfig::migrationUsername()) . '"' . PHP_EOL
    . 'password="' . $escapar(DatabaseConfig::migrationPassword()) . '"' . PHP_EOL
    . 'ssl=0' . PHP_EOL);

chmod($credenciais, 0600);

$sql = $arquivo;

if ($extensao === 'gz') {
    $sql = (string) tempnam(sys_get_temp_dir(), 'obsyrium-restore-');
    $origem = gzopen($arquivo, 'rb');
    $saida = fopen($sql, 'wb');

    if ($origem === false || $saida === false) {
        restoreFail('Não foi possível abrir o backup comprimido.');
    }

    while (!gzeof($origem)) {
        $bloco = gzread($origem, 1024 * 1024);

        if ($bloco === false) {
            break;
        }

        fwrite($saida, $bloco);
    }

    gzclose($origem);
    fclose($saida);
}

$processo = proc_open(
    ['mysql', '--defaults-extra-file=' . $credenciais, $destino],
    [
        0 => ['file', $sql, 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ],
    $tubos,
    null,
    null
);

try {
    if (!is_resource($processo)) {
        restoreFail('Não foi possível executar o cliente mysql.');
    }

    $saidaMysql = (string) stream_get_contents($tubos[1]);
    $erroMysql = (string) stream_get_contents($tubos[2]);
    fclose($tubos[1]);
    fclose($tubos[2]);

    $status = proc_close($processo);

    if ($status !== 0) {
        restoreFail('Restore falhou: ' . trim($erroMysql !== '' ? $erroMysql : $saidaMysql));
    }
} finally {
    @unlink($credenciais);

    if ($extensao === 'gz') {
        @unlink($sql);
    }
}

$pdo = new PDO(
    sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        (string) Env::get('DB_HOST', '127.0.0.1'),
        (int) Env::get('DB_PORT', '3306'),
        $destino
    ),
    DatabaseConfig::migrationUsername(),
    DatabaseConfig::migrationPassword(),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$tabelas = (int) $pdo->query(
    'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = \'BASE TABLE\''
)->fetchColumn();

printf('Restore concluído em %s: %d tabela(s).' . PHP_EOL, $destino, $tabelas);

if ($destino === $producao) {
    fwrite(STDERR, 'Atenção: o banco restaurado é o da loja.' . PHP_EOL);
}

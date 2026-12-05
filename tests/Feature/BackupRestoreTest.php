<?php

declare(strict_types=1);

namespace Tests\Feature;

use Config\Database as DatabaseConfig;
use Config\Env;
use Tests\Support\Database;
use Tests\Support\Fixtures;
use Tests\Support\TestCase;

/**
 * Backup e restauro de verdade: o arquivo é gerado a partir do banco de teste,
 * o banco é esvaziado e o restore devolve os dados. Não basta o arquivo existir.
 */
final class BackupRestoreTest extends TestCase
{
    private string $diretorio = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->diretorio = sys_get_temp_dir() . '/obsyrium-backup-' . bin2hex(random_bytes(6));
        mkdir($this->diretorio, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->diretorio . '/*') ?: [] as $arquivo) {
            if (is_dir($arquivo)) {
                foreach (glob($arquivo . '/*') ?: [] as $copia) {
                    @unlink($copia);
                }

                @rmdir($arquivo);

                continue;
            }

            @unlink($arquivo);
        }

        @rmdir($this->diretorio);

        parent::tearDown();
    }

    public function testBackupRestoresTheDataThatWasDumped(): void
    {
        $usuario = Fixtures::user($this->pdo);
        Fixtures::address($this->pdo, $usuario);
        Fixtures::product($this->pdo, stock: 4, price: 8800);

        $backup = $this->runScript('database/backup.php', [
            '--database=' . Database::name(),
            '--output=' . $this->diretorio,
            '--keep=2',
        ]);

        $this->assertSame(0, $backup['status'], 'O backup falhou. ' . $backup['erro']);

        $arquivos = glob($this->diretorio . '/*.sql.gz') ?: [];

        $this->assertCount(1, $arquivos);
        $this->assertStringContainsString('Backup gravado', $backup['saida']);
        $this->assertGreaterThan(0, (int) filesize($arquivos[0]));

        Database::resetData();

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM products')->fetchColumn());

        $restauro = $this->runScript('database/restore.php', [
            $arquivos[0],
            '--database=' . Database::name(),
        ]);

        $this->assertSame(0, $restauro['status'], 'O restore falhou. ' . $restauro['erro']);
        $this->assertStringContainsString('Restore concluído', $restauro['saida']);

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM products')->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM addresses')->fetchColumn());

        $cliente = $this->pdo->query('SELECT name, email FROM users LIMIT 1')->fetch();

        $this->assertSame('Cliente Teste', $cliente['name']);
        $this->assertSame('cliente@obsyrium.test', $cliente['email']);
        $this->assertSame(4, (int) $this->pdo->query('SELECT quantity FROM stock LIMIT 1')->fetchColumn());
        $this->assertSame(8800, (int) $this->pdo->query('SELECT price_cents FROM products LIMIT 1')->fetchColumn());
    }

    public function testRetentionKeepsOnlyTheConfiguredNumberOfFiles(): void
    {
        for ($rodada = 1; $rodada <= 3; $rodada++) {
            $backup = $this->runScript('database/backup.php', [
                '--database=' . Database::name(),
                '--output=' . $this->diretorio,
                '--keep=1',
            ]);

            $this->assertSame(0, $backup['status'], 'O backup falhou. ' . $backup['erro']);
        }

        $this->assertCount(1, glob($this->diretorio . '/*.sql.gz') ?: []);
    }

    public function testBackupCopiesTheFileOffsiteAndFailsLoudlyWhenTheCopyFails(): void
    {
        $fora = $this->diretorio . '/fora';
        mkdir($fora, 0700, true);

        $envio = $this->runScript('database/backup.php', [
            '--database=' . Database::name(),
            '--output=' . $this->diretorio,
            '--keep=3',
        ], ['BACKUP_REMOTE_COMMAND' => 'cp {file} ' . $fora . '/']);

        $this->assertSame(0, $envio['status'], 'O backup falhou. ' . $envio['erro']);
        $this->assertStringContainsString('fora do servidor', $envio['saida']);
        $this->assertCount(1, glob($fora . '/*.sql.gz') ?: []);

        $locaisAntes = count(glob($this->diretorio . '/*.sql.gz') ?: []);

        $recusado = $this->runScript('database/backup.php', [
            '--database=' . Database::name(),
            '--output=' . $this->diretorio,
            '--keep=3',
        ], ['BACKUP_REMOTE_COMMAND' => 'exit 1']);

        $this->assertNotSame(0, $recusado['status'], 'A falha do envio precisa sair com código diferente de zero.');
        $this->assertStringContainsString('Envio para fora do servidor falhou', $recusado['erro']);
        $this->assertCount(
            $locaisAntes + 1,
            glob($this->diretorio . '/*.sql.gz') ?: [],
            'O backup local não pode ser apagado só porque a cópia falhou.'
        );
    }

    public function testRestoreRefusesTheStoreDatabaseWithoutForce(): void
    {
        $compra = $this->diretorio . '/vazio.sql';
        file_put_contents($compra, 'SELECT 1;');

        $restauro = $this->runScript('database/restore.php', [
            $compra,
            '--database=' . (string) Env::get('DB_DATABASE', 'obsyrium_store'),
        ]);

        $this->assertNotSame(0, $restauro['status']);
        $this->assertStringContainsString('banco da loja', $restauro['erro']);
    }

    /**
     * O backup entrega ao `mysqldump` o arquivo montado por
     * `Database::clientCredentials()`: só host local desativa o TLS, e o
     * cliente MariaDB negocia TLS por conta própria em host remoto.
     */
    public function testBackupCredentialsDisableTlsOnlyForLoopbackHosts(): void
    {
        foreach (['localhost', '127.0.0.1', '::1'] as $local) {
            $credenciais = DatabaseConfig::clientCredentials($local, '3306', 'obsyrium_backup', 'senha-local');

            $this->assertStringContainsString(
                'ssl=0' . PHP_EOL,
                $credenciais,
                sprintf('O backup para %s precisa desativar o TLS.', $local)
            );
            $this->assertStringContainsString('host="' . $local . '"', $credenciais);
        }

        foreach (['db.exemplo.com.br', '10.0.0.5', '127.0.0.2', '127.0.0.1:3307'] as $remoto) {
            $credenciais = DatabaseConfig::clientCredentials($remoto, '3306', 'obsyrium_backup', 'senha-local');

            $this->assertStringNotContainsString(
                'ssl=0',
                $credenciais,
                sprintf('O backup para %s não pode desativar o TLS.', $remoto)
            );
            $this->assertStringContainsString('host="' . $remoto . '"', $credenciais);
        }
    }

    /**
     * O restore usa o mesmo arquivo, com o usuário das migrations, e mantém a
     * senha escapada e a porta informada.
     */
    public function testRestoreCredentialsDisableTlsOnlyForLoopbackHosts(): void
    {
        $senha = 'sen"ha\\secreta';

        foreach (['localhost', '127.0.0.1', '::1'] as $local) {
            $credenciais = DatabaseConfig::clientCredentials($local, '3307', 'obsyrium_migrator', $senha);

            $this->assertStringContainsString(
                'ssl=0' . PHP_EOL,
                $credenciais,
                sprintf('O restore para %s precisa desativar o TLS.', $local)
            );
            $this->assertStringContainsString('port=3307', $credenciais);
            $this->assertStringContainsString(
                'password="sen\\"ha\\\\secreta"',
                $credenciais,
                'A senha precisa continuar escapada no arquivo de credenciais.'
            );
        }

        foreach (['db.exemplo.com.br', '10.0.0.5', '127.0.0.2'] as $remoto) {
            $credenciais = DatabaseConfig::clientCredentials($remoto, '3307', 'obsyrium_migrator', $senha);

            $this->assertStringNotContainsString(
                'ssl=0',
                $credenciais,
                sprintf('O restore para %s não pode desativar o TLS.', $remoto)
            );
            $this->assertStringContainsString('user="obsyrium_migrator"', $credenciais);
        }
    }

    /**
     * @param list<string>          $argumentos
     * @param array<string, string> $ambiente
     *
     * @return array{status: int, saida: string, erro: string}
     */
    private function runScript(string $script, array $argumentos, array $ambiente = []): array
    {
        $raiz = dirname(__DIR__, 2);
        $variaveis = $ambiente === [] ? null : array_merge(getenv(), $ambiente);

        $processo = proc_open(
            array_merge([PHP_BINARY, $raiz . '/' . $script], $argumentos),
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $tubos,
            $raiz,
            $variaveis
        );

        $this->assertIsResource($processo, 'Não foi possível executar ' . $script . '.');

        $saida = (string) stream_get_contents($tubos[1]);
        $erro = (string) stream_get_contents($tubos[2]);

        fclose($tubos[1]);
        fclose($tubos[2]);

        return ['status' => proc_close($processo), 'saida' => $saida, 'erro' => $erro];
    }
}

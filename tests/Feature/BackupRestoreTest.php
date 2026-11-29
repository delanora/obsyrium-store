<?php

declare(strict_types=1);

namespace Tests\Feature;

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
     * @param list<string> $argumentos
     *
     * @return array{status: int, saida: string, erro: string}
     */
    private function runScript(string $script, array $argumentos): array
    {
        $raiz = dirname(__DIR__, 2);

        $processo = proc_open(
            array_merge([PHP_BINARY, $raiz . '/' . $script], $argumentos),
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $tubos,
            $raiz
        );

        $this->assertIsResource($processo, 'Não foi possível executar ' . $script . '.');

        $saida = (string) stream_get_contents($tubos[1]);
        $erro = (string) stream_get_contents($tubos[2]);

        fclose($tubos[1]);
        fclose($tubos[2]);

        return ['status' => proc_close($processo), 'saida' => $saida, 'erro' => $erro];
    }
}

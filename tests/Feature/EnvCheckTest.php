<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\TestCase;

/**
 * O verificador de ambiente precisa barrar o que não pode ir para produção:
 * debug ligado, credenciais compartilhadas e URL sem HTTPS.
 */
final class EnvCheckTest extends TestCase
{
    private string $diretorio = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->diretorio = sys_get_temp_dir() . '/obsyrium-env-' . bin2hex(random_bytes(6));
        mkdir($this->diretorio, 0700, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->diretorio . '/.env');
        @rmdir($this->diretorio);

        parent::tearDown();
    }

    public function testACompleteProductionEnvironmentPasses(): void
    {
        $resultado = $this->runCheck($this->envFile([]));

        $this->assertSame(0, $resultado['status'], $resultado['saida'] . $resultado['erro']);
        $this->assertStringContainsString('Ambiente pronto para produção', $resultado['saida']);
    }

    public function testDebugOnInProductionFailsTheCheck(): void
    {
        $resultado = $this->runCheck($this->envFile(['APP_DEBUG' => 'true']));

        $this->assertNotSame(0, $resultado['status']);
        $this->assertStringContainsString('APP_DEBUG', $resultado['saida']);
    }

    public function testSharingTheApplicationUserWithMigrationsFailsTheCheck(): void
    {
        $resultado = $this->runCheck($this->envFile(['DB_MIGRATION_USERNAME' => 'obsyrium_app']));

        $this->assertNotSame(0, $resultado['status']);
        $this->assertStringContainsString('usuário de migrations separado', $resultado['saida']);
    }

    public function testAnEnvironmentUrlWithoutHttpsFailsTheCheck(): void
    {
        $resultado = $this->runCheck($this->envFile(['APP_URL' => 'http://loja.exemplo.com.br']));

        $this->assertNotSame(0, $resultado['status']);
        $this->assertStringContainsString('APP_URL em https', $resultado['saida']);
    }

    /**
     * @param array<string, string> $sobrescrever
     */
    private function envFile(array $sobrescrever): string
    {
        $chave = static fn (string $letra): string => 'base64:' . base64_encode(str_repeat($letra, 32));

        $valores = array_merge([
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_URL' => 'https://loja.exemplo.com.br',
            'APP_KEY' => $chave('a'),
            'APP_INDEX_KEY' => $chave('b'),
            'DB_DATABASE' => 'obsyrium_store',
            'DB_USERNAME' => 'obsyrium_app',
            'DB_PASSWORD' => 'senha',
            'DB_MIGRATION_USERNAME' => 'obsyrium_migrator',
            'DB_MIGRATION_PASSWORD' => 'senha',
            'DB_BACKUP_USERNAME' => 'obsyrium_backup',
            'DB_BACKUP_PASSWORD' => 'senha',
            'MAIL_HOST' => 'smtp.exemplo.com.br',
            'MAIL_USERNAME' => 'contato',
            'MAIL_PASSWORD' => 'senha',
            'MAIL_FROM_ADDRESS' => 'contato@loja.exemplo.com.br',
        ], $sobrescrever);

        $linhas = [];

        foreach ($valores as $chaveNome => $valor) {
            $linhas[] = $chaveNome . '=' . $valor;
        }

        $arquivo = $this->diretorio . '/.env';
        file_put_contents($arquivo, implode(PHP_EOL, $linhas) . PHP_EOL);

        return $arquivo;
    }

    /**
     * @return array{status: int, saida: string, erro: string}
     */
    private function runCheck(string $env): array
    {
        $raiz = dirname(__DIR__, 2);

        $processo = proc_open(
            [PHP_BINARY, $raiz . '/bin/check-env.php', '--env=' . $env],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $tubos,
            $raiz
        );

        $this->assertIsResource($processo, 'Não foi possível executar bin/check-env.php.');

        $saida = (string) stream_get_contents($tubos[1]);
        $erro = (string) stream_get_contents($tubos[2]);

        fclose($tubos[1]);
        fclose($tubos[2]);

        return ['status' => proc_close($processo), 'saida' => $saida, 'erro' => $erro];
    }
}

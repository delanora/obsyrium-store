<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\Database;
use Tests\Support\TestCase;

/**
 * O seed roda com o usuário da aplicação — só DELETE e INSERT, nenhum DDL — e
 * recusa um banco que não seja de ensaio.
 */
final class SeedTest extends TestCase
{
    public function testSeedFillsTheTestDatabaseWithoutDdl(): void
    {
        $primeira = $this->runSeed(['--database=' . Database::name()]);

        $this->assertSame(0, $primeira['status'], 'O seed falhou: ' . $primeira['erro']);
        $this->assertStringContainsString('Seed concluído', $primeira['saida']);

        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn());
        $this->assertSame(8, (int) $this->pdo->query('SELECT COUNT(*) FROM products')->fetchColumn());
        $this->assertSame(40, (int) $this->pdo->query('SELECT COUNT(*) FROM product_variants')->fetchColumn());
        $this->assertSame(40, (int) $this->pdo->query('SELECT COUNT(*) FROM stock')->fetchColumn());
        $this->assertSame(8, (int) $this->pdo->query('SELECT COUNT(*) FROM product_images')->fetchColumn());

        // Rodar de novo é o caso real de uma demonstração: apaga o que ele mesmo
        // criou e recomeça, sem depender de TRUNCATE nem de DROP.
        $segunda = $this->runSeed(['--database=' . Database::name()]);

        $this->assertSame(0, $segunda['status'], 'O segundo seed falhou: ' . $segunda['erro']);
        $this->assertSame(8, (int) $this->pdo->query('SELECT COUNT(*) FROM products')->fetchColumn());
        $this->assertSame(40, (int) $this->pdo->query('SELECT COUNT(*) FROM stock')->fetchColumn());
    }

    public function testSeedRefusesADatabaseThatIsNotForTests(): void
    {
        $resultado = $this->runSeed(['--database=obsyrium_outro']);

        $this->assertNotSame(0, $resultado['status']);
        $this->assertStringContainsString('Seeder bloqueado', $resultado['erro']);
    }

    /**
     * @param list<string> $argumentos
     *
     * @return array{status: int, saida: string, erro: string}
     */
    private function runSeed(array $argumentos): array
    {
        $raiz = dirname(__DIR__, 2);
        $ambiente = array_merge(getenv(), ['APP_ENV' => 'local']);

        $processo = proc_open(
            array_merge([PHP_BINARY, $raiz . '/database/seed.php'], $argumentos),
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $tubos,
            $raiz,
            $ambiente
        );

        $this->assertIsResource($processo, 'Não foi possível executar database/seed.php.');

        $saida = (string) stream_get_contents($tubos[1]);
        $erro = (string) stream_get_contents($tubos[2]);

        fclose($tubos[1]);
        fclose($tubos[2]);

        return ['status' => proc_close($processo), 'saida' => $saida, 'erro' => $erro];
    }
}

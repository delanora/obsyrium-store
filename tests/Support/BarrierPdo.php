<?php

declare(strict_types=1);

namespace Tests\Support;

use Config\Database as Config;
use Config\Env;
use PDO;
use PDOStatement;

/**
 * Conexão de teste que espera os outros checkouts antes de disputar o cupom.
 *
 * Quando o checkout pede a linha do cupom com a transação já aberta, o
 * processo avisa que chegou e espera o arquivo de liberação. Assim os dois
 * checkouts estão dentro da transação, com as leituras anteriores feitas,
 * antes de um deles travar a linha do cupom — que é a corrida que interessa.
 *
 * Sem o arquivo de liberação (fora de teste de concorrência), a conexão não faz
 * nada de diferente.
 */
final class BarrierPdo extends PDO
{
    private string $barrierDir = '';

    private bool $arrived = false;

    private string $table = 'coupons';

    public static function forTestDatabase(string $barrierDir, string $table = 'coupons'): self
    {
        $pdo = new self(
            sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                Env::get('DB_HOST', '127.0.0.1'),
                Env::int('DB_PORT', 3306),
                Database::name(),
                Config::CHARSET
            ),
            Config::migrationUsername(),
            Config::migrationPassword(),
            Config::options()
        );

        $pdo->barrierDir = rtrim($barrierDir, '/');
        $pdo->table = $table;

        return $pdo;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        // Só a leitura travada do cupom dentro da transação: antes disso o
        // checkout ainda está montando o retrato, fora do BEGIN.
        if (!$this->arrived
            && $this->barrierDir !== ''
            && $this->inTransaction()
            && preg_match('/\bFROM\s+' . preg_quote($this->table, '/') . '\b/i', $query) === 1
        ) {
            $this->arrived = true;
            $this->waitForTheOthers();
        }

        return parent::prepare($query, $options);
    }

    private function waitForTheOthers(): void
    {
        file_put_contents($this->barrierDir . '/chegou-' . getmypid(), '1');

        $limite = microtime(true) + 10;

        while (!is_file($this->barrierDir . '/liberar')) {
            if (microtime(true) > $limite) {
                return;
            }

            usleep(2000);
        }
    }
}

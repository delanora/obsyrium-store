<?php

declare(strict_types=1);

namespace Tests\Support;

use Config\Database as Config;
use Config\Env;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Conexão de teste que recusa a preparação de uma instrução que contenha o
 * trecho informado.
 *
 * Serve para provar que a gravação financeira e o histórico são atômicos: a
 * linha de `payment_transactions` falha, o serviço desfaz a transação inteira
 * e nenhuma cobrança, tentativa ou reembolso fica pela metade.
 */
final class FailingPdo extends PDO
{
    private string $trecho = '';

    public static function forTestDatabase(string $trecho): self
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

        $pdo->trecho = $trecho;

        return $pdo;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->trecho !== '' && stripos($query, $this->trecho) !== false) {
            throw new PDOException('Gravação recusada pelo teste.');
        }

        return parent::prepare($query, $options);
    }
}
<?php

declare(strict_types=1);

namespace Tests\Support;

use Config\Database as Config;
use Config\Env;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Conexão de teste que recusa a escrita em `settings`.
 *
 * Serve para provar que o salvamento das condições de pagamento é atômico: a
 * instrução de gravação falha, o serviço desfaz a transação e nenhuma chave
 * fica pela metade.
 */
final class RejectingPdo extends PDO
{
    public static function forTestDatabase(): self
    {
        return new self(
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
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (stripos($query, 'INSERT INTO settings') !== false) {
            throw new PDOException('Gravação recusada pelo teste.');
        }

        return parent::prepare($query, $options);
    }
}

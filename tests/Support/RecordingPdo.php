<?php

declare(strict_types=1);

namespace Tests\Support;

use Config\Database as Config;
use Config\Env;
use PDO;
use PDOStatement;

/**
 * Conexão de teste que anota, para cada `prepare()`, se havia transação aberta
 * naquele instante.
 *
 * Serve para provar que a cotação do frete (cache e tokens do Melhor Envio)
 * roda fora da transação do pedido: dentro dela só entram as conferências
 * locais. Abre a própria conexão no banco descartável, com o mesmo DSN e o
 * mesmo usuário de migrations do resto da suíte.
 */
final class RecordingPdo extends PDO
{
    /** @var list<array{sql: string, inTransaction: bool}> */
    private array $statements = [];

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
        $this->statements[] = ['sql' => $query, 'inTransaction' => $this->inTransaction()];

        return parent::prepare($query, $options);
    }

    /**
     * @return list<array{sql: string, inTransaction: bool}>
     */
    public function statements(): array
    {
        return $this->statements;
    }
}

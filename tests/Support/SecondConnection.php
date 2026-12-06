<?php

declare(strict_types=1);

namespace Tests\Support;

use Config\Database as Config;
use Config\Env;
use PDO;

/**
 * Segunda conexão com o banco de teste, independente da usada pelo teste.
 *
 * Serve para reproduzir uma alteração concorrente: com uma transação aberta
 * aqui e as linhas de `settings` bloqueadas, a gravação feita pela conexão do
 * teste tem de esperar (ou desistir), provando que a escrita é serializada.
 */
final class SecondConnection
{
    /**
     * @param int $lockWaitSeconds Espera máxima por um bloqueio, em segundos.
     */
    public static function open(int $lockWaitSeconds = 1): PDO
    {
        $pdo = new PDO(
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

        $pdo->exec('SET SESSION innodb_lock_wait_timeout = ' . max(1, $lockWaitSeconds));

        return $pdo;
    }
}

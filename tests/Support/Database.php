<?php

declare(strict_types=1);

namespace Tests\Support;

use Config\Database as Config;
use Config\Env;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Banco de teste descartável.
 *
 * Usa o usuário das migrations — o único com CREATE e DROP — num banco
 * separado cujo nome termina em `_test`. O bootstrap apaga as tabelas e roda
 * todas as migrations; cada teste limpa os dados antes de começar. Nunca aponta
 * para o banco da loja: se o nome não terminar em `_test` ou for igual a
 * `DB_DATABASE`, a suíte para.
 */
final class Database
{
    private const DEFAULT_NAME = 'obsyrium_store_test';

    private static ?PDO $pdo = null;

    public static function name(): string
    {
        $name = getenv('TEST_DB_DATABASE');

        if ($name === false || $name === '') {
            $name = (string) ($_ENV['TEST_DB_DATABASE'] ?? '');
        }

        return $name !== '' ? $name : self::DEFAULT_NAME;
    }

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $name = self::name();
        $production = (string) Env::get('DB_DATABASE', '');

        if (!str_ends_with($name, '_test')) {
            throw new RuntimeException(sprintf(
                'O banco de testes precisa terminar em "_test" (recebido: %s).',
                $name
            ));
        }

        if ($name === $production) {
            throw new RuntimeException('O banco de testes não pode ser o banco da loja.');
        }

        try {
            self::$pdo = new PDO(
                sprintf(
                    'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                    Env::get('DB_HOST', '127.0.0.1'),
                    Env::int('DB_PORT', 3306),
                    $name,
                    Config::CHARSET
                ),
                Config::migrationUsername(),
                Config::migrationPassword(),
                Config::options()
            );
        } catch (PDOException $erro) {
            throw new RuntimeException(sprintf(
                "Não foi possível abrir o banco de teste '%s'.\n"
                . "Crie uma vez, no MySQL:\n"
                . "  CREATE DATABASE %s CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n"
                . '  GRANT ALL ON %s.* TO \'%s\'@\'localhost\';',
                $name,
                $name,
                $name,
                Config::migrationUsername()
            ), 0, $erro);
        }

        return self::$pdo;
    }

    /**
     * Apaga todas as tabelas do banco de teste e aplica as migrations do zero.
     */
    public static function migrateFresh(): void
    {
        $pdo = self::pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

        foreach (self::tables() as $tabela) {
            $pdo->exec(sprintf('DROP TABLE IF EXISTS `%s`', $tabela));
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        $arquivos = glob(dirname(__DIR__, 2) . '/database/migrations/*.php');
        sort($arquivos);

        foreach ($arquivos as $arquivo) {
            $migration = require $arquivo;
            $migration($pdo);
        }
    }

    /**
     * Limpa os dados de todos os testes, preservando o schema e o registro das
     * migrations.
     */
    public static function resetData(): void
    {
        $pdo = self::pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

        foreach (self::tables() as $tabela) {
            if ($tabela === 'migrations') {
                continue;
            }

            $pdo->exec(sprintf('TRUNCATE TABLE `%s`', $tabela));
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    /**
     * @return list<string>
     */
    private static function tables(): array
    {
        $consulta = self::pdo()->prepare(
            'SELECT table_name
               FROM information_schema.tables
              WHERE table_schema = :banco
                AND table_type = \'BASE TABLE\'
              ORDER BY table_name'
        );

        $consulta->execute([':banco' => self::name()]);

        return array_map(static fn (mixed $nome): string => (string) $nome, $consulta->fetchAll(PDO::FETCH_COLUMN));
    }
}

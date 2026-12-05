<?php

declare(strict_types=1);

namespace Config;

use PDO;

final class Database
{
    public const CHARSET = 'utf8mb4';

    public static function dsn(): string
    {
        return sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            Env::get('DB_HOST', '127.0.0.1'),
            Env::int('DB_PORT', 3306),
            Env::get('DB_DATABASE', ''),
            self::CHARSET
        );
    }

    public static function username(): string
    {
        return Env::get('DB_USERNAME', '');
    }

    public static function password(): string
    {
        return Env::get('DB_PASSWORD', '');
    }

    /**
     * Usuário das migrations: o único com CREATE, ALTER e DROP. A aplicação
     * roda sem esses privilégios, então uma falha de código não derruba o
     * schema. Sem a variável, cai no usuário da aplicação (ambientes locais).
     */
    public static function migrationUsername(): string
    {
        return self::credential('DB_MIGRATION_USERNAME') ?? self::username();
    }

    public static function migrationPassword(): string
    {
        return self::credential('DB_MIGRATION_PASSWORD') ?? self::password();
    }

    /**
     * Usuário do `mysqldump`: só leitura, sem permissão para alterar nada.
     * Sem a variável, usa o das migrations.
     */
    public static function backupUsername(): string
    {
        return self::credential('DB_BACKUP_USERNAME') ?? self::migrationUsername();
    }

    public static function backupPassword(): string
    {
        return self::credential('DB_BACKUP_PASSWORD') ?? self::migrationPassword();
    }

    /**
     * Conteúdo do arquivo `--defaults-extra-file` lido pelos clientes MySQL
     * (`mysqldump` no backup e `mysql` no restore). A senha fica fora da linha
     * de comando e `ssl=0` só entra quando o servidor é local, conforme a
     * regra de `mysqlClientsDisableTls()`.
     */
    public static function clientCredentials(string $host, string $port, string $user, string $password): string
    {
        $escapar = static fn (string $valor): string => str_replace(['\\', '"'], ['\\\\', '\\"'], $valor);

        $conteudo = "[client]\n"
            . 'host="' . $escapar($host) . '"' . PHP_EOL
            . 'port=' . (int) $port . PHP_EOL
            . 'user="' . $escapar($user) . '"' . PHP_EOL
            . 'password="' . $escapar($password) . '"' . PHP_EOL;

        if (self::mysqlClientsDisableTls($host)) {
            $conteudo .= 'ssl=0' . PHP_EOL;
        }

        return $conteudo;
    }

    private static function credential(string $key): ?string
    {
        $valor = Env::get($key);

        return $valor === null || $valor === '' ? null : $valor;
    }

    /**
     * @return array<int, mixed>
     */
    public static function options(): array
    {
        return [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ];
    }

    /**
     * O cliente MariaDB 10.10+ ativa TLS por padrão e, quando o servidor não
     * o suporta, a conexão TCP cai com o erro 2026 ("SSL is required, but
     * the server does not support it"). Para hosts locais a conexão usa
     * 127.0.0.1 e o banco não envolve a confiança do transporte, então desativa
     * o TLS no arquivo de credenciais do cliente. Para qualquer outro host, o
     * arquivo opera sem ajuste — o cliente negocia TLS livremente, sem desativação
     * ou fallback inseguro.
     */
    public static function mysqlClientsDisableTls(string $host): bool
    {
        $host = trim((string) $host);

        return $host === 'localhost'
            || $host === '127.0.0.1'
            || $host === '::1';
    }
}

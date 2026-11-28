<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Quem está autenticado nesta requisição, já conferido no banco.
 *
 * O identificador na sessão não basta: a conta pode ter sido desativada,
 * excluída ou removida do banco depois do login. `AuthenticationMiddleware`
 * roda uma vez por requisição, relê a conta e deposita aqui o resultado; o
 * restante do código lê deste registro em vez de confiar na sessão ou de
 * consultar o banco de novo.
 *
 * Cliente e administrador são independentes: o mesmo navegador pode estar
 * comprando na loja e operando o painel.
 */
final class Auth
{
    /**
     * @var array<string, mixed>|null
     */
    private static ?array $user = null;

    /**
     * @var array<string, mixed>|null
     */
    private static ?array $admin = null;

    /**
     * @param array<string, mixed>|null $user
     */
    public static function setUser(?array $user): void
    {
        self::$user = $user;
    }

    /**
     * @param array<string, mixed>|null $admin
     */
    public static function setAdmin(?array $admin): void
    {
        self::$admin = $admin;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function user(): ?array
    {
        return self::$user;
    }

    public static function userId(): ?int
    {
        return self::$user !== null ? (int) self::$user['id'] : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function admin(): ?array
    {
        return self::$admin;
    }

    public static function adminId(): ?int
    {
        return self::$admin !== null ? (int) self::$admin['id'] : null;
    }

    /**
     * Zera o registro. Usado no início de cada requisição e em scripts de
     * linha de comando, que não passam pelo front controller.
     */
    public static function reset(): void
    {
        self::$user = null;
        self::$admin = null;
    }
}

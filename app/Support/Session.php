<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Sessão do cliente: cookie HttpOnly, SameSite=Lax e Secure sob HTTPS.
 *
 * Endurecimento:
 * - `session.use_strict_mode`: identificador que o servidor não emitiu é
 *   descartado, então um id inventado no cookie não vira sessão.
 * - Expiração por inatividade (2 h) e absoluta (12 h). A sessão que passa do
 *   prazo é esvaziada e recebe um identificador novo, sem herdar nada.
 * - Sob HTTPS o cookie usa o prefixo `__Host-`, que o navegador só aceita com
 *   `Secure`, `Path=/` e sem `Domain` — um subdomínio comprometido não escreve
 *   o cookie da loja.
 *
 * O identificador é regenerado no login para impedir fixação de sessão.
 */
final class Session
{
    private const NAME = 'obsyrium_session';
    private const HOST_PREFIX = '__Host-';
    private const USER_KEY = 'user_id';
    private const ADMIN_KEY = 'admin_id';
    private const FLASH_KEY = '_flash';

    /** Inatividade que encerra a sessão. */
    public const IDLE_SECONDS = 7200;

    /** Vida máxima da sessão, mesmo com uso contínuo. */
    public const LIFETIME_SECONDS = 43200;

    /** Marca da última requisição e da criação da sessão. */
    public const SEEN_KEY = '_seen_at';
    public const CREATED_KEY = '_created_at';

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            self::enforceLifetime();

            return;
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');

        $secure = Request::isHttps();

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => $secure,
        ]);

        session_name(self::cookieName($secure));
        session_start();

        self::enforceLifetime();
    }

    /**
     * Esvazia a sessão quando ela passou do prazo de inatividade ou da vida
     * máxima. Roda no início de cada requisição; é público também para os
     * testes poderem envelhecer a sessão sem esperar.
     */
    public static function enforceLifetime(): void
    {
        if (!self::isStarted()) {
            return;
        }

        $agora = time();
        $criada = $_SESSION[self::CREATED_KEY] ?? null;
        $vista = $_SESSION[self::SEEN_KEY] ?? null;

        if (!is_int($criada) || !is_int($vista)) {
            self::markActivity();

            return;
        }

        if ($agora - $vista > self::IDLE_SECONDS || $agora - $criada > self::LIFETIME_SECONDS) {
            self::restart();

            return;
        }

        $_SESSION[self::SEEN_KEY] = $agora;
    }

    /**
     * Nome do cookie. Sob HTTPS o prefixo `__Host-` só é aceito pelo navegador
     * com `Secure`, `Path=/` e sem `Domain` — três exigências que o `start()`
     * já cumpre.
     */
    public static function cookieName(bool $secure): string
    {
        return ($secure ? self::HOST_PREFIX : '') . self::NAME;
    }

    public static function isStarted(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE;
    }

    public static function put(string $key, mixed $value): void
    {
        self::start();
        $_SESSION[$key] = $value;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::isStarted() ? ($_SESSION[$key] ?? $default) : $default;
    }

    public static function forget(string $key): void
    {
        if (self::isStarted()) {
            unset($_SESSION[$key]);
        }
    }

    public static function login(int $userId): void
    {
        self::start();
        session_regenerate_id(true);
        $_SESSION[self::USER_KEY] = $userId;
        self::markActivity();
        Csrf::rotate();
    }

    /**
     * Abre a sessão de administração sem tocar na sessão do cliente: o mesmo
     * navegador pode estar comprando na loja e operando o painel.
     */
    public static function loginAdmin(int $adminId): void
    {
        self::start();
        session_regenerate_id(true);
        $_SESSION[self::ADMIN_KEY] = $adminId;
        self::markActivity();
        Csrf::rotate();
    }

    public static function adminId(): ?int
    {
        $id = self::get(self::ADMIN_KEY);

        return is_int($id) ? $id : null;
    }

    /**
     * Sai do painel sem derrubar a conta do cliente no mesmo navegador.
     */
    public static function adminLogout(): void
    {
        if (!self::isStarted()) {
            return;
        }

        unset($_SESSION[self::ADMIN_KEY]);
        session_regenerate_id(true);
        Csrf::rotate();
    }

    public static function userId(): ?int
    {
        $id = self::get(self::USER_KEY);

        return is_int($id) ? $id : null;
    }

    /**
     * Encerra só a sessão do cliente, sem derrubar um painel aberto no mesmo
     * navegador.
     */
    public static function forgetUser(): void
    {
        if (!self::isStarted()) {
            return;
        }

        unset($_SESSION[self::USER_KEY]);
        session_regenerate_id(true);
        Csrf::rotate();
    }

    public static function logout(): void
    {
        if (!self::isStarted()) {
            return;
        }

        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }

        session_destroy();
    }

    public static function flash(string $type, string $message): void
    {
        self::put(self::FLASH_KEY, ['type' => $type, 'message' => $message]);
    }

    /**
     * Diz se há um aviso esperando a próxima página, sem consumi-lo: quem for
     * gravar outro flash no meio do caminho pode preservar o que já estava lá.
     */
    public static function hasFlash(): bool
    {
        return self::isStarted() && isset($_SESSION[self::FLASH_KEY]);
    }

    /**
     * @return array{type: string, message: string}|null
     */
    public static function takeFlash(): ?array
    {
        if (!self::isStarted() || !isset($_SESSION[self::FLASH_KEY])) {
            return null;
        }

        $flash = $_SESSION[self::FLASH_KEY];
        unset($_SESSION[self::FLASH_KEY]);

        return is_array($flash) && isset($flash['type'], $flash['message']) ? $flash : null;
    }

    /**
     * Zera a sessão vencida e entrega um identificador novo: nem o conteúdo
     * antigo nem o id anterior continuam valendo.
     */
    private static function restart(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
        self::markActivity();
    }

    private static function markActivity(): void
    {
        $agora = time();
        $_SESSION[self::CREATED_KEY] = $agora;
        $_SESSION[self::SEEN_KEY] = $agora;
    }
}

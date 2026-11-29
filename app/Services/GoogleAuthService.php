<?php

declare(strict_types=1);

namespace App\Services;

use Config\Env;

/**
 * Login com Google: só a parte de OAuth.
 *
 * O fluxo é o "authorization code": a loja manda o visitante para o Google com
 * `state` (um valor aleatório guardado na sessão, que volta no callback e prova
 * que a resposta pertence a esta sessão), recebe um código, troca o código por
 * access token e busca o perfil. Quem decide o que fazer com o e-mail é
 * `GoogleLoginService`; aqui não se toca em cliente, sessão nem banco.
 *
 * Sem `GOOGLE_CLIENT_ID` e `GOOGLE_CLIENT_SECRET` o serviço existe mas não
 * funciona: `configured()` é falso, o botão continua desligado e o callback
 * recusa. As URLs ficam em env para permitir apontar para um proxy — nenhum
 * detalhe de rede é configurado em produção além do padrão.
 */
final class GoogleAuthService
{
    public const NOT_CONFIGURED = 'Login com Google ainda não está configurado nesta loja.';

    public const AUTHORIZE_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const SCOPE = 'openid email profile';

    public const DEFAULT_TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const DEFAULT_USERINFO_URL = 'https://www.googleapis.com/oauth2/v3/userinfo';

    /**
     * @param null|callable(string, string, list<string>, string|null): array{status: int, body: string} $http
     *        transporte injetável; sem ele, streams HTTP com `file_get_contents`
     */
    public function __construct(private readonly mixed $http = null)
    {
    }

    public static function configured(): bool
    {
        return self::clientId() !== '' && self::clientSecret() !== '';
    }

    public static function clientId(): string
    {
        return trim((string) Env::get('GOOGLE_CLIENT_ID', ''));
    }

    public static function clientSecret(): string
    {
        return trim((string) Env::get('GOOGLE_CLIENT_SECRET', ''));
    }

    public static function redirectUri(): string
    {
        $explicito = trim((string) Env::get('GOOGLE_REDIRECT_URI', ''));

        if ($explicito !== '') {
            return $explicito;
        }

        return rtrim((string) Env::get('APP_URL', ''), '/') . '/login/google/callback';
    }

    public static function tokenUrl(): string
    {
        return trim((string) Env::get('GOOGLE_TOKEN_URL', '')) ?: self::DEFAULT_TOKEN_URL;
    }

    public static function userinfoUrl(): string
    {
        return trim((string) Env::get('GOOGLE_USERINFO_URL', '')) ?: self::DEFAULT_USERINFO_URL;
    }

    public function authorizationUrl(string $state): string
    {
        return self::AUTHORIZE_URL . '?' . http_build_query([
            'client_id' => self::clientId(),
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            'scope' => self::SCOPE,
            'state' => $state,
            'access_type' => 'online',
            'prompt' => 'select_account',
        ]);
    }

    /**
     * Troca o código pelo perfil. Só devolve e-mail verificado: uma conta Google
     * com e-mail não verificado não prova posse de endereço nenhum.
     *
     * @return array{ok: bool, error?: string, email?: string, name?: string}
     */
    public function profileFromCode(string $code): array
    {
        if (!self::configured()) {
            return ['ok' => false, 'error' => self::NOT_CONFIGURED];
        }

        $falha = ['ok' => false, 'error' => 'Não foi possível concluir o login com Google. Tente de novo.'];

        $token = $this->send(
            'POST',
            self::tokenUrl(),
            ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            http_build_query([
                'code' => $code,
                'client_id' => self::clientId(),
                'client_secret' => self::clientSecret(),
                'redirect_uri' => self::redirectUri(),
                'grant_type' => 'authorization_code',
            ])
        );

        if ($token['status'] !== 200) {
            return $falha;
        }

        $dados = json_decode($token['body'], true);
        $acesso = is_array($dados) ? (string) ($dados['access_token'] ?? '') : '';

        if ($acesso === '') {
            return $falha;
        }

        $info = $this->send(
            'GET',
            self::userinfoUrl(),
            ['Authorization: Bearer ' . $acesso, 'Accept: application/json'],
            null
        );

        if ($info['status'] !== 200) {
            return $falha;
        }

        $perfil = json_decode($info['body'], true);

        if (!is_array($perfil)) {
            return $falha;
        }

        $email = mb_strtolower(trim((string) ($perfil['email'] ?? '')));
        $verificado = $perfil['email_verified'] ?? false;

        if ($email === '' || !($verificado === true || $verificado === 'true' || $verificado === 1)) {
            return ['ok' => false, 'error' => 'A conta Google não tem e-mail verificado.'];
        }

        return [
            'ok' => true,
            'email' => $email,
            'name' => trim((string) ($perfil['name'] ?? '')),
        ];
    }

    /**
     * @param list<string> $headers
     *
     * @return array{status: int, body: string}
     */
    private function send(string $method, string $url, array $headers, ?string $body): array
    {
        if (is_callable($this->http)) {
            return ($this->http)($method, $url, $headers, $body);
        }

        // Streams, como o Melhor Envio: a extensão cURL não é pré-requisito da
        // loja, e o PHP do servidor não a tem instalada.
        $contexto = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => $body ?? '',
                'timeout' => 10,
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $resposta = @file_get_contents($url, false, $contexto);

        if ($resposta === false) {
            return ['status' => 0, 'body' => ''];
        }

        // A última linha de status é a que vale (redirecionamentos deixam várias).
        $status = 0;

        foreach ($http_response_header ?? [] as $cabecalho) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $cabecalho, $achado) === 1) {
                $status = (int) $achado[1];
            }
        }

        return ['status' => $status, 'body' => $resposta];
    }
}

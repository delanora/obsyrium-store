<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Dados da requisição que mais de uma camada precisa ler do mesmo jeito.
 *
 * A detecção de HTTPS decide o `Secure` do cookie, o prefixo `__Host-` e o
 * cabeçalho HSTS; o IP é a chave do bloqueio por origem. Ficam num lugar só
 * para as três regras não divergirem.
 *
 * Atrás de proxy reverso o protocolo e o IP reais chegam em outros cabeçalhos,
 * que ainda não são lidos de propósito: sem uma lista de proxies confiáveis,
 * qualquer cliente poderia forjar `X-Forwarded-Proto` e ganhar cookie `Secure`
 * (ou escapar do bloqueio) dizendo o que quisesse. O ajuste entra junto com o
 * domínio e o proxy, como está no roadmap.
 */
final class Request
{
    public static function isHttps(): bool
    {
        $https = $_SERVER['HTTPS'] ?? '';

        if (is_string($https) && $https !== '' && strtolower($https) !== 'off') {
            return true;
        }

        return (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }

    public static function ip(): string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';

        return is_string($ip) ? $ip : '';
    }
}

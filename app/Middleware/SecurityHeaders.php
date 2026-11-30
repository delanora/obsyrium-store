<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Support\Request;

/**
 * Cabeçalhos de segurança enviados em toda resposta, inclusive nas páginas de
 * erro: o front controller chama antes do roteador.
 *
 * A política de conteúdo não abre espaço para script embutido: os poucos
 * scripts que viviam no HTML foram para `public/assets/js/` (`boot.js` e
 * `checkout.js`). Blocos `application/ld+json` e `application/json` não são
 * executados e continuam valendo como dados.
 *
 * `connect-src` abre uma única origem externa: a BrasilAPI, usada só pelo
 * autopreenchimento de CEP do formulário de endereço. Todo o resto do
 * JavaScript fala com o próprio site.
 *
 * HSTS só vai quando a requisição já chegou por HTTPS: anunciar HSTS numa
 * resposta HTTP comum não tem efeito e atrapalharia o ambiente local.
 */
final class SecurityHeaders
{
    public const CONTENT_SECURITY_POLICY = "default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data: blob:; font-src 'self'; connect-src 'self' https://brasilapi.com.br";

    public function send(): void
    {
        if (headers_sent()) {
            return;
        }

        header('Content-Security-Policy: ' . self::CONTENT_SECURITY_POLICY);
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), geolocation=(), microphone=()');
        header('Cross-Origin-Opener-Policy: same-origin');

        if (Request::isHttps()) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }
}

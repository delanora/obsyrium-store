<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Middleware\SecurityHeaders;
use Tests\Support\HttpTestCase;

/**
 * Cabeçalhos de segurança em toda resposta e ausência de script embutido no
 * HTML — a política de conteúdo proíbe inline, então uma tag esquecida
 * quebraria a página sem nenhum aviso de build.
 */
final class SecurityHeadersHttpTest extends HttpTestCase
{
    public function testStorefrontSendsTheSecurityHeaders(): void
    {
        $resposta = $this->request('GET', '/');
        $cabecalhos = $resposta['headers'];

        $this->assertSame(200, $resposta['status']);

        $this->assertSame(
            SecurityHeaders::CONTENT_SECURITY_POLICY,
            $cabecalhos['content-security-policy'] ?? ''
        );
        $this->assertStringContainsString("default-src 'self'", $cabecalhos['content-security-policy']);
        $this->assertStringContainsString("script-src 'self'", $cabecalhos['content-security-policy']);
        $this->assertStringContainsString("frame-ancestors 'none'", $cabecalhos['content-security-policy']);
        $this->assertStringNotContainsString('unsafe-inline', $cabecalhos['content-security-policy']);
        $this->assertStringContainsString(
            "connect-src 'self' https://brasilapi.com.br",
            $cabecalhos['content-security-policy'],
            'O autopreenchimento de CEP precisa da BrasilAPI liberada em connect-src.'
        );

        $this->assertSame('nosniff', $cabecalhos['x-content-type-options'] ?? '');
        $this->assertSame('DENY', $cabecalhos['x-frame-options'] ?? '');
        $this->assertSame('strict-origin-when-cross-origin', $cabecalhos['referrer-policy'] ?? '');
        $this->assertSame('same-origin', $cabecalhos['cross-origin-opener-policy'] ?? '');
        $this->assertArrayHasKey('permissions-policy', $cabecalhos);

        // O servidor de teste fala HTTP: anunciar HSTS aqui apontaria para um
        // navegador que passaria a exigir HTTPS num endereço que não tem.
        $this->assertArrayNotHasKey('strict-transport-security', $cabecalhos);
    }

    public function testErrorPageCarriesTheSameHeaders(): void
    {
        $resposta = $this->request('GET', '/pagina-que-nao-existe');

        $this->assertSame(404, $resposta['status']);
        $this->assertSame(
            SecurityHeaders::CONTENT_SECURITY_POLICY,
            $resposta['headers']['content-security-policy'] ?? ''
        );
        $this->assertSame('nosniff', $resposta['headers']['x-content-type-options'] ?? '');
    }

    public function testAdminLoginCarriesTheSameHeaders(): void
    {
        $resposta = $this->request('GET', '/admin/login');

        $this->assertSame(200, $resposta['status']);
        $this->assertSame('DENY', $resposta['headers']['x-frame-options'] ?? '');
        $this->assertSame(
            SecurityHeaders::CONTENT_SECURITY_POLICY,
            $resposta['headers']['content-security-policy'] ?? ''
        );
    }

    public function testPagesDoNotCarryInlineScript(): void
    {
        $html = $this->request('GET', '/')['body'];

        $this->assertGreaterThan(0, preg_match_all('/<script\b([^>]*)>/i', $html, $achados));

        foreach ($achados[1] as $atributos) {
            // Blocos de dados (JSON-LD) não são executados e não entram na CSP.
            if (str_contains($atributos, 'application/ld+json')) {
                continue;
            }

            $this->assertStringContainsString('src=', $atributos, 'Script embutido no HTML: <script' . $atributos . '>');
        }

        $this->assertStringContainsString('/assets/js/boot.js', $html);
    }
}

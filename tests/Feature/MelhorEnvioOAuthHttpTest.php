<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\MelhorEnvioService;
use App\Support\Crypto;
use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Conexão do Melhor Envio pela pilha HTTP: sessão do painel, `state` do OAuth,
 * recusa da autorização, desconexão e verificação das credenciais.
 *
 * A troca do código por tokens e a cotação real ficam no teste do serviço, que
 * usa uma API local; aqui o caminho percorrido é o das rotas e da sessão.
 */
final class MelhorEnvioOAuthHttpTest extends HttpTestCase
{
    protected bool $useTestAppUrl = true;

    private string $adminCookie = '';

    protected function setUp(): void
    {
        parent::setUp();

        Fixtures::admin($this->pdo);
        $this->adminCookie = $this->loginAsAdmin();
    }

    public function testRoutesRequireTheAdminSession(): void
    {
        $conectar = $this->request('GET', '/admin/frete/melhor-envio/conectar');

        $this->assertSame(303, $conectar['status']);
        $this->assertSame('/admin/login', $conectar['location']);

        $callback = $this->request('GET', '/admin/frete/melhor-envio/callback?code=abc');

        $this->assertSame(303, $callback['status']);
        $this->assertSame('/admin/login', $callback['location']);

        $desconectar = $this->request('POST', '/admin/frete/melhor-envio/desconectar', [
            '_token' => str_repeat('a', 64),
        ]);

        $this->assertSame(303, $desconectar['status']);
        $this->assertSame('/admin/login', $desconectar['location']);
    }

    public function testConnectWithoutCredentialsExplainsWhatIsMissing(): void
    {
        $resposta = $this->request('GET', '/admin/frete/melhor-envio/conectar', [], [], $this->adminCookie);

        $this->assertSame(303, $resposta['status']);
        $this->assertSame('/admin/frete', $resposta['location']);

        $painel = $this->page('/admin/frete', $this->adminCookie);

        $this->assertSame(
            'Preencha o Client ID e o Client Secret do aplicativo antes de conectar.',
            $this->flash($painel['body'])
        );
    }

    public function testConnectCarriesStateAndCallbackChecksIt(): void
    {
        $this->setting('shipping_melhorenvio_client_id', '123');
        $this->setting('shipping_melhorenvio_client_secret', Crypto::encrypt('segredo-bom'));

        $resposta = $this->request('GET', '/admin/frete/melhor-envio/conectar', [], [], $this->adminCookie);

        $this->assertSame(303, $resposta['status']);
        $this->assertStringStartsWith('https://melhorenvio.com.br/oauth/authorize?', $resposta['location']);

        $consulta = [];
        parse_str((string) parse_url($resposta['location'], PHP_URL_QUERY), $consulta);

        $this->assertSame('123', $consulta['client_id']);
        $this->assertSame($this->base . '/admin/frete/melhor-envio/callback', $consulta['redirect_uri']);
        $this->assertSame('code', $consulta['response_type']);
        $this->assertSame('shipping-calculate', $consulta['scope']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $consulta['state']);

        $estado = (string) $consulta['state'];

        $semCodigo = $this->request(
            'GET',
            '/admin/frete/melhor-envio/callback?state=' . urlencode($estado),
            [],
            [],
            $this->adminCookie
        );

        $this->assertSame(303, $semCodigo['status']);
        $this->assertSame('/admin/frete', $semCodigo['location']);

        $painel = $this->page('/admin/frete', $this->adminCookie);

        $this->assertSame('O Melhor Envio não devolveu o código de autorização.', $this->flash($painel['body']));

        $repetida = $this->request(
            'GET',
            '/admin/frete/melhor-envio/callback?state=' . urlencode($estado),
            [],
            [],
            $this->adminCookie
        );

        $this->assertSame(303, $repetida['status']);

        $painel = $this->page('/admin/frete', $this->adminCookie);

        $this->assertSame(
            'A autorização expirou. Clique em Conectar de novo.',
            $this->flash($painel['body'])
        );
    }

    public function testCallbackReportsRefusedAuthorization(): void
    {
        $resposta = $this->request(
            'GET',
            '/admin/frete/melhor-envio/callback?error=access_denied&state=abc',
            [],
            [],
            $this->adminCookie
        );

        $this->assertSame(303, $resposta['status']);
        $this->assertSame('/admin/frete', $resposta['location']);

        $painel = $this->page('/admin/frete', $this->adminCookie);

        $this->assertSame('A autorização no Melhor Envio foi recusada.', $this->flash($painel['body']));
    }

    public function testCallbackWithoutTheStoredStateIsRejected(): void
    {
        $resposta = $this->request(
            'GET',
            '/admin/frete/melhor-envio/callback?code=abc&state=forjado',
            [],
            [],
            $this->adminCookie
        );

        $this->assertSame(303, $resposta['status']);
        $this->assertSame('/admin/frete', $resposta['location']);

        $painel = $this->page('/admin/frete', $this->adminCookie);

        $this->assertSame(
            'A autorização expirou. Clique em Conectar de novo.',
            $this->flash($painel['body'])
        );
    }

    public function testDisconnectClearsTheStoredTokens(): void
    {
        $this->setting('shipping_melhorenvio_access_token', Crypto::encrypt('acesso-1'));
        $this->setting('shipping_melhorenvio_refresh_token', Crypto::encrypt('renovacao-1'));
        $this->setting('shipping_melhorenvio_expires_at', (string) (time() + 3600));

        $painel = $this->page('/admin/frete', $this->adminCookie);

        $resposta = $this->request('POST', '/admin/frete/melhor-envio/desconectar', [
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $this->assertSame(303, $resposta['status']);
        $this->assertSame('/admin/frete', $resposta['location']);
        $this->assertFalse((new MelhorEnvioService($this->pdo))->hasToken());

        $painel = $this->page('/admin/frete', $this->adminCookie);

        $this->assertSame(
            'Conta do Melhor Envio desconectada. O frete volta para a tabela por estado.',
            $this->flash($painel['body'])
        );
    }

    public function testCredentialsTestRequiresBothFields(): void
    {
        $painel = $this->page('/admin/frete', $this->adminCookie);

        $resposta = $this->request('POST', '/admin/frete/melhor-envio/testar', [
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $this->assertSame(303, $resposta['status']);
        $this->assertSame('/admin/frete', $resposta['location']);

        $painel = $this->page('/admin/frete', $this->adminCookie);

        $this->assertSame(
            'Preencha o Client ID e o Client Secret antes de testar.',
            $this->flash($painel['body'])
        );
    }

    private function setting(string $nome, string $valor): void
    {
        $consulta = $this->pdo->prepare(
            'INSERT INTO settings (name, value) VALUES (:nome, :valor)
             ON DUPLICATE KEY UPDATE value = :valor2'
        );

        $consulta->execute([':nome' => $nome, ':valor' => $valor, ':valor2' => $valor]);
    }
}

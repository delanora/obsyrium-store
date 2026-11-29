<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\GoogleAuthService;
use Tests\Support\HttpTestCase;

/**
 * Rotas do login com Google pela pilha HTTP.
 *
 * Com credenciais, a loja manda o visitante para o Google com um `state` na
 * sessão; sem elas, as rotas explicam e o botão continua desligado. A troca do
 * código pelo perfil não roda aqui: depende do Google de verdade.
 */
final class GoogleAuthHttpTest extends HttpTestCase
{
    protected function setUp(): void
    {
        // O servidor herda o ambiente na subida, então a configuração precisa
        // existir antes de parent::setUp().
        if ($this->name() === 'testConfiguredStoreRedirectsToGoogleWithState') {
            putenv('GOOGLE_CLIENT_ID=cliente-teste.apps.googleusercontent.com');
            putenv('GOOGLE_CLIENT_SECRET=segredo-teste');
            putenv('GOOGLE_REDIRECT_URI=https://loja.test/login/google/callback');
        }

        parent::setUp();
    }

    protected function tearDown(): void
    {
        putenv('GOOGLE_CLIENT_ID');
        putenv('GOOGLE_CLIENT_SECRET');
        putenv('GOOGLE_REDIRECT_URI');

        parent::tearDown();
    }

    public function testWithoutCredentialsTheButtonStaysOffAndTheRouteExplains(): void
    {
        $login = $this->page('/login');

        $this->assertStringContainsString('Login social em breve. Por enquanto, use seu e-mail.', $login['body']);
        $this->assertStringNotContainsString('href="/login/google"', $login['body']);

        $rota = $this->request('GET', '/login/google', [], [], $login['cookie']);

        $this->assertSame(303, $rota['status']);
        $this->assertSame('/login', $rota['location']);

        $aviso = $this->page('/login', $rota['cookie']);

        $this->assertSame('Login com Google ainda não está configurado nesta loja.', $this->flash($aviso['body']));

        $callback = $this->request('GET', '/login/google/callback?state=x&code=y', [], [], $login['cookie']);

        $this->assertSame(303, $callback['status']);
        $this->assertSame('/login', $callback['location']);
    }

    public function testConfiguredStoreRedirectsToGoogleWithState(): void
    {
        $login = $this->page('/login');

        $this->assertStringContainsString('href="/login/google"', $login['body']);
        $this->assertStringContainsString(
            'A Apple ainda não está disponível. Entre com o Google ou com seu e-mail.',
            $login['body']
        );

        $inicio = $this->request('GET', '/login/google', [], [], $login['cookie']);

        $this->assertSame(303, $inicio['status']);
        $this->assertStringStartsWith(GoogleAuthService::AUTHORIZE_URL, $inicio['location']);

        parse_str((string) parse_url($inicio['location'], PHP_URL_QUERY), $consulta);

        $this->assertSame('cliente-teste.apps.googleusercontent.com', $consulta['client_id']);
        $this->assertSame('https://loja.test/login/google/callback', $consulta['redirect_uri']);
        $this->assertSame(1, preg_match('/^[0-9a-f]{64}$/', (string) $consulta['state']));

        $estado = (string) $consulta['state'];

        // Sem `code` o callback não troca nada e volta com a mensagem.
        $semCodigo = $this->request(
            'GET',
            '/login/google/callback?state=' . $estado,
            [],
            [],
            $inicio['cookie']
        );

        $this->assertSame(303, $semCodigo['status']);
        $this->assertSame('/login', $semCodigo['location']);

        $aviso = $this->page('/login', $semCodigo['cookie']);
        $this->assertSame('Não foi possível concluir o login com Google. Tente de novo.', $this->flash($aviso['body']));

        // O mesmo state não vale duas vezes.
        $repetido = $this->request(
            'GET',
            '/login/google/callback?state=' . $estado . '&code=abc',
            [],
            [],
            $semCodigo['cookie']
        );

        $this->assertSame(303, $repetido['status']);

        $expirado = $this->page('/login', $repetido['cookie']);
        $this->assertSame('A sessão do login com Google expirou. Tente de novo.', $this->flash($expirado['body']));
    }
}

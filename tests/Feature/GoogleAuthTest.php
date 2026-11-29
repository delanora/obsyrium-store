<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Repositories\UserRepository;
use Config\Env;
use App\Services\GoogleAuthService;
use App\Services\GoogleLoginService;
use Tests\Support\Fixtures;
use Tests\Support\TestCase;

/**
 * OAuth do Google sem rede: o transporte HTTP é injetado.
 *
 * O que importa testar aqui é o contrato com o Google (parâmetros da URL de
 * autorização, troca de código, exigência de e-mail verificado) e a decisão de
 * conta. O fluxo real depende de credenciais e não roda na suíte.
 */
final class GoogleAuthTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // O .env da loja tem precedência sobre o ambiente: aqui o redirecionamento
        // é fixado para o teste não depender do APP_URL configurado.
        putenv('GOOGLE_CLIENT_ID=cliente-teste.apps.googleusercontent.com');
        putenv('GOOGLE_CLIENT_SECRET=segredo-teste');
        putenv('GOOGLE_REDIRECT_URI=https://loja.test/login/google/callback');
        putenv('GOOGLE_TOKEN_URL');
        putenv('GOOGLE_USERINFO_URL');
    }

    protected function tearDown(): void
    {
        putenv('GOOGLE_CLIENT_ID');
        putenv('GOOGLE_CLIENT_SECRET');
        putenv('GOOGLE_REDIRECT_URI');

        parent::tearDown();
    }

    public function testIsConfiguredOnlyWithBothCredentials(): void
    {
        $this->assertTrue(GoogleAuthService::configured());

        putenv('GOOGLE_CLIENT_SECRET');

        $this->assertFalse(GoogleAuthService::configured());
    }

    public function testAuthorizationUrlCarriesTheRequiredParameters(): void
    {
        $url = (new GoogleAuthService())->authorizationUrl('estado-123');
        $consulta = [];

        parse_str((string) parse_url($url, PHP_URL_QUERY), $consulta);

        $this->assertStringStartsWith(GoogleAuthService::AUTHORIZE_URL, $url);
        $this->assertSame('cliente-teste.apps.googleusercontent.com', $consulta['client_id']);
        $this->assertSame('https://loja.test/login/google/callback', $consulta['redirect_uri']);
        $this->assertSame('code', $consulta['response_type']);
        $this->assertSame('openid email profile', $consulta['scope']);
        $this->assertSame('estado-123', $consulta['state']);
        $this->assertSame('select_account', $consulta['prompt']);
    }

    public function testExplicitRedirectUriWins(): void
    {
        putenv('GOOGLE_REDIRECT_URI=https://outra.test/volta');

        $this->assertSame('https://outra.test/volta', GoogleAuthService::redirectUri());
    }

    public function testRedirectUriFallsBackToAppUrl(): void
    {
        putenv('GOOGLE_REDIRECT_URI');

        // O .env manda: sem GOOGLE_REDIRECT_URI, a URI sai do APP_URL da loja.
        $this->assertSame(
            rtrim((string) Env::get('APP_URL', ''), '/') . '/login/google/callback',
            GoogleAuthService::redirectUri()
        );
    }

    public function testProfileFromCodeReturnsTheVerifiedEmail(): void
    {
        $chamadas = [];

        $servico = new GoogleAuthService(function (string $metodo, string $url, array $cabecalhos, ?string $corpo) use (&$chamadas): array {
            $chamadas[] = [$metodo, $url, $cabecalhos, $corpo];

            if ($metodo === 'POST') {
                return ['status' => 200, 'body' => '{"access_token":"abc123","token_type":"Bearer"}'];
            }

            return ['status' => 200, 'body' => '{"email":"ANA@Obsyrium.test","email_verified":true,"name":"Ana Souza"}'];
        });

        $perfil = $servico->profileFromCode('codigo-1');

        $this->assertTrue($perfil['ok']);
        $this->assertSame('ana@obsyrium.test', $perfil['email']);
        $this->assertSame('Ana Souza', $perfil['name']);

        $this->assertCount(2, $chamadas);
        $this->assertSame('POST', $chamadas[0][0]);
        $this->assertStringContainsString('grant_type=authorization_code', (string) $chamadas[0][3]);
        $this->assertStringContainsString('code=codigo-1', (string) $chamadas[0][3]);
        $this->assertStringContainsString('client_secret=segredo-teste', (string) $chamadas[0][3]);
        $this->assertStringContainsString('redirect_uri=', (string) $chamadas[0][3]);
        $this->assertSame('GET', $chamadas[1][0]);
        $this->assertContains('Authorization: Bearer abc123', $chamadas[1][2]);
    }

    public function testUnverifiedEmailIsRefused(): void
    {
        $servico = new GoogleAuthService(fn (string $metodo): array => $metodo === 'POST'
            ? ['status' => 200, 'body' => '{"access_token":"abc"}']
            : ['status' => 200, 'body' => '{"email":"ana@obsyrium.test","email_verified":false}']);

        $perfil = $servico->profileFromCode('codigo');

        $this->assertFalse($perfil['ok']);
        $this->assertSame('A conta Google não tem e-mail verificado.', $perfil['error']);
    }

    public function testTokenAndUserinfoFailuresAreHandled(): void
    {
        $semToken = new GoogleAuthService(fn (): array => ['status' => 400, 'body' => '{"error":"invalid_grant"}']);

        $this->assertFalse($semToken->profileFromCode('codigo')['ok']);
        $this->assertSame(
            'Não foi possível concluir o login com Google. Tente de novo.',
            $semToken->profileFromCode('codigo')['error']
        );

        $semPerfil = new GoogleAuthService(fn (string $metodo): array => $metodo === 'POST'
            ? ['status' => 200, 'body' => '{"access_token":"abc"}']
            : ['status' => 500, 'body' => 'erro']);

        $this->assertFalse($semPerfil->profileFromCode('codigo')['ok']);
    }

    public function testWithoutCredentialsNothingIsCalled(): void
    {
        putenv('GOOGLE_CLIENT_ID');

        $chamadas = 0;
        $servico = new GoogleAuthService(function () use (&$chamadas): array {
            $chamadas++;

            return ['status' => 200, 'body' => '{}'];
        });

        $perfil = $servico->profileFromCode('codigo');

        $this->assertSame(0, $chamadas);
        $this->assertSame(GoogleAuthService::NOT_CONFIGURED, $perfil['error']);
    }

    public function testLoginResolvesOnlyActiveExistingAccounts(): void
    {
        $servico = new GoogleLoginService(new UserRepository($this->pdo));

        $ativo = Fixtures::user($this->pdo, 'ativo@obsyrium.test');

        $this->assertSame(GoogleLoginService::OK, $servico->resolve('ATIVO@obsyrium.test')['status']);

        Fixtures::user($this->pdo, 'inativo@obsyrium.test', false, '11144477735');

        $this->assertSame(GoogleLoginService::INACTIVE, $servico->resolve('inativo@obsyrium.test')['status']);

        $this->assertSame(GoogleLoginService::UNKNOWN, $servico->resolve('ninguem@obsyrium.test')['status']);

        $this->pdo->prepare('UPDATE users SET deleted_at = NOW(), email = :email WHERE id = :id')
            ->execute([':email' => 'anonimo@excluido.invalid', ':id' => $ativo]);

        $this->assertSame(GoogleLoginService::UNKNOWN, $servico->resolve('ativo@obsyrium.test')['status']);
    }
}

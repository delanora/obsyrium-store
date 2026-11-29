<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\GoogleAuthService;
use Tests\Support\Fixtures;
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
    /** @var resource|null */
    private $googleFalso = null;

    protected function setUp(): void
    {
        // O servidor herda o ambiente na subida, então a configuração precisa
        // existir antes de parent::setUp().
        if ($this->name() === 'testConfiguredStoreRedirectsToGoogleWithState') {
            $this->configurarGoogle();
        }

        if ($this->name() === 'testGoogleLoginMergesGuestCartAndGoesToCheckout') {
            $this->configurarGoogle();

            $porta = $this->portaLivre();

            putenv('GOOGLE_TOKEN_URL=http://127.0.0.1:' . $porta . '/token');
            putenv('GOOGLE_USERINFO_URL=http://127.0.0.1:' . $porta . '/userinfo');

            $this->googleFalso = $this->subirGoogleFalso($porta);
        }

        parent::setUp();
    }

    protected function tearDown(): void
    {
        if (is_resource($this->googleFalso)) {
            proc_terminate($this->googleFalso);
            proc_close($this->googleFalso);
            $this->googleFalso = null;
        }

        putenv('GOOGLE_CLIENT_ID');
        putenv('GOOGLE_CLIENT_SECRET');
        putenv('GOOGLE_REDIRECT_URI');
        putenv('GOOGLE_TOKEN_URL');
        putenv('GOOGLE_USERINFO_URL');

        parent::tearDown();
    }

    /**
     * Login completo com um Google falso (token + userinfo locais): o carrinho
     * de visitante tem de entrar na conta e a volta é o checkout, não a home.
     */
    public function testGoogleLoginMergesGuestCartAndGoesToCheckout(): void
    {
        $usuario = Fixtures::user($this->pdo, 'cliente@obsyrium.test');
        $variante = Fixtures::product($this->pdo, 5)['variant_id'];

        $produto = $this->page('/produto/camiseta-teste-1');

        $adicao = $this->request('POST', '/carrinho/adicionar', [
            'variant_id' => (string) $variante,
            'quantity' => '1',
            'slug' => 'camiseta-teste-1',
            '_token' => $produto['csrf'],
        ], [], $produto['cookie']);

        $this->assertSame(303, $adicao['status'], $adicao['body']);

        $inicio = $this->request('GET', '/login/google', [], [], $adicao['cookie']);

        $this->assertSame(303, $inicio['status']);

        parse_str((string) parse_url($inicio['location'], PHP_URL_QUERY), $consulta);

        $volta = $this->request(
            'GET',
            '/login/google/callback?state=' . $consulta['state'] . '&code=codigo-falso',
            [],
            [],
            $inicio['cookie']
        );

        $this->assertSame(303, $volta['status'], $volta['body']);
        $this->assertSame('/checkout', $volta['location']);

        $this->assertSame(
            1,
            (int) $this->pdo->query(
                'SELECT COUNT(*) FROM cart_items ci INNER JOIN carts c ON c.id = ci.cart_id WHERE c.user_id = ' . $usuario
            )->fetchColumn(),
            'O item do visitante precisa ir para o carrinho da conta.'
        );

        $checkout = $this->page('/checkout', $volta['cookie']);

        $this->assertStringContainsString('Camiseta Teste 1', $checkout['body']);
        $this->assertSame('Bem-vindo de volta. Os itens do seu carrinho continuam aqui.', $this->flash($checkout['body']));
    }

    private function configurarGoogle(): void
    {
        putenv('GOOGLE_CLIENT_ID=cliente-teste.apps.googleusercontent.com');
        putenv('GOOGLE_CLIENT_SECRET=segredo-teste');
        putenv('GOOGLE_REDIRECT_URI=https://loja.test/login/google/callback');
    }

    private function portaLivre(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $erro, $mensagem);

        $this->assertIsResource($socket, 'Sem porta livre: ' . (string) $mensagem);

        $nome = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($nome, strrpos($nome, ':') + 1);
    }

    /**
     * @return resource
     */
    private function subirGoogleFalso(int $porta)
    {
        $script = dirname(__DIR__) . '/Support/fake-google.php';

        $processo = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $porta, $script],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', '/dev/null', 'a'],
                2 => ['file', '/dev/null', 'a'],
            ],
            $tubos
        );

        $this->assertIsResource($processo, 'Não foi possível subir o Google falso.');

        for ($tentativa = 0; $tentativa < 100; $tentativa++) {
            $conexao = @fsockopen('127.0.0.1', $porta, $erro, $mensagem, 0.1);

            if (is_resource($conexao)) {
                fclose($conexao);

                return $processo;
            }

            usleep(50000);
        }

        $this->fail('O Google falso não respondeu na porta ' . $porta . '.');
    }

    public function testWithoutCredentialsTheButtonStaysOffAndTheRouteExplains(): void
    {
        $login = $this->page('/login');

        $this->assertStringContainsString('Login social em breve. Por enquanto, use seu e-mail.', $login['body']);
        $this->assertStringNotContainsString('href="/login/google"', $login['body']);
        $this->assertStringNotContainsString('Apple', $login['body']);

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
        $this->assertSame(
            1,
            substr_count($login['body'], 'auth__social-button'),
            'O Google é o único provedor social: o botão da Apple saiu.'
        );
        $this->assertStringNotContainsString('Apple', $login['body']);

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

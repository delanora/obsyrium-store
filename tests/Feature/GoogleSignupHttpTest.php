<?php

declare(strict_types=1);

namespace Tests\Feature;

use PDO;
use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Cadastro pelo Google de ponta a ponta, com o Google falso local.
 *
 * Quem volta do consentimento com um e-mail sem conta na loja não vira cliente
 * ainda: cai em `/cadastro/google`, que pede CPF, telefone e o aceite dos
 * termos. O e-mail confirmado vem da sessão, nunca do formulário, e o carrinho
 * de visitante continua valendo até o checkout.
 */
final class GoogleSignupHttpTest extends HttpTestCase
{
    private const GOOGLE_EMAIL = 'novato@obsyrium.test';

    /** @var resource|null */
    private $googleFalso = null;

    protected function setUp(): void
    {
        // O servidor de teste herda o ambiente na subida: a configuração precisa
        // existir antes de parent::setUp().
        if (in_array($this->name(), [
            'testNewGoogleAccountCompletesSignupAndGoesToCheckout',
            'testCpfAlreadyInUseKeepsTheFormWithTheGoogleEmail',
        ], true)) {
            $this->configurarGoogle(self::GOOGLE_EMAIL);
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

    public function testNewGoogleAccountCompletesSignupAndGoesToCheckout(): void
    {
        $variante = Fixtures::product($this->pdo, 5)['variant_id'];

        $produto = $this->page('/produto/camiseta-teste-1');

        $adicao = $this->request('POST', '/carrinho/adicionar', [
            'variant_id' => (string) $variante,
            'quantity' => '1',
            'slug' => 'camiseta-teste-1',
            '_token' => $produto['csrf'],
        ], [], $produto['cookie']);

        $this->assertSame(303, $adicao['status'], $adicao['body']);

        $volta = $this->voltarDoGoogle($adicao['cookie']);

        $this->assertSame(303, $volta['status'], $volta['body']);
        $this->assertSame(
            '/cadastro/google',
            $volta['location'],
            'E-mail sem conta precisa parar na tela de conclusão, não no login.'
        );

        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM users WHERE email = 'novato@obsyrium.test'")->fetchColumn(),
            'Nada pode ser criado antes de CPF, telefone e termos.'
        );

        $formulario = $this->page('/cadastro/google', $volta['cookie']);

        $this->assertStringContainsString(self::GOOGLE_EMAIL, $formulario['body']);
        $this->assertStringContainsString('value="Cliente Teste"', $formulario['body']);
        $this->assertStringContainsString('name="cpf"', $formulario['body']);
        $this->assertStringContainsString('name="phone"', $formulario['body']);
        $this->assertStringContainsString('name="terms"', $formulario['body']);
        $this->assertStringNotContainsString('name="password"', $formulario['body']);

        $invalido = $this->request('POST', '/cadastro/google', [
            'name' => 'Novata Teste',
            'cpf' => '123',
            'phone' => '',
            '_token' => $formulario['csrf'],
        ], [], $formulario['cookie']);

        $this->assertSame(200, $invalido['status'], $invalido['body']);
        $this->assertStringContainsString('CPF inválido', $invalido['body']);
        $this->assertStringContainsString('É preciso aceitar os termos', $invalido['body']);
        $this->assertStringContainsString(self::GOOGLE_EMAIL, $invalido['body']);

        // `email` no corpo é lixo de propósito: o endereço vem da sessão.
        $valido = $this->request('POST', '/cadastro/google', [
            'name' => 'Novata Teste',
            'cpf' => '11144477735',
            'phone' => '11988887777',
            'terms' => '1',
            'email' => 'invasor@obsyrium.test',
            '_token' => $this->csrfOf($invalido['body']),
        ], [], $invalido['cookie']);

        $this->assertSame(303, $valido['status'], $valido['body']);
        $this->assertSame('/checkout', $valido['location']);

        $usuario = $this->pdo
            ->query("SELECT id, name, email, password, email_verified_at, terms_accepted_at FROM users WHERE email = 'novato@obsyrium.test'")
            ->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray($usuario, 'A conta precisa nascer com o e-mail confirmado pelo Google.');
        $this->assertSame('Novata Teste', $usuario['name']);
        $this->assertNotNull($usuario['email_verified_at'], 'O e-mail veio verificado do Google.');
        $this->assertNotNull($usuario['terms_accepted_at']);
        $this->assertStringStartsWith('$argon2id$', (string) $usuario['password']);
        $this->assertFalse(password_verify('', (string) $usuario['password']));

        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM users WHERE email = 'invasor@obsyrium.test'")->fetchColumn(),
            'O e-mail do formulário não pode substituir o que o Google confirmou.'
        );

        $checkout = $this->page('/checkout', $valido['cookie']);

        $this->assertStringContainsString('Camiseta Teste 1', $checkout['body']);
        $this->assertSame(
            'Conta criada. Você já está conectado. Os itens do seu carrinho continuam aqui.',
            $this->flash($checkout['body'])
        );

        $this->assertSame(
            1,
            (int) $this->pdo->query(
                'SELECT COUNT(*) FROM cart_items ci INNER JOIN carts c ON c.id = ci.cart_id WHERE c.user_id = ' . (int) $usuario['id']
            )->fetchColumn(),
            'O item do visitante precisa ir para o carrinho da conta nova.'
        );

        $conta = $this->page('/conta', $valido['cookie']);

        $this->assertStringContainsString('Novata Teste', $conta['body']);

        // O consentimento é de uso único: depois de criar, o pendente sumiu.
        $reabrir = $this->request('GET', '/cadastro/google', [], [], $valido['cookie']);

        $this->assertSame(303, $reabrir['status']);
        $this->assertSame('/login', $reabrir['location']);
    }

    public function testSignupPagesRequireTheGoogleConsentInTheSession(): void
    {
        $login = $this->page('/login');

        $semPendente = $this->request('GET', '/cadastro/google', [], [], $login['cookie']);

        $this->assertSame(303, $semPendente['status']);
        $this->assertSame('/login', $semPendente['location']);

        $aviso = $this->page('/login', $semPendente['cookie']);

        $this->assertSame('O cadastro com Google expirou. Entre com o Google de novo.', $this->flash($aviso['body']));

        $post = $this->request('POST', '/cadastro/google', [
            'name' => 'Sem Consentimento',
            'cpf' => '11144477735',
            'phone' => '11988887777',
            'terms' => '1',
            '_token' => $aviso['csrf'],
        ], [], $aviso['cookie']);

        $this->assertSame(303, $post['status']);
        $this->assertSame('/login', $post['location']);

        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM users WHERE name = 'Sem Consentimento'")->fetchColumn(),
            'Sem o consentimento na sessão, nenhum POST cria conta.'
        );
    }

    public function testCpfAlreadyInUseKeepsTheFormWithTheGoogleEmail(): void
    {
        Fixtures::user($this->pdo); // CPF 52998224725

        $login = $this->page('/login');

        $volta = $this->voltarDoGoogle($login['cookie']);

        $this->assertSame('/cadastro/google', $volta['location']);

        $formulario = $this->page('/cadastro/google', $volta['cookie']);

        $resposta = $this->request('POST', '/cadastro/google', [
            'name' => 'Novata Teste',
            'cpf' => '52998224725',
            'phone' => '11988887777',
            'terms' => '1',
            '_token' => $formulario['csrf'],
        ], [], $formulario['cookie']);

        $this->assertSame(200, $resposta['status'], $resposta['body']);
        $this->assertStringContainsString('Não foi possível criar a conta com estes dados', $resposta['body']);
        $this->assertStringContainsString(self::GOOGLE_EMAIL, $resposta['body']);

        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM users WHERE email = 'novato@obsyrium.test'")->fetchColumn()
        );
    }

    private function voltarDoGoogle(string $cookie): array
    {
        $inicio = $this->request('GET', '/login/google?compra=1', [], [], $cookie);

        $this->assertSame(303, $inicio['status'], $inicio['body']);

        parse_str((string) parse_url($inicio['location'], PHP_URL_QUERY), $consulta);

        return $this->request(
            'GET',
            '/login/google/callback?state=' . $consulta['state'] . '&code=codigo-falso',
            [],
            [],
            $inicio['cookie']
        );
    }

    private function configurarGoogle(string $email): void
    {
        $porta = $this->portaLivre();

        putenv('GOOGLE_CLIENT_ID=cliente-teste.apps.googleusercontent.com');
        putenv('GOOGLE_CLIENT_SECRET=segredo-teste');
        putenv('GOOGLE_REDIRECT_URI=https://loja.test/login/google/callback');
        putenv('GOOGLE_TOKEN_URL=http://127.0.0.1:' . $porta . '/token');
        putenv('GOOGLE_USERINFO_URL=http://127.0.0.1:' . $porta . '/userinfo?email=' . rawurlencode($email));

        $this->googleFalso = $this->subirGoogleFalso($porta);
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
}

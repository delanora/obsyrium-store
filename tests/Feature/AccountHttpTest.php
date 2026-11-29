<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\Fixtures;
use Tests\Support\TestCase;

/**
 * Área do cliente pela pilha HTTP: rotas fechadas sem sessão, POSTs de
 * exclusão/exportação exigindo CSRF e dados intactos quando o token falta.
 */
final class AccountHttpTest extends TestCase
{
    private const ROTAS_DO_CLIENTE = [
        '/conta',
        '/conta/compras',
        '/conta/enderecos',
    ];

    /** @var resource|null */
    private $http = null;

    private string $base = '';

    private string $log = '';

    protected function setUp(): void
    {
        parent::setUp();

        Fixtures::user($this->pdo);
        $this->subirServidor();
    }

    protected function tearDown(): void
    {
        if (is_resource($this->http)) {
            proc_terminate($this->http);
            proc_close($this->http);
            $this->http = null;
        }

        if ($this->log !== '') {
            @unlink($this->log);
            $this->log = '';
        }

        parent::tearDown();
    }

    public function testAccountRoutesRedirectToLoginWithoutSession(): void
    {
        foreach (self::ROTAS_DO_CLIENTE as $rota) {
            $resposta = $this->requisicao('GET', $rota);

            $this->assertSame(303, $resposta['status'], $rota . ' deveria redirecionar.');
            $this->assertSame('/login', $resposta['location'], $rota . ' mandou para ' . $resposta['location']);
        }
    }

    public function testDeleteWithoutCsrfReturns403AndKeepsTheAccount(): void
    {
        $usuario = (int) $this->pdo->query('SELECT id FROM users LIMIT 1')->fetchColumn();
        Fixtures::address($this->pdo, $usuario);
        $variantId = Fixtures::product($this->pdo, 5)['variant_id'];
        Fixtures::cartItem($this->pdo, $usuario, $variantId, 1);

        $cookie = $this->entrarNoPainel();

        $conta = $this->requisicao('GET', '/conta', [], $cookie);
        $this->assertSame(200, $conta['status']);

        $dados = [
            'delete_password' => Fixtures::PASSWORD,
            'confirmation' => 'EXCLUIR',
        ];

        $semToken = $this->requisicao('POST', '/conta/excluir', $dados, $cookie);

        $this->assertSame(403, $semToken['status']);

        $tokenErrado = $this->requisicao('POST', '/conta/excluir', $dados + [
            '_token' => str_repeat('a', 64),
        ], $cookie);

        $this->assertSame(403, $tokenErrado['status']);

        $linha = $this->pdo->query('SELECT email, deleted_at FROM users WHERE id = ' . $usuario)->fetch();

        $this->assertSame('cliente@obsyrium.test', $linha['email']);
        $this->assertNull($linha['deleted_at']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM addresses')->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM cart_items')->fetchColumn());
    }

    /**
     * Cadastrar endereço com peças no carrinho devolve o cliente ao checkout,
     * que é onde a compra foi interrompida.
     */
    public function testNewAddressWithItemsInTheCartGoesStraightToCheckout(): void
    {
        $usuario = (int) $this->pdo->query('SELECT id FROM users LIMIT 1')->fetchColumn();
        $variantId = Fixtures::product($this->pdo, 5)['variant_id'];
        Fixtures::cartItem($this->pdo, $usuario, $variantId, 1);

        $cookie = $this->entrarNoPainel();

        $enderecos = $this->requisicao('GET', '/conta/enderecos', [], $cookie);
        $this->assertSame(200, $enderecos['status']);

        $resposta = $this->requisicao('POST', '/conta/enderecos/salvar', $this->endereco() + [
            '_token' => $this->extrairToken($enderecos['body']),
        ], $cookie);

        $this->assertSame(303, $resposta['status'], $resposta['body']);
        $this->assertSame('/checkout', $resposta['location']);

        $checkout = $this->requisicao('GET', '/checkout', [], $resposta['cookie']);

        $this->assertSame(200, $checkout['status']);
        $this->assertStringContainsString('Camiseta Teste 1', $checkout['body']);
        $this->assertStringContainsString('Endereço cadastrado.', $checkout['body']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM addresses')->fetchColumn());
    }

    public function testNewAddressWithEmptyCartStaysOnTheAddressPage(): void
    {
        $cookie = $this->entrarNoPainel();

        $enderecos = $this->requisicao('GET', '/conta/enderecos', [], $cookie);

        $resposta = $this->requisicao('POST', '/conta/enderecos/salvar', $this->endereco() + [
            '_token' => $this->extrairToken($enderecos['body']),
        ], $cookie);

        $this->assertSame(303, $resposta['status'], $resposta['body']);
        $this->assertSame('/conta/enderecos', $resposta['location']);
    }

    /**
     * Editar um endereço não é começar a comprar: a lista continua no lugar.
     */
    public function testEditingAnAddressWithItemsInTheCartStaysOnTheAddressPage(): void
    {
        $usuario = (int) $this->pdo->query('SELECT id FROM users LIMIT 1')->fetchColumn();
        $enderecoId = Fixtures::address($this->pdo, $usuario);
        $variantId = Fixtures::product($this->pdo, 5)['variant_id'];
        Fixtures::cartItem($this->pdo, $usuario, $variantId, 1);

        $cookie = $this->entrarNoPainel();

        $enderecos = $this->requisicao('GET', '/conta/enderecos', [], $cookie);

        $resposta = $this->requisicao('POST', '/conta/enderecos/salvar', $this->endereco([
            'address_id' => (string) $enderecoId,
        ]) + [
            '_token' => $this->extrairToken($enderecos['body']),
        ], $cookie);

        $this->assertSame(303, $resposta['status'], $resposta['body']);
        $this->assertSame('/conta/enderecos', $resposta['location']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM addresses')->fetchColumn());
    }

    public function testExportWithoutCsrfReturns403AndNoDownload(): void
    {
        $cookie = $this->entrarNoPainel();

        $semToken = $this->requisicao('POST', '/conta/dados', [], $cookie);

        $this->assertSame(403, $semToken['status']);
        $this->assertStringNotContainsString('application/json', strtolower($semToken['headers']['content-type'] ?? ''));
        $this->assertStringNotContainsString('attachment', strtolower($semToken['headers']['content-disposition'] ?? ''));
        $this->assertStringNotContainsString('"account"', $semToken['body']);

        $tokenErrado = $this->requisicao('POST', '/conta/dados', [
            '_token' => str_repeat('b', 64),
        ], $cookie);

        $this->assertSame(403, $tokenErrado['status']);
        $this->assertStringNotContainsString('application/json', strtolower($tokenErrado['headers']['content-type'] ?? ''));
    }

    public function testExportWithValidCsrfReturnsTheCustomerJson(): void
    {
        $cookie = $this->entrarNoPainel();

        $conta = $this->requisicao('GET', '/conta', [], $cookie);
        $token = $this->extrairToken($conta['body']);

        $resposta = $this->requisicao('POST', '/conta/dados', ['_token' => $token], $cookie);

        $this->assertSame(200, $resposta['status']);
        $this->assertStringContainsString('application/json', strtolower($resposta['headers']['content-type'] ?? ''));
        $this->assertStringContainsString('attachment', strtolower($resposta['headers']['content-disposition'] ?? ''));

        $dados = json_decode($resposta['body'], true);

        $this->assertIsArray($dados);
        $this->assertSame('cliente@obsyrium.test', $dados['account']['email']);
        $this->assertArrayNotHasKey('password', $dados['account']);
        $this->assertStringNotContainsString('"password"', $resposta['body']);
    }

    /**
     * @param array<string, string> $extra
     *
     * @return array<string, string>
     */
    private function endereco(array $extra = []): array
    {
        return $extra + [
            'label' => 'Trabalho',
            'recipient' => 'Cliente Teste',
            'postal_code' => '01001-000',
            'street' => 'Rua Nova',
            'number' => '200',
            'complement' => 'Sala 3',
            'district' => 'Centro',
            'city' => 'São Paulo',
            'state' => 'SP',
        ];
    }

    private function entrarNoPainel(): string
    {
        $login = $this->requisicao('GET', '/login');

        $this->assertSame(200, $login['status']);

        $resposta = $this->requisicao('POST', '/login', [
            'email' => 'cliente@obsyrium.test',
            'password' => Fixtures::PASSWORD,
            '_token' => $this->extrairToken($login['body']),
        ], $login['cookie']);

        $this->assertSame(303, $resposta['status']);
        $this->assertSame('/', $resposta['location']);
        $this->assertNotSame('', $resposta['cookie'], 'O login deveria renovar a sessão.');

        return $resposta['cookie'];
    }

    private function extrairToken(string $html): string
    {
        $this->assertSame(1, preg_match('/name="_token" value="([a-f0-9]{64})"/', $html, $achado), 'Token CSRF não encontrado.');

        return $achado[1];
    }

    /**
     * @param array<string, string> $dados
     *
     * @return array{status: int, location: string, cookie: string, headers: array<string, string>, body: string}
     */
    private function requisicao(string $metodo, string $caminho, array $dados = [], string $cookie = ''): array
    {
        $cabecalhos = "Connection: close\r\n";
        $conteudo = '';

        if ($cookie !== '') {
            $cabecalhos .= 'Cookie: ' . $cookie . "\r\n";
        }

        if ($metodo === 'POST') {
            $conteudo = http_build_query($dados);
            $cabecalhos .= "Content-Type: application/x-www-form-urlencoded\r\n";
        }

        $contexto = stream_context_create(['http' => [
            'method' => $metodo,
            'header' => $cabecalhos,
            'content' => $conteudo,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 15,
        ]]);

        $corpo = @file_get_contents($this->base . $caminho, false, $contexto);

        $this->assertNotFalse($corpo, 'Sem resposta do servidor de teste. ' . $this->logDoServidor());

        $status = 0;
        $location = '';
        $novoCookie = '';
        $headers = [];

        foreach ($http_response_header ?? [] as $linha) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $linha, $achado) === 1) {
                $status = (int) $achado[1];
                continue;
            }

            $partes = explode(':', $linha, 2);

            if (count($partes) !== 2) {
                continue;
            }

            $nome = strtolower(trim($partes[0]));
            $valor = trim($partes[1]);

            if ($nome === 'location') {
                $location = $valor;
            }

            if ($nome === 'set-cookie' && str_contains($linha, 'obsyrium_session=')) {
                $novoCookie = trim(explode(';', $valor)[0]);
            }

            if (!isset($headers[$nome])) {
                $headers[$nome] = $valor;
            }
        }

        return [
            'status' => $status,
            'location' => $location,
            'cookie' => $novoCookie !== '' ? $novoCookie : $cookie,
            'headers' => $headers,
            'body' => (string) $corpo,
        ];
    }

    private function subirServidor(): void
    {
        $raiz = dirname(__DIR__, 2);
        $porta = $this->portaLivre();

        $this->base = 'http://127.0.0.1:' . $porta;
        $this->log = (string) tempnam(sys_get_temp_dir(), 'obsyrium-http-');

        $processo = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $porta, '-t', $raiz . '/public', $raiz . '/tests/Support/http-router.php'],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $this->log, 'a'],
                2 => ['file', $this->log, 'a'],
            ],
            $tubos,
            $raiz
        );

        $this->assertIsResource($processo, 'Não foi possível subir o servidor de teste.');
        $this->http = $processo;

        $limite = microtime(true) + 10;

        while (microtime(true) < $limite) {
            $socket = @fsockopen('127.0.0.1', $porta, $erro, $mensagem, 0.2);

            if (is_resource($socket)) {
                fclose($socket);
                return;
            }

            usleep(50000);
        }

        $this->fail('O servidor de teste não abriu a porta. ' . $this->logDoServidor());
    }

    private function portaLivre(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $erro, $mensagem);

        $this->assertIsResource($socket, 'Não foi possível reservar uma porta para o teste.');

        $nome = stream_socket_get_name($socket, false);
        fclose($socket);

        $this->assertNotFalse($nome);

        return (int) substr((string) strrchr((string) $nome, ':'), 1);
    }

    private function logDoServidor(): string
    {
        if ($this->log === '' || !is_file($this->log)) {
            return '';
        }

        return 'Log: ' . trim((string) file_get_contents($this->log));
    }
}

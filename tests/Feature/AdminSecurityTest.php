<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\Fixtures;
use Tests\Support\TestCase;

/**
 * Segurança do painel pela pilha HTTP de verdade: servidor embutido, rotas,
 * middleware de autenticação, sessão, CSRF e controllers.
 *
 * O roteador de teste troca o banco para o descartável antes do front
 * controller, então nada aqui escreve na base da loja.
 */
final class AdminSecurityTest extends TestCase
{
    private const ROTAS_PROTEGIDAS = [
        '/admin',
        '/admin/pedidos',
        '/admin/estoque',
        '/admin/estoque/movimentacoes',
        '/admin/estoque/novo',
        '/admin/categorias',
        '/admin/frete',
        '/admin/mensagens',
        '/admin/paginas',
    ];

    /** @var resource|null */
    private $servidor = null;

    private string $base = '';

    private string $log = '';

    protected function setUp(): void
    {
        parent::setUp();

        Fixtures::admin($this->pdo);
        $this->subirServidor();
    }

    protected function tearDown(): void
    {
        $this->derrubarServidor();

        parent::tearDown();
    }

    public function testProtectedRoutesRedirectToLoginWithoutSession(): void
    {
        foreach (self::ROTAS_PROTEGIDAS as $rota) {
            $resposta = $this->requisicao('GET', $rota);

            $this->assertSame(303, $resposta['status'], sprintf('%s deveria redirecionar.', $rota));
            $this->assertSame('/admin/login', $resposta['location'], sprintf('%s mandou para %s.', $rota, $resposta['location']));
        }
    }

    public function testLoginPostWithoutCsrfIsForbidden(): void
    {
        $resposta = $this->requisicao('POST', '/admin/login', [
            'email' => 'admin@obsyrium.test',
            'password' => Fixtures::PASSWORD,
        ]);

        $this->assertSame(403, $resposta['status']);
        $this->assertStringContainsString('403', $resposta['body']);
    }

    public function testAdminPostWithoutValidCsrfIsForbidden(): void
    {
        $cookie = $this->entrarNoPainel();

        $semToken = $this->requisicao('POST', '/admin/estoque/saldo', [
            'variant_id' => '1',
            'atual' => '10',
            'quantity' => '99',
        ], $cookie);

        $this->assertSame(403, $semToken['status']);

        $tokenErrado = $this->requisicao('POST', '/admin/estoque/saldo', [
            'variant_id' => '1',
            'atual' => '10',
            'quantity' => '99',
            '_token' => str_repeat('a', 64),
        ], $cookie);

        $this->assertSame(403, $tokenErrado['status']);

        $semTokenPedido = $this->requisicao('POST', '/admin/pedidos/OBS-000001/status', [
            'status' => 'pago',
        ], $cookie);

        $this->assertSame(403, $semTokenPedido['status']);
    }

    public function testValidCsrfTokenLetsTheActionThrough(): void
    {
        $variantId = Fixtures::product($this->pdo, 10)['variant_id'];

        $cookie = $this->entrarNoPainel();
        $token = $this->tokenDaPagina('/admin/estoque', $cookie);

        $resposta = $this->requisicao('POST', '/admin/estoque/saldo', [
            'variant_id' => (string) $variantId,
            'atual' => '10',
            'quantity' => '12',
            'reason' => 'Teste de CSRF',
            '_token' => $token,
        ], $cookie);

        $this->assertSame(303, $resposta['status']);
        $this->assertSame(12, (int) $this->pdo->query('SELECT quantity FROM stock WHERE variant_id = 1')->fetchColumn());
    }

    public function testDeactivatedAdminSessionIsDropped(): void
    {
        $cookie = $this->entrarNoPainel();

        $this->pdo->exec('UPDATE admins SET is_active = 0');

        $resposta = $this->requisicao('GET', '/admin', [], $cookie);

        $this->assertSame(303, $resposta['status']);
        $this->assertSame('/admin/login', $resposta['location']);
    }

    private function entrarNoPainel(): string
    {
        $login = $this->requisicao('GET', '/admin/login');

        $this->assertSame(200, $login['status']);

        $token = $this->extrairToken($login['body']);
        $cookie = $login['cookie'];

        $resposta = $this->requisicao('POST', '/admin/login', [
            'email' => 'admin@obsyrium.test',
            'password' => Fixtures::PASSWORD,
            '_token' => $token,
        ], $cookie);

        $this->assertSame(303, $resposta['status']);
        $this->assertSame('/admin', $resposta['location']);
        $this->assertNotSame('', $resposta['cookie'], 'O login deveria renovar o cookie da sessão.');

        return $resposta['cookie'];
    }

    private function tokenDaPagina(string $rota, string $cookie): string
    {
        $pagina = $this->requisicao('GET', $rota, [], $cookie);

        $this->assertSame(200, $pagina['status']);

        return $this->extrairToken($pagina['body']);
    }

    private function extrairToken(string $html): string
    {
        $this->assertSame(1, preg_match('/name="_token" value="([a-f0-9]{64})"/', $html, $encontrado), 'Token CSRF não encontrado na página.');

        return $encontrado[1];
    }

    /**
     * @param array<string, string> $dados
     *
     * @return array{status: int, location: string, cookie: string, body: string}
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

        foreach ($http_response_header ?? [] as $linha) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $linha, $achado) === 1) {
                $status = (int) $achado[1];
            }

            if (stripos($linha, 'Location:') === 0) {
                $location = trim(substr($linha, 9));
            }

            if (stripos($linha, 'Set-Cookie:') === 0 && str_contains($linha, 'obsyrium_session=')) {
                $par = explode(';', trim(substr($linha, 11)))[0];
                $novoCookie = trim($par);
            }
        }

        return [
            'status' => $status,
            'location' => $location,
            'cookie' => $novoCookie !== '' ? $novoCookie : $cookie,
            'body' => (string) $corpo,
        ];
    }

    private function subirServidor(): void
    {
        $raiz = dirname(__DIR__, 2);
        $porta = $this->portaLivre();

        $this->base = 'http://127.0.0.1:' . $porta;
        $this->log = (string) tempnam(sys_get_temp_dir(), 'obsyrium-http-');

        $descritores = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $this->log, 'a'],
            2 => ['file', $this->log, 'a'],
        ];

        $processo = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $porta, '-t', $raiz . '/public', $raiz . '/tests/Support/http-router.php'],
            $descritores,
            $tubos,
            $raiz
        );

        $this->assertIsResource($processo, 'Não foi possível subir o servidor de teste.');
        $this->servidor = $processo;

        $limite = microtime(true) + 10;
        $conectado = false;

        while (microtime(true) < $limite) {
            $socket = @fsockopen('127.0.0.1', $porta, $erro, $mensagem, 0.2);

            if (is_resource($socket)) {
                fclose($socket);
                $conectado = true;
                break;
            }

            usleep(50000);
        }

        $this->assertTrue($conectado, 'O servidor de teste não abriu a porta. ' . $this->logDoServidor());
    }

    private function derrubarServidor(): void
    {
        if (!is_resource($this->servidor)) {
            return;
        }

        proc_terminate($this->servidor);
        proc_close($this->servidor);

        $this->servidor = null;

        if ($this->log !== '') {
            @unlink($this->log);
            $this->log = '';
        }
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

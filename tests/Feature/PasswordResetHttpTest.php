<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Repositories\PasswordResetRepository;
use Tests\Support\Fixtures;
use Tests\Support\TestCase;

/**
 * Redefinição de senha pela pilha HTTP: servidor embutido, banco de teste e um
 * SMTP local. O roteador aponta o MailService para esse SMTP, então nenhum
 * e-mail sai para a internet.
 */
final class PasswordResetHttpTest extends TestCase
{
    private const MENSAGEM_PEDIDO = 'Se este e-mail estiver cadastrado, o link para criar uma senha nova chega em alguns minutos. Confira também a caixa de spam.';

    private const MENSAGEM_TOKEN = 'Link inválido ou expirado. Peça um novo abaixo.';

    private const SENHA_NOVA = 'NovaSenha123';

    /** @var resource|null */
    private $http = null;

    /** @var resource|null */
    private $smtp = null;

    private string $base = '';

    private string $logHttp = '';

    private string $caixa = '';

    private int $portaSmtp = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->subirSmtp();
        $this->subirServidor();
    }

    protected function tearDown(): void
    {
        $this->derrubarServidor();

        if (is_resource($this->smtp)) {
            proc_terminate($this->smtp);
            proc_close($this->smtp);
            $this->smtp = null;
        }

        foreach ([$this->logHttp, $this->caixa] as $arquivo) {
            if ($arquivo !== '') {
                @unlink($arquivo);
            }
        }

        $this->logHttp = '';
        $this->caixa = '';

        parent::tearDown();
    }

    public function testForgotPasswordAnswersTheSameForExistingAndUnknownEmail(): void
    {
        $id = Fixtures::user($this->pdo);

        $inicio = $this->pagina('/esqueci-a-senha');

        $existente = $this->requisicao('POST', '/esqueci-a-senha', [
            'email' => 'cliente@obsyrium.test',
            '_token' => $inicio['csrf'],
        ], $inicio['cookie']);

        $this->assertSame(303, $existente['status']);
        $this->assertSame('/esqueci-a-senha', $existente['location']);

        $flashExistente = $this->requisicao('GET', '/esqueci-a-senha', [], $existente['cookie']);

        $this->assertSame(200, $flashExistente['status']);
        $this->assertSame(self::MENSAGEM_PEDIDO, $this->flash($flashExistente['body']));
        $this->assertSame(1, $this->quantidadeDeTokens());

        $token = $this->tokenDoEmail();

        $this->assertSame(
            hash('sha256', $token),
            (string) $this->pdo->query('SELECT token_hash FROM password_resets')->fetchColumn(),
            'O e-mail deveria apontar para o token guardado.'
        );

        $outroInicio = $this->pagina('/esqueci-a-senha');

        $inexistente = $this->requisicao('POST', '/esqueci-a-senha', [
            'email' => 'naoexiste@obsyrium.test',
            '_token' => $outroInicio['csrf'],
        ], $outroInicio['cookie']);

        $this->assertSame(303, $inexistente['status']);
        $this->assertSame('/esqueci-a-senha', $inexistente['location']);

        $flashInexistente = $this->requisicao('GET', '/esqueci-a-senha', [], $inexistente['cookie']);

        $this->assertSame(200, $flashInexistente['status']);
        $this->assertSame(self::MENSAGEM_PEDIDO, $this->flash($flashInexistente['body']));

        $this->assertSame($existente['status'], $inexistente['status']);
        $this->assertSame($existente['location'], $inexistente['location']);
        $this->assertSame($this->flash($flashExistente['body']), $this->flash($flashInexistente['body']));
        $this->assertSame(1, $this->quantidadeDeTokens(), 'O e-mail sem conta não pode criar token.');
    }

    public function testValidTokenOpensTheFormAndThePostNeedsCsrf(): void
    {
        $id = Fixtures::user($this->pdo);
        $token = $this->criarToken($id);

        $formulario = $this->pagina('/redefinir-senha/' . $token);

        $this->assertStringContainsString('name="token" value="' . $token . '"', $formulario['body']);

        $dados = [
            'token' => $token,
            'password' => self::SENHA_NOVA,
            'password_confirmation' => self::SENHA_NOVA,
        ];

        $semToken = $this->requisicao('POST', '/redefinir-senha', $dados, $formulario['cookie']);

        $this->assertSame(403, $semToken['status']);
        $this->assertTrue($this->senhaAntigaContinua($id));
        $this->assertSame(1, $this->quantidadeDeTokens());

        $tokenErrado = $this->requisicao('POST', '/redefinir-senha', $dados + [
            '_token' => str_repeat('a', 64),
        ], $formulario['cookie']);

        $this->assertSame(403, $tokenErrado['status']);
        $this->assertTrue($this->senhaAntigaContinua($id));
        $this->assertSame(1, $this->quantidadeDeTokens());

        $certo = $this->requisicao('POST', '/redefinir-senha', $dados + [
            '_token' => $formulario['csrf'],
        ], $formulario['cookie']);

        $this->assertSame(303, $certo['status']);
        $this->assertSame('/login', $certo['location']);
        $this->assertTrue($this->senhaNovaVale($id));
        $this->assertSame(0, $this->quantidadeDeTokens());

        $reuso = $this->requisicao('POST', '/redefinir-senha', [
            'token' => $token,
            'password' => 'OutraSenha123',
            'password_confirmation' => 'OutraSenha123',
            '_token' => $formulario['csrf'],
        ], $formulario['cookie']);

        $this->assertSame(303, $reuso['status']);
        $this->assertSame('/esqueci-a-senha', $reuso['location']);
        $this->assertTrue($this->senhaNovaVale($id));
    }

    public function testExpiredTokenIsRedirectedAndCannotBePosted(): void
    {
        $id = Fixtures::user($this->pdo);
        $token = $this->criarToken($id);

        $this->pdo->exec('UPDATE password_resets SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE)');

        $abrir = $this->requisicao('GET', '/redefinir-senha/' . $token);

        $this->assertSame(303, $abrir['status']);
        $this->assertSame('/esqueci-a-senha', $abrir['location']);

        $aviso = $this->requisicao('GET', '/esqueci-a-senha', [], $abrir['cookie']);

        $this->assertSame(200, $aviso['status']);
        $this->assertSame(self::MENSAGEM_TOKEN, $this->flash($aviso['body']));

        $inicio = $this->pagina('/esqueci-a-senha');

        $post = $this->requisicao('POST', '/redefinir-senha', [
            'token' => $token,
            'password' => self::SENHA_NOVA,
            'password_confirmation' => self::SENHA_NOVA,
            '_token' => $inicio['csrf'],
        ], $inicio['cookie']);

        $this->assertSame(303, $post['status']);
        $this->assertSame('/esqueci-a-senha', $post['location']);
        $this->assertTrue($this->senhaAntigaContinua($id));
    }

    private function criarToken(int $userId): string
    {
        $token = bin2hex(random_bytes(32));

        (new PasswordResetRepository($this->pdo))->create($userId, hash('sha256', $token), 60);

        return $token;
    }

    private function quantidadeDeTokens(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM password_resets')->fetchColumn();
    }

    private function senhaAntigaContinua(int $id): bool
    {
        $hash = (string) $this->pdo->query('SELECT password FROM users WHERE id = ' . $id)->fetchColumn();

        return password_verify(Fixtures::PASSWORD, $hash) && !password_verify(self::SENHA_NOVA, $hash);
    }

    private function senhaNovaVale(int $id): bool
    {
        $hash = (string) $this->pdo->query('SELECT password FROM users WHERE id = ' . $id)->fetchColumn();

        return password_verify(self::SENHA_NOVA, $hash);
    }

    /**
     * @return array{cookie: string, csrf: string, body: string}
     */
    private function pagina(string $caminho): array
    {
        $resposta = $this->requisicao('GET', $caminho);

        $this->assertSame(200, $resposta['status'], 'A página ' . $caminho . ' não abriu.');

        return [
            'cookie' => $resposta['cookie'],
            'csrf' => $this->extrairCsrf($resposta['body']),
            'body' => $resposta['body'],
        ];
    }

    private function extrairCsrf(string $html): string
    {
        $this->assertSame(1, preg_match('/name="_token" value="([a-f0-9]{64})"/', $html, $achado));

        return $achado[1];
    }

    private function flash(string $html): string
    {
        $this->assertSame(1, preg_match('/<p class="flash__message">(.*?)<\/p>/s', $html, $achado), 'Aviso não encontrado na página.');

        return html_entity_decode($achado[1], ENT_QUOTES, 'UTF-8');
    }

    private function tokenDoEmail(): string
    {
        $this->assertFileExists($this->caixa, 'O e-mail de redefinição não chegou.');

        $bruto = (string) file_get_contents($this->caixa);

        foreach (preg_split('/\r?\n\r?\n/', $bruto) ?: [] as $bloco) {
            $limpo = preg_replace('/^--.*$/m', '', $bloco) ?? '';
            $limpo = preg_replace('/\s+/', '', $limpo) ?? '';

            if ($limpo === '' || preg_match('#^[A-Za-z0-9+/=]+$#', $limpo) !== 1) {
                continue;
            }

            $texto = base64_decode($limpo, true);

            if ($texto !== false && preg_match('#/redefinir-senha/([a-f0-9]{64})#', $texto, $achado) === 1) {
                return $achado[1];
            }
        }

        $this->fail('Token não encontrado no e-mail de redefinição.');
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

    private function subirSmtp(): void
    {
        $this->portaSmtp = $this->portaLivre();
        $this->caixa = (string) tempnam(sys_get_temp_dir(), 'obsyrium-smtp-');

        $processo = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Support/smtp-server.php', (string) $this->portaSmtp, $this->caixa],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', '/dev/null', 'w'],
                2 => ['file', '/dev/null', 'w'],
            ],
            $tubos
        );

        $this->assertIsResource($processo, 'Não foi possível subir o SMTP de teste.');
        $this->smtp = $processo;

        $this->esperarPorta($this->portaSmtp, 'SMTP');
    }

    private function subirServidor(): void
    {
        $raiz = dirname(__DIR__, 2);
        $porta = $this->portaLivre();

        $this->base = 'http://127.0.0.1:' . $porta;
        $this->logHttp = (string) tempnam(sys_get_temp_dir(), 'obsyrium-http-');

        $ambiente = getenv();
        $ambiente['TEST_SMTP_PORT'] = (string) $this->portaSmtp;

        $processo = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $porta, '-t', $raiz . '/public', $raiz . '/tests/Support/http-router.php'],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $this->logHttp, 'a'],
                2 => ['file', $this->logHttp, 'a'],
            ],
            $tubos,
            $raiz,
            $ambiente
        );

        $this->assertIsResource($processo, 'Não foi possível subir o servidor de teste.');
        $this->http = $processo;

        $this->esperarPorta($porta, 'HTTP');
    }

    private function esperarPorta(int $porta, string $nome): void
    {
        $limite = microtime(true) + 10;

        while (microtime(true) < $limite) {
            $socket = @fsockopen('127.0.0.1', $porta, $erro, $mensagem, 0.2);

            if (is_resource($socket)) {
                fclose($socket);
                return;
            }

            usleep(50000);
        }

        $this->fail('O ' . $nome . ' de teste não abriu a porta. ' . $this->logDoServidor());
    }

    private function derrubarServidor(): void
    {
        if (!is_resource($this->http)) {
            return;
        }

        proc_terminate($this->http);
        proc_close($this->http);

        $this->http = null;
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
        if ($this->logHttp === '' || !is_file($this->logHttp)) {
            return '';
        }

        return 'Log: ' . trim((string) file_get_contents($this->logHttp));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Pilha HTTP de teste: servidor embutido com o roteador que troca o banco pelo
 * descartável e um SMTP local para os e-mails disparados pela aplicação.
 *
 * As requisições usam o cliente de stream do PHP, sem depender de extensão de
 * navegador, e um POST multipart de verdade — é o que permite testar upload de
 * imagem, já que `is_uploaded_file()` só aceita arquivo vindo de um envio real.
 */
abstract class HttpTestCase extends TestCase
{
    use SmtpHarness;

    /** @var resource|null */
    private $httpProcess = null;

    protected string $base = '';

    /**
     * Quando ligado, o servidor de teste usa o próprio endereço como `APP_URL`.
     * Só o teste do OAuth do Melhor Envio precisa disso: a volta da autorização
     * tem de cair no host do painel aberto, e não no domínio de produção.
     */
    protected bool $useTestAppUrl = false;

    private string $httpLog = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->startSmtp();
        $this->startHttpServer();
    }

    protected function tearDown(): void
    {
        $this->stopHttpServer();
        $this->stopSmtp();

        foreach ([$this->httpLog, $this->mailbox] as $arquivo) {
            if ($arquivo !== '') {
                @unlink($arquivo);
            }
        }

        $this->httpLog = '';
        $this->mailbox = '';

        parent::tearDown();
    }

    /**
     * @param array<string, string> $campos
     * @param array<string, array{name: string, type: string, content: string}> $arquivos
     *
     * @return array{status: int, location: string, contentType: string, cookie: string, headers: array<string, string>, body: string}
     */
    protected function request(string $metodo, string $caminho, array $campos = [], array $arquivos = [], string $cookie = ''): array
    {
        $cabecalhos = "Connection: close\r\n";
        $conteudo = '';

        if ($cookie !== '') {
            $cabecalhos .= 'Cookie: ' . $cookie . "\r\n";
        }

        if ($metodo === 'POST') {
            if ($arquivos === []) {
                $conteudo = http_build_query($campos);
                $cabecalhos .= "Content-Type: application/x-www-form-urlencoded\r\n";
            } else {
                $fronteira = '----obsyrium' . bin2hex(random_bytes(12));

                foreach ($campos as $nome => $valor) {
                    // O formulário do produto manda listas (`categories[]`,
                    // `sizes[]`) e mapa de subcategorias no mesmo POST das fotos.
                    if (is_array($valor)) {
                        $lista = array_is_list($valor);

                        foreach ($valor as $chave => $item) {
                            $campo = $lista
                                ? rtrim($nome, '[]') . '[]'
                                : $nome . '[' . $chave . ']';

                            $conteudo .= '--' . $fronteira . "\r\n";
                            $conteudo .= 'Content-Disposition: form-data; name="' . $campo . "\"\r\n\r\n";
                            $conteudo .= (string) $item . "\r\n";
                        }

                        continue;
                    }

                    $conteudo .= '--' . $fronteira . "\r\n";
                    $conteudo .= 'Content-Disposition: form-data; name="' . $nome . "\"\r\n\r\n";
                    $conteudo .= $valor . "\r\n";
                }

                foreach ($arquivos as $nome => $arquivo) {
                    $conteudo .= '--' . $fronteira . "\r\n";
                    $conteudo .= 'Content-Disposition: form-data; name="' . $nome . '"; filename="' . $arquivo['name'] . "\"\r\n";
                    $conteudo .= 'Content-Type: ' . $arquivo['type'] . "\r\n\r\n";
                    $conteudo .= $arquivo['content'] . "\r\n";
                }

                $conteudo .= '--' . $fronteira . "--\r\n";
                $cabecalhos .= 'Content-Type: multipart/form-data; boundary=' . $fronteira . "\r\n";
            }
        }

        $contexto = stream_context_create(['http' => [
            'method' => $metodo,
            'header' => $cabecalhos,
            'content' => $conteudo,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 30,
        ]]);

        $corpo = @file_get_contents($this->base . $caminho, false, $contexto);

        $this->assertNotFalse($corpo, 'Sem resposta do servidor de teste. ' . $this->logDoServidor());

        $status = 0;
        $location = '';
        $contentType = '';
        $novoCookie = '';
        $cabecalhosResposta = [];

        foreach ($http_response_header ?? [] as $linha) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $linha, $achado) === 1) {
                $status = (int) $achado[1];
                continue;
            }

            $partes = explode(':', $linha, 2);

            if (count($partes) !== 2) {
                continue;
            }

            // Nome em minúsculas: os testes de cabeçalho leem como o navegador.
            $cabecalhosResposta[strtolower(trim($partes[0]))] = trim($partes[1]);

            if (stripos($linha, 'Location:') === 0) {
                $location = trim(substr($linha, 9));
            }

            if (stripos($linha, 'Content-Type:') === 0) {
                $contentType = trim(substr($linha, 13));
            }

            if (stripos($linha, 'Set-Cookie:') === 0 && str_contains($linha, 'obsyrium_session=')) {
                $novoCookie = trim(explode(';', trim(substr($linha, 11)))[0]);
            }
        }

        return [
            'status' => $status,
            'location' => $location,
            'contentType' => $contentType,
            'cookie' => $novoCookie !== '' ? $novoCookie : $cookie,
            'headers' => $cabecalhosResposta,
            'body' => (string) $corpo,
        ];
    }

    /**
     * Abre uma página autenticada e devolve cookie, token CSRF e HTML.
     *
     * @return array{cookie: string, csrf: string, body: string}
     */
    protected function page(string $caminho, string $cookie = ''): array
    {
        $resposta = $this->request('GET', $caminho, [], [], $cookie);

        $this->assertSame(200, $resposta['status'], 'A página ' . $caminho . ' não abriu. ' . $this->logDoServidor());

        return [
            'cookie' => $resposta['cookie'],
            'csrf' => $this->csrfOf($resposta['body']),
            'body' => $resposta['body'],
        ];
    }

    protected function csrfOf(string $html): string
    {
        $this->assertSame(1, preg_match('/name="_token" value="([a-f0-9]{64})"/', $html, $achado), 'Token CSRF não encontrado na página.');

        return $achado[1];
    }

    /**
     * Id opaco da renderização do checkout, enviado junto com o pedido.
     */
    protected function checkoutTokenOf(string $html): string
    {
        $this->assertSame(
            1,
            preg_match('/name="checkout_token" value="([a-f0-9]{32})"/', $html, $achado),
            'Token do checkout não encontrado na página.'
        );

        return $achado[1];
    }

    protected function flash(string $html): string
    {
        $this->assertSame(1, preg_match('/<p class="flash__message">(.*?)<\/p>/s', $html, $achado), 'Aviso não encontrado na página.');

        return html_entity_decode($achado[1], ENT_QUOTES, 'UTF-8');
    }

    protected function loginAsCustomer(string $email = 'cliente@obsyrium.test'): string
    {
        $login = $this->page('/login');

        $resposta = $this->request('POST', '/login', [
            'email' => $email,
            'password' => Fixtures::PASSWORD,
            '_token' => $login['csrf'],
        ], [], $login['cookie']);

        $this->assertSame(303, $resposta['status'], 'O login do cliente falhou. ' . $this->logDoServidor());
        $this->assertNotSame('', $resposta['cookie'], 'O login deveria renovar o cookie da sessão.');

        return $resposta['cookie'];
    }

    protected function loginAsAdmin(string $email = 'admin@obsyrium.test'): string
    {
        $login = $this->page('/admin/login');

        $resposta = $this->request('POST', '/admin/login', [
            'email' => $email,
            'password' => Fixtures::PASSWORD,
            '_token' => $login['csrf'],
        ], [], $login['cookie']);

        $this->assertSame(303, $resposta['status'], 'O login do painel falhou. ' . $this->logDoServidor());
        $this->assertSame('/admin', $resposta['location']);

        return $resposta['cookie'];
    }

    private function startHttpServer(): void
    {
        $raiz = dirname(__DIR__, 2);
        $porta = $this->freePort();

        $this->base = 'http://127.0.0.1:' . $porta;
        $this->httpLog = (string) tempnam(sys_get_temp_dir(), 'obsyrium-http-');

        $ambiente = getenv();
        $ambiente['TEST_SMTP_PORT'] = (string) $this->smtpPort;

        if ($this->useTestAppUrl) {
            $ambiente['TEST_APP_URL'] = $this->base;
        }

        $processo = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $porta, '-t', $raiz . '/public', $raiz . '/tests/Support/http-router.php'],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $this->httpLog, 'a'],
                2 => ['file', $this->httpLog, 'a'],
            ],
            $tubos,
            $raiz,
            $ambiente
        );

        if (!is_resource($processo)) {
            $this->fail('Não foi possível subir o servidor de teste.');
        }

        $this->httpProcess = $processo;

        $this->waitForPort($porta, 'HTTP');
    }

    private function stopHttpServer(): void
    {
        if (!is_resource($this->httpProcess)) {
            return;
        }

        proc_terminate($this->httpProcess);
        proc_close($this->httpProcess);

        $this->httpProcess = null;
    }

    private function logDoServidor(): string
    {
        if ($this->httpLog === '' || !is_file($this->httpLog)) {
            return '';
        }

        return 'Log: ' . trim((string) file_get_contents($this->httpLog));
    }
}

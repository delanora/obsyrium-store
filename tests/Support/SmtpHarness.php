<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * SMTP local para os testes.
 *
 * Sobe `tests/Support/smtp-server.php` numa porta livre e deixa a caixa de
 * entrada num arquivo temporário. Nenhuma mensagem sai da máquina: quem envia
 * é o próprio MailService, apontado para este servidor.
 */
trait SmtpHarness
{
    /** @var resource|null */
    private $smtpProcess = null;

    protected string $mailbox = '';

    protected int $smtpPort = 0;

    protected function startSmtp(): void
    {
        $this->smtpPort = $this->freePort();
        $this->mailbox = (string) tempnam(sys_get_temp_dir(), 'obsyrium-mail-');

        $processo = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Support/smtp-server.php', (string) $this->smtpPort, $this->mailbox],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', '/dev/null', 'w'],
                2 => ['file', '/dev/null', 'w'],
            ],
            $tubos
        );

        if (!is_resource($processo)) {
            $this->fail('Não foi possível subir o SMTP de teste.');
        }

        $this->smtpProcess = $processo;

        $this->waitForPort($this->smtpPort, 'SMTP');
    }

    protected function stopSmtp(): void
    {
        if (!is_resource($this->smtpProcess)) {
            return;
        }

        proc_terminate($this->smtpProcess);
        proc_close($this->smtpProcess);

        $this->smtpProcess = null;
    }

    /**
     * Configuração do MailService apontada para o SMTP local.
     *
     * @return array<string, mixed>
     */
    protected function smtpConfig(): array
    {
        return [
            'host' => '127.0.0.1',
            'port' => $this->smtpPort,
            'username' => 'teste@obsyrium.test',
            'password' => 'segredo',
            'encryption' => 'none',
            'from_address' => 'no-reply@obsyrium.test',
            'from_name' => 'Obsyrium Store',
        ];
    }

    /**
     * @return list<string> mensagens cruas, na ordem em que chegaram
     */
    protected function messages(): array
    {
        if ($this->mailbox === '' || !is_file($this->mailbox)) {
            return [];
        }

        $bruto = (string) file_get_contents($this->mailbox);

        return array_values(array_filter(
            array_map('trim', explode('=== fim da mensagem ===', $bruto)),
            static fn (string $bloco): bool => $bloco !== ''
        ));
    }

    /**
     * Espera a mensagem chegar e devolve a última já decodificada.
     *
     * @return array{subject: string, body: string}
     */
    protected function lastMessage(): array
    {
        $limite = microtime(true) + 5;

        while (microtime(true) < $limite && $this->messages() === []) {
            usleep(50000);
        }

        $mensagens = $this->messages();

        $this->assertNotSame([], $mensagens, 'Nenhum e-mail chegou ao SMTP de teste.');

        return $this->readableMessage((string) end($mensagens));
    }

    /**
     * Cabeçalho de assunto e todos os trechos base64 do corpo em texto legível.
     *
     * @return array{subject: string, body: string}
     */
    protected function readableMessage(string $raw): array
    {
        $subject = '';

        if (preg_match('/^Subject:[ \t]*(.*(?:\r?\n[ \t]+.*)*)/mi', $raw, $achado) === 1) {
            $subject = mb_decode_mimeheader(preg_replace('/\r?\n[ \t]+/', ' ', trim($achado[1])) ?? '');

            // No cabeçalho codificado, "_" representa o espaço.
            $subject = str_replace('_', ' ', $subject);
        }

        $partes = [];
        $acumulado = '';

        foreach (preg_split('/\r?\n/', $raw) ?: [] as $linha) {
            $linha = trim($linha);

            if (strlen($linha) >= 40 && preg_match('#^[A-Za-z0-9+/=]+$#', $linha) === 1) {
                $acumulado .= $linha;

                continue;
            }

            if ($acumulado !== '') {
                $texto = base64_decode($acumulado, true);

                if ($texto !== false && $texto !== '') {
                    $partes[] = $texto;
                }

                $acumulado = '';
            }
        }

        if ($acumulado !== '') {
            $texto = base64_decode($acumulado, true);

            if ($texto !== false && $texto !== '') {
                $partes[] = $texto;
            }
        }

        return [
            'subject' => $subject,
            'body' => implode("\n", $partes),
        ];
    }

    protected function waitForPort(int $porta, string $nome): void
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

        $this->fail('O ' . $nome . ' de teste não abriu a porta.');
    }

    protected function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $erro, $mensagem);

        $this->assertIsResource($socket, 'Não foi possível reservar uma porta para o teste.');

        $nome = stream_socket_get_name($socket, false);
        fclose($socket);

        $this->assertNotFalse($nome);

        return (int) substr((string) strrchr((string) $nome, ':'), 1);
    }
}

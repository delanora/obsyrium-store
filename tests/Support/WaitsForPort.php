<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Porta livre e espera pelo servidor local dos testes.
 *
 * Vale para o SMTP, o servidor HTTP e a API falsa do Melhor Envio: todos sobem
 * em 127.0.0.1 numa porta sorteada e precisam responder antes do primeiro uso.
 */
trait WaitsForPort
{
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

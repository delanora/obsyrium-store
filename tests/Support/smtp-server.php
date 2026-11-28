<?php

declare(strict_types=1);

/*
 * SMTP mínimo para os testes: aceita conexões em sequência, autentica com
 * AUTH LOGIN/PLAIN e grava o corpo de cada mensagem no arquivo indicado.
 *
 * Uso: php tests/Support/smtp-server.php <porta> <arquivo-de-saída>
 */

$porta = (int) ($argv[1] ?? 0);
$saida = (string) ($argv[2] ?? '');

if ($porta <= 0 || $saida === '') {
    fwrite(STDERR, "uso: smtp-server.php <porta> <arquivo>\n");
    exit(1);
}

$servidor = @stream_socket_server('tcp://127.0.0.1:' . $porta, $erro, $mensagem);

if ($servidor === false) {
    fwrite(STDERR, 'smtp-server: ' . $mensagem . "\n");
    exit(1);
}

while (true) {
    $conexao = @stream_socket_accept($servidor, -1);

    if ($conexao === false) {
        continue;
    }

    fwrite($conexao, "220 obsyrium.test ESMTP\r\n");

    $emDados = false;
    $corpo = '';
    $esperandoUsuario = false;
    $esperandoSenha = false;

    while (($linha = fgets($conexao)) !== false) {
        if ($esperandoUsuario) {
            $esperandoUsuario = false;
            $esperandoSenha = true;
            fwrite($conexao, "334 UGFzc3dvcmQ6\r\n");

            continue;
        }

        if ($esperandoSenha) {
            $esperandoSenha = false;
            fwrite($conexao, "235 2.7.0 Authentication successful\r\n");

            continue;
        }

        if ($emDados) {
            if (rtrim($linha, "\r\n") === '.') {
                file_put_contents($saida, $corpo . "\n=== fim da mensagem ===\n", FILE_APPEND);
                $corpo = '';
                $emDados = false;
                fwrite($conexao, "250 2.0.0 Ok: queued\r\n");

                continue;
            }

            $corpo .= $linha;

            continue;
        }

        $comando = strtoupper(trim($linha));

        if (str_starts_with($comando, 'EHLO') || str_starts_with($comando, 'HELO')) {
            fwrite($conexao, "250-obsyrium.test\r\n250-AUTH PLAIN LOGIN\r\n250 HELP\r\n");
        } elseif (str_starts_with($comando, 'AUTH LOGIN')) {
            $esperandoUsuario = true;
            fwrite($conexao, "334 VXNlcm5hbWU6\r\n");
        } elseif (str_starts_with($comando, 'AUTH PLAIN')) {
            fwrite($conexao, "235 2.7.0 Authentication successful\r\n");
        } elseif (str_starts_with($comando, 'MAIL FROM') || str_starts_with($comando, 'RCPT TO')) {
            fwrite($conexao, "250 2.1.0 Ok\r\n");
        } elseif (str_starts_with($comando, 'DATA')) {
            $emDados = true;
            fwrite($conexao, "354 End data with <CR><LF>.<CR><LF>\r\n");
        } elseif (str_starts_with($comando, 'QUIT')) {
            fwrite($conexao, "221 2.0.0 Bye\r\n");
            break;
        } elseif (str_starts_with($comando, 'RSET') || str_starts_with($comando, 'NOOP')) {
            fwrite($conexao, "250 2.0.0 Ok\r\n");
        } else {
            fwrite($conexao, "250 2.0.0 Ok\r\n");
        }
    }

    fclose($conexao);
}

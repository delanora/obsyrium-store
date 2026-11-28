<?php

declare(strict_types=1);

namespace App\Support;

use Throwable;

/**
 * Tarefa que roda depois da resposta sair para o navegador.
 *
 * Enviar e-mail por SMTP leva alguns segundos. Cadastro e checkout não podem
 * esperar por isso: o registro já está gravado e a resposta é só um
 * redirecionamento. Com PHP-FPM, `fastcgi_finish_request()` entrega a resposta
 * antes de abrir a conexão SMTP; no mod_php (Apache deste projeto), o
 * equivalente é fechar a sessão, despejar os buffers e fazer o flush.
 *
 * Sem essa entrega antecipada, o redirecionamento do cadastro só chegava depois
 * do SMTP (~4 s). Quem clicava em "Criar conta" mais de uma vez disparava uma
 * segunda requisição com o token CSRF antigo — o login já tinha rotacionado o
 * token — e via a página 403 mesmo com a conta criada e o e-mail enviado.
 *
 * A tarefa nunca derruba a requisição: qualquer erro vai para o log.
 */
final class AfterResponse
{
    public static function run(callable $task): void
    {
        register_shutdown_function(static function () use ($task): void {
            self::finishResponse();

            try {
                $task();
            } catch (Throwable $erro) {
                error_log('[after-response] ' . $erro->getMessage());
            }
        });
    }

    /**
     * Entrega cabeçalhos e corpo pendentes antes de executar a tarefa.
     */
    private static function finishResponse(): void
    {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();

            return;
        }

        // A sessão já foi gravada (login, flash e CSRF); fechá-la agora libera
        // o arquivo de sessão e o navegador recebe o novo cookie no flush.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        // O cliente não deve cancelar a tarefa ao navegar para o destino.
        ignore_user_abort(true);

        // Recolhe o que está nos buffers (nas respostas adiadas é vazio: um
        // redirecionamento 303) para poder anunciar o tamanho exato.
        $partes = [];

        while (ob_get_level() > 0) {
            $partes[] = (string) ob_get_clean();
        }

        $corpo = implode('', array_reverse($partes));

        if (!headers_sent()) {
            // Sem Content-Length o navegador só considera a resposta completa
            // quando a conexão fecha — e ela fica aberta até a tarefa terminar.
            header('Content-Length: ' . strlen($corpo));
        }

        echo $corpo;

        flush();
    }
}

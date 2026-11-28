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
 * antes de abrir a conexão SMTP; sem ele (CLI, servidor embutido), a tarefa
 * ainda roda no fim do script, na mesma ordem.
 *
 * A tarefa nunca derruba a requisição: qualquer erro vai para o log.
 */
final class AfterResponse
{
    public static function run(callable $task): void
    {
        register_shutdown_function(static function () use ($task): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }

            try {
                $task();
            } catch (Throwable $erro) {
                error_log('[after-response] ' . $erro->getMessage());
            }
        });
    }
}

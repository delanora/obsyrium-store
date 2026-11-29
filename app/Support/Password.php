<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Regras da senha do cliente, num lugar só.
 *
 * O cadastro e a redefinição de senha usam a mesma régua, para não aparecer
 * senha aceita numa tela e recusada na outra.
 */
final class Password
{
    public const MIN_LENGTH = 8;

    /**
     * Hash de uma senha que ninguém conhece, usado só para gastar o mesmo tempo
     * quando o e-mail não existe. Sem isso, a resposta volta na hora para
     * e-mail desconhecido e depois de um Argon2id para e-mail existente — uma
     * diferença de tempo que denuncia quem tem conta.
     */
    public const DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$U2ZuSC9CUTJUVy8wck85Vw$tX8oBrhEfMQnl6NtdqSNpoW8En+2+YaqO0JLcR958wQ';

    /**
     * @return array<string, string> erros por campo; vazio quando a senha serve
     */
    public static function errors(string $password, string $confirmation): array
    {
        $erros = [];

        if (mb_strlen($password) < self::MIN_LENGTH) {
            $erros['password'] = 'A senha precisa ter ao menos 8 caracteres.';
        }

        if ($password !== $confirmation) {
            $erros['password_confirmation'] = 'As senhas não conferem.';
        }

        return $erros;
    }

    /**
     * Confere a senha contra o hash falso para igualar o tempo de resposta das
     * tentativas de login de um e-mail que não existe. O resultado é sempre
     * falso e é descartado.
     */
    public static function burnVerification(string $password): void
    {
        password_verify($password, self::DUMMY_HASH);
    }
}

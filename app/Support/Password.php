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
}

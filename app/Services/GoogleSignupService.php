<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Session;

/**
 * O que o Google provou enquanto o cadastro não termina.
 *
 * Quando o consentimento volta com um e-mail sem conta na loja, ainda não dá
 * para criar o cliente: faltam CPF, telefone e o aceite dos termos. O e-mail e
 * o nome confirmados ficam na sessão — nunca num campo do formulário, que
 * qualquer um poderia trocar — com validade curta, até a tela de conclusão
 * mandar o restante. Só o navegador que fez o consentimento tem essa sessão.
 */
final class GoogleSignupService
{
    private const KEY = 'google_signup';

    /** Tempo de sobra para preencher dois campos e marcar o aceite. */
    public const TTL_SECONDS = 1800;

    public function begin(string $email, string $name): void
    {
        Session::put(self::KEY, [
            'email' => mb_strtolower(trim($email)),
            'name' => trim($name),
            'at' => time(),
        ]);
    }

    /**
     * @return array{email: string, name: string}|null
     */
    public function pending(): ?array
    {
        $dados = Session::get(self::KEY);

        if (!is_array($dados)) {
            return null;
        }

        $email = (string) ($dados['email'] ?? '');
        $momento = (int) ($dados['at'] ?? 0);

        if ($email === '' || $momento + self::TTL_SECONDS < time()) {
            $this->forget();

            return null;
        }

        return [
            'email' => $email,
            'name' => (string) ($dados['name'] ?? ''),
        ];
    }

    public function forget(): void
    {
        Session::forget(self::KEY);
    }
}

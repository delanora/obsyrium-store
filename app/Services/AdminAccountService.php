<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\AdminRepository;
use App\Support\Password;

/**
 * Troca de senha do administrador logado.
 *
 * A senha atual é exigida mesmo com a sessão aberta: é o que impede alguém que
 * pegou o navegador destravado de trocar a senha e tomar a conta. A régua da
 * senha nova é a mesma de `Password`, usada no cadastro do cliente e na criação
 * de membro da equipe.
 *
 * A conta não pode continuar com a senha antiga: trocar por ela mesma seria
 * uma operação sem efeito que parece ter dado certo.
 */
final class AdminAccountService
{
    public function __construct(private readonly AdminRepository $admins)
    {
    }

    /**
     * @param array<string, mixed> $dados
     *
     * @return list<string> erros; vazio quando a senha foi trocada
     */
    public function changePassword(int $adminId, array $dados): array
    {
        $atual = (string) ($dados['current_password'] ?? '');
        $nova = (string) ($dados['password'] ?? '');
        $confirmacao = (string) ($dados['password_confirmation'] ?? '');

        $admin = $this->admins->findById($adminId);

        if ($admin === null) {
            return ['Conta não encontrada. Entre de novo no painel.'];
        }

        $hashAtual = (string) ($admin['password'] ?? '');

        if ($atual === '' || !password_verify($atual, $hashAtual)) {
            return ['A senha atual não confere.'];
        }

        $erros = array_values(Password::errors($nova, $confirmacao));

        if ($nova !== '' && password_verify($nova, $hashAtual)) {
            $erros[] = 'A senha nova precisa ser diferente da atual.';
        }

        if ($erros !== []) {
            return $erros;
        }

        $this->admins->updatePassword($adminId, password_hash($nova, PASSWORD_ARGON2ID));

        return [];
    }
}

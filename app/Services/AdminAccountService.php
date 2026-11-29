<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\AdminRepository;
use App\Repositories\PasswordAttemptRepository;
use App\Support\Password;

/**
 * Troca de senha do administrador logado.
 *
 * A senha atual é exigida mesmo com a sessão aberta: é o que impede alguém que
 * pegou o navegador destravado de trocar a senha e tomar a conta. Como o
 * formulário aceita a senha atual, ele também é um alvo de adivinhação — por
 * isso cinco erros no par conta + IP travam novas tentativas por quinze
 * minutos, mesmo que a sexta mande a senha certa. Acertar limpa o contador.
 *
 * A régua da senha nova é a mesma de `Password`, usada no cadastro do cliente e
 * na criação de membro da equipe, e a conta não pode continuar com a senha
 * antiga: trocar por ela mesma seria uma operação sem efeito que parece ter
 * dado certo.
 */
final class AdminAccountService
{
    private const WINDOW_MINUTES = 15;
    private const MAX_FAILURES = 5;
    private const KEEP_MINUTES = 24 * 60;

    public function __construct(
        private readonly AdminRepository $admins,
        private readonly PasswordAttemptRepository $attempts,
    ) {
    }

    /**
     * @param array<string, mixed> $dados
     *
     * @return list<string> erros; vazio quando a senha foi trocada
     */
    public function changePassword(int $adminId, string $ip, array $dados): array
    {
        $atual = (string) ($dados['current_password'] ?? '');
        $nova = (string) ($dados['password'] ?? '');
        $confirmacao = (string) ($dados['password_confirmation'] ?? '');

        $bloqueio = $this->blockedFor($adminId, $ip);

        if ($bloqueio !== null) {
            return [$bloqueio];
        }

        $admin = $this->admins->findById($adminId);

        if ($admin === null) {
            return ['Conta não encontrada. Entre de novo no painel.'];
        }

        $hashAtual = (string) ($admin['password'] ?? '');

        if ($atual === '' || !password_verify($atual, $hashAtual)) {
            $this->attempts->record($adminId, $ip);
            $this->attempts->purgeBefore(self::KEEP_MINUTES);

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
        $this->attempts->clearForAdmin($adminId);

        return [];
    }

    /**
     * @return string|null aviso de bloqueio, ou null quando ainda pode tentar
     */
    private function blockedFor(int $adminId, string $ip): ?string
    {
        $falhas = $this->attempts->failuresFor($adminId, $ip, self::WINDOW_MINUTES);

        if ($falhas['total'] < self::MAX_FAILURES) {
            return null;
        }

        $idade = $falhas['idade'] ?? 0;
        $restam = max(1, self::WINDOW_MINUTES * 60 - $idade);
        $minutos = max(1, (int) ceil($restam / 60));

        return sprintf(
            'Muitas tentativas de senha atual. Tente de novo em %d minuto%s.',
            $minutos,
            $minutos === 1 ? '' : 's'
        );
    }
}

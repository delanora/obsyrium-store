<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\AdminRepository;
use App\Support\AdminRole;
use App\Support\Password;

/**
 * Equipe do painel: quem entra, com qual papel e se está ativo.
 *
 * Duas travas existem para ninguém trancar o painel: um administrador não muda
 * o próprio papel nem desativa a própria conta, e a última conta de
 * administração ativa não pode ser rebaixada ou desativada.
 */
final class AdminTeamService
{
    public function __construct(private readonly AdminRepository $admins)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->admins->all();
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{errors: array<string, string>, values: array<string, string>, id: int, email: string, role: string}
     */
    public function create(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        $email = mb_strtolower(trim((string) ($input['email'] ?? '')));
        $role = (string) ($input['role'] ?? AdminRole::OPERATOR);
        $password = (string) ($input['password'] ?? '');
        $confirmation = (string) ($input['password_confirmation'] ?? '');

        $errors = [];

        if (mb_strlen($name) < 3 || mb_strlen($name) > 120) {
            $errors['name'] = 'O nome precisa ter de 3 a 120 caracteres.';
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Informe um e-mail válido.';
        } elseif ($this->admins->emailExists($email)) {
            $errors['email'] = 'Já existe uma conta de administração com este e-mail.';
        }

        if (!AdminRole::isValid($role)) {
            $errors['role'] = 'Escolha um papel válido.';
        }

        $errors += Password::errors($password, $confirmation);

        if ($errors !== []) {
            return [
                'errors' => $errors,
                'values' => ['name' => $name, 'email' => $email, 'role' => $role],
                'id' => 0,
                'email' => $email,
                'role' => $role,
            ];
        }

        $id = $this->admins->create($name, $email, password_hash($password, PASSWORD_ARGON2ID), $role);

        return ['errors' => [], 'values' => [], 'id' => $id, 'email' => $email, 'role' => $role];
    }

    public function updateRole(int $id, string $role, int $authorId): ?string
    {
        if ($id === $authorId) {
            return 'Você não pode mudar o próprio papel.';
        }

        if (!AdminRole::isValid($role)) {
            return 'Escolha um papel válido.';
        }

        $alvo = $this->admins->findById($id);

        if ($alvo === null) {
            return 'Membro não encontrado.';
        }

        if ($alvo['role'] === AdminRole::ADMIN && $role !== AdminRole::ADMIN && $this->admins->countActiveExcluding($id) === 0) {
            return 'O painel precisa de ao menos um administrador ativo.';
        }

        $this->admins->updateRole($id, $role);

        return null;
    }

    public function toggle(int $id, int $authorId): ?string
    {
        if ($id === $authorId) {
            return 'Você não pode desativar a própria conta.';
        }

        $alvo = $this->admins->findById($id);

        if ($alvo === null) {
            return 'Membro não encontrado.';
        }

        if ($alvo['is_active'] && $this->admins->countActiveExcluding($id) === 0) {
            return 'O painel precisa de ao menos uma conta ativa.';
        }

        $this->admins->setActive($id, !$alvo['is_active']);

        return null;
    }

}

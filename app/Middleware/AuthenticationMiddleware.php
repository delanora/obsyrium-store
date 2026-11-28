<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Database\Connection;
use App\Repositories\AdminRepository;
use App\Repositories\UserRepository;
use App\Support\Auth;
use App\Support\Session;
use PDO;

/**
 * Reconhece o cliente e o administrador a cada requisição.
 *
 * A sessão guarda só o identificador. Aqui ele vira a conta lida do banco, e a
 * conta só continua valendo se ainda existir, estiver ativa e (no cliente) não
 * tiver sido excluída. Quando não vale, a sessão daquele lado é encerrada antes
 * de a rota rodar — nenhum controller precisa repetir essa conferência.
 *
 * Sem sessão de cliente nem de administrador, nada é consultado: visitante não
 * paga o custo de duas consultas por página.
 */
final class AuthenticationMiddleware
{
    /**
     * O banco pode ser passado nos testes, que usam o descartável; no front
     * controller fica nulo e vale a conexão normal da aplicação.
     */
    public function __construct(private readonly ?PDO $pdo = null)
    {
    }

    public function handle(): void
    {
        Auth::reset();

        $userId = Session::userId();
        $adminId = Session::adminId();

        if ($userId === null && $adminId === null) {
            return;
        }

        $pdo = $this->pdo ?? Connection::get();

        $this->resolveUser(new UserRepository($pdo), $userId);
        $this->resolveAdmin(new AdminRepository($pdo), $adminId);
    }

    private function resolveUser(UserRepository $users, ?int $userId): void
    {
        if ($userId === null) {
            return;
        }

        $usuario = $users->findById($userId);

        if ($usuario === null || !$usuario['is_active'] || $usuario['deleted_at'] !== null) {
            Session::forgetUser();

            return;
        }

        Auth::setUser($usuario);
    }

    private function resolveAdmin(AdminRepository $admins, ?int $adminId): void
    {
        if ($adminId === null) {
            return;
        }

        $admin = $admins->findById($adminId);

        if ($admin === null || !$admin['is_active']) {
            Session::adminLogout();

            return;
        }

        Auth::setAdmin($admin);
    }
}

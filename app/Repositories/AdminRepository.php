<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\AdminRole;
use PDO;

/*
 * Leitura e escrita das contas de administração.
 *
 * A senha é sempre gravada como hash (Argon2id, o mesmo do cliente); o
 * repositório não guarda nem devolve senha em texto.
 */
final class AdminRepository
{
    private const COLUNAS = 'id, name, email, role, password, is_active, last_login_at, created_at';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByEmail(string $email): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT ' . self::COLUNAS . ' FROM admins WHERE email = :email LIMIT 1'
        );

        $consulta->bindValue(':email', mb_strtolower(trim($email)));
        $consulta->execute();

        $linha = $consulta->fetch();

        return $linha === false ? null : $this->hidratar($linha);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT ' . self::COLUNAS . ' FROM admins WHERE id = :id LIMIT 1'
        );

        $consulta->bindValue(':id', $id, PDO::PARAM_INT);
        $consulta->execute();

        $linha = $consulta->fetch();

        return $linha === false ? null : $this->hidratar($linha);
    }

    public function create(string $name, string $email, string $hash, string $role = AdminRole::ADMIN): int
    {
        $consulta = $this->pdo->prepare(
            'INSERT INTO admins (name, email, password, role)
             VALUES (:name, :email, :password, :role)'
        );

        $consulta->bindValue(':name', trim($name));
        $consulta->bindValue(':email', mb_strtolower(trim($email)));
        $consulta->bindValue(':password', $hash);
        $consulta->bindValue(':role', AdminRole::isValid($role) ? $role : AdminRole::ADMIN);
        $consulta->execute();

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $consulta = $this->pdo->query(
            'SELECT ' . self::COLUNAS . ' FROM admins ORDER BY is_active DESC, name ASC'
        );

        return array_map(
            fn (array $linha): array => $this->hidratar($linha),
            $consulta->fetchAll()
        );
    }

    public function updateRole(int $id, string $role): void
    {
        $consulta = $this->pdo->prepare('UPDATE admins SET role = :role WHERE id = :id');

        $consulta->bindValue(':role', $role);
        $consulta->bindValue(':id', $id, PDO::PARAM_INT);
        $consulta->execute();
    }

    public function setActive(int $id, bool $active): void
    {
        $consulta = $this->pdo->prepare('UPDATE admins SET is_active = :active WHERE id = :id');

        $consulta->bindValue(':active', $active ? 1 : 0, PDO::PARAM_INT);
        $consulta->bindValue(':id', $id, PDO::PARAM_INT);
        $consulta->execute();
    }

    /**
     * Quantas contas ativas existem além desta. Serve para não desativar a
     * última porta de entrada do painel.
     */
    public function countActiveExcluding(int $id): int
    {
        $consulta = $this->pdo->prepare('SELECT COUNT(*) FROM admins WHERE is_active = 1 AND id <> :id');
        $consulta->bindValue(':id', $id, PDO::PARAM_INT);
        $consulta->execute();

        return (int) $consulta->fetchColumn();
    }

    public function emailExists(string $email): bool
    {
        $consulta = $this->pdo->prepare('SELECT 1 FROM admins WHERE email = :email LIMIT 1');

        $consulta->bindValue(':email', mb_strtolower(trim($email)));
        $consulta->execute();

        return $consulta->fetchColumn() !== false;
    }

    public function updatePassword(int $id, string $hash): void
    {
        $consulta = $this->pdo->prepare('UPDATE admins SET password = :password WHERE id = :id');

        $consulta->bindValue(':password', $hash);
        $consulta->bindValue(':id', $id, PDO::PARAM_INT);
        $consulta->execute();
    }

    public function touchLastLogin(int $id): void
    {
        $consulta = $this->pdo->prepare('UPDATE admins SET last_login_at = NOW() WHERE id = :id');

        $consulta->bindValue(':id', $id, PDO::PARAM_INT);
        $consulta->execute();
    }

    /**
     * @param array<string, mixed> $linha
     *
     * @return array<string, mixed>
     */
    private function hidratar(array $linha): array
    {
        return [
            'id' => (int) $linha['id'],
            'name' => (string) $linha['name'],
            'email' => (string) $linha['email'],
            'role' => (string) ($linha['role'] ?? AdminRole::ADMIN),
            'password' => (string) $linha['password'],
            'is_active' => (int) $linha['is_active'] === 1,
            'last_login_at' => $linha['last_login_at'],
            'created_at' => (string) $linha['created_at'],
        ];
    }
}

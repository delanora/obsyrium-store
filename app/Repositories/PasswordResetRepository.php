<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

/**
 * Tokens de redefinição de senha.
 *
 * Só o SHA-256 do token fica no banco. A consulta que vale é a que junta com
 * `users` e exige token não usado e dentro do prazo, então um link velho não
 * abre a tela nem redefine nada.
 */
final class PasswordResetRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * O prazo é somado pelo próprio MySQL: o relógio do banco e o do PHP não
     * estão necessariamente no mesmo fuso, e a validade é conferida com
     * `NOW()` na consulta.
     */
    public function create(int $userId, string $tokenHash, int $ttlMinutes): void
    {
        $consulta = $this->pdo->prepare(
            'INSERT INTO password_resets (user_id, token_hash, expires_at)
             VALUES (:user, :hash, TIMESTAMPADD(MINUTE, :minutos, NOW()))'
        );

        $consulta->bindValue(':user', $userId, PDO::PARAM_INT);
        $consulta->bindValue(':hash', $tokenHash);
        $consulta->bindValue(':minutos', max(1, $ttlMinutes), PDO::PARAM_INT);
        $consulta->execute();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findValid(string $tokenHash): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT r.id, r.user_id, r.expires_at, u.name, u.email, u.is_active, u.deleted_at
               FROM password_resets r
               INNER JOIN users u ON u.id = r.user_id
              WHERE r.token_hash = :hash
                AND r.used_at IS NULL
                AND r.expires_at > NOW()
                AND u.is_active = 1
                AND u.deleted_at IS NULL
              LIMIT 1'
        );

        $consulta->bindValue(':hash', $tokenHash);
        $consulta->execute();

        $linha = $consulta->fetch();

        if ($linha === false) {
            return null;
        }

        return [
            'id' => (int) $linha['id'],
            'user_id' => (int) $linha['user_id'],
            'expires_at' => (string) $linha['expires_at'],
            'name' => (string) $linha['name'],
            'email' => (string) $linha['email'],
            'is_active' => (int) $linha['is_active'] === 1,
            'deleted_at' => $linha['deleted_at'],
        ];
    }

    public function markUsed(int $id): void
    {
        $consulta = $this->pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE id = :id AND used_at IS NULL');
        $consulta->bindValue(':id', $id, PDO::PARAM_INT);
        $consulta->execute();
    }

    public function deleteForUser(int $userId): void
    {
        $consulta = $this->pdo->prepare('DELETE FROM password_resets WHERE user_id = :user');
        $consulta->bindValue(':user', $userId, PDO::PARAM_INT);
        $consulta->execute();
    }

    /**
     * Segundos desde o último pedido, contados pelo MySQL (mesmo relógio de
     * `NOW()` que decide a validade).
     */
    public function secondsSinceLast(int $userId): ?int
    {
        $consulta = $this->pdo->prepare(
            'SELECT TIMESTAMPDIFF(SECOND, created_at, NOW())
               FROM password_resets
              WHERE user_id = :user
              ORDER BY id DESC
              LIMIT 1'
        );

        $consulta->bindValue(':user', $userId, PDO::PARAM_INT);
        $consulta->execute();

        $valor = $consulta->fetchColumn();

        return $valor === false ? null : (int) $valor;
    }
}

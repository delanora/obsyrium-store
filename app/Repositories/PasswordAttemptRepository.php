<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

/**
 * Falhas de "senha atual" na troca de senha do painel, por conta + IP.
 *
 * A janela usa `NOW()` do banco, como no bloqueio de login: o relógio do PHP
 * pode estar em outro fuso e um corte calculado nele desligaria o limite sem
 * ninguém perceber.
 */
final class PasswordAttemptRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function record(int $adminId, string $ip): void
    {
        $consulta = $this->pdo->prepare(
            'INSERT INTO admin_password_attempts (admin_id, ip) VALUES (:admin_id, :ip)'
        );

        $consulta->bindValue(':admin_id', $adminId, PDO::PARAM_INT);
        $consulta->bindValue(':ip', $ip);
        $consulta->execute();
    }

    /**
     * @return array{total: int, idade: int|null} idade em segundos da falha mais antiga da janela
     */
    public function failuresFor(int $adminId, string $ip, int $janelaMinutos): array
    {
        $consulta = $this->pdo->prepare(
            'SELECT COUNT(*) AS total, TIMESTAMPDIFF(SECOND, MIN(created_at), NOW()) AS idade
               FROM admin_password_attempts
              WHERE admin_id = :admin_id
                AND ip = :ip
                AND created_at >= DATE_SUB(NOW(), INTERVAL :janela MINUTE)'
        );

        $consulta->bindValue(':admin_id', $adminId, PDO::PARAM_INT);
        $consulta->bindValue(':ip', $ip);
        $consulta->bindValue(':janela', $janelaMinutos, PDO::PARAM_INT);
        $consulta->execute();

        $linha = $consulta->fetch();

        return [
            'total' => (int) ($linha['total'] ?? 0),
            'idade' => $linha['idade'] === null ? null : (int) $linha['idade'],
        ];
    }

    public function clearForAdmin(int $adminId): void
    {
        $consulta = $this->pdo->prepare('DELETE FROM admin_password_attempts WHERE admin_id = :admin_id');
        $consulta->bindValue(':admin_id', $adminId, PDO::PARAM_INT);
        $consulta->execute();
    }

    public function purgeBefore(int $minutos): void
    {
        $janela = max(1, $minutos);

        $this->pdo->exec(
            "DELETE FROM admin_password_attempts WHERE created_at < DATE_SUB(NOW(), INTERVAL {$janela} MINUTE)"
        );
    }
}

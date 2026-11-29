<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

/**
 * Erros de cupom por conta + IP, na janela do bloqueio.
 *
 * O relógio é o do banco, como no bloqueio de login: um corte calculado no PHP
 * pode cair no futuro se os fusos divergirem e desligar o limite.
 */
final class CouponAttemptRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function record(?int $userId, string $ip): void
    {
        $consulta = $this->pdo->prepare(
            'INSERT INTO coupon_attempts (user_id, ip) VALUES (:user_id, :ip)'
        );

        $consulta->bindValue(':user_id', $userId, $userId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $consulta->bindValue(':ip', $ip);
        $consulta->execute();
    }

    /**
     * @return array{total: int, idade: int|null}
     */
    public function failuresFor(?int $userId, string $ip, int $janelaMinutos): array
    {
        $consulta = $this->pdo->prepare(
            'SELECT COUNT(*) AS total, TIMESTAMPDIFF(SECOND, MIN(created_at), NOW()) AS idade
               FROM coupon_attempts
              WHERE user_id <=> :user_id
                AND ip <=> :ip
                AND created_at >= DATE_SUB(NOW(), INTERVAL :janela MINUTE)'
        );

        $consulta->bindValue(':user_id', $userId, $userId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $consulta->bindValue(':ip', $ip);
        $consulta->bindValue(':janela', $janelaMinutos, PDO::PARAM_INT);
        $consulta->execute();

        $linha = $consulta->fetch();

        return [
            'total' => (int) ($linha['total'] ?? 0),
            'idade' => $linha['idade'] === null ? null : (int) $linha['idade'],
        ];
    }

    public function clearFor(?int $userId): void
    {
        $consulta = $this->pdo->prepare('DELETE FROM coupon_attempts WHERE user_id <=> :user_id');
        $consulta->bindValue(':user_id', $userId, $userId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $consulta->execute();
    }

    public function purgeBefore(int $minutos): void
    {
        $janela = max(1, $minutos);

        $this->pdo->exec(
            "DELETE FROM coupon_attempts WHERE created_at < DATE_SUB(NOW(), INTERVAL {$janela} MINUTE)"
        );
    }
}

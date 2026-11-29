<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

/**
 * Cadastros por IP, base do limite de taxa do formulário de criação de conta.
 *
 * A janela de tempo usa `NOW()` do banco, pelo mesmo motivo de
 * `LoginAttemptRepository`: o relógio do PHP e o do banco podem estar em fusos
 * diferentes, e um corte calculado no PHP poderia cair no futuro.
 */
final class RegistrationAttemptRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function record(string $ip): void
    {
        $consulta = $this->pdo->prepare('INSERT INTO registration_attempts (ip) VALUES (:ip)');
        $consulta->bindValue(':ip', $ip);
        $consulta->execute();
    }

    /**
     * @return array{total: int, idade: int|null} idade em segundos do cadastro mais antigo
     */
    public function countForIp(string $ip, int $janelaMinutos): array
    {
        $janela = max(1, $janelaMinutos);

        $consulta = $this->pdo->prepare(
            'SELECT COUNT(*) AS total,
                    TIMESTAMPDIFF(SECOND, MIN(created_at), NOW()) AS idade
               FROM registration_attempts
              WHERE ip = :ip
                AND created_at >= DATE_SUB(NOW(), INTERVAL ' . $janela . ' MINUTE)'
        );

        $consulta->bindValue(':ip', $ip);
        $consulta->execute();

        $linha = $consulta->fetch();

        return [
            'total' => (int) ($linha['total'] ?? 0),
            'idade' => $linha['idade'] !== null ? (int) $linha['idade'] : null,
        ];
    }

    public function purgeBefore(int $minutos): void
    {
        $janela = max(1, $minutos);

        $this->pdo->exec(
            "DELETE FROM registration_attempts WHERE created_at < DATE_SUB(NOW(), INTERVAL {$janela} MINUTE)"
        );
    }
}

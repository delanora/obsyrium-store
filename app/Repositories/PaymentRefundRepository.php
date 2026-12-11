<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

/**
 * Persistência dos reembolsos.
 *
 * A soma dos reembolsos não confirmados e confirmados é lida com a cobrança
 * travada (`PaymentRefundService`), então duas solicitações simultâneas não
 * passam do valor aprovado.
 */
final class PaymentRefundRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed> $dados
     */
    public function insert(array $dados): int
    {
        $consulta = $this->pdo->prepare(
            'INSERT INTO payment_refunds
                (payment_id, provider, status, amount_cents, currency, reason, idempotency_key,
                 external_id, requested_by, actor, confirmed_at)
             VALUES
                (:cobranca, :provedor, :situacao, :valor, :moeda, :motivo, :chave,
                 :externo, :origem, :autor, :confirmado)'
        );

        $consulta->execute([
            ':cobranca' => (int) $dados['payment_id'],
            ':provedor' => (string) $dados['provider'],
            ':situacao' => (string) $dados['status'],
            ':valor' => (int) $dados['amount_cents'],
            ':moeda' => (string) $dados['currency'],
            ':motivo' => (string) $dados['reason'],
            ':chave' => (string) $dados['idempotency_key'],
            ':externo' => $dados['external_id'] ?? null,
            ':origem' => (string) ($dados['requested_by'] ?? 'loja'),
            ':autor' => $dados['actor'] ?? null,
            ':confirmado' => $dados['confirmed_at'] ?? null,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id, bool $lock = false): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT * FROM payment_refunds WHERE id = :id LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
        );
        $consulta->execute([':id' => $id]);

        $linha = $consulta->fetch();

        return is_array($linha) ? $linha : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByKey(string $key, bool $lock = false): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT * FROM payment_refunds WHERE idempotency_key = :chave LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
        );
        $consulta->execute([':chave' => $key]);

        $linha = $consulta->fetch();

        return is_array($linha) ? $linha : null;
    }

    /**
     * Soma comprometida: pendentes, em processamento e confirmados. Um
     * reembolso recusado ou cancelado libera o valor de volta.
     *
     * A leitura travada (`FOR UPDATE`) vale nas decisões dentro da transação:
     * no isolamento repetível do InnoDB, uma leitura comum poderia devolver o
     * retrato anterior à espera pelo bloqueio da cobrança. A cobrança é
     * travada antes (ordem pedido → cobrança), então esta soma sempre enxerga
     * o que a transação anterior acabou de confirmar.
     */
    public function reservedTotal(int $paymentId, bool $lock = false): int
    {
        $consulta = $this->pdo->prepare(
            "SELECT COALESCE(SUM(amount_cents), 0)
               FROM payment_refunds
              WHERE payment_id = :cobranca
                AND status IN ('pendente', 'processando', 'confirmado')"
            . ($lock ? ' FOR UPDATE' : '')
        );
        $consulta->execute([':cobranca' => $paymentId]);

        return (int) $consulta->fetchColumn();
    }

    public function confirmedTotal(int $paymentId, bool $lock = false): int
    {
        $consulta = $this->pdo->prepare(
            "SELECT COALESCE(SUM(amount_cents), 0)
               FROM payment_refunds
              WHERE payment_id = :cobranca
                AND status = 'confirmado'"
            . ($lock ? ' FOR UPDATE' : '')
        );
        $consulta->execute([':cobranca' => $paymentId]);

        return (int) $consulta->fetchColumn();
    }

    /**
     * Reembolso já vinculado a um identificador externo do provedor.
     *
     * @return array<string, mixed>|null
     */
    public function findByExternalId(string $provider, string $externalId, bool $lock = false): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT * FROM payment_refunds
              WHERE provider = :provedor AND external_id = :externo
              LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
        );
        $consulta->execute([':provedor' => $provider, ':externo' => $externalId]);

        $linha = $consulta->fetch();

        return is_array($linha) ? $linha : null;
    }

    /**
     * @param array<string, mixed> $dados
     */
    public function update(int $id, array $dados): void
    {
        $permitidos = ['status', 'external_id', 'confirmed_at', 'actor'];
        $partes = [];
        $parametros = [':id' => $id];

        foreach ($permitidos as $campo) {
            if (!array_key_exists($campo, $dados)) {
                continue;
            }

            $partes[] = $campo . ' = :' . $campo;
            $parametros[':' . $campo] = $dados[$campo];
        }

        $this->pdo->prepare(
            sprintf('UPDATE payment_refunds SET %s WHERE id = :id', implode(', ', $partes))
        )->execute($parametros);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forCharge(int $paymentId): array
    {
        $consulta = $this->pdo->prepare(
            'SELECT * FROM payment_refunds WHERE payment_id = :cobranca ORDER BY created_at ASC, id ASC'
        );
        $consulta->execute([':cobranca' => $paymentId]);

        return $consulta->fetchAll();
    }
}

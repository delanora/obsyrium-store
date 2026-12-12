<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\PaymentMetadata;
use JsonException;
use PDO;
use PDOException;

/**
 * Persistência da cobrança, das tentativas, do histórico e das inconsistências.
 *
 * Só SQL: nenhuma regra de transição mora aqui. Os métodos com `$lock` fazem
 * `SELECT ... FOR UPDATE` e precisam rodar dentro de uma transação — é o
 * chamador (PaymentService/PaymentRefundService) que define a ordem de
 * travamento e o que fazer com o resultado.
 */
final class PaymentRepository
{
    private const CHARGE_FIELDS = ['status', 'external_id', 'paid_at', 'expires_at', 'approved_order_id'];

    private const ATTEMPT_FIELDS = ['status', 'provider_attempt_id', 'result', 'error_code', 'error_message'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findOrderByNumber(string $number, bool $lock = false): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT id, number, user_id, status, subtotal_cents, discount_cents, shipping_cents, total_cents, coupon_code
               FROM orders
              WHERE number = :numero
              LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
        );
        $consulta->execute([':numero' => $number]);

        $linha = $consulta->fetch();

        return $linha === false ? null : $linha;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findOrderById(int $id, bool $lock = false): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT id, number, user_id, status, subtotal_cents, discount_cents, shipping_cents, total_cents, coupon_code
               FROM orders
              WHERE id = :id
              LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
        );
        $consulta->execute([':id' => $id]);

        return self::row($consulta->fetch());
    }

    /**
     * @param array<string, mixed> $dados
     */
    public function insertCharge(array $dados): int
    {
        $consulta = $this->pdo->prepare(
            'INSERT INTO payments
                (order_id, provider, method, status, amount_cents, currency, installments,
                 external_id, expires_at, paid_at, commercial_snapshot)
             VALUES
                (:pedido, :provedor, :modalidade, :situacao, :valor, :moeda, :parcelas,
                 :externo, :vence, :pago, :retrato)'
        );

        $consulta->execute([
            ':pedido' => (int) $dados['order_id'],
            ':provedor' => (string) $dados['provider'],
            ':modalidade' => (string) $dados['method'],
            ':situacao' => (string) $dados['status'],
            ':valor' => (int) $dados['amount_cents'],
            ':moeda' => (string) $dados['currency'],
            ':parcelas' => (int) $dados['installments'],
            ':externo' => $dados['external_id'] ?? null,
            ':vence' => $dados['expires_at'] ?? null,
            ':pago' => $dados['paid_at'] ?? null,
            ':retrato' => self::json($dados['commercial_snapshot'] ?? null),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findCharge(int $id, bool $lock = false): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT * FROM payments WHERE id = :id LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
        );
        $consulta->execute([':id' => $id]);

        return self::row($consulta->fetch());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findChargeByExternalId(string $provider, string $externalId, bool $lock = false): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT * FROM payments
              WHERE provider = :provedor AND external_id = :externo
              LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
        );
        $consulta->execute([':provedor' => $provider, ':externo' => $externalId]);

        return self::row($consulta->fetch());
    }

    /**
     * Cobrança que já recebeu dinheiro: aprovada ou reembolsada. Reembolso
     * integral não libera o pedido para outra cobrança — o dinheiro entrou e
     * voltou, e a nova cobrança exige conciliação.
     *
     * @return array<string, mixed>|null
     */
    public function approvedChargeForOrder(int $orderId, bool $lock = false): ?array
    {
        $consulta = $this->pdo->prepare(
            "SELECT * FROM payments
              WHERE order_id = :pedido AND status IN ('aprovado', 'reembolsado')
              ORDER BY id ASC
              LIMIT 1" . ($lock ? ' FOR UPDATE' : '')
        );
        $consulta->execute([':pedido' => $orderId]);

        return self::row($consulta->fetch());
    }

    /**
     * Cobrança com resultado incerto do pedido, se houver. Enquanto ela
     * existir, outra cobrança do mesmo pedido não pode nascer: repetir a
     * tentativa poderia cobrar duas vezes.
     *
     * @return array<string, mixed>|null
     */
    public function uncertainChargeForOrder(int $orderId, bool $lock = false): ?array
    {
        $consulta = $this->pdo->prepare(
            "SELECT * FROM payments
              WHERE order_id = :pedido AND status = 'incerto'
              LIMIT 1" . ($lock ? ' FOR UPDATE' : '')
        );
        $consulta->execute([':pedido' => $orderId]);

        return self::row($consulta->fetch());
    }

    /**
     * Cobrança ainda aberta do pedido. Enquanto existir uma pendente,
     * processando ou incerta, o pedido não aceita outra cobrança.
     *
     * @return array<string, mixed>|null
     */
    public function openChargeForOrder(int $orderId, bool $lock = false): ?array
    {
        $consulta = $this->pdo->prepare(
            "SELECT * FROM payments
              WHERE order_id = :pedido
                AND status IN ('pendente', 'processando', 'incerto')
              ORDER BY id ASC
              LIMIT 1" . ($lock ? ' FOR UPDATE' : '')
        );
        $consulta->execute([':pedido' => $orderId]);

        return self::row($consulta->fetch());
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function chargesForOrder(int $orderId): array
    {
        $consulta = $this->pdo->prepare(
            'SELECT * FROM payments WHERE order_id = :pedido ORDER BY created_at ASC, id ASC'
        );
        $consulta->execute([':pedido' => $orderId]);

        return array_map([self::class, 'row'], $consulta->fetchAll());
    }

    /**
     * @param array<string, mixed> $dados
     */
    public function updateCharge(int $id, array $dados): void
    {
        [$sql, $parametros] = self::update('payments', $id, self::CHARGE_FIELDS, $dados);

        $this->pdo->prepare($sql)->execute($parametros);
    }

    /**
     * @param array<string, mixed> $dados
     */
    public function insertAttempt(array $dados): int
    {
        $codigo = PaymentMetadata::code($dados['error_code'] ?? null);

        $consulta = $this->pdo->prepare(
            'INSERT INTO payment_attempts
                (payment_id, provider, method, status, amount_cents, installments, idempotency_key,
                 provider_attempt_id, result, error_code, error_message)
             VALUES
                (:cobranca, :provedor, :modalidade, :situacao, :valor, :parcelas, :chave,
                 :externo, :resultado, :codigo, :mensagem)'
        );

        $consulta->execute([
            ':cobranca' => (int) $dados['payment_id'],
            ':provedor' => (string) $dados['provider'],
            ':modalidade' => (string) $dados['method'],
            ':situacao' => (string) $dados['status'],
            ':valor' => (int) $dados['amount_cents'],
            ':parcelas' => (int) $dados['installments'],
            ':chave' => (string) $dados['idempotency_key'],
            ':externo' => PaymentMetadata::externalId($dados['provider_attempt_id'] ?? null),
            ':resultado' => self::json(PaymentMetadata::result($dados['result'] ?? null)),
            ':codigo' => $codigo,
            ':mensagem' => PaymentMetadata::messageFromCode($codigo),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findAttempt(int $id, bool $lock = false): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT * FROM payment_attempts WHERE id = :id LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
        );
        $consulta->execute([':id' => $id]);

        return self::row($consulta->fetch());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findAttemptByKey(string $key, bool $lock = false): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT * FROM payment_attempts WHERE idempotency_key = :chave LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
        );
        $consulta->execute([':chave' => $key]);

        return self::row($consulta->fetch());
    }

    /**
     * A tentativa mais recente que ainda pode cobrar ou já cobrou sem resposta.
     *
     * @return array<string, mixed>|null
     */
    public function openAttemptForCharge(int $paymentId, bool $lock = false): ?array
    {
        $consulta = $this->pdo->prepare(
            "SELECT * FROM payment_attempts
              WHERE payment_id = :cobranca
                AND status IN ('pendente', 'processando', 'incerta')
              ORDER BY created_at DESC, id DESC
              LIMIT 1" . ($lock ? ' FOR UPDATE' : '')
        );
        $consulta->execute([':cobranca' => $paymentId]);

        return self::row($consulta->fetch());
    }


    /**
     * @return list<array<string, mixed>>
     */
    public function attemptsForCharge(int $paymentId): array
    {
        $consulta = $this->pdo->prepare(
            'SELECT * FROM payment_attempts WHERE payment_id = :cobranca ORDER BY created_at ASC, id ASC'
        );
        $consulta->execute([':cobranca' => $paymentId]);

        return array_map([self::class, 'row'], $consulta->fetchAll());
    }

    /**
     * @param array<string, mixed> $dados
     */
    public function updateAttempt(int $id, array $dados): void
    {
        [$sql, $parametros] = self::update('payment_attempts', $id, self::ATTEMPT_FIELDS, $dados);

        $this->pdo->prepare($sql)->execute($parametros);
    }

    /**
     * @param array<string, mixed> $dados
     */
    public function insertTransaction(array $dados): int
    {
        $consulta = $this->pdo->prepare(
            'INSERT INTO payment_transactions
                (payment_id, attempt_id, refund_id, type, from_status, to_status,
                 amount_cents, currency, origin, external_id, actor, note)
             VALUES
                (:cobranca, :tentativa, :reembolso, :tipo, :de, :para,
                 :valor, :moeda, :origem, :externo, :autor, :nota)'
        );

        $consulta->execute([
            ':cobranca' => (int) $dados['payment_id'],
            ':tentativa' => $dados['attempt_id'] ?? null,
            ':reembolso' => $dados['refund_id'] ?? null,
            ':tipo' => (string) $dados['type'],
            ':de' => $dados['from_status'] ?? null,
            ':para' => $dados['to_status'] ?? null,
            ':valor' => PaymentMetadata::amount($dados['amount_cents'] ?? 0, true, true) ?? 0,
            ':moeda' => PaymentMetadata::currency($dados['currency'] ?? null) ?? 'BRL',
            ':origem' => (string) $dados['origin'],
            ':externo' => PaymentMetadata::externalId($dados['external_id'] ?? null),
            ':autor' => PaymentMetadata::adminNote($dados['actor'] ?? null, 80),
            ':nota' => PaymentMetadata::adminNote($dados['note'] ?? null),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function transactionsForCharge(int $paymentId): array
    {
        $consulta = $this->pdo->prepare(
            'SELECT * FROM payment_transactions WHERE payment_id = :cobranca ORDER BY created_at ASC, id ASC'
        );
        $consulta->execute([':cobranca' => $paymentId]);

        return array_map([self::class, 'row'], $consulta->fetchAll());
    }

    /**
     * Registra a divergência; repetir o mesmo evento não abre outra.
     *
     * @param array<string, mixed> $dados
     */
    public function insertInconsistency(array $dados): ?int
    {
        $consulta = $this->pdo->prepare(
            'INSERT INTO payment_inconsistencies
                (provider, kind, order_id, payment_id, external_id, amount_cents, currency, details)
             VALUES
                (:provedor, :tipo, :pedido, :cobranca, :externo, :valor, :moeda, :detalhes)'
        );

        $valor = $dados['amount_cents'] ?? null;
        $valor = is_int($valor) && $valor >= 0 && $valor <= PaymentMetadata::MAX_AMOUNT_CENTS
            ? $valor
            : null;

        $moeda = $dados['currency'] ?? null;
        $moeda = is_string($moeda) && preg_match('/^[A-Z]{3}$/', strtoupper(trim($moeda))) === 1
            ? strtoupper(trim($moeda))
            : null;

        $externo = $dados['external_id'] ?? null;
        $externo = is_string($externo) && $externo !== ''
            ? mb_substr(trim($externo), 0, PaymentMetadata::MAX_EXTERNAL_ID)
            : null;

        try {
            $consulta->execute([
                ':provedor' => mb_substr((string) $dados['provider'], 0, 30),
                ':tipo' => mb_substr((string) $dados['kind'], 0, 40),
                ':pedido' => $dados['order_id'] ?? null,
                ':cobranca' => $dados['payment_id'] ?? null,
                ':externo' => $externo,
                ':valor' => $valor,
                ':moeda' => $moeda,
                ':detalhes' => self::json(PaymentMetadata::details($dados['details'] ?? null)),
            ]);
        } catch (PDOException $erro) {
            if ($erro->getCode() === '23000') {
                return null;
            }

            throw $erro;
        }

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function inconsistenciesForOrder(int $orderId): array
    {
        $consulta = $this->pdo->prepare(
            'SELECT * FROM payment_inconsistencies WHERE order_id = :pedido ORDER BY id ASC'
        );
        $consulta->execute([':pedido' => $orderId]);

        return array_map([self::class, 'row'], $consulta->fetchAll());
    }

    /**
     * @param array<string, mixed> $dados
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function update(string $table, int $id, array $permitidos, array $dados): array
    {
        $partes = [];
        $parametros = [':id' => $id];

        foreach ($permitidos as $campo) {
            if (!array_key_exists($campo, $dados)) {
                continue;
            }

            $partes[] = $campo . ' = :' . $campo;
            $parametros[':' . $campo] = $dados[$campo];
        }

        return [
            sprintf('UPDATE %s SET %s WHERE id = :id', $table, implode(', ', $partes)),
            $parametros,
        ];
    }

    private static function json(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        try {
            return json_encode($valor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException $erro) {
            throw new \RuntimeException('Não foi possível guardar o retrato financeiro.', 0, $erro);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function row(mixed $linha): ?array
    {
        return is_array($linha) ? $linha : null;
    }
}

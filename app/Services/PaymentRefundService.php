<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\PaymentRefundRepository;
use App\Repositories\PaymentRepository;
use App\Support\PaymentState;
use PDO;
use PDOException;
use Throwable;

/**
 * Reembolsos: solicitação, confirmação e recusa.
 *
 * Só cobrança aprovada recebe reembolso. A soma dos reembolsos pendentes, em
 * processamento e confirmados nunca passa do valor aprovado — a conferência
 * acontece com a cobrança travada, então duas solicitações simultâneas não
 * furam o limite. A cobrança só vira `reembolsado` quando o total confirmado
 * alcança o valor aprovado; reembolso parcial a mantém aprovada.
 *
 * Nada aqui chama o provedor, apaga cobrança ou altera o pedido: nesta etapa
 * o reembolso é registro e histórico, à espera da integração da Etapa 05.
 */
final class PaymentRefundService
{
    public const REFUND_NOT_FOUND = 'Reembolso não encontrado.';

    public const CHARGE_NOT_FOUND = 'Cobrança não encontrada.';

    public const NOT_APPROVED = 'Só uma cobrança aprovada pode ser reembolsada.';

    public const INVALID_AMOUNT = 'O valor do reembolso precisa ser maior que zero.';

    public const EXCEEDS_APPROVED = 'O reembolso passaria do valor aprovado da cobrança.';

    public const INVALID_REASON = 'Conte o motivo do reembolso (de 3 a 200 caracteres).';

    public const INVALID_KEY = 'A chave de idempotência é obrigatória e deve ter de 8 a 120 caracteres.';

    public const IDEMPOTENCY_REUSED = 'Esta chave de idempotência já foi usada com outros dados.';

    public const INVALID_EXTERNAL_ID = 'Informe o identificador externo do reembolso.';

    public const INVALID_TRANSITION = 'Esta mudança de situação do reembolso não é válida.';

    public const LOCK_ERROR = 'Outra operação financeira está em andamento para esta cobrança. Tente de novo em instantes.';

    private readonly PaymentRepository $payments;

    private readonly PaymentRefundRepository $refunds;

    public function __construct(private readonly PDO $pdo)
    {
        $this->payments = new PaymentRepository($pdo);
        $this->refunds = new PaymentRefundRepository($pdo);
    }

    /**
     * @param array<string, mixed> $dados amount_cents, reason, idempotency_key, actor
     *
     * @return array<string, mixed>
     */
    public function request(int $chargeId, array $dados): array
    {
        $valor = filter_var($dados['amount_cents'] ?? null, FILTER_VALIDATE_INT);
        $motivo = $this->reason((string) ($dados['reason'] ?? ''));
        $chave = trim((string) ($dados['idempotency_key'] ?? ''));

        if ($valor === false || $valor <= 0) {
            return ['error' => self::INVALID_AMOUNT];
        }

        if ($motivo === null) {
            return ['error' => self::INVALID_REASON];
        }

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,119}$/', $chave) !== 1) {
            return ['error' => self::INVALID_KEY];
        }

        return $this->locked(function () use ($chargeId, $valor, $motivo, $chave, $dados): array {
            $cobranca = $this->payments->findCharge($chargeId, true);

            if ($cobranca === null) {
                return ['error' => self::CHARGE_NOT_FOUND];
            }

            $existente = $this->refunds->findByKey($chave, true);

            if ($existente !== null) {
                return (int) $existente['payment_id'] === $chargeId && (int) $existente['amount_cents'] === $valor
                    ? ['refund' => $existente, 'replayed' => true]
                    : ['error' => self::IDEMPOTENCY_REUSED];
            }

            if ((string) $cobranca['status'] !== 'aprovado') {
                return ['error' => self::NOT_APPROVED];
            }

            $comprometido = $this->refunds->reservedTotal($chargeId);
            $disponivel = (int) $cobranca['amount_cents'] - $comprometido;

            if ($valor > $disponivel) {
                return ['error' => self::EXCEEDS_APPROVED];
            }

            $reembolsoId = $this->refunds->insert([
                'payment_id' => $chargeId,
                'provider' => (string) $cobranca['provider'],
                'status' => 'pendente',
                'amount_cents' => $valor,
                'currency' => (string) $cobranca['currency'],
                'reason' => $motivo,
                'idempotency_key' => $chave,
                'requested_by' => 'loja',
                'actor' => $this->short((string) ($dados['actor'] ?? ''), 80),
            ]);

            $this->payments->insertTransaction([
                'payment_id' => $chargeId,
                'refund_id' => $reembolsoId,
                'type' => 'reembolso.solicitado',
                'from_status' => null,
                'to_status' => 'pendente',
                'amount_cents' => $valor,
                'currency' => (string) $cobranca['currency'],
                'origin' => 'loja',
                'note' => $motivo,
                'actor' => $this->short((string) ($dados['actor'] ?? ''), 80),
            ]);

            return ['refund' => $this->refunds->find($reembolsoId), 'replayed' => false];
        });
    }

    /**
     * @param array<string, mixed> $dados external_id, actor, note
     *
     * @return array<string, mixed>
     */
    public function confirm(int $refundId, array $dados = []): array
    {
        $externo = trim((string) ($dados['external_id'] ?? ''));

        if ($externo === '' || mb_strlen($externo) > 120) {
            return ['error' => self::INVALID_EXTERNAL_ID];
        }

        return $this->locked(function () use ($refundId, $dados, $externo): array {
            $reembolso = $this->refunds->find($refundId);

            if ($reembolso === null) {
                return ['error' => self::REFUND_NOT_FOUND];
            }

            $cobranca = $this->payments->findCharge((int) $reembolso['payment_id'], true);

            if ($cobranca === null) {
                return ['error' => self::CHARGE_NOT_FOUND];
            }

            $reembolso = $this->refunds->find($refundId, true);

            if (
                (string) $reembolso['status'] === 'confirmado'
                && (string) $reembolso['external_id'] === $externo
            ) {
                return ['refund' => $reembolso, 'charge' => $cobranca, 'replayed' => true];
            }

            if (!PaymentState::refundCan((string) $reembolso['status'], 'confirmado')) {
                return ['error' => self::INVALID_TRANSITION];
            }

            $de = (string) $reembolso['status'];

            $this->refunds->update($refundId, [
                'status' => 'confirmado',
                'external_id' => $externo,
                'confirmed_at' => gmdate('Y-m-d H:i:s'),
                'actor' => $this->short((string) ($dados['actor'] ?? ''), 80),
            ]);

            $this->payments->insertTransaction([
                'payment_id' => (int) $cobranca['id'],
                'refund_id' => $refundId,
                'type' => 'reembolso.confirmado',
                'from_status' => $de,
                'to_status' => 'confirmado',
                'amount_cents' => (int) $reembolso['amount_cents'],
                'currency' => (string) $cobranca['currency'],
                'origin' => 'loja',
                'external_id' => $externo,
                'note' => $this->short((string) ($dados['note'] ?? ''), 255),
            ]);

            $confirmado = $this->refunds->confirmedTotal((int) $cobranca['id']);

            if (
                $confirmado === (int) $cobranca['amount_cents']
                && PaymentState::chargeCan((string) $cobranca['status'], 'reembolsado')
            ) {
                $this->payments->updateCharge((int) $cobranca['id'], [
                    'status' => 'reembolsado',
                    'approved_order_id' => null,
                ]);
                $this->payments->insertTransaction([
                    'payment_id' => (int) $cobranca['id'],
                    'refund_id' => $refundId,
                    'type' => 'cobranca.reembolsada',
                    'from_status' => (string) $cobranca['status'],
                    'to_status' => 'reembolsado',
                    'amount_cents' => $confirmado,
                    'currency' => (string) $cobranca['currency'],
                    'origin' => 'loja',
                ]);
            }

            return [
                'refund' => $this->refunds->find($refundId),
                'charge' => $this->payments->findCharge((int) $cobranca['id']),
                'replayed' => false,
            ];
        });
    }

    /**
     * @param array<string, mixed> $dados reason, note
     *
     * @return array<string, mixed>
     */
    public function refuse(int $refundId, array $dados = []): array
    {
        return $this->locked(function () use ($refundId, $dados): array {
            $reembolso = $this->refunds->find($refundId);

            if ($reembolso === null) {
                return ['error' => self::REFUND_NOT_FOUND];
            }

            $cobranca = $this->payments->findCharge((int) $reembolso['payment_id'], true);

            if ($cobranca === null) {
                return ['error' => self::CHARGE_NOT_FOUND];
            }

            $reembolso = $this->refunds->find($refundId, true);

            if (!PaymentState::refundCan((string) $reembolso['status'], 'recusado')) {
                return ['error' => self::INVALID_TRANSITION];
            }

            $motivo = $this->short((string) ($dados['note'] ?? ($dados['reason'] ?? '')), 255);

            $this->refunds->update($refundId, ['status' => 'recusado']);

            $this->payments->insertTransaction([
                'payment_id' => (int) $cobranca['id'],
                'refund_id' => $refundId,
                'type' => 'reembolso.recusado',
                'from_status' => (string) $reembolso['status'],
                'to_status' => 'recusado',
                'amount_cents' => (int) $reembolso['amount_cents'],
                'currency' => (string) $cobranca['currency'],
                'origin' => 'loja',
                'note' => $motivo,
            ]);

            return ['refund' => $this->refunds->find($refundId), 'charge' => $cobranca];
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forCharge(int $chargeId): array
    {
        return $this->refunds->forCharge($chargeId);
    }

    private function reason(string $reason): ?string
    {
        $texto = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');

        return mb_strlen($texto) >= 3 && mb_strlen($texto) <= 200 ? $texto : null;
    }

    private function short(string $valor, int $limite): ?string
    {
        $texto = trim($valor);

        return $texto === '' ? null : mb_substr($texto, 0, $limite);
    }

    /**
     * @param callable(): array<string, mixed> $bloco
     *
     * @return array<string, mixed>
     */
    private function locked(callable $bloco): array
    {
        $this->pdo->beginTransaction();

        try {
            $resultado = $bloco();
            $this->pdo->commit();

            return $resultado;
        } catch (Throwable $erro) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            if ($erro instanceof PDOException) {
                $codigo = (int) ($erro->errorInfo[1] ?? 0);

                if ($codigo === 1205 || $codigo === 1213 || (string) ($erro->errorInfo[0] ?? '') === '40001') {
                    return ['error' => self::LOCK_ERROR];
                }
            }

            throw $erro;
        }
    }
}

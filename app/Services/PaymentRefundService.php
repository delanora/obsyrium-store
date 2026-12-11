<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\PaymentRefundRepository;
use App\Repositories\PaymentRepository;
use App\Support\PaymentMetadata;
use App\Support\PaymentState;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;

/**
 * Reembolsos: solicitação, processamento, confirmação e recusa.
 *
 * Só cobrança aprovada (ou já reembolsada) recebe reembolso. A soma dos
 * reembolsos pendentes, em processamento e confirmados nunca passa do valor
 * aprovado — a conferência usa leitura travada, com a cobrança já travada, de
 * modo que duas solicitações simultâneas não furam o limite. A cobrança só
 * vira `reembolsado` quando o total confirmado alcança o valor aprovado, e
 * essa transição acontece uma única vez mesmo com duas confirmações parciais
 * concorrentes: a leitura do total confirmado é atual, não o retrato anterior
 * ao bloqueio.
 *
 * Reembolso integral não libera o pedido para outra cobrança: o identificador
 * de aprovação continua gravado e a nova cobrança exige conciliação.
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

    public const EXTERNAL_ID_IN_USE = 'Este identificador externo já está vinculado a outro reembolso.';

    public const EXTERNAL_ID_CONFLICT = 'Este reembolso já está vinculado a outro identificador externo.';

    public const CURRENCY_DIVERGES = 'A moeda do reembolso não corresponde à da cobrança.';

    public const AMOUNT_DIVERGES = 'O valor do reembolso não corresponde ao registrado.';

    public const INVALID_METADATA = 'Os dados de apoio da operação têm formato inválido.';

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
        try {
            $valor = PaymentMetadata::amount($dados['amount_cents'] ?? null);
        } catch (InvalidArgumentException) {
            return ['error' => self::INVALID_AMOUNT];
        }

        if ($valor === null) {
            return ['error' => self::INVALID_AMOUNT];
        }

        try {
            $motivo = PaymentMetadata::text($dados['reason'] ?? null, 200);
        } catch (InvalidArgumentException) {
            return ['error' => self::INVALID_REASON];
        }

        if ($motivo === null || mb_strlen($motivo) < 3) {
            return ['error' => self::INVALID_REASON];
        }

        try {
            $autor = PaymentMetadata::text($dados['actor'] ?? null, 80);
        } catch (InvalidArgumentException) {
            return ['error' => self::INVALID_METADATA];
        }

        $chave = is_string($dados['idempotency_key'] ?? null) ? trim($dados['idempotency_key']) : '';

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,119}$/', $chave) !== 1) {
            return ['error' => self::INVALID_KEY];
        }

        $cobrancaLida = $this->payments->findCharge($chargeId);

        if ($cobrancaLida === null) {
            return ['error' => self::CHARGE_NOT_FOUND];
        }

        return $this->locked(function () use ($chargeId, $valor, $motivo, $chave, $autor, $cobrancaLida): array {
            $this->payments->findOrderById((int) $cobrancaLida['order_id'], true);
            $cobranca = $this->payments->findCharge($chargeId, true);

            if ($cobranca === null) {
                return ['error' => self::CHARGE_NOT_FOUND];
            }

            $existente = $this->refunds->findByKey($chave, true);

            if ($existente !== null) {
                return (int) $existente['payment_id'] === $chargeId
                    && (int) $existente['amount_cents'] === $valor
                    ? ['refund' => $existente, 'replayed' => true]
                    : ['error' => self::IDEMPOTENCY_REUSED];
            }

            if (!in_array((string) $cobranca['status'], ['aprovado', 'reembolsado'], true)) {
                return ['error' => self::NOT_APPROVED];
            }

            $comprometido = $this->refunds->reservedTotal($chargeId, true);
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
                'actor' => $autor,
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
                'actor' => $autor,
            ]);

            return ['refund' => $this->refunds->find($reembolsoId), 'replayed' => false];
        });
    }

    /**
     * Início explícito do processamento de um reembolso. Repetir quando ele já
     * está processando devolve o mesmo estado sem novo evento.
     *
     * @param array<string, mixed> $dados note, actor
     *
     * @return array<string, mixed>
     */
    public function startProcessing(int $refundId, array $dados = []): array
    {
        try {
            $nota = PaymentMetadata::text($dados['note'] ?? null);
            $autor = PaymentMetadata::text($dados['actor'] ?? null, 80);
        } catch (InvalidArgumentException) {
            return ['error' => self::INVALID_METADATA];
        }

        $reembolsoLido = $this->refunds->find($refundId);

        if ($reembolsoLido === null) {
            return ['error' => self::REFUND_NOT_FOUND];
        }

        $cobrancaLida = $this->payments->findCharge((int) $reembolsoLido['payment_id']);

        if ($cobrancaLida === null) {
            return ['error' => self::CHARGE_NOT_FOUND];
        }

        return $this->locked(function () use ($refundId, $nota, $autor, $cobrancaLida): array {
            $this->payments->findOrderById((int) $cobrancaLida['order_id'], true);
            $cobranca = $this->payments->findCharge((int) $cobrancaLida['id'], true);
            $reembolso = $this->refunds->find($refundId, true);

            if ($cobranca === null) {
                return ['error' => self::CHARGE_NOT_FOUND];
            }

            if ($reembolso === null) {
                return ['error' => self::REFUND_NOT_FOUND];
            }

            if ((string) $reembolso['status'] === 'processando') {
                return ['refund' => $reembolso, 'charge' => $cobranca, 'replayed' => true];
            }

            if (!PaymentState::refundCan((string) $reembolso['status'], 'processando')) {
                return ['error' => self::INVALID_TRANSITION];
            }

            $this->refunds->update($refundId, ['status' => 'processando']);

            $this->payments->insertTransaction([
                'payment_id' => (int) $cobranca['id'],
                'refund_id' => $refundId,
                'type' => 'reembolso.processando',
                'from_status' => (string) $reembolso['status'],
                'to_status' => 'processando',
                'amount_cents' => (int) $reembolso['amount_cents'],
                'currency' => (string) $cobranca['currency'],
                'origin' => 'loja',
                'actor' => $autor,
                'note' => $nota,
            ]);

            return [
                'refund' => $this->refunds->find($refundId),
                'charge' => $cobranca,
                'replayed' => false,
            ];
        });
    }

    /**
     * Confirmação do reembolso no provedor.
     *
     * Os dados são conferidos antes de qualquer sucesso idempotente: moeda da
     * cobrança, valor registrado, identificador externo único e situação
     * válida. O total confirmado é lido de forma atual, com a cobrança
     * travada; duas confirmações parciais simultâneas que somam o valor
     * aprovado produzem exatamente uma transição para `reembolsado`.
     *
     * @param array<string, mixed> $dados external_id, actor, note
     *
     * @return array<string, mixed>
     */
    public function confirm(int $refundId, array $dados = []): array
    {
        try {
            $externo = PaymentMetadata::externalId($dados['external_id'] ?? null);
            $autor = PaymentMetadata::text($dados['actor'] ?? null, 80);
            $nota = PaymentMetadata::text($dados['note'] ?? null);
        } catch (InvalidArgumentException) {
            return ['error' => self::INVALID_METADATA];
        }

        if ($externo === null) {
            return ['error' => self::INVALID_EXTERNAL_ID];
        }

        $reembolsoLido = $this->refunds->find($refundId);

        if ($reembolsoLido === null) {
            return ['error' => self::REFUND_NOT_FOUND];
        }

        $cobrancaLida = $this->payments->findCharge((int) $reembolsoLido['payment_id']);

        if ($cobrancaLida === null) {
            return ['error' => self::CHARGE_NOT_FOUND];
        }

        return $this->locked(function () use (
            $refundId,
            $externo,
            $autor,
            $nota,
            $reembolsoLido,
            $cobrancaLida
        ): array {
            $this->payments->findOrderById((int) $cobrancaLida['order_id'], true);
            $cobranca = $this->payments->findCharge((int) $cobrancaLida['id'], true);
            $reembolso = $this->refunds->find($refundId, true);

            if ($cobranca === null) {
                return ['error' => self::CHARGE_NOT_FOUND];
            }

            if ($reembolso === null) {
                return ['error' => self::REFUND_NOT_FOUND];
            }

            if (!in_array((string) $cobranca['status'], ['aprovado', 'reembolsado'], true)) {
                return ['error' => self::NOT_APPROVED];
            }

            $valor = (int) $reembolso['amount_cents'];
            $moeda = (string) $reembolso['currency'];

            if ($valor <= 0 || $valor > (int) $cobranca['amount_cents']) {
                $this->inconsistency($cobranca, $reembolso, 'reembolso_valor_invalido', [
                    'refund_cents' => $valor,
                    'approved_cents' => (int) $cobranca['amount_cents'],
                ]);

                return ['error' => self::AMOUNT_DIVERGES];
            }

            if ($moeda !== (string) $cobranca['currency']) {
                $this->inconsistency($cobranca, $reembolso, 'reembolso_moeda_divergente', [
                    'expected_currency' => (string) $cobranca['currency'],
                    'received_currency' => $moeda,
                ]);

                return ['error' => self::CURRENCY_DIVERGES];
            }

            $outro = $this->refunds->findByExternalId((string) $reembolso['provider'], $externo, true);

            if ($outro !== null && (int) $outro['id'] !== $refundId) {
                $this->inconsistency($cobranca, $reembolso, 'reembolso_externo_duplicado', [
                    'other_refund_id' => (int) $outro['id'],
                ]);

                return ['error' => self::EXTERNAL_ID_IN_USE];
            }

            $vinculado = $reembolso['external_id'] === null ? null : (string) $reembolso['external_id'];

            if ((string) $reembolso['status'] === 'confirmado') {
                if ($vinculado === $externo) {
                    return ['refund' => $reembolso, 'charge' => $cobranca, 'replayed' => true];
                }

                $this->inconsistency($cobranca, $reembolso, 'reembolso_identificador_divergente', [
                    'expected_external_id' => $vinculado,
                    'received_external_id' => $externo,
                ]);

                return ['error' => self::EXTERNAL_ID_CONFLICT];
            }

            if ($vinculado !== null && $vinculado !== $externo) {
                $this->inconsistency($cobranca, $reembolso, 'reembolso_identificador_divergente', [
                    'expected_external_id' => $vinculado,
                    'received_external_id' => $externo,
                ]);

                return ['error' => self::EXTERNAL_ID_CONFLICT];
            }

            if (!PaymentState::refundCan((string) $reembolso['status'], 'confirmado')) {
                return ['error' => self::INVALID_TRANSITION];
            }

            $de = (string) $reembolso['status'];

            $this->refunds->update($refundId, [
                'status' => 'confirmado',
                'external_id' => $externo,
                'confirmed_at' => gmdate('Y-m-d H:i:s'),
                'actor' => $autor,
            ]);

            $this->payments->insertTransaction([
                'payment_id' => (int) $cobranca['id'],
                'refund_id' => $refundId,
                'type' => 'reembolso.confirmado',
                'from_status' => $de,
                'to_status' => 'confirmado',
                'amount_cents' => $valor,
                'currency' => (string) $cobranca['currency'],
                'origin' => 'loja',
                'external_id' => $externo,
                'note' => $nota,
            ]);

            $confirmado = $this->refunds->confirmedTotal((int) $cobranca['id'], true);

            if (
                $confirmado === (int) $cobranca['amount_cents']
                && PaymentState::chargeCan((string) $cobranca['status'], 'reembolsado')
            ) {
                $this->payments->updateCharge((int) $cobranca['id'], ['status' => 'reembolsado']);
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
        try {
            $motivo = PaymentMetadata::text($dados['note'] ?? $dados['reason'] ?? null);
        } catch (InvalidArgumentException) {
            return ['error' => self::INVALID_METADATA];
        }

        $reembolsoLido = $this->refunds->find($refundId);

        if ($reembolsoLido === null) {
            return ['error' => self::REFUND_NOT_FOUND];
        }

        $cobrancaLida = $this->payments->findCharge((int) $reembolsoLido['payment_id']);

        if ($cobrancaLida === null) {
            return ['error' => self::CHARGE_NOT_FOUND];
        }

        return $this->locked(function () use ($refundId, $motivo, $cobrancaLida): array {
            $this->payments->findOrderById((int) $cobrancaLida['order_id'], true);
            $cobranca = $this->payments->findCharge((int) $cobrancaLida['id'], true);
            $reembolso = $this->refunds->find($refundId, true);

            if ($cobranca === null) {
                return ['error' => self::CHARGE_NOT_FOUND];
            }

            if ($reembolso === null) {
                return ['error' => self::REFUND_NOT_FOUND];
            }

            if ((string) $reembolso['status'] === 'recusado') {
                return ['refund' => $reembolso, 'charge' => $cobranca, 'replayed' => true];
            }

            if (!PaymentState::refundCan((string) $reembolso['status'], 'recusado')) {
                return ['error' => self::INVALID_TRANSITION];
            }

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

    /**
     * @param array<string, mixed> $cobranca
     * @param array<string, mixed> $reembolso
     * @param array<string, mixed> $detalhes
     */
    private function inconsistency(array $cobranca, array $reembolso, string $kind, array $detalhes): void
    {
        $this->payments->insertInconsistency([
            'provider' => (string) $cobranca['provider'],
            'kind' => $kind,
            'order_id' => (int) $cobranca['order_id'],
            'payment_id' => (int) $cobranca['id'],
            'external_id' => $reembolso['external_id'] ?? null,
            'amount_cents' => (int) $reembolso['amount_cents'],
            'currency' => (string) $reembolso['currency'],
            'details' => $detalhes,
        ]);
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

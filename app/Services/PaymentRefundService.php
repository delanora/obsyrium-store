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

    public const INVALID_CONFIRMED_AMOUNT = 'Informe o valor confirmado pelo provedor, em centavos, maior que zero.';

    public const INVALID_CONFIRMED_CURRENCY = 'Informe a moeda confirmada pelo provedor, com três letras.';

    public const INVALID_REGISTER = 'O reembolso registrado não tem valor ou moeda válidos.';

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
            $motivo = PaymentMetadata::adminNote($dados['reason'] ?? null, 200);
        } catch (InvalidArgumentException) {
            return ['error' => self::INVALID_REASON];
        }

        if ($motivo === null || mb_strlen($motivo) < 3) {
            return ['error' => self::INVALID_REASON];
        }

        try {
            $autor = PaymentMetadata::adminNote($dados['actor'] ?? null, 80);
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
            $nota = PaymentMetadata::adminNote($dados['note'] ?? null);
            $autor = PaymentMetadata::adminNote($dados['actor'] ?? null, 80);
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
     * Exige valor e moeda efetivamente confirmados, além do identificador
     * externo. O valor local nunca substitui o externo: valor ou moeda
     * diferentes do solicitado viram inconsistência com os dois números e são
     * recusados, inclusive em replay. O identificador já gravado não é
     * sobrescrito. O total confirmado é lido com a cobrança travada e o saldo
     * aprovado é conferido antes da gravação; duas confirmações parciais
     * simultâneas que somam o valor aprovado produzem exatamente uma transição
     * para `reembolsado`.
     *
     * @param array<string, mixed> $dados external_id, amount_cents, currency, actor, note
     *
     * @return array<string, mixed>
     */
    public function confirm(int $refundId, array $dados = []): array
    {
        try {
            $externo = PaymentMetadata::externalId($dados['external_id'] ?? null);
        } catch (InvalidArgumentException) {
            return ['error' => self::INVALID_EXTERNAL_ID];
        }

        if ($externo === null) {
            return ['error' => self::INVALID_EXTERNAL_ID];
        }

        try {
            $confirmadoValor = PaymentMetadata::amount($dados['amount_cents'] ?? null);
        } catch (InvalidArgumentException) {
            return ['error' => self::INVALID_CONFIRMED_AMOUNT];
        }

        if ($confirmadoValor === null) {
            return ['error' => self::INVALID_CONFIRMED_AMOUNT];
        }

        try {
            $confirmadaMoeda = PaymentMetadata::currency($dados['currency'] ?? null);
        } catch (InvalidArgumentException) {
            return ['error' => self::INVALID_CONFIRMED_CURRENCY];
        }

        if ($confirmadaMoeda === null) {
            return ['error' => self::INVALID_CONFIRMED_CURRENCY];
        }

        try {
            $autor = PaymentMetadata::adminNote($dados['actor'] ?? null, 80);
            $nota = PaymentMetadata::adminNote($dados['note'] ?? null);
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

        return $this->locked(function () use (
            $refundId,
            $externo,
            $confirmadoValor,
            $confirmadaMoeda,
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
            $aprovado = (int) $cobranca['amount_cents'];

            if ($valor <= 0 || $valor > $aprovado || $moeda !== (string) $cobranca['currency']) {
                $this->inconsistency($cobranca, 'reembolso_registro_invalido', $externo, [
                    'refund_cents' => $valor,
                    'approved_cents' => $aprovado,
                    'refund_currency' => $moeda,
                    'approved_currency' => (string) $cobranca['currency'],
                ]);

                return ['error' => self::INVALID_REGISTER];
            }

            if ($confirmadoValor !== $valor) {
                $this->inconsistency($cobranca, 'reembolso_valor_divergente', $externo, [
                    'expected_cents' => $valor,
                    'received_cents' => $confirmadoValor,
                ]);

                return ['error' => self::AMOUNT_DIVERGES];
            }

            if ($confirmadaMoeda !== $moeda) {
                $this->inconsistency($cobranca, 'reembolso_moeda_divergente', $externo, [
                    'expected_currency' => $moeda,
                    'received_currency' => $confirmadaMoeda,
                ]);

                return ['error' => self::CURRENCY_DIVERGES];
            }

            $outro = $this->refunds->findByExternalId((string) $reembolso['provider'], $externo, true);

            if ($outro !== null && (int) $outro['id'] !== $refundId) {
                $this->inconsistency($cobranca, 'reembolso_externo_duplicado', $externo, [
                    'other_refund_id' => (int) $outro['id'],
                ]);

                return ['error' => self::EXTERNAL_ID_IN_USE];
            }

            $vinculado = $reembolso['external_id'] === null ? null : (string) $reembolso['external_id'];

            if ((string) $reembolso['status'] === 'confirmado') {
                if ($vinculado === $externo) {
                    return ['refund' => $reembolso, 'charge' => $cobranca, 'replayed' => true];
                }

                $this->inconsistency($cobranca, 'reembolso_identificador_divergente', $externo, [
                    'expected_external_id' => $vinculado,
                    'received_external_id' => $externo,
                ]);

                return ['error' => self::EXTERNAL_ID_CONFLICT];
            }

            if ($vinculado !== null && $vinculado !== $externo) {
                $this->inconsistency($cobranca, 'reembolso_identificador_divergente', $externo, [
                    'expected_external_id' => $vinculado,
                    'received_external_id' => $externo,
                ]);

                return ['error' => self::EXTERNAL_ID_CONFLICT];
            }

            if (!PaymentState::refundCan((string) $reembolso['status'], 'confirmado')) {
                return ['error' => self::INVALID_TRANSITION];
            }

            $jaConfirmado = $this->refunds->confirmedTotal((int) $cobranca['id'], true);

            if ($jaConfirmado + $valor > $aprovado) {
                $this->inconsistency($cobranca, 'reembolso_acima_do_saldo', $externo, [
                    'confirmed_cents' => $jaConfirmado,
                    'refund_cents' => $valor,
                    'approved_cents' => $aprovado,
                ]);

                return ['error' => self::EXCEEDS_APPROVED];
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
                'amount_cents' => $confirmadoValor,
                'currency' => $confirmadaMoeda,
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
            $motivo = PaymentMetadata::adminNote($dados['note'] ?? $dados['reason'] ?? null);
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
     * A ocorrência usa o identificador externo recebido, não o gravado: é o
     * que deduplica o mesmo evento repetido e deixa rastro do que chegou.
     *
     * @param array<string, mixed> $cobranca
     * @param array<string, mixed> $detalhes
     */
    private function inconsistency(array $cobranca, string $kind, string $externo, array $detalhes): void
    {
        $valor = is_int($detalhes['received_cents'] ?? null)
            ? $detalhes['received_cents']
            : (is_int($detalhes['refund_cents'] ?? null) ? $detalhes['refund_cents'] : null);

        $this->payments->insertInconsistency([
            'provider' => (string) $cobranca['provider'],
            'kind' => $kind,
            'order_id' => (int) $cobranca['order_id'],
            'payment_id' => (int) $cobranca['id'],
            'external_id' => $externo,
            'amount_cents' => $valor,
            'currency' => (string) $cobranca['currency'],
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

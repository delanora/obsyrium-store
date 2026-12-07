<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\PaymentRepository;
use App\Support\CommercialTerms;
use App\Support\PaymentSnapshot;
use App\Support\PaymentState;
use App\Support\Price;
use PDO;
use PDOException;
use Throwable;

/**
 * Cobranças: abrir, tentar, aprovar, recusar, expirar e cancelar.
 *
 * Nenhum método fala com o provedor, nenhum altera o pedido, o estoque ou o
 * cupom. O que existe é o registro financeiro fiel ao que foi contratado:
 * a cobrança nasce de um pedido e de um retrato imutável, cada tentativa tem
 * chave de idempotência e o histórico só cresce. A ligação com gateway,
 * webhooks e ciclo do pedido entra nas Etapas 03/04/05.
 *
 * Toda escrita acontece numa transação com a cobrança travada (`FOR UPDATE`),
 * e as transições passam pela matriz de `PaymentState`. Repetir uma chamada
 * idempotente devolve o registro existente sem gravar nova operação.
 */
final class PaymentService
{
    public const NO_ORDER = 'Pedido não encontrado.';

    public const INVALID_METHOD = 'Escolha Pix ou cartão de crédito.';

    public const INVALID_INSTALLMENTS = 'O número de parcelas não vale para esta cobrança.';

    public const INVALID_KEY = 'A chave de idempotência é obrigatória e deve ter de 8 a 120 caracteres.';

    public const IDEMPOTENCY_REUSED = 'Esta chave de idempotência já foi usada com outros dados.';

    public const APPROVED_EXISTS = 'Este pedido já tem uma cobrança aprovada.';

    public const VALUE_DIVERGES = 'O valor contratado não corresponde ao total do pedido.';

    public const AMOUNT_DIVERGES = 'O valor informado pelo provedor não corresponde ao valor da cobrança.';

    public const CURRENCY_DIVERGES = 'A moeda informada pelo provedor não corresponde à da cobrança.';

    public const DUPLICATE_CHARGE = 'Já existe outra cobrança aprovada para este pedido.';

    public const CHARGE_CLOSED = 'Esta cobrança não está mais aberta para esta operação.';

    public const INVALID_TRANSITION = 'Esta mudança de situação não é válida.';

    public const INVALID_EXTERNAL_ID = 'Informe o identificador externo da operação.';

    public const UNCERTAIN = 'O resultado da tentativa anterior é incerto. Resolva a cobrança antes de tentar de novo.';

    public const ATTEMPT_OPEN = 'Já existe uma tentativa em andamento para esta cobrança.';

    public const ATTEMPT_NOT_FOUND = 'Tentativa de pagamento não encontrada.';

    public const CHARGE_NOT_FOUND = 'Cobrança não encontrada.';

    public const LOCK_ERROR = 'Outra operação financeira está em andamento para esta cobrança. Tente de novo em instantes.';

    public const MAX_CHARGE_CENTS = 4_000_000_000;

    private const ORIGINS = ['gateway', 'loja', 'sistema', 'cliente'];

    private readonly PaymentRepository $payments;

    public function __construct(private readonly PDO $pdo)
    {
        $this->payments = new PaymentRepository($pdo);
    }

    /**
     * Abre a cobrança e a primeira tentativa.
     *
     * O total do retrato tem de ser exatamente o total do pedido. Como o
     * checkout ainda não aplica desconto por modalidade, um Pix com desconto
     * sobre um pedido que só tem o cupom é recusado aqui — é a garantia de que
     * a loja nunca cobre valor diferente do contratado. A Etapa 03 passa a
     * gravar o total já com o desconto escolhido.
     *
     * @param array<string, mixed> $dados order_number, method, installments, idempotency_key
     *
     * @return array<string, mixed>
     */
    public function open(array $dados): array
    {
        $numero = trim((string) ($dados['order_number'] ?? ''));
        $modalidade = strtolower(trim((string) ($dados['method'] ?? '')));
        $parcelas = filter_var($dados['installments'] ?? 1, FILTER_VALIDATE_INT);
        $chave = trim((string) ($dados['idempotency_key'] ?? ''));

        if ($numero === '') {
            return ['error' => self::NO_ORDER];
        }

        if (!in_array($modalidade, PaymentSnapshot::METHODS, true)) {
            return ['error' => self::INVALID_METHOD];
        }

        if ($parcelas === false || $parcelas < 1) {
            return ['error' => self::INVALID_INSTALLMENTS];
        }

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,119}$/', $chave) !== 1) {
            return ['error' => self::INVALID_KEY];
        }

        try {
            return $this->locked(function () use ($numero, $modalidade, $parcelas, $chave): array {
            $pedido = $this->payments->findOrderByNumber($numero, true);

            if ($pedido === null) {
                return ['error' => self::NO_ORDER];
            }

            $existente = $this->payments->findAttemptByKey($chave, true);

            if ($existente !== null) {
                return $this->replay($existente, $numero, $modalidade, $parcelas);
            }

            $termos = CommercialTerms::forRequest($this->pdo);

            if ($modalidade === 'pix' && !$termos->pixEnabled) {
                return ['error' => 'O Pix está desligado na loja.'];
            }

            if ($modalidade === 'card' && !$termos->cardEnabled) {
                return ['error' => 'O cartão de crédito está desligado na loja.'];
            }

            $aprovada = $this->payments->approvedChargeForOrder((int) $pedido['id'], true);

            if ($aprovada !== null) {
                return ['error' => self::APPROVED_EXISTS];
            }

            $incerta = $this->payments->uncertainChargeForOrder((int) $pedido['id'], true);

            if ($incerta !== null) {
                return ['error' => self::UNCERTAIN];
            }

            $retrato = PaymentSnapshot::build($pedido, $termos, $modalidade, $parcelas);
            $total = (int) $retrato['total_cents'];

            if ($total <= 0 || $total > self::MAX_CHARGE_CENTS) {
                return ['error' => self::VALUE_DIVERGES];
            }

            if ($total !== (int) $pedido['total_cents']) {
                return ['error' => self::VALUE_DIVERGES];
            }

            $erroParcelas = $this->validateInstallments($termos, $modalidade, $parcelas, $total);

            if ($erroParcelas !== null) {
                return ['error' => $erroParcelas];
            }

            $vence = $modalidade === 'pix'
                ? gmdate('Y-m-d H:i:s', time() + ($termos->pixExpiresMinutes * 60))
                : null;

            $cobrancaId = $this->payments->insertCharge([
                'order_id' => (int) $pedido['id'],
                'provider' => $termos->provider,
                'method' => $modalidade,
                'status' => 'pendente',
                'amount_cents' => $total,
                'currency' => $termos->currency,
                'installments' => $parcelas,
                'external_id' => null,
                'expires_at' => $vence,
                'paid_at' => null,
                'commercial_snapshot' => $retrato,
            ]);

            $tentativaId = $this->payments->insertAttempt([
                'payment_id' => $cobrancaId,
                'provider' => $termos->provider,
                'method' => $modalidade,
                'status' => 'pendente',
                'amount_cents' => $total,
                'installments' => $parcelas,
                'idempotency_key' => $chave,
            ]);

            $this->payments->insertTransaction([
                'payment_id' => $cobrancaId,
                'attempt_id' => $tentativaId,
                'type' => 'cobranca.criada',
                'from_status' => null,
                'to_status' => 'pendente',
                'amount_cents' => $total,
                'currency' => $termos->currency,
                'origin' => 'sistema',
                'note' => 'Cobrança criada para o pedido ' . $numero,
            ]);

            return [
                'charge' => $this->payments->findCharge($cobrancaId),
                'attempt' => $this->payments->findAttempt($tentativaId),
                'replayed' => false,
            ];
            });
        } catch (PDOException $erro) {
            if (!$this->isDuplicate($erro)) {
                throw $erro;
            }

            $tentativa = $this->payments->findAttemptByKey($chave);

            return $tentativa === null
                ? ['error' => self::IDEMPOTENCY_REUSED]
                : $this->replay($tentativa, $numero, $modalidade, $parcelas);
        }
    }

    /**
     * Nova tentativa sobre uma cobrança ainda aberta.
     *
     * Cobrança com resultado incerto ou tentativa aberta não aceitam outra:
     * repetir poderia cobrar duas vezes o mesmo pedido.
     *
     * @param array<string, mixed> $dados
     *
     * @return array<string, mixed>
     */
    public function beginAttempt(int $chargeId, string $idempotencyKey, array $dados = []): array
    {
        $chave = trim($idempotencyKey);

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,119}$/', $chave) !== 1) {
            return ['error' => self::INVALID_KEY];
        }

        return $this->locked(function () use ($chargeId, $chave, $dados): array {
            $cobranca = $this->payments->findCharge($chargeId, true);

            if ($cobranca === null) {
                return ['error' => self::CHARGE_NOT_FOUND];
            }

            $existente = $this->payments->findAttemptByKey($chave, true);

            if ($existente !== null) {
                return (int) $existente['payment_id'] === $chargeId
                    ? ['attempt' => $existente, 'replayed' => true]
                    : ['error' => self::IDEMPOTENCY_REUSED];
            }

            if ((string) $cobranca['status'] === 'incerto') {
                return ['error' => self::UNCERTAIN];
            }

            if (!in_array((string) $cobranca['status'], ['pendente', 'processando'], true)) {
                return ['error' => self::CHARGE_CLOSED];
            }

            if ($this->payments->openAttemptForCharge($chargeId, true) !== null) {
                return ['error' => self::ATTEMPT_OPEN];
            }

            $tentativaId = $this->payments->insertAttempt([
                'payment_id' => $chargeId,
                'provider' => (string) $cobranca['provider'],
                'method' => (string) $cobranca['method'],
                'status' => 'pendente',
                'amount_cents' => (int) $cobranca['amount_cents'],
                'installments' => (int) $cobranca['installments'],
                'idempotency_key' => $chave,
                'result' => $dados['result'] ?? null,
            ]);

            $this->payments->insertTransaction([
                'payment_id' => $chargeId,
                'attempt_id' => $tentativaId,
                'type' => 'tentativa.criada',
                'from_status' => null,
                'to_status' => 'pendente',
                'amount_cents' => (int) $cobranca['amount_cents'],
                'currency' => (string) $cobranca['currency'],
                'origin' => 'sistema',
            ]);

            return ['attempt' => $this->payments->findAttempt($tentativaId), 'replayed' => false];
        });
    }

    /**
     * Recusa de uma tentativa. O pedido não é cancelado e a cobrança continua
     * pendente — salvo quando a recusa resolve um resultado incerto, que aí
     * fecha a cobrança como recusada para não repetir a cobrança duvidosa.
     *
     * @param array<string, mixed> $dados
     *
     * @return array<string, mixed>
     */
    public function declineAttempt(int $attemptId, array $dados = []): array
    {
        return $this->locked(function () use ($attemptId, $dados): array {
            $tentativa = $this->payments->findAttempt($attemptId);

            if ($tentativa === null) {
                return ['error' => self::ATTEMPT_NOT_FOUND];
            }

            $cobranca = $this->payments->findCharge((int) $tentativa['payment_id'], true);

            if ($cobranca === null) {
                return ['error' => self::CHARGE_NOT_FOUND];
            }

            $tentativa = $this->payments->findAttempt($attemptId, true);

            if (!PaymentState::attemptCan((string) $tentativa['status'], 'recusada')) {
                return ['error' => self::INVALID_TRANSITION];
            }

            $motivo = $this->note($dados);
            $de = (string) $tentativa['status'];

            $cobrancaDe = (string) $cobranca['status'];
            $cobrancaPara = $cobrancaDe;

            if ($cobrancaDe === 'incerto') {
                if (!PaymentState::chargeCan('incerto', 'recusado')) {
                    return ['error' => self::INVALID_TRANSITION];
                }

                $cobrancaPara = 'recusado';
            }

            $this->payments->updateAttempt($attemptId, [
                'status' => 'recusada',
                'error_code' => $this->short((string) ($dados['error_code'] ?? ''), 60),
                'error_message' => $motivo,
            ]);

            if ($cobrancaPara !== $cobrancaDe) {
                $this->payments->updateCharge((int) $cobranca['id'], ['status' => 'recusado']);
            }

            $this->payments->insertTransaction([
                'payment_id' => (int) $cobranca['id'],
                'attempt_id' => $attemptId,
                'type' => 'tentativa.recusada',
                'from_status' => $de,
                'to_status' => 'recusada',
                'amount_cents' => (int) $tentativa['amount_cents'],
                'currency' => (string) $cobranca['currency'],
                'origin' => $this->origin($dados),
                'note' => $motivo,
            ]);

            return [
                'attempt' => $this->payments->findAttempt($attemptId),
                'charge' => $this->payments->findCharge((int) $cobranca['id']),
                'charge_status' => $cobrancaPara,
            ];
        });
    }

    /**
     * Resultado incerto de uma tentativa: bloqueia novas tentativas até que a
     * cobrança seja aprovada, recusada, expirada ou cancelada.
     *
     * @param array<string, mixed> $dados
     *
     * @return array<string, mixed>
     */
    public function markUncertain(int $attemptId, array $dados = []): array
    {
        return $this->locked(function () use ($attemptId, $dados): array {
            $tentativa = $this->payments->findAttempt($attemptId);

            if ($tentativa === null) {
                return ['error' => self::ATTEMPT_NOT_FOUND];
            }

            $cobranca = $this->payments->findCharge((int) $tentativa['payment_id'], true);

            if ($cobranca === null) {
                return ['error' => self::CHARGE_NOT_FOUND];
            }

            $tentativa = $this->payments->findAttempt($attemptId, true);

            if (!PaymentState::attemptCan((string) $tentativa['status'], 'incerta')) {
                return ['error' => self::INVALID_TRANSITION];
            }

            $de = (string) $cobranca['status'];

            if (!PaymentState::chargeCan($de, 'incerto')) {
                return ['error' => self::INVALID_TRANSITION];
            }

            $motivo = $this->note($dados);

            $this->payments->updateAttempt($attemptId, [
                'status' => 'incerta',
                'error_code' => $this->short((string) ($dados['error_code'] ?? ''), 60),
                'error_message' => $motivo,
            ]);
            $this->payments->updateCharge((int) $cobranca['id'], ['status' => 'incerto']);

            $this->payments->insertTransaction([
                'payment_id' => (int) $cobranca['id'],
                'attempt_id' => $attemptId,
                'type' => 'tentativa.incerta',
                'from_status' => $de,
                'to_status' => 'incerto',
                'amount_cents' => (int) $cobranca['amount_cents'],
                'currency' => (string) $cobranca['currency'],
                'origin' => $this->origin($dados),
                'note' => $motivo,
            ]);

            return [
                'charge' => $this->payments->findCharge((int) $cobranca['id']),
                'attempt' => $this->payments->findAttempt($attemptId),
            ];
        });
    }

    /**
     * Aprovação da cobrança.
     *
     * Não confirma o pedido, não devolve estoque e não consome cupom. Valor ou
     * moeda divergentes, cobrança duplicada e aprovação de cobrança já fechada
     * viram inconsistência para conciliação, sem alterar a cobrança.
     *
     * @param array<string, mixed> $dados external_id, amount_cents, currency, origin, note, actor
     *
     * @return array<string, mixed>
     */
    public function approve(int $chargeId, array $dados = []): array
    {
        $externo = trim((string) ($dados['external_id'] ?? ''));

        if ($externo === '' || mb_strlen($externo) > 120) {
            return ['error' => self::INVALID_EXTERNAL_ID];
        }

        return $this->locked(function () use ($chargeId, $dados, $externo): array {
            $cobranca = $this->payments->findCharge($chargeId, true);

            if ($cobranca === null) {
                return ['error' => self::CHARGE_NOT_FOUND];
            }

            if ((string) $cobranca['status'] === 'aprovado') {
                if ((string) $cobranca['external_id'] === $externo) {
                    return ['charge' => $cobranca, 'replayed' => true];
                }

                return ['error' => self::DUPLICATE_CHARGE];
            }

            $divergencia = $this->paymentDivergence($cobranca, $dados, $externo);

            if ($divergencia !== null) {
                return $divergencia;
            }

            $de = (string) $cobranca['status'];

            if (!PaymentState::chargeCan($de, 'aprovado')) {
                $this->payments->insertInconsistency([
                    'provider' => (string) $cobranca['provider'],
                    'kind' => 'aprovacao_apos_' . $de,
                    'order_id' => (int) $cobranca['order_id'],
                    'payment_id' => $chargeId,
                    'external_id' => $externo,
                    'amount_cents' => (int) $cobranca['amount_cents'],
                    'currency' => (string) $cobranca['currency'],
                    'details' => ['charge_status' => $de],
                ]);

                return ['error' => self::CHARGE_CLOSED, 'inconsistency' => true];
            }

            $duplicada = $this->payments->approvedChargeForOrder((int) $cobranca['order_id'], true);

            if ($duplicada !== null && (int) $duplicada['id'] !== $chargeId) {
                $this->payments->insertInconsistency([
                    'provider' => (string) $cobranca['provider'],
                    'kind' => 'cobranca_duplicada',
                    'order_id' => (int) $cobranca['order_id'],
                    'payment_id' => $chargeId,
                    'external_id' => $externo,
                    'amount_cents' => (int) $cobranca['amount_cents'],
                    'currency' => (string) $cobranca['currency'],
                    'details' => ['approved_payment_id' => (int) $duplicada['id']],
                ]);

                return ['error' => self::DUPLICATE_CHARGE, 'inconsistency' => true];
            }

            $this->payments->updateCharge($chargeId, [
                'status' => 'aprovado',
                'external_id' => $externo,
                'paid_at' => gmdate('Y-m-d H:i:s'),
                'approved_order_id' => (int) $cobranca['order_id'],
            ]);

            $tentativa = $this->payments->openAttemptForCharge($chargeId, true);

            if ($tentativa !== null && PaymentState::attemptCan((string) $tentativa['status'], 'aprovada')) {
                $this->payments->updateAttempt((int) $tentativa['id'], ['status' => 'aprovada']);
            }

            $this->payments->insertTransaction([
                'payment_id' => $chargeId,
                'attempt_id' => $tentativa === null ? null : (int) $tentativa['id'],
                'type' => 'cobranca.aprovada',
                'from_status' => $de,
                'to_status' => 'aprovado',
                'amount_cents' => (int) $cobranca['amount_cents'],
                'currency' => (string) $cobranca['currency'],
                'origin' => $this->origin($dados),
                'external_id' => $externo,
                'actor' => $this->short((string) ($dados['actor'] ?? ''), 80),
                'note' => $this->note($dados),
            ]);

            $pedido = $this->payments->findOrderById((int) $cobranca['order_id']);
            $aviso = null;

            if ($pedido !== null && (string) $pedido['status'] === 'cancelado') {
                $this->payments->insertInconsistency([
                    'provider' => (string) $cobranca['provider'],
                    'kind' => 'aprovacao_apos_cancelamento',
                    'order_id' => (int) $cobranca['order_id'],
                    'payment_id' => $chargeId,
                    'external_id' => $externo,
                    'amount_cents' => (int) $cobranca['amount_cents'],
                    'currency' => (string) $cobranca['currency'],
                    'details' => ['order_status' => 'cancelado'],
                ]);

                $aviso = 'A cobrança foi aprovada, mas o pedido estava cancelado. A ocorrência ficou para conciliação.';
            }

            $resultado = [
                'charge' => $this->payments->findCharge($chargeId),
                'replayed' => false,
            ];

            if ($aviso !== null) {
                $resultado['warning'] = $aviso;
                $resultado['inconsistency'] = true;
            }

            return $resultado;
        });
    }

    /**
     * Recusa definitiva da cobrança. O pedido continua como está.
     *
     * @param array<string, mixed> $dados
     *
     * @return array<string, mixed>
     */
    public function refuse(int $chargeId, array $dados = []): array
    {
        return $this->close($chargeId, 'recusado', 'cobranca.recusada', $dados, 'recusada');
    }

    /**
     * Expiração explícita (o agendamento automático entra na Etapa 04).
     *
     * @param array<string, mixed> $dados
     *
     * @return array<string, mixed>
     */
    public function expire(int $chargeId, array $dados = []): array
    {
        return $this->close($chargeId, 'expirado', 'cobranca.expirada', $dados, 'expirada');
    }

    /**
     * Cancelamento local da cobrança, sem tocar no pedido.
     *
     * @param array<string, mixed> $dados
     *
     * @return array<string, mixed>
     */
    public function cancel(int $chargeId, array $dados = []): array
    {
        return $this->close($chargeId, 'cancelado', 'cobranca.cancelada', $dados, 'cancelada');
    }

    /**
     * Pagamento externo sem cobrança local ou com valor/moeda/estado
     * divergente. Não apaga nada e não confirma pedido: só abre a ocorrência
     * de conciliação, uma por evento repetido.
     *
     * @param array<string, mixed> $dados provider, external_id, amount_cents, currency, order_number
     *
     * @return array<string, mixed>
     */
    public function registerExternalPayment(array $dados): array
    {
        $provedor = trim((string) ($dados['provider'] ?? ''));
        $externo = trim((string) ($dados['external_id'] ?? ''));
        $valor = filter_var($dados['amount_cents'] ?? null, FILTER_VALIDATE_INT);
        $moeda = strtoupper(trim((string) ($dados['currency'] ?? 'BRL')));
        $numero = trim((string) ($dados['order_number'] ?? ''));

        if ($provedor === '' || $externo === '' || $valor === false || $valor < 0) {
            return ['error' => 'Informe provedor, identificador externo e valor do pagamento.'];
        }

        return $this->locked(function () use ($provedor, $externo, $valor, $moeda, $numero): array {
            $cobranca = $this->payments->findChargeByExternalId($provedor, $externo, true);
            $pedido = $numero === '' ? null : $this->payments->findOrderByNumber($numero);

            if ($cobranca === null) {
                $id = $this->payments->insertInconsistency([
                    'provider' => $provedor,
                    'kind' => 'pagamento_externo_sem_cobranca',
                    'order_id' => $pedido === null ? null : (int) $pedido['id'],
                    'external_id' => $externo,
                    'amount_cents' => $valor,
                    'currency' => $moeda,
                    'details' => ['order_number' => $numero],
                ]);

                return ['inconsistency' => $id === null ? 'existente' : $id, 'charge' => null];
            }

            $detalhes = [
                'expected_cents' => (int) $cobranca['amount_cents'],
                'received_cents' => $valor,
                'expected_currency' => (string) $cobranca['currency'],
                'received_currency' => $moeda,
            ];

            if ($moeda !== (string) $cobranca['currency']) {
                $id = $this->inconsistency($cobranca, 'moeda_divergente', $externo, $valor, $moeda, $detalhes);

                return ['inconsistency' => $id, 'charge' => $cobranca];
            }

            if ($valor !== (int) $cobranca['amount_cents']) {
                $tipo = $valor > (int) $cobranca['amount_cents'] ? 'valor_excedente' : 'valor_divergente';
                $id = $this->inconsistency($cobranca, $tipo, $externo, $valor, $moeda, $detalhes);

                return ['inconsistency' => $id, 'charge' => $cobranca];
            }

            if (in_array((string) $cobranca['status'], ['cancelado', 'expirado', 'recusado'], true)) {
                $id = $this->inconsistency(
                    $cobranca,
                    'pagamento_apos_' . (string) $cobranca['status'],
                    $externo,
                    $valor,
                    $moeda,
                    $detalhes
                );

                return ['inconsistency' => $id, 'charge' => $cobranca];
            }

            return [
                'inconsistency' => null,
                'charge' => $cobranca,
                'already_approved' => (string) $cobranca['status'] === 'aprovado',
            ];
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public function charge(int $id): ?array
    {
        return $this->payments->findCharge($id);
    }

    /**
     * @param array<string, mixed> $tentativa
     *
     * @return array<string, mixed>
     */
    private function replay(array $tentativa, string $orderNumber, string $method, int $installments): array
    {
        if ((string) $tentativa['method'] !== $method || (int) $tentativa['installments'] !== $installments) {
            return ['error' => self::IDEMPOTENCY_REUSED];
        }

        $cobranca = $this->payments->findCharge((int) $tentativa['payment_id']);
        $pedido = $cobranca === null ? null : $this->payments->findOrderById((int) $cobranca['order_id']);

        if ($cobranca === null || $pedido === null || (string) $pedido['number'] !== $orderNumber) {
            return ['error' => self::IDEMPOTENCY_REUSED];
        }

        return [
            'charge' => $cobranca,
            'attempt' => $tentativa,
            'replayed' => true,
        ];
    }

    /**
     * @param array<string, mixed> $dados
     *
     * @return array<string, mixed>|null
     */
    private function paymentDivergence(array $cobranca, array $dados, string $externo): ?array
    {
        if (array_key_exists('amount_cents', $dados) && $dados['amount_cents'] !== null) {
            $valor = filter_var($dados['amount_cents'], FILTER_VALIDATE_INT);

            if ($valor === false || $valor !== (int) $cobranca['amount_cents']) {
                $id = $this->inconsistency(
                    $cobranca,
                    'valor_divergente',
                    $externo,
                    $valor === false ? null : $valor,
                    (string) $cobranca['currency'],
                    ['expected_cents' => (int) $cobranca['amount_cents'], 'received_cents' => $valor]
                );

                return ['error' => self::AMOUNT_DIVERGES, 'inconsistency' => $id ?? true];
            }
        }

        if (array_key_exists('currency', $dados) && $dados['currency'] !== null) {
            $moeda = strtoupper(trim((string) $dados['currency']));

            if ($moeda !== '' && $moeda !== (string) $cobranca['currency']) {
                $id = $this->inconsistency(
                    $cobranca,
                    'moeda_divergente',
                    $externo,
                    (int) $cobranca['amount_cents'],
                    $moeda,
                    ['expected_currency' => (string) $cobranca['currency'], 'received_currency' => $moeda]
                );

                return ['error' => self::CURRENCY_DIVERGES, 'inconsistency' => $id ?? true];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $dados
     *
     * @return array<string, mixed>
     */
    private function close(int $chargeId, string $to, string $type, array $dados, string $attemptTo): array
    {
        return $this->locked(function () use ($chargeId, $to, $type, $dados, $attemptTo): array {
            $cobranca = $this->payments->findCharge($chargeId, true);

            if ($cobranca === null) {
                return ['error' => self::CHARGE_NOT_FOUND];
            }

            $de = (string) $cobranca['status'];

            if (!PaymentState::chargeCan($de, $to)) {
                return ['error' => self::INVALID_TRANSITION];
            }

            $motivo = $this->note($dados);

            $this->payments->updateCharge($chargeId, ['status' => $to]);

            $tentativa = $this->payments->openAttemptForCharge($chargeId, true);

            if ($tentativa !== null && PaymentState::attemptCan((string) $tentativa['status'], $attemptTo)) {
                $this->payments->updateAttempt((int) $tentativa['id'], ['status' => $attemptTo]);
            }

            $this->payments->insertTransaction([
                'payment_id' => $chargeId,
                'attempt_id' => $tentativa === null ? null : (int) $tentativa['id'],
                'type' => $type,
                'from_status' => $de,
                'to_status' => $to,
                'amount_cents' => (int) $cobranca['amount_cents'],
                'currency' => (string) $cobranca['currency'],
                'origin' => $this->origin($dados, 'sistema'),
                'external_id' => $this->short((string) ($dados['external_id'] ?? ''), 120),
                'actor' => $this->short((string) ($dados['actor'] ?? ''), 80),
                'note' => $motivo,
            ]);

            return ['charge' => $this->payments->findCharge($chargeId), 'replayed' => false];
        });
    }

    /**
     * @param array<string, mixed> $cobranca
     * @param array<string, mixed> $detalhes
     */
    private function inconsistency(
        array $cobranca,
        string $kind,
        string $externo,
        ?int $valor,
        string $moeda,
        array $detalhes
    ): ?int {
        return $this->payments->insertInconsistency([
            'provider' => (string) $cobranca['provider'],
            'kind' => $kind,
            'order_id' => (int) $cobranca['order_id'],
            'payment_id' => (int) $cobranca['id'],
            'external_id' => $externo,
            'amount_cents' => $valor,
            'currency' => $moeda,
            'details' => $detalhes,
        ]);
    }

    private function validateInstallments(
        CommercialTerms $termos,
        string $method,
        int $installments,
        int $total
    ): ?string {
        if ($method === 'pix') {
            return $installments === 1 ? null : self::INVALID_INSTALLMENTS;
        }

        if ($installments > $termos->maxInstallments) {
            return self::INVALID_INSTALLMENTS;
        }

        if ($installments > 1 && $termos->minInstallmentCents > 0) {
            $partes = Price::installmentParts($total, $installments);

            if (min($partes) < $termos->minInstallmentCents) {
                return self::INVALID_INSTALLMENTS;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $dados
     */
    private function origin(array $dados, string $padrao = 'gateway'): string
    {
        $origem = (string) ($dados['origin'] ?? $padrao);

        return in_array($origem, self::ORIGINS, true) ? $origem : $padrao;
    }

    /**
     * @param array<string, mixed> $dados
     */
    private function note(array $dados): ?string
    {
        $texto = trim((string) ($dados['note'] ?? ($dados['error_message'] ?? '')));
        $texto = trim(preg_replace('/\s+/u', ' ', $texto) ?? '');

        return $texto === '' ? null : mb_substr($texto, 0, 255);
    }

    private function short(string $valor, int $limite): ?string
    {
        $texto = trim($valor);

        return $texto === '' ? null : mb_substr($texto, 0, $limite);
    }

    /**
     * Executa o bloco numa transação e traduz espera de bloqueio em mensagem.
     *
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

            if ($erro instanceof PDOException && $this->isLockError($erro)) {
                return ['error' => self::LOCK_ERROR];
            }

            throw $erro;
        }
    }

    private function isDuplicate(PDOException $erro): bool
    {
        return $erro->getCode() === '23000' || (int) ($erro->errorInfo[1] ?? 0) === 1062;
    }

    private function isLockError(PDOException $erro): bool
    {
        $codigo = (int) ($erro->errorInfo[1] ?? 0);
        $sqlstate = (string) ($erro->errorInfo[0] ?? $erro->getCode());

        return $codigo === 1205 || $codigo === 1213 || $sqlstate === '40001';
    }
}

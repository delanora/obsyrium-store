<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\PaymentRepository;
use App\Support\CommercialTerms;
use App\Support\PaymentMetadata;
use App\Support\PaymentSnapshot;
use App\Support\PaymentState;
use App\Support\Price;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;

/**
 * Cobranças: abrir, processar, tentar, aprovar, recusar, expirar e cancelar.
 *
 * Nenhum método fala com o provedor, nenhum altera o pedido, o estoque ou o
 * cupom. O que existe é o registro financeiro fiel ao que foi contratado:
 * a cobrança nasce de um pedido e de um retrato imutável, cada tentativa tem
 * chave de idempotência e o histórico só cresce.
 *
 * Toda escrita acontece numa transação com a linha do pedido travada antes da
 * cobrança e da tentativa (pedido → cobrança → tentativa). A ordem fixa evita
 * inversão de bloqueios e faz duas operações do mesmo pedido esperarem uma à
 * outra: a segunda já enxerga o que a primeira gravou. Uma cobrança nova só
 * nasce quando o pedido ainda aguarda pagamento e nenhuma cobrança anterior
 * está pendente, processando, incerta, aprovada ou reembolsada.
 */
final class PaymentService
{
    public const NO_ORDER = 'Pedido não encontrado.';

    public const ORDER_NOT_PAYABLE = 'Este pedido não está aguardando pagamento e não aceita nova cobrança.';

    public const INVALID_METHOD = 'Escolha Pix ou cartão de crédito.';

    public const INVALID_INSTALLMENTS = 'O número de parcelas não vale para esta cobrança.';

    public const INVALID_KEY = 'A chave de idempotência é obrigatória e deve ter de 8 a 120 caracteres.';

    public const INVALID_EXTERNAL_ID = 'Informe o identificador externo da operação.';

    public const EXTERNAL_ID_IN_USE = 'Este identificador externo já está vinculado a outra cobrança.';

    public const EXTERNAL_ID_CONFLICT = 'Esta cobrança já está vinculada a outro identificador externo.';

    public const IDEMPOTENCY_REUSED = 'Esta chave de idempotência já foi usada com outros dados.';

    public const APPROVED_EXISTS = 'Este pedido já tem uma cobrança aprovada.';

    public const CHARGE_EXISTS = 'Este pedido já tem uma cobrança em andamento.';

    public const VALUE_DIVERGES = 'O valor contratado não corresponde ao total do pedido.';

    public const AMOUNT_DIVERGES = 'O valor informado pelo provedor não corresponde ao valor da cobrança.';

    public const CURRENCY_DIVERGES = 'A moeda informada pelo provedor não corresponde à da cobrança.';

    public const INVALID_AMOUNT = 'Informe o valor inteiro, em centavos, e maior que zero.';

    public const INVALID_CURRENCY = 'Informe a moeda com três letras, como BRL.';

    public const INVALID_METADATA = 'Os dados de apoio da operação têm formato inválido.';

    public const DUPLICATE_CHARGE = 'Já existe outra cobrança aprovada para este pedido.';

    public const CHARGE_CLOSED = 'Esta cobrança não está mais aberta para esta operação.';

    public const CHARGE_EXPIRED = 'Esta cobrança está vencida e não aceita nova tentativa.';

    public const INVALID_TRANSITION = 'Esta mudança de situação não é válida.';

    public const UNCERTAIN = 'O resultado da tentativa anterior é incerto. Resolva a cobrança antes de tentar de novo.';

    public const ATTEMPT_OPEN = 'Já existe uma tentativa em andamento para esta cobrança.';

    public const ATTEMPT_NOT_FOUND = 'Tentativa de pagamento não encontrada.';

    public const CHARGE_NOT_FOUND = 'Cobrança não encontrada.';

    public const LOCK_ERROR = 'Outra operação financeira está em andamento para esta cobrança. Tente de novo em instantes.';

    public const MAX_CHARGE_CENTS = 4_000_000_000;

    private const ORIGINS = ['gateway', 'loja', 'sistema', 'cliente'];

    private const PAYABLE = 'aguardando_pagamento';

    private readonly PaymentRepository $payments;

    public function __construct(private readonly PDO $pdo)
    {
        $this->payments = new PaymentRepository($pdo);
    }

    /**
     * Abre a cobrança e a primeira tentativa.
     *
     * O pedido é travado primeiro. Só entra cobrança nova quando ele ainda
     * aguarda pagamento e não existe cobrança pendente, processando, incerta,
     * aprovada ou reembolsada. O total do retrato tem de ser exatamente o
     * total do pedido; como o checkout ainda não aplica desconto por
     * modalidade, um Pix com desconto sobre um pedido que só tem o cupom é
     * recusado aqui.
     *
     * @param array<string, mixed> $dados order_number, method, installments, idempotency_key
     *
     * @return array<string, mixed>
     */
    public function open(array $dados): array
    {
        $numero = is_string($dados['order_number'] ?? null) ? trim($dados['order_number']) : '';
        $modalidade = is_string($dados['method'] ?? null) ? strtolower(trim($dados['method'])) : '';
        $parcelas = filter_var($dados['installments'] ?? 1, FILTER_VALIDATE_INT);
        $chave = is_string($dados['idempotency_key'] ?? null) ? trim($dados['idempotency_key']) : '';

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

                if ((string) $pedido['status'] !== self::PAYABLE) {
                    return ['error' => self::ORDER_NOT_PAYABLE];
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

                $aberta = $this->payments->openChargeForOrder((int) $pedido['id'], true);

                if ($aberta !== null) {
                    return ['error' => (string) $aberta['status'] === 'incerto' ? self::UNCERTAIN : self::CHARGE_EXISTS];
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
     * O pedido precisa continuar aguardando pagamento, a cobrança não pode
     * estar vencida nem ter resultado incerto, e nenhuma outra cobrança do
     * pedido pode estar em andamento ou aprovada. Repetir a mesma chave
     * devolve a tentativa existente.
     *
     * @param array<string, mixed> $dados result
     *
     * @return array<string, mixed>
     */
    public function beginAttempt(int $chargeId, string $idempotencyKey, array $dados = []): array
    {
        $chave = trim($idempotencyKey);

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,119}$/', $chave) !== 1) {
            return ['error' => self::INVALID_KEY];
        }

        try {
            $resultado = PaymentMetadata::result($dados['result'] ?? null);
        } catch (InvalidArgumentException) {
            return ['error' => self::INVALID_METADATA];
        }

        $cobrancaLida = $this->payments->findCharge($chargeId);

        if ($cobrancaLida === null) {
            return ['error' => self::CHARGE_NOT_FOUND];
        }

        return $this->locked(function () use ($chargeId, $chave, $resultado, $cobrancaLida): array {
            $pedido = $this->payments->findOrderById((int) $cobrancaLida['order_id'], true);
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

            if ($pedido === null || (string) $pedido['status'] !== self::PAYABLE) {
                return ['error' => self::ORDER_NOT_PAYABLE];
            }

            if ((string) $cobranca['status'] === 'incerto') {
                return ['error' => self::UNCERTAIN];
            }

            if (!in_array((string) $cobranca['status'], ['pendente', 'processando'], true)) {
                return ['error' => self::CHARGE_CLOSED];
            }

            if ($this->expired($cobranca)) {
                return ['error' => self::CHARGE_EXPIRED];
            }

            if ($this->payments->approvedChargeForOrder((int) $cobranca['order_id'], true) !== null) {
                return ['error' => self::APPROVED_EXISTS];
            }

            if ($this->payments->uncertainChargeForOrder((int) $cobranca['order_id'], true) !== null) {
                return ['error' => self::UNCERTAIN];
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
                'result' => $resultado,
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
     * Início explícito do processamento de uma cobrança aberta.
     *
     * A transição é atômica com a tentativa aberta e com o histórico. Antes de
     * gravar, a situação do pedido, o vencimento, as outras cobranças e a
     * existência de tentativa válida são relidos sob bloqueio. Cobrança que já
     * está processando devolve replay quando a tentativa aberta também está em
     * processamento; uma tentativa pendente mais nova é promovida, com evento
     * próprio — não é replay da anterior. Cobrança incerta não é resolvida
     * aqui. Sem tentativa válida, nada começa.
     *
     * @param array<string, mixed> $dados note, actor, origin
     *
     * @return array<string, mixed>
     */
    public function startProcessing(int $chargeId, array $dados = []): array
    {
        try {
            $nota = PaymentMetadata::adminNote($dados['note'] ?? null);
            $autor = PaymentMetadata::adminNote($dados['actor'] ?? null, 80);
        } catch (InvalidArgumentException) {
            return ['error' => self::INVALID_METADATA];
        }

        $cobrancaLida = $this->payments->findCharge($chargeId);

        if ($cobrancaLida === null) {
            return ['error' => self::CHARGE_NOT_FOUND];
        }

        return $this->locked(function () use ($chargeId, $dados, $nota, $autor, $cobrancaLida): array {
            $pedido = $this->payments->findOrderById((int) $cobrancaLida['order_id'], true);
            $cobranca = $this->payments->findCharge($chargeId, true);

            if ($cobranca === null) {
                return ['error' => self::CHARGE_NOT_FOUND];
            }

            $de = (string) $cobranca['status'];
            $tentativa = $this->payments->openAttemptForCharge($chargeId, true);

            if ($de === 'processando') {
                if ($tentativa === null) {
                    return ['error' => self::ATTEMPT_NOT_FOUND];
                }

                $situacao = (string) $tentativa['status'];

                if ($situacao === 'processando') {
                    return [
                        'charge' => $cobranca,
                        'attempt' => $tentativa,
                        'replayed' => true,
                    ];
                }

                if ($situacao === 'incerta') {
                    return ['error' => self::UNCERTAIN];
                }

                if ($situacao !== 'pendente' || !PaymentState::attemptCan($situacao, 'processando')) {
                    return ['error' => self::INVALID_TRANSITION];
                }

                if ($pedido === null || (string) $pedido['status'] !== self::PAYABLE) {
                    return ['error' => self::ORDER_NOT_PAYABLE];
                }

                if ($this->expired($cobranca)) {
                    return ['error' => self::CHARGE_EXPIRED];
                }

                $this->payments->updateAttempt((int) $tentativa['id'], ['status' => 'processando']);

                $this->payments->insertTransaction([
                    'payment_id' => $chargeId,
                    'attempt_id' => (int) $tentativa['id'],
                    'type' => 'tentativa.processando',
                    'from_status' => $situacao,
                    'to_status' => 'processando',
                    'amount_cents' => (int) $cobranca['amount_cents'],
                    'currency' => (string) $cobranca['currency'],
                    'origin' => $this->origin($dados, 'sistema'),
                    'actor' => $autor,
                    'note' => $nota,
                ]);

                return [
                    'charge' => $cobranca,
                    'attempt' => $this->payments->findAttempt((int) $tentativa['id']),
                    'replayed' => false,
                ];
            }

            if (!PaymentState::chargeCan($de, 'processando')) {
                return ['error' => self::INVALID_TRANSITION];
            }

            if ($pedido === null || (string) $pedido['status'] !== self::PAYABLE) {
                return ['error' => self::ORDER_NOT_PAYABLE];
            }

            if ($this->expired($cobranca)) {
                return ['error' => self::CHARGE_EXPIRED];
            }

            if ($this->payments->approvedChargeForOrder((int) $cobranca['order_id'], true) !== null) {
                return ['error' => self::APPROVED_EXISTS];
            }

            if ($this->payments->uncertainChargeForOrder((int) $cobranca['order_id'], true) !== null) {
                return ['error' => self::UNCERTAIN];
            }

            if ($tentativa === null) {
                return ['error' => self::ATTEMPT_NOT_FOUND];
            }

            if ((string) $tentativa['status'] === 'incerta') {
                return ['error' => self::UNCERTAIN];
            }

            if (!PaymentState::attemptCan((string) $tentativa['status'], 'processando')) {
                return ['error' => self::INVALID_TRANSITION];
            }

            $this->payments->updateCharge($chargeId, ['status' => 'processando']);
            $this->payments->updateAttempt((int) $tentativa['id'], ['status' => 'processando']);

            $this->payments->insertTransaction([
                'payment_id' => $chargeId,
                'attempt_id' => (int) $tentativa['id'],
                'type' => 'cobranca.processando',
                'from_status' => $de,
                'to_status' => 'processando',
                'amount_cents' => (int) $cobranca['amount_cents'],
                'currency' => (string) $cobranca['currency'],
                'origin' => $this->origin($dados, 'sistema'),
                'actor' => $autor,
                'note' => $nota,
            ]);

            return [
                'charge' => $this->payments->findCharge($chargeId),
                'attempt' => $this->payments->findAttempt((int) $tentativa['id']),
                'replayed' => false,
            ];
        });
    }

    /**
     * Recusa de uma tentativa. O pedido não é cancelado e a cobrança continua
     * pendente — salvo quando a recusa resolve um resultado incerto, que aí
     * fecha a cobrança como recusada para não repetir a cobrança duvidosa.
     *
     * @param array<string, mixed> $dados note, error_code, error_message, origin
     *
     * @return array<string, mixed>
     */
    public function declineAttempt(int $attemptId, array $dados = []): array
    {
        try {
            $motivo = PaymentMetadata::adminNote($dados['note'] ?? null);
            $codigo = PaymentMetadata::code($dados['error_code'] ?? null);
        } catch (InvalidArgumentException) {
            return ['error' => self::INVALID_METADATA];
        }

        $tentativaLida = $this->payments->findAttempt($attemptId);

        if ($tentativaLida === null) {
            return ['error' => self::ATTEMPT_NOT_FOUND];
        }

        $cobrancaLida = $this->payments->findCharge((int) $tentativaLida['payment_id']);

        if ($cobrancaLida === null) {
            return ['error' => self::CHARGE_NOT_FOUND];
        }

        return $this->locked(function () use ($attemptId, $dados, $motivo, $codigo, $cobrancaLida): array {
            $this->payments->findOrderById((int) $cobrancaLida['order_id'], true);
            $cobranca = $this->payments->findCharge((int) $cobrancaLida['id'], true);
            $tentativa = $this->payments->findAttempt($attemptId, true);

            if ($cobranca === null) {
                return ['error' => self::CHARGE_NOT_FOUND];
            }

            if ($tentativa === null) {
                return ['error' => self::ATTEMPT_NOT_FOUND];
            }

            if ((string) $tentativa['status'] === 'recusada') {
                return [
                    'attempt' => $tentativa,
                    'charge' => $cobranca,
                    'charge_status' => (string) $cobranca['status'],
                    'replayed' => true,
                ];
            }

            if (!PaymentState::attemptCan((string) $tentativa['status'], 'recusada')) {
                return ['error' => self::INVALID_TRANSITION];
            }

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
                'error_code' => $codigo,
                'error_message' => PaymentMetadata::messageFromCode($codigo),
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
     * cobrança seja aprovada ou recusada de forma comprovada.
     *
     * @param array<string, mixed> $dados note, error_code, origin
     *
     * @return array<string, mixed>
     */
    public function markUncertain(int $attemptId, array $dados = []): array
    {
        try {
            $motivo = PaymentMetadata::adminNote($dados['note'] ?? null);
            $codigo = PaymentMetadata::code($dados['error_code'] ?? null);
        } catch (InvalidArgumentException) {
            return ['error' => self::INVALID_METADATA];
        }

        $tentativaLida = $this->payments->findAttempt($attemptId);

        if ($tentativaLida === null) {
            return ['error' => self::ATTEMPT_NOT_FOUND];
        }

        $cobrancaLida = $this->payments->findCharge((int) $tentativaLida['payment_id']);

        if ($cobrancaLida === null) {
            return ['error' => self::CHARGE_NOT_FOUND];
        }

        return $this->locked(function () use ($attemptId, $dados, $motivo, $codigo, $cobrancaLida): array {
            $this->payments->findOrderById((int) $cobrancaLida['order_id'], true);
            $cobranca = $this->payments->findCharge((int) $cobrancaLida['id'], true);
            $tentativa = $this->payments->findAttempt($attemptId, true);

            if ($cobranca === null) {
                return ['error' => self::CHARGE_NOT_FOUND];
            }

            if ($tentativa === null) {
                return ['error' => self::ATTEMPT_NOT_FOUND];
            }

            if ((string) $tentativa['status'] === 'incerta' && (string) $cobranca['status'] === 'incerto') {
                return ['charge' => $cobranca, 'attempt' => $tentativa, 'replayed' => true];
            }

            if (!PaymentState::attemptCan((string) $tentativa['status'], 'incerta')) {
                return ['error' => self::INVALID_TRANSITION];
            }

            $de = (string) $cobranca['status'];

            if (!PaymentState::chargeCan($de, 'incerto')) {
                return ['error' => self::INVALID_TRANSITION];
            }

            $this->payments->updateAttempt($attemptId, [
                'status' => 'incerta',
                'error_code' => $codigo,
                'error_message' => PaymentMetadata::messageFromCode($codigo),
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
     * Exige identificador externo, valor inteiro positivo e moeda válida em
     * toda chamada, inclusive na repetição: os dados são conferidos antes de
     * qualquer sucesso idempotente. Valor ou moeda divergentes, identificador
     * já vinculado a outra cobrança, identificador diferente numa cobrança
     * aprovada, aprovação fora de hora e pagamento duplicado viram
     * inconsistência para conciliação.
     *
     * Não confirma o pedido, não devolve estoque e não consome cupom. O
     * identificador externo já gravado nunca é sobrescrito.
     *
     * @param array<string, mixed> $dados external_id, amount_cents, currency, origin, note, actor
     *
     * @return array<string, mixed>
     */
    public function approve(int $chargeId, array $dados = []): array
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
            $valor = PaymentMetadata::amount($dados['amount_cents'] ?? null);
        } catch (InvalidArgumentException) {
            return ['error' => self::INVALID_AMOUNT];
        }

        if ($valor === null || $valor > self::MAX_CHARGE_CENTS) {
            return ['error' => self::INVALID_AMOUNT];
        }

        try {
            $moeda = PaymentMetadata::currency($dados['currency'] ?? null);
        } catch (InvalidArgumentException) {
            return ['error' => self::INVALID_CURRENCY];
        }

        if ($moeda === null) {
            return ['error' => self::INVALID_CURRENCY];
        }

        try {
            $nota = PaymentMetadata::adminNote($dados['note'] ?? null);
            $autor = PaymentMetadata::adminNote($dados['actor'] ?? null, 80);
        } catch (InvalidArgumentException) {
            return ['error' => self::INVALID_METADATA];
        }

        $cobrancaLida = $this->payments->findCharge($chargeId);

        if ($cobrancaLida === null) {
            return ['error' => self::CHARGE_NOT_FOUND];
        }

        return $this->locked(function () use (
            $chargeId,
            $dados,
            $externo,
            $valor,
            $moeda,
            $nota,
            $autor,
            $cobrancaLida
        ): array {
            $this->payments->findOrderById((int) $cobrancaLida['order_id'], true);
            $cobranca = $this->payments->findCharge($chargeId, true);

            if ($cobranca === null) {
                return ['error' => self::CHARGE_NOT_FOUND];
            }

            $divergencia = $this->paymentDivergence($cobranca, $valor, $moeda, $externo);

            if ($divergencia !== null) {
                return $divergencia;
            }

            $vinculado = $cobranca['external_id'] === null ? null : (string) $cobranca['external_id'];

            if ($vinculado !== null && $vinculado !== $externo) {
                $this->inconsistency(
                    $cobranca,
                    'identificador_divergente',
                    $externo,
                    $valor,
                    $moeda,
                    ['expected_external_id' => $vinculado, 'received_external_id' => $externo]
                );

                return ['error' => self::EXTERNAL_ID_CONFLICT, 'inconsistency' => true];
            }

            $outra = $this->payments->findChargeByExternalId((string) $cobranca['provider'], $externo, true);

            if ($outra !== null && (int) $outra['id'] !== $chargeId) {
                $this->inconsistency(
                    $cobranca,
                    'identificador_em_outra_cobranca',
                    $externo,
                    $valor,
                    $moeda,
                    ['other_payment_id' => (int) $outra['id']]
                );

                return ['error' => self::EXTERNAL_ID_IN_USE, 'inconsistency' => true];
            }

            $de = (string) $cobranca['status'];

            if ($vinculado === $externo && in_array($de, ['aprovado', 'reembolsado'], true)) {
                return ['charge' => $cobranca, 'replayed' => true];
            }

            if (!PaymentState::chargeCan($de, 'aprovado')) {
                $this->payments->insertInconsistency([
                    'provider' => (string) $cobranca['provider'],
                    'kind' => 'aprovacao_apos_' . $de,
                    'order_id' => (int) $cobranca['order_id'],
                    'payment_id' => $chargeId,
                    'external_id' => $externo,
                    'amount_cents' => $valor,
                    'currency' => $moeda,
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
                    'amount_cents' => $valor,
                    'currency' => $moeda,
                    'details' => ['approved_payment_id' => (int) $duplicada['id']],
                ]);

                return ['error' => self::DUPLICATE_CHARGE, 'inconsistency' => true];
            }

            $dadosCobranca = [
                'status' => 'aprovado',
                'paid_at' => gmdate('Y-m-d H:i:s'),
                'approved_order_id' => (int) $cobranca['order_id'],
            ];

            if ($vinculado === null) {
                $dadosCobranca['external_id'] = $externo;
            }

            $this->payments->updateCharge($chargeId, $dadosCobranca);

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
                'amount_cents' => $valor,
                'currency' => $moeda,
                'origin' => $this->origin($dados),
                'external_id' => $externo,
                'actor' => $autor,
                'note' => $nota,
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
                    'amount_cents' => $valor,
                    'currency' => $moeda,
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
     * Expiração explícita de cobrança ainda pendente ou em processamento.
     * Cobrança incerta não expira localmente: o dinheiro pode ter entrado.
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
     * Cancelamento local da cobrança, sem tocar no pedido. Cobrança incerta
     * não é cancelada por aqui: a resolução exige aprovação ou recusa.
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
        $provedor = is_string($dados['provider'] ?? null) ? trim($dados['provider']) : '';
        $numero = is_string($dados['order_number'] ?? null) ? trim($dados['order_number']) : '';

        if ($provedor === '' || mb_strlen($provedor) > 30 || preg_match('/^[A-Za-z0-9_.-]+$/', $provedor) !== 1) {
            return ['error' => 'Informe um provedor válido.'];
        }

        try {
            $externo = PaymentMetadata::externalId($dados['external_id'] ?? null);
            $valor = PaymentMetadata::amount($dados['amount_cents'] ?? null, true);
            $moeda = PaymentMetadata::currency($dados['currency'] ?? null) ?? 'BRL';
        } catch (InvalidArgumentException) {
            return ['error' => 'Informe provedor, identificador externo e valor do pagamento.'];
        }

        if ($externo === null || $valor === null) {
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

            if (in_array((string) $cobranca['status'], ['cancelado', 'expirado', 'recusado', 'reembolsado'], true)) {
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

    private function expired(array $cobranca): bool
    {
        if ($cobranca['expires_at'] === null || $cobranca['expires_at'] === '') {
            return false;
        }

        $limite = strtotime((string) $cobranca['expires_at'] . ' UTC');

        return $limite !== false && $limite <= time();
    }

    /**
     * @param array<string, mixed> $cobranca
     *
     * @return array<string, mixed>|null
     */
    private function paymentDivergence(array $cobranca, int $valor, string $moeda, string $externo): ?array
    {
        if ($valor !== (int) $cobranca['amount_cents']) {
            $this->inconsistency(
                $cobranca,
                'valor_divergente',
                $externo,
                $valor,
                $moeda,
                ['expected_cents' => (int) $cobranca['amount_cents'], 'received_cents' => $valor]
            );

            return ['error' => self::AMOUNT_DIVERGES, 'inconsistency' => true];
        }

        if ($moeda !== (string) $cobranca['currency']) {
            $this->inconsistency(
                $cobranca,
                'moeda_divergente',
                $externo,
                $valor,
                $moeda,
                ['expected_currency' => (string) $cobranca['currency'], 'received_currency' => $moeda]
            );

            return ['error' => self::CURRENCY_DIVERGES, 'inconsistency' => true];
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
        try {
            $motivo = PaymentMetadata::adminNote($dados['note'] ?? null);
            $externo = PaymentMetadata::externalId($dados['external_id'] ?? null);
            $autor = PaymentMetadata::adminNote($dados['actor'] ?? null, 80);
        } catch (InvalidArgumentException) {
            return ['error' => self::INVALID_METADATA];
        }

        $cobrancaLida = $this->payments->findCharge($chargeId);

        if ($cobrancaLida === null) {
            return ['error' => self::CHARGE_NOT_FOUND];
        }

        return $this->locked(function () use (
            $chargeId,
            $to,
            $type,
            $dados,
            $attemptTo,
            $motivo,
            $externo,
            $autor,
            $cobrancaLida
        ): array {
            $this->payments->findOrderById((int) $cobrancaLida['order_id'], true);
            $cobranca = $this->payments->findCharge($chargeId, true);

            if ($cobranca === null) {
                return ['error' => self::CHARGE_NOT_FOUND];
            }

            $de = (string) $cobranca['status'];

            if ($de === $to) {
                return ['charge' => $cobranca, 'replayed' => true];
            }

            if (!PaymentState::chargeCan($de, $to)) {
                return ['error' => self::INVALID_TRANSITION];
            }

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
                'external_id' => $externo,
                'actor' => $autor,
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

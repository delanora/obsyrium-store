<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Estados financeiros e transições válidas.
 *
 * A cobrança (`payments`) conta a história do dinheiro; a tentativa
 * (`payment_attempts`) conta cada chamada ao provedor; o reembolso
 * (`payment_refunds`) conta cada devolução. Os três têm ciclos próprios e
 * nenhuma transição acontece por acaso: o serviço confere a matriz abaixo
 * antes de gravar, com a linha travada.
 *
 * Regras que a matriz expressa:
 * - `incerto` só sai para aprovação ou recusa comprovadas — nunca volta para
 *   `pendente`, e cancelamento ou expiração apenas local não liberam a
 *   cobrança, porque o resultado anterior pode ter cobrado. A recusa é a
 *   confirmação de que o dinheiro não entrou; sem ela, o pedido continua
 *   bloqueado para novas cobranças até a conciliação.
 * - `aprovado` só vai para `reembolsado` (total). Reembolso parcial mantém a
 *   cobrança aprovada e é somado em `payment_refunds`.
 * - `recusado`, `expirado`, `cancelado` e `reembolsado` são finais.
 * - Tentativa recusada não cancela o pedido nem fecha a cobrança: o cliente
 *   pode tentar de novo, desde que não haja outra tentativa aberta nem
 *   resultado incerto.
 *
 * Compatibilidade com `OrderService` (a matriz completa está no README, seção
 * 10.2): nenhuma transição financeira altera o pedido nesta etapa. Aprovar
 * uma cobrança não marca o pedido como pago, não baixa estoque e não consome
 * cupom; recusar não cancela o pedido; aprovar depois de o pedido ser
 * cancelado vira inconsistência para conciliação; pagamento duplicado ou com
 * valor divergente também. A ligação automática pedido ↔ cobrança entra nas
 * Etapas 03, 04 e 05, junto com o gateway, os webhooks e a expiração.
 */
final class PaymentState
{
    public const CHARGE = [
        'pendente',
        'processando',
        'incerto',
        'aprovado',
        'recusado',
        'expirado',
        'cancelado',
        'reembolsado',
    ];

    public const CHARGE_TRANSITIONS = [
        'pendente' => ['processando', 'aprovado', 'incerto', 'recusado', 'expirado', 'cancelado'],
        'processando' => ['aprovado', 'incerto', 'recusado', 'expirado', 'cancelado'],
        'incerto' => ['aprovado', 'recusado'],
        'aprovado' => ['reembolsado'],
        'recusado' => [],
        'expirado' => [],
        'cancelado' => [],
        'reembolsado' => [],
    ];

    public const CHARGE_LABELS = [
        'pendente' => 'Pendente',
        'processando' => 'Processando',
        'incerto' => 'Resultado incerto',
        'aprovado' => 'Aprovado',
        'recusado' => 'Recusado',
        'expirado' => 'Expirado',
        'cancelado' => 'Cancelado',
        'reembolsado' => 'Reembolsado',
    ];

    public const ATTEMPT = [
        'pendente',
        'processando',
        'aprovada',
        'recusada',
        'incerta',
        'cancelada',
        'expirada',
    ];

    public const ATTEMPT_TRANSITIONS = [
        'pendente' => ['processando', 'aprovada', 'recusada', 'incerta', 'cancelada', 'expirada'],
        'processando' => ['aprovada', 'recusada', 'incerta', 'cancelada', 'expirada'],
        'incerta' => ['aprovada', 'recusada'],
        'aprovada' => [],
        'recusada' => [],
        'cancelada' => [],
        'expirada' => [],
    ];

    public const ATTEMPT_LABELS = [
        'pendente' => 'Pendente',
        'processando' => 'Processando',
        'aprovada' => 'Aprovada',
        'recusada' => 'Recusada',
        'incerta' => 'Resultado incerto',
        'cancelada' => 'Cancelada',
        'expirada' => 'Expirada',
    ];

    public const REFUND = ['pendente', 'processando', 'confirmado', 'recusado', 'cancelado'];

    public const REFUND_TRANSITIONS = [
        'pendente' => ['processando', 'confirmado', 'recusado', 'cancelado'],
        'processando' => ['confirmado', 'recusado', 'cancelado'],
        'confirmado' => [],
        'recusado' => [],
        'cancelado' => [],
    ];

    public const REFUND_LABELS = [
        'pendente' => 'Pendente',
        'processando' => 'Processando',
        'confirmado' => 'Confirmado',
        'recusado' => 'Recusado',
        'cancelado' => 'Cancelado',
    ];

    /**
     * Tentativas que ainda podem produzir dinheiro. Enquanto existir uma, a
     * cobrança não aceita outra tentativa — repetir poderia cobrar duas vezes.
     */
    public const ATTEMPT_OPEN = ['pendente', 'processando', 'incerta'];

    public static function chargeCan(string $from, string $to): bool
    {
        return in_array($to, self::CHARGE_TRANSITIONS[$from] ?? [], true);
    }

    public static function attemptCan(string $from, string $to): bool
    {
        return in_array($to, self::ATTEMPT_TRANSITIONS[$from] ?? [], true);
    }

    public static function refundCan(string $from, string $to): bool
    {
        return in_array($to, self::REFUND_TRANSITIONS[$from] ?? [], true);
    }

    public static function chargeLabel(string $status): string
    {
        return self::CHARGE_LABELS[$status] ?? 'Em análise';
    }

    public static function attemptLabel(string $status): string
    {
        return self::ATTEMPT_LABELS[$status] ?? 'Em análise';
    }

    public static function refundLabel(string $status): string
    {
        return self::REFUND_LABELS[$status] ?? 'Em análise';
    }
}

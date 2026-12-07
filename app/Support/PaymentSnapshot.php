<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Retrato financeiro imutável de uma cobrança.
 *
 * Guarda o que o cliente contratou no momento da cobrança — produtos, cupom,
 * desconto da modalidade, frete, total, parcelas, moeda e as condições
 * comerciais que valiam — em centavos inteiros. Mudar `/admin/pagamentos`
 * depois não reescreve este retrato: uma cobrança nova nasce com as condições
 * novas, as antigas continuam contando a verdade do que foi aceito.
 *
 * O Pix incide só sobre os produtos depois do cupom e nunca sobre o frete.
 * Com a acumulação desligada, cupom e Pix não se somam: o cupom prevalece e o
 * desconto da modalidade fica zero. Qual desconto deve prevalecer nesse caso é
 * uma decisão comercial ainda aberta; até ela, o checkout continua aplicando
 * apenas o cupom, então o retrato segue o que o pedido já tinha.
 *
 * A soma é feita com `Price` (inteiros) e o total é comparado com o total do
 * pedido pelo serviço: cobrança com valor diferente do contratado é recusada.
 */
final class PaymentSnapshot
{
    public const VERSION = 1;

    public const METHODS = ['pix', 'card'];

    /**
     * @param array<string, mixed> $pedido linha de `orders` com subtotal, cupom, frete e total
     *
     * @return array<string, mixed>
     */
    public static function build(
        array $pedido,
        CommercialTerms $terms,
        string $method,
        int $installments
    ): array {
        $subtotal = max(0, (int) ($pedido['subtotal_cents'] ?? 0));
        $cupom = Price::discount($subtotal, (int) ($pedido['discount_cents'] ?? 0));
        $base = Price::base($subtotal, $cupom);
        $frete = max(0, (int) ($pedido['shipping_cents'] ?? 0));

        $descontoModalidade = 0;

        if (
            $method === 'pix'
            && $terms->pixEnabled
            && $terms->pixDiscountPercent > 0
            && ($terms->stackPixWithCoupon || $cupom === 0)
        ) {
            $descontoModalidade = $base - Price::discounted($base, $terms->pixDiscountPercent);
        }

        $total = Price::total($subtotal, $cupom + $descontoModalidade, $frete);

        return [
            'version' => self::VERSION,
            'provider' => $terms->provider,
            'currency' => $terms->currency,
            'method' => $method,
            'installments' => $installments,
            'subtotal_cents' => $subtotal,
            'coupon_code' => (string) ($pedido['coupon_code'] ?? ''),
            'coupon_discount_cents' => $cupom,
            'modality_discount_cents' => $descontoModalidade,
            'shipping_cents' => $frete,
            'total_cents' => $total,
            'pix_discount_percent' => $method === 'pix' ? $terms->pixDiscountPercent : 0,
            'stack_pix_with_coupon' => $terms->stackPixWithCoupon,
            'pix_expires_minutes' => $terms->pixExpiresMinutes,
            'contracted_at' => gmdate('c'),
            'terms' => [
                'pix_enabled' => $terms->pixEnabled,
                'pix_discount_percent' => $terms->pixDiscountPercent,
                'card_enabled' => $terms->cardEnabled,
                'max_installments' => $terms->maxInstallments,
                'min_installment_cents' => $terms->minInstallmentCents,
                'stack_pix_with_coupon' => $terms->stackPixWithCoupon,
                'provider' => $terms->provider,
                'currency' => $terms->currency,
            ],
        ];
    }
}

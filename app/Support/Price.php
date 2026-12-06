<?php

declare(strict_types=1);

namespace App\Support;

/*
 * Valores monetários guardados em centavos: formatação, cálculo de linha,
 * subtotal, desconto e total do pedido. Toda a conta é feita com inteiros —
 * ponto flutuante só aparece na formatação para leitura.
 */
final class Price
{
    /**
     * Desconto no Pix e parcelas sem juros: a regra comercial da loja, lida
     * pela vitrine, pela página do produto e pelo cadastro no painel.
     */
    public const PIX_DISCOUNT_PERCENT = 5;
    public const INSTALLMENTS = 3;

    public static function format(int $cents): string
    {
        return 'R$ ' . number_format($cents / 100, 2, ',', '.');
    }

    /**
     * Lê um valor em reais digitado à mão ("25,90", "1.234,56", "R$ 0") e
     * devolve em centavos. Texto vazio é zero; o que não for número é null.
     */
    public static function parse(string $value): ?int
    {
        $limpo = str_replace(['R$', ' ', "\u{00A0}"], '', trim($value));

        if ($limpo === '') {
            return 0;
        }

        if (str_contains($limpo, ',')) {
            $limpo = str_replace(['.', ','], ['', '.'], $limpo);
        }

        if (preg_match('/^\d+(\.\d{1,2})?$/', $limpo) !== 1) {
            return null;
        }

        return (int) round(((float) $limpo) * 100);
    }

    /**
     * Valor de uma linha do carrinho: preço unitário vezes a quantidade.
     */
    public static function lineTotal(int $unitCents, int $quantity): int
    {
        if ($unitCents <= 0 || $quantity <= 0) {
            return 0;
        }

        return $unitCents * $quantity;
    }

    /**
     * Subtotal das peças: soma das linhas, em centavos. Cada item precisa de
     * `price_cents` e `quantity`.
     *
     * @param array<int|string, array<string, mixed>> $items
     */
    public static function subtotal(array $items): int
    {
        $total = 0;

        foreach ($items as $item) {
            $total += self::lineTotal((int) ($item['price_cents'] ?? 0), (int) ($item['quantity'] ?? 0));
        }

        return $total;
    }

    /**
     * Desconto aplicado às peças: nunca negativo nem maior que o subtotal.
     */
    public static function discount(int $subtotalCents, int $discountCents): int
    {
        return max(0, min(max(0, $subtotalCents), $discountCents));
    }

    /**
     * Base do pedido: peças menos o desconto do cupom, que incide só nos
     * produtos e nunca no frete.
     */
    public static function base(int $subtotalCents, int $discountCents): int
    {
        return max(0, $subtotalCents) - self::discount($subtotalCents, $discountCents);
    }

    /**
     * Total do pedido: `max(0, subtotal - desconto) + frete`.
     */
    public static function total(int $subtotalCents, int $discountCents, int $shippingCents): int
    {
        return self::base($subtotalCents, $discountCents) + max(0, $shippingCents);
    }

    /**
     * Centavos de cada parcela: o resto da divisão é distribuído nas primeiras,
     * então a soma bate exatamente com o preço anunciado.
     *
     * @return list<int>
     */
    public static function installmentParts(int $cents, int $times): array
    {
        $total = max(0, $cents);
        $quantidade = max(1, $times);
        $base = intdiv($total, $quantidade);
        $resto = $total % $quantidade;
        $partes = [];

        for ($i = 0; $i < $quantidade; $i++) {
            $partes[] = $base + ($i < $resto ? 1 : 0);
        }

        return $partes;
    }

    public static function installment(int $cents, int $times): string
    {
        $quantidade = max(1, $times);
        $partes = self::installmentParts($cents, $quantidade);
        $menor = min($partes);
        $maior = max($partes);

        // Parcelas diferentes aparecem como faixa: dizer "3x de R$ 33,33"
        // quando uma delas é R$ 33,34 prometeria o que a loja não cobra.
        if ($menor === $maior) {
            return sprintf('%dx de %s sem juros', $quantidade, self::format($maior));
        }

        return sprintf('%dx de %s a %s sem juros', $quantidade, self::format($menor), self::format($maior));
    }

    public static function withDiscount(int $cents, int $percent): string
    {
        return self::format((int) round($cents * (100 - $percent) / 100));
    }

    /**
     * Preço no Pix, já com o desconto da loja.
     */
    public static function pix(int $cents): string
    {
        return self::withDiscount($cents, self::PIX_DISCOUNT_PERCENT);
    }

    /**
     * Parcelas sem juros da loja para o preço.
     */
    public static function installments(int $cents): string
    {
        return self::installment($cents, self::INSTALLMENTS);
    }

    /**
     * O desconto do Pix como aparece na tela: "-5%".
     */
    public static function pixLabel(): string
    {
        return '-' . self::PIX_DISCOUNT_PERCENT . '%';
    }

    /**
     * As parcelas como aparecem na vitrine: "3x".
     */
    public static function installmentLabel(): string
    {
        return self::INSTALLMENTS . 'x';
    }

    public static function discountPercent(int $from, int $to): int
    {
        if ($from <= 0 || $to >= $from) {
            return 0;
        }

        return (int) round((1 - $to / $from) * 100);
    }
}

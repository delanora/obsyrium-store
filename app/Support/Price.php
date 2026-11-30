<?php

declare(strict_types=1);

namespace App\Support;

/*
 * Formatação de valores monetários guardados em centavos.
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

    public static function installment(int $cents, int $times): string
    {
        // Arredonda para cima para o total das parcelas não ficar abaixo do preço.
        $parcela = (int) ceil($cents / $times);

        return sprintf('%dx de %s sem juros', $times, self::format($parcela));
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

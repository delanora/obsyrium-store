<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Price;
use PHPUnit\Framework\TestCase;

/**
 * Contas de dinheiro da loja, sem banco: linha, subtotal, desconto, total e
 * parcelamento. Tudo em centavos inteiros.
 */
final class PriceTest extends TestCase
{
    public function testLineAndSubtotalKeepTheCentsOfEveryItem(): void
    {
        $this->assertSame(3998, Price::lineTotal(1999, 2));
        $this->assertSame(0, Price::lineTotal(1999, 0));
        $this->assertSame(0, Price::lineTotal(0, 3));

        $itens = [
            ['price_cents' => 1999, 'quantity' => 2],
            ['price_cents' => 450, 'quantity' => 3],
            ['price_cents' => 999, 'quantity' => 1],
        ];

        $this->assertSame(3998 + 1350 + 999, Price::subtotal($itens));
    }

    public function testDiscountIsClampedToTheSubtotalAndNeverNegative(): void
    {
        $this->assertSame(990, Price::discount(9900, 990));
        $this->assertSame(9900, Price::discount(9900, 15000), 'O desconto não passa das peças.');
        $this->assertSame(0, Price::discount(9900, -500));
        $this->assertSame(0, Price::discount(0, 500));
    }

    public function testTotalKeepsTheCouponOffTheShipping(): void
    {
        $this->assertSame(20410, Price::total(19800, 1980, 2590));
        $this->assertSame(8910, Price::total(9900, 990, 0));
        $this->assertSame(700, Price::total(1500, 1500, 700), 'Desconto maior que as peças não abate o frete.');
        $this->assertSame(0, Price::total(0, 0, 0));
        $this->assertSame(17820, Price::base(19800, 1980));
        $this->assertSame(0, Price::base(100, 500));
    }

    public function testInstallmentsSumExactlyToThePrice(): void
    {
        foreach ([9900, 9999, 10000, 1999, 1] as $preco) {
            $partes = Price::installmentParts($preco, 3);

            $this->assertCount(3, $partes);
            $this->assertSame($preco, array_sum($partes), 'A soma das parcelas tem de ser o preço.');

            foreach ($partes as $parte) {
                $this->assertLessThanOrEqual(intdiv($preco, 3) + 1, $parte);
                $this->assertGreaterThanOrEqual(intdiv($preco, 3), $parte);
            }
        }
    }

    public function testInstallmentTextDoesNotPromiseEqualParts(): void
    {
        $this->assertSame('3x de R$ 33,00 sem juros', Price::installment(9900, 3));
        $this->assertSame('3x de R$ 33,33 a R$ 33,34 sem juros', Price::installment(10000, 3));
        $this->assertSame('3x de R$ 0,01 sem juros', Price::installment(3, 3));
        $this->assertSame('2x de R$ 30,00 sem juros', Price::installment(6000, 2));
    }

    public function testDiscountPercentRoundsToTheNearestCent(): void
    {
        $this->assertSame(9500, Price::discounted(10000, 5));
        $this->assertSame(95, Price::discounted(100, 5));
        $this->assertSame(9491, Price::discounted(9990, 5), '9990 × 95% = 9490,5 centavos.');
        $this->assertSame('R$ 95,00', Price::withDiscount(10000, 5));

        $this->assertSame(10000, Price::discounted(10000, 0));
        $this->assertSame(0, Price::discounted(10000, 100));
        $this->assertSame(10000, Price::discounted(10000, -10), 'Percentual negativo não aumenta o preço.');
        $this->assertSame(0, Price::discounted(10000, 150), 'Percentual acima de 100 é limitado.');
        $this->assertSame(0, Price::discounted(0, 5));
    }

    public function testIntegerRoundingMatchesThePreviousHalfUpRule(): void
    {
        foreach ([0, 1, 5, 33, 50, 99, 100] as $percentual) {
            for ($centavos = 0; $centavos <= 2000; $centavos += 11) {
                $this->assertSame(
                    (int) round($centavos * (100 - $percentual) / 100),
                    Price::discounted($centavos, $percentual),
                    sprintf('%d centavos com %d%% de desconto.', $centavos, $percentual)
                );
            }
        }
    }

    public function testDiscountRoundingAtTheBoundaryCents(): void
    {
        $this->assertSame(1, Price::discounted(1, 5), '0,95 centavo arredonda para 1.');
        $this->assertSame(1, Price::discounted(1, 50), 'Meio centavo arredonda para cima.');
        $this->assertSame(2, Price::discounted(3, 50), '1,5 centavo arredonda para 2.');
        $this->assertSame(100, Price::discounted(199, 50));
        $this->assertSame(9491, Price::discounted(9990, 5));
        $this->assertSame(0, Price::discounted(1, 100));
        $this->assertSame(99900, Price::discounted(99900, 0));
    }

    public function testDiscountDoesNotOverflowAtTheLargestSupportedValues(): void
    {
        $maior = Price::discounted(PHP_INT_MAX, 50);

        $this->assertIsInt($maior);
        $this->assertGreaterThan(0, $maior);

        $this->assertSame(100_000_000, Price::discounted(200_000_000, 50));
        $this->assertSame(
            95_000_000,
            Price::discounted(100_000_000, 5),
            'O teto de parcela mínima continua com a mesma conta.'
        );
    }

    public function testMoneyParsingIsExactAndRejectsExcessiveInput(): void
    {
        $this->assertSame(115, Price::parse('1,15'));
        $this->assertSame(29, Price::parse('0,29'));
        $this->assertSame(4990, Price::parse('49,90'));
        $this->assertSame(123456, Price::parse('1.234,56'));
        $this->assertSame(0, Price::parse(''));
        $this->assertSame(100_000_000, Price::parse('1000000,00'));

        $this->assertNull(Price::parse('1000000000000,00'), 'Mais de doze dígitos não é preço.');
        $this->assertNull(Price::parse('100000000000000000000,00'));
        $this->assertNull(Price::parse('30,001'));
        $this->assertNull(Price::parse('1e6'));
        $this->assertNull(Price::parse('-10,00'));
    }
}

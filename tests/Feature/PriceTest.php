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
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\PaymentSettingsService;
use App\Support\CommercialTerms;
use App\Support\Price;
use Tests\Support\RecordingPdo;
use Tests\Support\TestCase;

/**
 * Condições comerciais: o que a vitrine anuncia a partir da configuração do
 * painel. Cobre desconto em centavos, parcelamento limitado pela parcela
 * mínima, modalidades desligadas e a leitura única por requisição.
 */
final class CommercialTermsTest extends TestCase
{
    /**
     * @param array<string, bool|int> $extra
     */
    private function termos(array $extra = []): CommercialTerms
    {
        return CommercialTerms::fromSettings($extra + PaymentSettingsService::DEFAULTS);
    }

    public function testPixDiscountIsRoundedToTheNearestCent(): void
    {
        $termos = $this->termos(['pix_discount' => 5]);

        $this->assertSame(9500, $termos->pixCents(10000));
        $this->assertSame(95, $termos->pixCents(100));
        // 9990 × 95% = 9490,5 centavos: arredonda para 9491, como a regra antiga.
        $this->assertSame(9491, $termos->pixCents(9990));
        $this->assertSame('R$ 94,91', $termos->pix(9990));
        $this->assertSame('-5%', $termos->pixLabel());
    }

    public function testZeroOrDisabledPixIsNotAdvertised(): void
    {
        $this->assertNull($this->termos(['pix_discount' => 0])->pixCents(10000));
        $this->assertNull($this->termos(['pix_discount' => 0])->pixLabel());

        $desligado = $this->termos(['pix_enabled' => false]);
        $this->assertNull($desligado->pix(10000));
        $this->assertNull($desligado->pixLabel());
    }

    public function testInstallmentsRespectTheMaximumAndTheMinimumPart(): void
    {
        $termos = $this->termos(['max_installments' => 3, 'min_installment' => 3000]);

        $this->assertSame(3, $termos->installmentsFor(9900));
        $this->assertSame(3, $termos->installmentsFor(9000));
        $this->assertSame(2, $termos->installmentsFor(6000));
        $this->assertNull($termos->installmentsFor(5000), 'Uma parcela só não é parcelamento.');
        $this->assertNull($termos->installmentsFor(2900), 'Abaixo da parcela mínima não há anúncio.');

        $this->assertSame('3x de R$ 33,00 sem juros', $termos->installments(9900));
        $this->assertSame('2x de R$ 30,00 sem juros', $termos->installments(6000));
    }

    public function testInstallmentsSumExactlyToThePrice(): void
    {
        $termos = $this->termos(['max_installments' => 3, 'min_installment' => 100]);

        foreach ([9900, 9999, 10000, 12345] as $preco) {
            $partes = Price::installmentParts($preco, $termos->installmentsFor($preco) ?? 1);

            $this->assertSame($preco, array_sum($partes), 'A soma das parcelas tem de ser o preço.');
        }

        $this->assertSame('3x de R$ 33,33 a R$ 33,34 sem juros', $termos->installments(10000));
    }

    public function testDisabledCardHidesTheInstallmentsButKeepsThePix(): void
    {
        $termos = $this->termos(['card_enabled' => false]);

        $this->assertNull($termos->installmentsFor(9900));
        $this->assertNull($termos->installments(9900));
        $this->assertNull($termos->installmentLabel());
        $this->assertSame('R$ 94,05', $termos->pix(9900));
    }

    public function testOneInstallmentConfiguredIsNotAdvertised(): void
    {
        $termos = $this->termos(['max_installments' => 1]);

        $this->assertNull($termos->installmentsFor(9900));
        $this->assertNull($termos->installmentLabel());
    }

    public function testSettingsAreReadOncePerRequest(): void
    {
        PaymentSettingsService::forget();

        $pdo = RecordingPdo::forTestDatabase();

        $primeiro = CommercialTerms::forRequest($pdo);
        $segundo = CommercialTerms::forRequest($pdo);

        $this->assertSame($primeiro, $segundo, 'Cards e componentes compartilham a mesma leitura.');

        $leituras = array_values(array_filter(
            $pdo->statements(),
            static fn (array $consulta): bool => stripos($consulta['sql'], 'FROM settings') !== false
        ));

        $this->assertCount(1, $leituras, 'Uma página inteira consulta settings uma vez só.');
        $this->assertSame(PaymentSettingsService::DEFAULTS['pix_discount'], $primeiro->pixDiscountPercent);
    }

    public function testSavedConfigurationRefreshesTheTermsInTheSameRequest(): void
    {
        PaymentSettingsService::forget();

        $pdo = RecordingPdo::forTestDatabase();
        $antes = CommercialTerms::forRequest($pdo);

        $this->assertSame(5, $antes->pixDiscountPercent);

        $resultado = (new PaymentSettingsService($pdo))->save([
            'pix_enabled' => '1',
            'pix_discount' => '12',
            'card_enabled' => '1',
            'max_installments' => '3',
            'min_installment' => '30,00',
            'stack_pix_coupon' => '1',
        ], static function (): void {
        });

        $this->assertSame([], $resultado['errors']);

        $depois = CommercialTerms::forRequest($pdo);

        $this->assertNotSame($antes, $depois, 'O salvamento invalida o retrato da requisição.');
        $this->assertSame(12, $depois->pixDiscountPercent);
        $this->assertSame(8800, $depois->pixCents(10000));

        // E a leitura renovada volta a valer para a requisição inteira.
        $leituras = count(array_filter(
            $pdo->statements(),
            static fn (array $consulta): bool => stripos($consulta['sql'], 'FROM settings') !== false
        ));

        CommercialTerms::forRequest($pdo);
        CommercialTerms::forRequest($pdo);

        $depoisDasLeituras = count(array_filter(
            $pdo->statements(),
            static fn (array $consulta): bool => stripos($consulta['sql'], 'FROM settings') !== false
        ));

        $this->assertSame($leituras, $depoisDasLeituras, 'Sem nova consulta depois de renovado.');
    }

    public function testFixedProviderRulesComeFromTheService(): void
    {
        $termos = $this->termos();

        $this->assertSame('mercadopago', $termos->provider);
        $this->assertSame('Mercado Pago', $termos->providerLabel);
        $this->assertSame('BRL', $termos->currency);
        $this->assertSame(30, $termos->pixExpiresMinutes);
    }
}

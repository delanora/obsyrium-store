<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\PaymentSettingsService;
use App\Support\CommercialTerms;
use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * A vitrine anuncia exatamente o que o painel configura: desconto do Pix,
 * parcelamento máximo e parcela mínima, sem modalidade desligada aparecendo.
 */
final class StorefrontPaymentTermsHttpTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Fixtures::product($this->pdo, 10, 9900);

        PaymentSettingsService::forget();
        CommercialTerms::forget();
    }

    /**
     * @param array<string, string> $dados
     */
    private function configurar(array $dados = []): void
    {
        // O que interessa aqui é a vitrine; a auditoria do painel tem testes
        // próprios. A gravação exige um auditor: o cenário não precisa dele.
        $resultado = (new PaymentSettingsService($this->pdo))->save($dados + [
            'pix_enabled' => '1',
            'pix_discount' => '5',
            'card_enabled' => '1',
            'max_installments' => '3',
            'min_installment' => '30,00',
            'stack_pix_coupon' => '1',
        ], static function (): void {
        });

        $this->assertSame([], $resultado['errors']);
        CommercialTerms::forget();
    }

    public function testDefaultsKeepTheStorefrontAsBefore(): void
    {
        $home = $this->request('GET', '/')['body'];

        $this->assertStringContainsString('em até 3x sem juros ou com desconto no Pix', $home);
        $this->assertStringContainsString('R$ 94,05 no pix', $home);
        $this->assertStringContainsString('3x de R$ 33,00 sem juros', $home);

        $produto = $this->request('GET', '/produto/camiseta-teste-1')['body'];

        $this->assertStringContainsString('product-info__pix', $produto);
        $this->assertStringContainsString('R$ 94,05', $produto);
        $this->assertStringContainsString('(-5%)', $produto);
        $this->assertStringContainsString('3x de R$ 33,00 sem juros', $produto);
    }

    public function testDisabledPixDisappearsFromTheWholeStorefront(): void
    {
        $this->configurar(['pix_enabled' => '0']);

        foreach (['/', '/catalogo', '/produto/camiseta-teste-1'] as $caminho) {
            $pagina = $this->request('GET', $caminho)['body'];

            $this->assertStringNotContainsString('no pix', $pagina, 'Pix desligado não pode aparecer em ' . $caminho);
            $this->assertStringNotContainsString('(-5%)', $pagina, 'Desconto inexistente em ' . $caminho);
            $this->assertStringNotContainsString('product-info__pix', $pagina);
        }

        $home = $this->request('GET', '/')['body'];
        $this->assertStringContainsString('em até 3x sem juros.', $home, 'O texto do topo perde a menção ao Pix.');
    }

    public function testDisabledCardHidesTheInstallments(): void
    {
        $this->configurar(['card_enabled' => '0']);

        $produto = $this->request('GET', '/produto/camiseta-teste-1')['body'];

        $this->assertStringNotContainsString('sem juros', $produto);
        $this->assertStringNotContainsString('product-info__installments', $produto);
        $this->assertStringContainsString('R$ 94,05 no pix', $produto, 'O Pix continua anunciado.');

        $home = $this->request('GET', '/')['body'];
        $this->assertStringNotContainsString('sem juros', $home);
        $this->assertStringContainsString('com desconto no Pix.', $home);
    }

    public function testChangedDiscountAndMaximumShowUpEverywhere(): void
    {
        $this->configurar(['pix_discount' => '10', 'max_installments' => '2']);

        $produto = $this->request('GET', '/produto/camiseta-teste-1')['body'];

        $this->assertStringContainsString('R$ 89,10', $produto);
        $this->assertStringContainsString('(-10%)', $produto);
        $this->assertStringContainsString('2x de R$ 49,50 sem juros', $produto);

        $catalogo = $this->request('GET', '/catalogo')['body'];
        $this->assertStringContainsString('R$ 89,10 no pix', $catalogo);
        $this->assertStringContainsString('2x de R$ 49,50 sem juros', $catalogo);
    }

    public function testMinimumPartKeepsSmallPricesWithoutInstallments(): void
    {
        $this->configurar(['min_installment' => '100,00']);

        $produto = $this->request('GET', '/produto/camiseta-teste-1')['body'];

        $this->assertStringNotContainsString('sem juros', $produto, 'R$ 99,00 não fecha uma parcela de R$ 100,00.');
        $this->assertStringNotContainsString('product-info__installments', $produto);
        $this->assertStringContainsString('R$ 94,05 no pix', $produto, 'Pagar à vista continua anunciado.');
    }

    public function testZeroDiscountHidesOnlyThePixHighlight(): void
    {
        $this->configurar(['pix_discount' => '0']);

        $produto = $this->request('GET', '/produto/camiseta-teste-1')['body'];

        $this->assertStringNotContainsString('product-info__pix', $produto);
        $this->assertStringNotContainsString('(-0%)', $produto);
        $this->assertStringContainsString('3x de R$ 33,00 sem juros', $produto);
    }
}

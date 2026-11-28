<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Seo;
use Config\Env;
use ReflectionProperty;
use Tests\Support\TestCase;

/**
 * SEO: endereço canônico a partir do `APP_URL`, descrição curta e dados
 * estruturados do produto.
 */
final class SeoTest extends TestCase
{
    private ReflectionProperty $valores;

    /** @var array<string, string>|null */
    private ?array $originais = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->valores = new ReflectionProperty(Env::class, 'values');
        $this->valores->setAccessible(true);

        $originais = $this->valores->getValue();
        $this->originais = is_array($originais) ? $originais : [];
    }

    protected function tearDown(): void
    {
        $this->valores->setValue(null, $this->originais);

        parent::tearDown();
    }

    public function testCanonicalUsesTheConfiguredBaseUrl(): void
    {
        $this->appUrl('https://loja.test/');

        $this->assertSame('https://loja.test/produto/camiseta', Seo::canonical('/produto/camiseta'));
        $this->assertSame('https://loja.test/produto/camiseta', Seo::canonical('produto/camiseta'));
    }

    public function testCanonicalStaysRelativeWithoutBaseUrl(): void
    {
        $this->appUrl('');

        $this->assertSame('/produto/camiseta', Seo::canonical('produto/camiseta'));
    }

    public function testDescriptionRemovesTagsAndCollapsesSpaces(): void
    {
        $this->assertSame(
            'Camiseta preta de algodão',
            Seo::description('<p>Camiseta   <strong>preta</strong> de algodão</p>', 'Padrão')
        );
    }

    public function testDescriptionFallsBackWhenTheTextIsEmpty(): void
    {
        $this->assertSame('Descrição da loja', Seo::description("  \n ", ' Descrição da loja '));
    }

    public function testDescriptionIsCutAtTheLimit(): void
    {
        $cortada = Seo::description(str_repeat('a', 200), 'Padrão');

        $this->assertSame(160, mb_strlen($cortada));
        $this->assertSame(str_repeat('a', 159) . '…', $cortada);
    }

    public function testDescriptionKeepsExactlyTheLimit(): void
    {
        $texto = str_repeat('b', Seo::DESCRIPTION_LIMIT);

        $this->assertSame($texto, Seo::description($texto, 'Padrão'));
    }

    public function testDescriptionCountsAccentedCharacters(): void
    {
        $this->assertSame(160, mb_strlen(Seo::description(str_repeat('ç', 200), 'Padrão')));
    }

    public function testProductStructuredDataHasOfferAndAvailability(): void
    {
        $this->appUrl('https://loja.test');

        $dados = Seo::product(
            'Camiseta Obsyrium',
            'Algodão preto',
            'https://loja.test/produto/camiseta',
            ['/uploads/camiseta-1.jpg', 'uploads/camiseta-2.jpg'],
            9990,
            true
        );

        $this->assertSame('https://schema.org', $dados['@context']);
        $this->assertSame('Product', $dados['@type']);
        $this->assertSame('Camiseta Obsyrium', $dados['name']);
        $this->assertSame(Seo::SITE, $dados['brand']['name']);
        $this->assertSame(
            [
                'https://loja.test/uploads/camiseta-1.jpg',
                'https://loja.test/uploads/camiseta-2.jpg',
            ],
            $dados['image']
        );
        $this->assertSame('99.90', $dados['offers']['price']);
        $this->assertSame('BRL', $dados['offers']['priceCurrency']);
        $this->assertSame('https://schema.org/InStock', $dados['offers']['availability']);
        $this->assertSame('https://schema.org/NewCondition', $dados['offers']['itemCondition']);
    }

    public function testProductWithoutStockIsMarkedOutOfStock(): void
    {
        $dados = Seo::product('Camiseta', 'Preta', '/produto/camiseta', [], 1990, false);

        $this->assertSame('https://schema.org/OutOfStock', $dados['offers']['availability']);
        $this->assertSame('19.90', $dados['offers']['price']);
    }

    public function testRobotsKeepPrivateAreasOutOfTheIndex(): void
    {
        $this->assertContains('/admin', Seo::ROBOTS_DISALLOW);
        $this->assertContains('/carrinho', Seo::ROBOTS_DISALLOW);
        $this->assertContains('/checkout', Seo::ROBOTS_DISALLOW);
        $this->assertContains('/conta', Seo::ROBOTS_DISALLOW);
        $this->assertContains('/pedido', Seo::ROBOTS_DISALLOW);
        $this->assertNotContains('/produto', Seo::ROBOTS_DISALLOW);
    }

    private function appUrl(string $url): void
    {
        $valores = $this->originais ?? [];
        $valores['APP_URL'] = $url;

        $this->valores->setValue(null, $valores);
    }
}

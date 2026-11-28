<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\PageService;
use Tests\Support\StorefrontFixtures;
use Tests\Support\TestCase;

/**
 * Texto dos blocos institucionais virando HTML: parágrafos, listas, links
 * internos e a regra que importa — tudo é escapado antes de qualquer tag.
 */
final class PageRenderTest extends TestCase
{
    private PageService $paginas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->paginas = new PageService($this->pdo);
    }

    public function testBlankLineSeparatesParagraphsAndSingleBreakKeepsTheLine(): void
    {
        $html = $this->paginas->renderBody("Primeira linha\nSegunda linha\n\nOutro parágrafo");

        $this->assertSame(
            '<p>Primeira linha<br>Segunda linha</p><p>Outro parágrafo</p>',
            $html
        );
    }

    public function testDashLinesBecomeAList(): void
    {
        $html = $this->paginas->renderBody("- Um item\n- Outro item");

        $this->assertSame('<ul><li>Um item</li><li>Outro item</li></ul>', $html);
    }

    public function testInternalAndExternalLinksBecomeAnchors(): void
    {
        $html = $this->paginas->renderBody(
            'Veja o [catálogo](/catalogo) e o [site](https://exemplo.com) ou volte ao [topo](#topo).'
        );

        $this->assertStringContainsString('<a class="page__link" href="/catalogo">catálogo</a>', $html);
        $this->assertStringContainsString('<a class="page__link" href="https://exemplo.com">site</a>', $html);
        $this->assertStringContainsString('<a class="page__link" href="#topo">topo</a>', $html);
    }

    public function testHtmlIsEscapedBeforeAnyTag(): void
    {
        $html = $this->paginas->renderBody('<script>alert("xss")</script> & [link](/catalogo)');

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $html);
        $this->assertStringContainsString('&amp;', $html);
        $this->assertStringContainsString('<a class="page__link" href="/catalogo">link</a>', $html);
    }

    public function testUnsafeSchemesStayAsPlainText(): void
    {
        foreach (['javascript:alert(1)', 'data:text/html;base64,PHNjcmlwdD4='] as $destino) {
            $html = $this->paginas->renderBody('[clique](' . $destino . ')');

            $this->assertStringNotContainsString('<a ', $html, 'Destino perigoso não pode virar link: ' . $destino);
            $this->assertStringContainsString('clique', $html);
        }
    }

    public function testServiceLoadsTheBlocksInTheStoredOrder(): void
    {
        $pagina = StorefrontFixtures::page($this->pdo, 'termos', 'Termos de uso');

        $segundo = StorefrontFixtures::block($this->pdo, $pagina, 'Segundo', 'Texto do segundo', '', '', 1);
        $primeiro = StorefrontFixtures::block($this->pdo, $pagina, 'Primeiro', "Texto do primeiro\n\nCom dois parágrafos", '', '', 0);

        $carregada = $this->paginas->findBySlug('termos');

        $this->assertIsArray($carregada);
        $this->assertSame('Termos de uso', $carregada['title']);
        $this->assertSame([$primeiro, $segundo], array_column($carregada['blocks'], 'id'));
        $this->assertSame('<p>Texto do primeiro</p><p>Com dois parágrafos</p>', $carregada['blocks'][0]['html']);
        $this->assertSame('<p>Texto do segundo</p>', $carregada['blocks'][1]['html']);

        $this->assertNull($this->paginas->findBySlug('nao-existe'));
    }
}

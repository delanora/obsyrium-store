<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\SitemapService;
use Config\Env;
use Tests\Support\HttpTestCase;
use Tests\Support\StorefrontFixtures;

/**
 * `sitemap.xml` e `robots.txt`: só entra o que a loja abre de verdade.
 */
final class SitemapTest extends HttpTestCase
{
    public function testSitemapListsTheFixedPagesActiveCategoriesAndActiveProducts(): void
    {
        StorefrontFixtures::page($this->pdo, 'sobre', 'Sobre');

        $camisetas = StorefrontFixtures::category($this->pdo, 'Camisetas', 'camisetas');
        StorefrontFixtures::category($this->pdo, 'Básicas', 'basicas', $camisetas);
        StorefrontFixtures::category($this->pdo, 'Saldos', 'saldos', null, false);

        StorefrontFixtures::product($this->pdo, [
            'name' => 'Camiseta Ativa',
            'slug' => 'camiseta-ativa',
            'category' => $camisetas,
        ]);

        StorefrontFixtures::product($this->pdo, [
            'name' => 'Camiseta Fora',
            'slug' => 'camiseta-fora',
            'category' => $camisetas,
            'active' => false,
        ]);

        $urls = (new SitemapService($this->pdo))->urls();
        $locais = array_column($urls, 'loc');

        foreach (['/', '/catalogo', '/contato', '/sobre', '/categoria/camisetas', '/categoria/camisetas/basicas', '/produto/camiseta-ativa'] as $endereco) {
            $this->assertContains($endereco, $locais);
        }

        $this->assertNotContains('/categoria/saldos', $locais, 'Categoria desativada fica fora.');
        $this->assertNotContains('/produto/camiseta-fora', $locais, 'Produto fora de linha fica fora.');

        $sobre = array_values(array_filter($urls, static fn (array $url): bool => $url['loc'] === '/sobre'));

        $this->assertCount(1, $sobre);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}/', (string) $sobre[0]['lastmod']);
    }

    public function testChildOfAnInactiveParentIsLeftOut(): void
    {
        $escondida = StorefrontFixtures::category($this->pdo, 'Escondida', 'escondida', null, false);
        StorefrontFixtures::category($this->pdo, 'Filha', 'filha', $escondida, true);

        $locais = array_column((new SitemapService($this->pdo))->urls(), 'loc');

        $this->assertNotContains('/categoria/escondida', $locais);
        $this->assertNotContains('/categoria/escondida/filha', $locais, 'Sem a mãe ativa, a filha não tem endereço válido.');
    }

    public function testRobotsAndSitemapAreServedWithTheRightContentType(): void
    {
        $categoria = StorefrontFixtures::category($this->pdo, 'Camisetas', 'camisetas');

        StorefrontFixtures::product($this->pdo, [
            'name' => 'Camiseta Ativa',
            'slug' => 'camiseta-ativa',
            'category' => $categoria,
        ]);

        $site = rtrim((string) Env::get('APP_URL', ''), '/');

        $robots = $this->request('GET', '/robots.txt');

        $this->assertSame(200, $robots['status']);
        $this->assertStringContainsString('text/plain', $robots['contentType']);
        $this->assertStringContainsString('User-agent: *', $robots['body']);
        $this->assertStringContainsString('Disallow: /admin', $robots['body']);
        $this->assertStringContainsString('Sitemap: ' . $site . '/sitemap.xml', $robots['body']);

        $sitemap = $this->request('GET', '/sitemap.xml');

        $this->assertSame(200, $sitemap['status']);
        $this->assertStringContainsString('application/xml', $sitemap['contentType']);
        $this->assertStringContainsString('<urlset', $sitemap['body']);
        $this->assertStringContainsString('<loc>' . $site . '/produto/camiseta-ativa</loc>', $sitemap['body']);
        $this->assertStringContainsString('<loc>' . $site . '/catalogo</loc>', $sitemap['body']);
    }
}

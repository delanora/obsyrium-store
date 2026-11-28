<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\HttpTestCase;
use Tests\Support\StorefrontFixtures;

/**
 * Vitrine pela pilha HTTP: redirecionamentos de categoria, 404 de produto e de
 * página, home com as fotos do topo e as institucionais lidas do banco.
 */
final class StorefrontHttpTest extends HttpTestCase
{
    public function testCatalogWithCategoryRedirectsToTheCategoryPage(): void
    {
        StorefrontFixtures::category($this->pdo, 'Camisetas', 'camisetas');

        $resposta = $this->request('GET', '/catalogo?categoria=camisetas&ordem=preco-asc&pagina=2');

        $this->assertSame(301, $resposta['status']);
        $this->assertSame('/categoria/camisetas?ordem=preco-asc', $resposta['location'], 'O resto dos filtros vai junto e a página é descartada.');
    }

    public function testSubcategoryRedirectsToTheCanonicalPathAndWrongParentIs404(): void
    {
        $camisetas = StorefrontFixtures::category($this->pdo, 'Camisetas', 'camisetas');
        StorefrontFixtures::category($this->pdo, 'Básicas', 'basicas', $camisetas);
        StorefrontFixtures::category($this->pdo, 'Moletons', 'moletons', null, true, 1);
        StorefrontFixtures::category($this->pdo, 'Saldos', 'saldos', null, false, 2);

        $curto = $this->request('GET', '/categoria/basicas');

        $this->assertSame(301, $curto['status']);
        $this->assertSame('/categoria/camisetas/basicas', $curto['location']);

        $maeErrada = $this->request('GET', '/categoria/moletons/basicas');

        $this->assertSame(404, $maeErrada['status']);

        $inexistente = $this->request('GET', '/categoria/nao-existe');

        $this->assertSame(404, $inexistente['status']);

        $inativa = $this->request('GET', '/categoria/saldos');

        $this->assertSame(404, $inativa['status'], 'Categoria desativada sai da loja.');
    }

    public function testProductPageShowsTheSizesAndHidesInactiveOrMissingProducts(): void
    {
        $categoria = StorefrontFixtures::category($this->pdo, 'Camisetas', 'camisetas');

        StorefrontFixtures::product($this->pdo, [
            'name' => 'Camiseta Página',
            'slug' => 'camiseta-pagina',
            'category' => $categoria,
            'sizes' => ['P' => 2, 'M' => 0],
        ]);

        StorefrontFixtures::product($this->pdo, [
            'name' => 'Camiseta Esgotada',
            'slug' => 'camiseta-esgotada',
            'category' => $categoria,
            'sizes' => ['M' => 0],
        ]);

        StorefrontFixtures::product($this->pdo, [
            'name' => 'Camiseta Fora de Linha',
            'slug' => 'camiseta-fora-de-linha',
            'category' => $categoria,
            'active' => false,
        ]);

        $pagina = $this->request('GET', '/produto/camiseta-pagina');

        $this->assertSame(200, $pagina['status']);
        $this->assertStringContainsString('Camiseta Página', $pagina['body']);
        $this->assertStringContainsString('Últimas 2 unidades', $pagina['body']);
        $this->assertStringContainsString('Tamanhos riscados estão esgotados.', $pagina['body']);

        $esgotada = $this->request('GET', '/produto/camiseta-esgotada');

        $this->assertSame(200, $esgotada['status']);
        $this->assertStringContainsString('Esgotado', $esgotada['body']);
        $this->assertStringContainsString('Todas as numerações estão esgotadas.', $esgotada['body']);

        $inativa = $this->request('GET', '/produto/camiseta-fora-de-linha');

        $this->assertSame(404, $inativa['status'], 'Produto descontinuado não abre.');

        $inexistente = $this->request('GET', '/produto/nao-existe');

        $this->assertSame(404, $inexistente['status']);
    }

    public function testCatalogFiltersProductsAndShowsTheEmptyState(): void
    {
        $categoria = StorefrontFixtures::category($this->pdo, 'Camisetas', 'camisetas');

        StorefrontFixtures::product($this->pdo, [
            'name' => 'Camiseta Preta',
            'slug' => 'camiseta-preta',
            'category' => $categoria,
            'color' => 'Preta',
        ]);

        StorefrontFixtures::product($this->pdo, [
            'name' => 'Camiseta Branca',
            'slug' => 'camiseta-branca',
            'category' => $categoria,
            'color' => 'Branca',
        ]);

        $filtrado = $this->request('GET', '/catalogo?cor=Preta');

        $this->assertSame(200, $filtrado['status']);
        $this->assertStringContainsString('Camiseta Preta', $filtrado['body']);
        $this->assertStringNotContainsString('Camiseta Branca', $filtrado['body']);

        $vazio = $this->request('GET', '/catalogo?q=estampa-que-nao-existe');

        $this->assertSame(200, $vazio['status']);
        $this->assertStringContainsString('Nenhuma camiseta encontrada para', $vazio['body']);
    }

    public function testHomeShowsOnlyActiveHeroSlidesAndLimitsTheShowcase(): void
    {
        $categoria = StorefrontFixtures::category($this->pdo, 'Camisetas', 'camisetas');

        for ($indice = 1; $indice <= 9; $indice++) {
            StorefrontFixtures::product($this->pdo, [
                'name' => 'Camiseta Vitrine ' . str_pad((string) $indice, 2, '0', STR_PAD_LEFT),
                'slug' => 'vitrine-' . $indice,
                'category' => $categoria,
                'createdAt' => sprintf('2026-02-%02d 10:00:00', $indice),
            ]);
        }

        StorefrontFixtures::hero($this->pdo, '/uploads/hero/inativa.png', false, 0);
        StorefrontFixtures::hero($this->pdo, '/uploads/hero/primeira.png', true, 1);
        StorefrontFixtures::hero($this->pdo, '/uploads/hero/segunda.png', true, 2);

        $home = $this->request('GET', '/');

        $this->assertSame(200, $home['status']);
        $this->assertStringContainsString('/uploads/hero/primeira.png', $home['body']);
        $this->assertStringContainsString('/uploads/hero/segunda.png', $home['body']);
        $this->assertStringNotContainsString('/uploads/hero/inativa.png', $home['body']);

        $this->assertLessThan(
            (int) strpos($home['body'], '/uploads/hero/segunda.png'),
            (int) strpos($home['body'], '/uploads/hero/primeira.png'),
            'As fotos precisam sair na ordem da coluna position.'
        );

        for ($indice = 2; $indice <= 9; $indice++) {
            $this->assertStringContainsString(
                'Camiseta Vitrine ' . str_pad((string) $indice, 2, '0', STR_PAD_LEFT),
                $home['body'],
                'A vitrine mostra as oito mais novas.'
            );
        }

        $this->assertStringNotContainsString('Camiseta Vitrine 01', $home['body'], 'A nona mais nova fica fora da vitrine.');
    }

    public function testInstitutionalPagesComeFromTheDatabase(): void
    {
        $pagina = StorefrontFixtures::page($this->pdo, 'sobre', 'Sobre a Obsyrium Teste', 'Introdução vinda do banco');

        StorefrontFixtures::block(
            $this->pdo,
            $pagina,
            'O que fazemos',
            "- Primeiro item\n- Segundo item",
            'Ver catálogo',
            '/catalogo',
            0
        );

        $sobre = $this->request('GET', '/sobre');

        $this->assertSame(200, $sobre['status']);
        $this->assertStringContainsString('Sobre a Obsyrium Teste', $sobre['body']);
        $this->assertStringContainsString('Introdução vinda do banco', $sobre['body']);
        $this->assertStringContainsString('O que fazemos', $sobre['body']);
        $this->assertStringContainsString('<li>Primeiro item</li>', $sobre['body']);
        $this->assertStringContainsString('<li>Segundo item</li>', $sobre['body']);
        $this->assertStringContainsString('href="/catalogo"', $sobre['body']);

        $semLinha = $this->request('GET', '/entrega');

        $this->assertSame(404, $semLinha['status'], 'Página sem linha no banco responde 404.');
    }
}

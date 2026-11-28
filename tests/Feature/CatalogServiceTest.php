<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CatalogService;
use Tests\Support\StorefrontFixtures;
use Tests\Support\TestCase;

/**
 * Filtros do catálogo: o estado que vem da URL, as condições no banco e as
 * contagens da barra de filtros.
 */
final class CatalogServiceTest extends TestCase
{
    private CatalogService $catalogo;

    private int $camisetas;

    private int $basicas;

    private int $moletons;

    protected function setUp(): void
    {
        parent::setUp();

        $this->catalogo = new CatalogService($this->pdo);

        $this->camisetas = StorefrontFixtures::category($this->pdo, 'Camisetas', 'camisetas', null, true, 0);
        $this->basicas = StorefrontFixtures::category($this->pdo, 'Básicas', 'basicas', $this->camisetas, true, 0);
        $this->moletons = StorefrontFixtures::category($this->pdo, 'Moletons', 'moletons', null, true, 1);
    }

    public function testOnlyActiveProductsEnterTheCatalog(): void
    {
        StorefrontFixtures::product($this->pdo, [
            'name' => 'Camiseta Ativa',
            'slug' => 'camiseta-ativa',
            'category' => $this->camisetas,
        ]);

        StorefrontFixtures::product($this->pdo, [
            'name' => 'Camiseta Fora de Linha',
            'slug' => 'camiseta-fora-de-linha',
            'category' => $this->camisetas,
            'active' => false,
        ]);

        $resultado = $this->catalogo->results($this->catalogo->state([]));

        $this->assertSame(1, $resultado['total']);
        $this->assertSame('Camiseta Ativa', (string) $resultado['items'][0]['name']);
        $this->assertSame(1, $this->catalogo->totalProducts());
    }

    public function testCategoryFilterBringsTheChildrenAndLeavesTheSiblingsOut(): void
    {
        StorefrontFixtures::product($this->pdo, ['name' => 'Na raiz', 'slug' => 'na-raiz', 'category' => $this->camisetas]);
        StorefrontFixtures::product($this->pdo, ['name' => 'Na filha', 'slug' => 'na-filha', 'category' => $this->basicas]);
        StorefrontFixtures::product($this->pdo, ['name' => 'Em moletons', 'slug' => 'em-moletons', 'category' => $this->moletons]);

        $resultado = $this->catalogo->results($this->catalogo->state(['categoria' => 'camisetas']));

        $this->assertSame(2, $resultado['total']);
        $this->assertSame(['Na filha', 'Na raiz'], $this->nomes($resultado));

        $categoria = $this->catalogo->categoryWithChildren('camisetas');

        $this->assertIsArray($categoria);
        $this->assertNull($categoria['parent']);
        $this->assertSame('Básicas', (string) $categoria['children'][0]['name']);
        $this->assertSame(1, $categoria['children'][0]['total']);

        $filha = $this->catalogo->categoryWithChildren('basicas');

        $this->assertIsArray($filha);
        $this->assertSame('camisetas', (string) $filha['parent']['slug']);
        $this->assertSame([], $filha['children']);

        $this->assertNull($this->catalogo->categoryWithChildren('nao-existe'));
    }

    public function testSubcategoryFilterIsExactAndIgnoresAnotherParent(): void
    {
        StorefrontFixtures::product($this->pdo, ['name' => 'Na raiz', 'slug' => 'na-raiz', 'category' => $this->camisetas]);
        StorefrontFixtures::product($this->pdo, ['name' => 'Na filha', 'slug' => 'na-filha', 'category' => $this->basicas]);

        $soAfilha = $this->catalogo->state(['sub' => 'basicas']);
        $resultado = $this->catalogo->results($soAfilha);

        $this->assertSame('camisetas', $soAfilha['categoria']);
        $this->assertSame('basicas', $soAfilha['sub']);
        $this->assertSame(['Na filha'], $this->nomes($resultado));

        $maeErrada = $this->catalogo->state(['categoria' => 'moletons', 'sub' => 'basicas']);

        $this->assertSame('moletons', $maeErrada['categoria']);
        $this->assertSame('', $maeErrada['sub'], 'A subcategoria de outra mãe precisa ser ignorada.');
        $this->assertSame([], $this->nomes($this->catalogo->results($maeErrada)));
    }

    public function testInvalidFiltersFallBackToTheDefaults(): void
    {
        $estado = $this->catalogo->state([
            'categoria' => 'nao-existe',
            'sub' => 'tambem-nao',
            'tamanho' => 'XP',
            'cor' => 'Verde-limão',
            'disponibilidade' => 'talvez',
            'preco_min' => 'abc',
            'ordem' => 'mais-caro',
            'pagina' => '-3',
        ]);

        $this->assertSame('', $estado['categoria']);
        $this->assertSame('', $estado['tamanho']);
        $this->assertSame('', $estado['cor']);
        $this->assertSame('', $estado['disponibilidade']);
        $this->assertSame('', $estado['preco_min']);
        $this->assertSame('novidades', $estado['ordem']);
        $this->assertSame(1, $estado['pagina']);
    }

    public function testPriceBoundsAreReadAsMoneyAndSwapWhenInverted(): void
    {
        $estado = $this->catalogo->state(['preco_min' => '250', 'preco_max' => '100']);

        $this->assertSame(10000, $estado['preco_min']);
        $this->assertSame(25000, $estado['preco_max']);

        $this->assertSame(15090, $this->catalogo->state(['preco_min' => '150,90'])['preco_min']);
        $this->assertSame(123456, $this->catalogo->state(['preco_max' => '1.234,56'])['preco_max']);
        $this->assertSame('', $this->catalogo->state(['preco_min' => '0'])['preco_min'], 'Zero quer dizer sem limite.');
    }

    public function testSizeAndAvailabilityFiltersFollowTheStock(): void
    {
        StorefrontFixtures::product($this->pdo, [
            'name' => 'Só P',
            'slug' => 'so-p',
            'category' => $this->camisetas,
            'sizes' => ['P' => 5],
        ]);

        StorefrontFixtures::product($this->pdo, [
            'name' => 'Esgotada',
            'slug' => 'esgotada',
            'category' => $this->camisetas,
            'sizes' => ['M' => 0],
        ]);

        $this->assertSame(['Só P'], $this->nomes($this->catalogo->results($this->catalogo->state(['tamanho' => 'P']))));
        $this->assertSame([], $this->nomes($this->catalogo->results($this->catalogo->state(['tamanho' => 'M']))));

        $this->assertSame(
            ['Só P'],
            $this->nomes($this->catalogo->results($this->catalogo->state(['disponibilidade' => 'disponivel'])))
        );
        $this->assertSame(
            ['Esgotada'],
            $this->nomes($this->catalogo->results($this->catalogo->state(['disponibilidade' => 'esgotado'])))
        );
    }

    public function testColorAndPriceFiltersNarrowTheResults(): void
    {
        StorefrontFixtures::product($this->pdo, ['name' => 'Preta barata', 'slug' => 'preta-barata', 'category' => $this->camisetas, 'color' => 'Preta', 'price' => 9900]);
        StorefrontFixtures::product($this->pdo, ['name' => 'Branca', 'slug' => 'branca', 'category' => $this->camisetas, 'color' => 'Branca', 'price' => 15000]);
        StorefrontFixtures::product($this->pdo, ['name' => 'Preta cara', 'slug' => 'preta-cara', 'category' => $this->camisetas, 'color' => 'Preta', 'price' => 25000]);

        $this->assertSame(
            ['Preta barata', 'Preta cara'],
            $this->nomes($this->catalogo->results($this->catalogo->state(['cor' => 'preta'])))
        );

        $this->assertSame(
            ['Branca', 'Preta barata'],
            $this->nomes($this->catalogo->results($this->catalogo->state(['preco_max' => '150'])))
        );

        $this->assertSame(
            ['Branca'],
            $this->nomes($this->catalogo->results($this->catalogo->state(['cor' => 'Branca', 'preco_min' => '100'])))
        );

        $desconhecida = $this->catalogo->state(['cor' => 'Verde']);

        $this->assertSame('', $desconhecida['cor'], 'Cor fora da lista volta para o filtro vazio.');
        $this->assertSame(
            ['Branca', 'Preta barata', 'Preta cara'],
            $this->nomes($this->catalogo->results($desconhecida))
        );
    }

    public function testSearchCoversEveryTextFieldAndEscapesWildcards(): void
    {
        StorefrontFixtures::product($this->pdo, [
            'name' => 'Camiseta Estampa Lua',
            'slug' => 'estampa-lua',
            'category' => $this->camisetas,
            'color' => 'Grafite',
            'material' => 'algodão 100%',
            'description' => 'arte noturna impressa',
        ]);

        StorefrontFixtures::product($this->pdo, [
            'name' => 'Camiseta Lisa',
            'slug' => 'camiseta-lisa',
            'category' => $this->moletons,
            'color' => 'Off white',
            'material' => 'algodão',
            'description' => 'peça do dia a dia',
        ]);

        foreach (['lua', 'grafite', 'noturna', 'camisetas', '100%'] as $termo) {
            $this->assertSame(
                ['Camiseta Estampa Lua'],
                $this->nomes($this->catalogo->results($this->catalogo->state(['q' => $termo]))),
                'A busca por "' . $termo . '" deveria achar a estampa.'
            );
        }

        $this->assertSame(
            ['Camiseta Estampa Lua'],
            $this->nomes($this->catalogo->results($this->catalogo->state(['q' => '%']))),
            'O curinga digitado precisa ser procurado como texto.'
        );

        $this->assertSame([], $this->nomes($this->catalogo->results($this->catalogo->state(['q' => '_']))));
    }

    public function testSortingAndPaginationWalkThroughEveryProduct(): void
    {
        for ($indice = 1; $indice <= 13; $indice++) {
            StorefrontFixtures::product($this->pdo, [
                'name' => 'Camiseta ' . str_pad((string) $indice, 2, '0', STR_PAD_LEFT),
                'slug' => 'camiseta-' . $indice,
                'category' => $this->camisetas,
                'price' => 1000 + ($indice * 100),
                'createdAt' => sprintf('2026-01-%02d 10:00:00', $indice),
            ]);
        }

        $primeira = $this->catalogo->results($this->catalogo->state([
            'ordem' => 'preco-asc',
            'pagina' => '1',
        ]));

        $this->assertSame(13, $primeira['total']);
        $this->assertSame(2, $primeira['paginas']);
        $this->assertSame(1, $primeira['inicio']);
        $this->assertSame(12, $primeira['fim']);
        $this->assertCount(12, $primeira['items']);
        $this->assertSame('Camiseta 01', (string) $primeira['items'][0]['name']);

        $segunda = $this->catalogo->results($this->catalogo->state(['ordem' => 'preco-asc', 'pagina' => '2']));

        $this->assertSame(2, $segunda['pagina']);
        $this->assertCount(1, $segunda['items']);
        $this->assertSame(13, $segunda['inicio']);
        $this->assertSame(13, $segunda['fim']);

        $foraDoIntervalo = $this->catalogo->results($this->catalogo->state(['pagina' => '99']));

        $this->assertSame(2, $foraDoIntervalo['pagina'], 'Página fora do intervalo cai na última.');

        $novidades = $this->catalogo->results($this->catalogo->state([]));

        $this->assertSame('Camiseta 13', (string) $novidades['items'][0]['name']);
        $this->assertSame('Camiseta 02', (string) $novidades['items'][11]['name'], 'A mais antiga fica fora da primeira página.');

        $porNome = $this->catalogo->results($this->catalogo->state(['ordem' => 'nome-asc']));

        $this->assertSame('Camiseta 01', (string) $porNome['items'][0]['name']);
    }

    public function testFilterBarCountsAndPriceBoundsIgnoreInactiveProducts(): void
    {
        $unico = StorefrontFixtures::product($this->pdo, [
            'name' => 'Ligada em duas',
            'slug' => 'ligada-em-duas',
            'category' => $this->camisetas,
            'price' => 8900,
            'categories' => [$this->basicas],
        ]);

        StorefrontFixtures::product($this->pdo, [
            'name' => 'Fora de linha',
            'slug' => 'fora-de-linha',
            'category' => $this->moletons,
            'price' => 40000,
            'active' => false,
        ]);

        $arvore = $this->catalogo->categories();

        $this->assertSame('Camisetas', (string) $arvore[0]['name']);
        $this->assertSame(1, $arvore[0]['total'], 'Produto ligado à mãe e à filha conta uma vez.');
        $this->assertSame(1, $arvore[0]['children'][0]['total']);
        $this->assertSame(0, $arvore[1]['total']);

        $this->assertGreaterThan(0, $unico);
        $this->assertSame(1, $this->catalogo->totalProducts());
        $this->assertSame(['min' => 8900, 'max' => 8900], $this->catalogo->priceBounds());
        $this->assertSame([['name' => 'Preta', 'total' => 1]], $this->catalogo->colors());
    }

    public function testStateForCategoryKeepsTheFilterFromThePath(): void
    {
        $raiz = ['id' => $this->camisetas, 'name' => 'Camisetas', 'slug' => 'camisetas', 'parent_id' => null];
        $filha = ['id' => $this->basicas, 'name' => 'Básicas', 'slug' => 'basicas', 'parent_id' => $this->camisetas];

        $naRaiz = $this->catalogo->stateForCategory(['categoria' => 'moletons'], $raiz);

        $this->assertSame('camisetas', $naRaiz['categoria']);
        $this->assertSame($this->camisetas, $naRaiz['categoria_id']);
        $this->assertSame('', $naRaiz['sub']);

        $naFilha = $this->catalogo->stateForCategory(['categoria' => 'moletons', 'ordem' => 'preco-desc'], $filha);

        $this->assertSame('', $naFilha['categoria']);
        $this->assertSame('basicas', $naFilha['sub']);
        $this->assertSame($this->basicas, $naFilha['sub_id']);
        $this->assertSame('preco-desc', $naFilha['ordem']);
    }

    /**
     * @param array{items: list<array<string, mixed>>} $resultado
     *
     * @return list<string>
     */
    private function nomes(array $resultado): array
    {
        $nomes = array_map(static fn (array $item): string => (string) $item['name'], $resultado['items']);

        sort($nomes);

        return $nomes;
    }
}

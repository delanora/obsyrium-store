<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\HomeHeroService;
use App\Services\PageService;
use App\Services\SizeGuideService;
use Tests\Support\StorefrontFixtures;
use Tests\Support\TestCase;

/**
 * Conteúdo do painel: cabeçalho das páginas, blocos, textos do topo da home e
 * as medidas do guia. As regras de validação moram nos serviços.
 */
final class AdminContentTest extends TestCase
{
    private PageService $paginas;

    private HomeHeroService $hero;

    private SizeGuideService $medidas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->paginas = new PageService($this->pdo);
        $this->hero = new HomeHeroService($this->pdo);
        $this->medidas = new SizeGuideService($this->pdo);
    }

    public function testPageHeaderSavesAndValidatesTheLimits(): void
    {
        $id = StorefrontFixtures::page($this->pdo, 'termos', 'Termos de uso', 'Introdução antiga');

        $ok = $this->paginas->save($id, [
            'eyebrow' => 'Documentos',
            'title' => 'Termos e condições',
            'intro' => 'Nova introdução',
            'note' => 'Nota do fim',
        ]);

        $this->assertSame([], $ok['errors']);

        $pagina = $this->paginas->findBySlug('termos');

        $this->assertIsArray($pagina);
        $this->assertSame('Termos e condições', $pagina['title']);
        $this->assertSame('Nova introdução', $pagina['intro']);
        $this->assertSame('Nota do fim', $pagina['note']);

        $curto = $this->paginas->save($id, ['title' => 'A']);

        $this->assertContains('O título precisa ter ao menos 2 caracteres.', $curto['errors']);

        $longo = $this->paginas->save($id, ['title' => str_repeat('a', 141)]);

        $this->assertContains('Título: use até 140 caracteres.', $longo['errors']);
        $this->assertSame('Termos e condições', $this->paginas->find($id)['title'], 'Erro não pode gravar nada.');
    }

    public function testUnknownPageCannotBeSaved(): void
    {
        $resultado = $this->paginas->save(999, ['title' => 'Qualquer']);

        $this->assertSame(['Página não encontrada.'], $resultado['errors']);
    }

    public function testBlockValidatesTheTextAndTheLink(): void
    {
        $id = StorefrontFixtures::page($this->pdo, 'termos', 'Termos');
        $bloco = StorefrontFixtures::block($this->pdo, $id, '', '');

        $vazio = $this->paginas->saveBlock($id, $bloco, ['heading' => '', 'body' => '']);

        $this->assertContains('Escreva um título ou um texto para o bloco.', $vazio['errors']);

        $soRotulo = $this->paginas->saveBlock($id, $bloco, [
            'heading' => 'Trocas',
            'body' => 'Como funciona',
            'link_label' => 'Falar com a loja',
        ]);

        $this->assertContains('Link: preencha o texto e o endereço, ou deixe os dois vazios.', $soRotulo['errors']);

        $linkPerigoso = $this->paginas->saveBlock($id, $bloco, [
            'heading' => 'Trocas',
            'body' => 'Como funciona',
            'link_label' => 'Clique',
            'link_href' => 'javascript:alert(1)',
        ]);

        $this->assertContains('Link: comece com /, # ou http.', $linkPerigoso['errors']);

        $longo = $this->paginas->saveBlock($id, $bloco, [
            'heading' => 'Trocas',
            'body' => str_repeat('a', 6001),
        ]);

        $this->assertContains('Texto do bloco: use até 6000 caracteres.', $longo['errors']);

        $ok = $this->paginas->saveBlock($id, $bloco, [
            'heading' => 'Trocas',
            'body' => 'Veja [a política](/termos)',
            'link_label' => 'Falar',
            'link_href' => '/contato',
        ]);

        $this->assertSame([], $ok['errors']);

        $salvo = $this->paginas->find($id)['blocks'][0];

        $this->assertSame('Trocas', $salvo['heading']);
        $this->assertStringContainsString('<a class="page__link" href="/termos">a política</a>', $salvo['html']);
    }

    public function testBlockFromAnotherPageIsRejected(): void
    {
        $termos = StorefrontFixtures::page($this->pdo, 'termos', 'Termos');
        $privacidade = StorefrontFixtures::page($this->pdo, 'privacidade', 'Privacidade');
        $bloco = StorefrontFixtures::block($this->pdo, $termos, 'Título', 'Texto');

        $this->assertContains(
            'Bloco não encontrado nesta página.',
            $this->paginas->saveBlock($privacidade, $bloco, ['heading' => 'Outro', 'body' => 'Texto'])['errors']
        );

        $this->assertSame('Bloco não encontrado nesta página.', $this->paginas->removeBlock($privacidade, $bloco));
        $this->assertSame('Bloco não encontrado nesta página.', $this->paginas->moveBlock($privacidade, $bloco, 1));
    }

    public function testBlocksMoveAndRemovalRenumbersTheRest(): void
    {
        $id = StorefrontFixtures::page($this->pdo, 'termos', 'Termos');

        $primeiro = StorefrontFixtures::block($this->pdo, $id, 'Primeiro', 'Texto', '', '', 0);
        $segundo = StorefrontFixtures::block($this->pdo, $id, 'Segundo', 'Texto', '', '', 1);
        $terceiro = StorefrontFixtures::block($this->pdo, $id, 'Terceiro', 'Texto', '', '', 2);

        $this->assertNull($this->paginas->moveBlock($id, $terceiro, -1));
        $this->assertSame([$primeiro, $terceiro, $segundo], $this->ids($id));

        $this->assertNull($this->paginas->moveBlock($id, $primeiro, -1), 'Já está no topo: nada muda.');
        $this->assertSame([$primeiro, $terceiro, $segundo], $this->ids($id));

        $this->assertSame('Direção inválida para mover o bloco.', $this->paginas->moveBlock($id, $primeiro, 0));

        $this->assertNull($this->paginas->removeBlock($id, $terceiro));
        $this->assertSame([$primeiro, $segundo], $this->ids($id));
        $this->assertSame([0, 1], $this->posicoes($id));
    }

    public function testHeroTextsValidateTheButtonTheLinkAndTheLimits(): void
    {
        $id = StorefrontFixtures::hero($this->pdo, '/uploads/hero/onda3.png');

        $this->assertSame(
            'Botão: preencha o texto e o link, ou deixe os dois vazios.',
            $this->hero->save($id, ['button_label' => 'Ver o catálogo'])
        );

        $this->assertSame(
            'Link do botão: comece com /, # ou http.',
            $this->hero->save($id, ['button_label' => 'Ver', 'button_href' => 'javascript:alert(1)'])
        );

        $this->assertStringContainsString(
            'Título: use até 160 caracteres.',
            (string) $this->hero->save($id, ['title' => str_repeat('a', 161)])
        );

        $this->assertStringContainsString(
            'Descrição da foto: use até 160 caracteres.',
            (string) $this->hero->save($id, ['image_alt' => str_repeat('a', 161)])
        );

        $this->assertSame('Foto não encontrada no topo da loja.', $this->hero->save(999, []));

        $this->assertNull($this->hero->save($id, [
            'eyebrow' => 'Nova coleção',
            'title' => 'Estampas novas',
            'text' => 'Chegaram hoje',
            'button_label' => 'Ver o catálogo',
            'button_href' => '/catalogo',
            'is_active' => '1',
        ]));

        $slide = $this->hero->find($id);

        $this->assertIsArray($slide);
        $this->assertSame('Estampas novas', $slide['title']);
        $this->assertSame('/catalogo', $slide['button_href']);
        $this->assertTrue($slide['is_active']);

        $this->assertNull($this->hero->save($id, []), 'Todos os campos vazios é um slide só de foto.');

        $semTexto = $this->hero->find($id);

        $this->assertIsArray($semTexto);
        $this->assertSame('', $semTexto['title']);
        $this->assertFalse($semTexto['is_active'], 'Sem is_active marcado, a foto fica escondida.');
    }

    public function testHeroOrderMovesAndRemovalDeletesTheFile(): void
    {
        $primeira = StorefrontFixtures::hero($this->pdo, '/uploads/hero/a.png', true, 0);
        $segunda = StorefrontFixtures::hero($this->pdo, '/uploads/hero/b.png', true, 1);
        $terceira = StorefrontFixtures::hero($this->pdo, '/uploads/hero/c.png', true, 2);

        $this->assertNull($this->hero->move($terceira, -1));
        $this->assertSame([$primeira, $terceira, $segunda], array_column($this->hero->all(), 'id'));

        $this->assertWithPositions();

        $this->assertNull($this->hero->move($primeira, -1), 'Já está no topo: nada muda.');
        $this->assertSame('Direção inválida para mover a foto.', $this->hero->move($primeira, 0));
        $this->assertSame('Foto não encontrada no topo da loja.', $this->hero->move(999, 1));

        $arquivo = dirname(__DIR__, 2) . '/public/uploads/hero/onda3-' . bin2hex(random_bytes(4)) . '.png';
        file_put_contents($arquivo, 'arquivo de teste');

        $ultima = StorefrontFixtures::hero($this->pdo, '/uploads/hero/' . basename($arquivo), true, 3);

        $this->assertNull($this->hero->remove($ultima));
        $this->assertNull($this->hero->find($ultima));
        $this->assertFileDoesNotExist($arquivo);

        $this->assertSame('Foto não encontrada no topo da loja.', $this->hero->remove($ultima));
    }

    public function testSizeGuideOnlyShowsSizesThatHaveAMeasurement(): void
    {
        $ids = $this->guias();

        $this->assertSame([], $this->medidas->visible(), 'Sem medida, a loja não mostra a tabela.');

        $this->assertSame([], $this->medidas->save([
            'chest' => [$ids['M'] => '56'],
            'length' => [$ids['M'] => '72'],
        ])['errors']);

        $visiveis = $this->medidas->visible();

        $this->assertCount(1, $visiveis);
        $this->assertSame('M', $visiveis[0]['label']);
        $this->assertSame(56, $visiveis[0]['chest']);
        $this->assertSame(72, $visiveis[0]['length']);
    }

    public function testSizeGuideRejectsInvalidNumbersAndStoresEmptyAsNull(): void
    {
        $ids = $this->guias();
        $m = $ids['M'];

        $this->assertContains(
            'Largura de M: use só números inteiros, em centímetros.',
            $this->medidas->save(['chest' => [$m => 'abc']])['errors']
        );

        $this->assertContains(
            'Largura de M: use um valor entre 20 e 150 cm.',
            $this->medidas->save(['chest' => [$m => '500']])['errors']
        );

        $this->assertContains(
            'Comprimento de M: use um valor entre 20 e 150 cm.',
            $this->medidas->save(['length' => [$m => '19']])['errors']
        );

        $this->assertNull($this->medidas->rows()[2]['chest'], 'Erro não pode gravar nada.');

        $this->assertSame([], $this->medidas->save([
            'chest' => [$m => '56'],
            'length' => [$m => ''],
        ])['errors']);

        $linha = $this->medidas->rows()[2];

        $this->assertSame('M', $linha['label']);
        $this->assertSame(56, $linha['chest']);
        $this->assertNull($linha['length'], 'Campo vazio vira NULL, não zero.');
    }

    /**
     * @return array<string, int>
     */
    private function guias(): array
    {
        $ids = [];

        foreach (['PP', 'P', 'M', 'G'] as $posicao => $tamanho) {
            $this->pdo->prepare('INSERT INTO size_guides (label, position) VALUES (:label, :position)')
                ->execute([':label' => $tamanho, ':position' => $posicao]);

            $ids[$tamanho] = (int) $this->pdo->lastInsertId();
        }

        return $ids;
    }

    /**
     * @return list<int>
     */
    private function ids(int $paginaId): array
    {
        return array_map(
            'intval',
            $this->pdo->query('SELECT id FROM page_blocks WHERE page_id = ' . $paginaId . ' ORDER BY position, id')
                ->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    /**
     * @return list<int>
     */
    private function posicoes(int $paginaId): array
    {
        return array_map(
            'intval',
            $this->pdo->query('SELECT position FROM page_blocks WHERE page_id = ' . $paginaId . ' ORDER BY position, id')
                ->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    private function assertWithPositions(): void
    {
        $this->assertSame(
            [0, 1, 2],
            array_map('intval', array_column($this->hero->all(), 'position')),
            'A ordem é renumerada de 0 a n-1.'
        );
    }
}

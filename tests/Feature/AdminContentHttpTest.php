<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;
use Tests\Support\StorefrontFixtures;

/**
 * Conteúdo do painel pela pilha HTTP: páginas e blocos, guia de medidas
 * refletindo na página do produto e textos do topo da home.
 */
final class AdminContentHttpTest extends HttpTestCase
{
    private string $adminCookie = '';

    private int $paginaId = 0;

    private string $arquivoHero = '';

    protected function setUp(): void
    {
        parent::setUp();

        Fixtures::admin($this->pdo);
        $this->adminCookie = $this->loginAsAdmin();
        $this->paginaId = StorefrontFixtures::page($this->pdo, 'termos', 'Termos de uso', 'Introdução');
    }

    protected function tearDown(): void
    {
        if ($this->arquivoHero !== '' && is_file($this->arquivoHero)) {
            @unlink($this->arquivoHero);
        }

        $this->arquivoHero = '';

        parent::tearDown();
    }

    public function testPageAndBlocksAreEditedThroughThePanel(): void
    {
        $painel = $this->page('/admin/paginas?pagina=' . $this->paginaId, $this->adminCookie);
        $token = $painel['csrf'];
        $url = '/admin/paginas?pagina=' . $this->paginaId;

        $salvo = $this->request('POST', '/admin/paginas/' . $this->paginaId, [
            'eyebrow' => 'Documentos',
            'title' => 'Termos e condições',
            'intro' => 'Introdução nova',
            'note' => '',
            '_token' => $token,
        ], [], $this->adminCookie);

        $this->assertSame(303, $salvo['status']);
        $this->assertSame($url, $salvo['location']);
        $this->assertSame(
            'Termos e condições',
            (string) $this->pdo->query('SELECT title FROM pages WHERE id = ' . $this->paginaId)->fetchColumn()
        );
        $this->assertSame(
            'conteudo.pagina',
            (string) $this->pdo->query('SELECT action FROM admin_audit_logs ORDER BY id DESC LIMIT 1')->fetchColumn()
        );

        $invalido = $this->request('POST', '/admin/paginas/' . $this->paginaId, [
            'title' => 'A',
            '_token' => $token,
        ], [], $this->adminCookie);

        $this->assertSame(200, $invalido['status']);
        $this->assertStringContainsString('O título precisa ter ao menos 2 caracteres.', $invalido['body']);
        $this->assertSame(
            'Termos e condições',
            (string) $this->pdo->query('SELECT title FROM pages WHERE id = ' . $this->paginaId)->fetchColumn(),
            'Formulário com erro não pode gravar.'
        );

        $this->request('POST', '/admin/paginas/' . $this->paginaId . '/blocos', [
            '_token' => $token,
        ], [], $this->adminCookie);

        $primeiro = (int) $this->pdo->query('SELECT id FROM page_blocks ORDER BY id LIMIT 1')->fetchColumn();

        $this->assertGreaterThan(0, $primeiro);

        $texto = $this->request('POST', '/admin/paginas/' . $this->paginaId . '/blocos/' . $primeiro, [
            'heading' => 'Trocas',
            'body' => 'Veja [a política](/termos)',
            'link_label' => '',
            'link_href' => '',
            '_token' => $token,
        ], [], $this->adminCookie);

        $this->assertSame(303, $texto['status']);
        $this->assertSame(
            'Veja [a política](/termos)',
            (string) $this->pdo->query('SELECT body FROM page_blocks WHERE id = ' . $primeiro)->fetchColumn()
        );
        $this->assertSame(
            'conteudo.bloco',
            (string) $this->pdo->query('SELECT action FROM admin_audit_logs ORDER BY id DESC LIMIT 1')->fetchColumn()
        );

        $this->request('POST', '/admin/paginas/' . $this->paginaId . '/blocos', [
            '_token' => $token,
        ], [], $this->adminCookie);

        $segundo = (int) $this->pdo->query('SELECT id FROM page_blocks ORDER BY id DESC LIMIT 1')->fetchColumn();

        $this->request('POST', '/admin/paginas/' . $this->paginaId . '/blocos/' . $segundo . '/subir', [
            '_token' => $token,
        ], [], $this->adminCookie);

        $this->assertSame([$segundo, $primeiro], $this->idsDosBlocos());

        $remocao = $this->request('POST', '/admin/paginas/' . $this->paginaId . '/blocos/' . $segundo . '/remover', [
            '_token' => $token,
        ], [], $this->adminCookie);

        $this->assertSame(303, $remocao['status']);
        $this->assertSame([$primeiro], $this->idsDosBlocos());
        $this->assertSame(0, (int) $this->pdo->query('SELECT position FROM page_blocks WHERE id = ' . $primeiro)->fetchColumn());
    }

    public function testSizeGuideSavesThroughThePanelAndAppearsOnTheProduct(): void
    {
        $ids = $this->guias();
        Fixtures::product($this->pdo, 5);

        $antes = $this->request('GET', '/produto/camiseta-teste-1');

        $this->assertSame(200, $antes['status']);
        $this->assertStringNotContainsString('Guia de medidas', $antes['body'], 'Sem medida, o guia não aparece.');

        $painel = $this->page('/admin/guia-de-medidas', $this->adminCookie);
        $token = $painel['csrf'];

        $invalido = $this->request('POST', '/admin/guia-de-medidas', [
            'chest' => [$ids['M'] => '500'],
            '_token' => $token,
        ], [], $this->adminCookie);

        $this->assertSame(200, $invalido['status']);
        $this->assertStringContainsString('Largura de M: use um valor entre 20 e 150 cm.', $invalido['body']);
        $this->assertNull($this->pdo->query('SELECT chest_cm FROM size_guides WHERE id = ' . $ids['M'])->fetchColumn());

        $salvo = $this->request('POST', '/admin/guia-de-medidas', [
            'chest' => [$ids['M'] => '56'],
            'length' => [$ids['M'] => '72'],
            '_token' => $token,
        ], [], $this->adminCookie);

        $this->assertSame(303, $salvo['status']);
        $this->assertSame('/admin/guia-de-medidas', $salvo['location']);

        $medida = $this->pdo->query('SELECT chest_cm, length_cm FROM size_guides WHERE id = ' . $ids['M'])->fetch();

        $this->assertSame(56, (int) $medida['chest_cm']);
        $this->assertSame(72, (int) $medida['length_cm']);
        $this->assertSame(
            'conteudo.medidas',
            (string) $this->pdo->query('SELECT action FROM admin_audit_logs ORDER BY id DESC LIMIT 1')->fetchColumn()
        );

        $depois = $this->request('GET', '/produto/camiseta-teste-1');

        $this->assertSame(200, $depois['status']);
        $this->assertStringContainsString('Guia de medidas', $depois['body']);
        $this->assertStringContainsString('56', $depois['body']);
    }

    public function testHeroTextsAreSavedAndRemovalDeletesTheFile(): void
    {
        $this->arquivoHero = dirname(__DIR__, 2) . '/public/uploads/hero/onda3-http-' . bin2hex(random_bytes(4)) . '.png';

        file_put_contents($this->arquivoHero, 'arquivo de teste');

        $id = StorefrontFixtures::hero($this->pdo, '/uploads/hero/' . basename($this->arquivoHero));

        $painel = $this->page('/admin/pagina-inicial', $this->adminCookie);

        $salvo = $this->request('POST', '/admin/pagina-inicial/' . $id, [
            'image_alt' => 'Foto de teste',
            'eyebrow' => 'Nova coleção',
            'title' => 'Título novo',
            'text' => 'Texto do slide',
            'button_label' => 'Ver o catálogo',
            'button_href' => '/catalogo',
            'is_active' => '1',
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $this->assertSame(303, $salvo['status']);
        $this->assertSame('/admin/pagina-inicial', $salvo['location']);

        $slide = $this->pdo->query('SELECT title, button_href, is_active FROM hero_slides WHERE id = ' . $id)->fetch();

        $this->assertSame('Título novo', (string) $slide['title']);
        $this->assertSame('/catalogo', (string) $slide['button_href']);
        $this->assertSame(1, (int) $slide['is_active']);
        $this->assertSame(
            'conteudo.hero',
            (string) $this->pdo->query('SELECT action FROM admin_audit_logs ORDER BY id DESC LIMIT 1')->fetchColumn()
        );

        $remocao = $this->request('POST', '/admin/pagina-inicial/' . $id . '/remover', [
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $this->assertSame(303, $remocao['status']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM hero_slides')->fetchColumn());
        $this->assertFileDoesNotExist($this->arquivoHero);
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
    private function idsDosBlocos(): array
    {
        return array_map(
            'intval',
            $this->pdo->query('SELECT id FROM page_blocks ORDER BY position, id')->fetchAll(\PDO::FETCH_COLUMN)
        );
    }
}

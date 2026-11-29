<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * CRUD de categorias pelas rotas do painel: criação de raiz e subcategoria,
 * validações, edição, ordem entre irmãs, exclusão só quando vazia, permissão
 * e CSRF.
 */
final class AdminCategoryCrudHttpTest extends HttpTestCase
{
    private string $adminCookie = '';

    protected function setUp(): void
    {
        parent::setUp();

        Fixtures::admin($this->pdo);
        $this->adminCookie = $this->loginAsAdmin();
    }

    public function testCreateRootCategoryAndSubcategory(): void
    {
        $painel = $this->page('/admin/categorias', $this->adminCookie);

        $raiz = $this->request('POST', '/admin/categorias', [
            'name' => 'Estampas',
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $this->assertSame(303, $raiz['status']);
        $this->assertSame('/admin/categorias', $raiz['location']);

        $linha = $this->pdo->query('SELECT * FROM categories LIMIT 1')->fetch();

        $this->assertIsArray($linha);
        $this->assertSame('Estampas', $linha['name']);
        $this->assertSame('estampas', $linha['slug']);
        $this->assertNull($linha['parent_id']);
        $this->assertSame(0, (int) $linha['position']);

        $registro = $this->pdo->query('SELECT action, target_type, target_id FROM admin_audit_logs ORDER BY id DESC LIMIT 1')->fetch();

        $this->assertIsArray($registro);
        $this->assertSame('categoria.criada', (string) $registro['action']);
        $this->assertSame('categoria', (string) $registro['target_type']);
        $this->assertSame((int) $linha['id'], (int) $registro['target_id']);

        $categorias = $this->page('/admin/categorias', $this->adminCookie);

        $this->assertSame('Categoria "Estampas" criada.', $this->flash($categorias['body']));

        $filha = $this->request('POST', '/admin/categorias', [
            'name' => 'Animais',
            'is_subcategory' => '1',
            'parent_id' => (string) $linha['id'],
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $this->assertSame(303, $filha['status']);

        $criada = $this->pdo->query('SELECT * FROM categories WHERE slug = "animais"')->fetch();

        $this->assertIsArray($criada);
        $this->assertSame((int) $linha['id'], (int) $criada['parent_id']);
        $this->assertSame(0, (int) $criada['position']);
    }

    public function testCreateCategoryValidatesNameSlugAndParent(): void
    {
        $painel = $this->page('/admin/categorias', $this->adminCookie);

        $curta = $this->request('POST', '/admin/categorias', [
            'name' => 'A',
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $this->assertSame(200, $curta['status']);
        $this->assertStringContainsString('O nome precisa ter de 2 a 80 caracteres.', $curta['body']);

        $this->request('POST', '/admin/categorias', [
            'name' => 'Estampas',
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $repetida = $this->request('POST', '/admin/categorias', [
            'name' => 'Estampas',
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $this->assertSame(200, $repetida['status']);
        $this->assertStringContainsString(
            'Já existe uma categoria em "estampas".',
            html_entity_decode($repetida['body'], ENT_QUOTES, 'UTF-8')
        );
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn());

        $semMae = $this->request('POST', '/admin/categorias', [
            'name' => 'Animais',
            'is_subcategory' => '1',
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $this->assertSame(200, $semMae['status']);
        $this->assertStringContainsString('Escolha a categoria principal da subcategoria.', $semMae['body']);

        $raiz = (int) $this->pdo->query('SELECT id FROM categories WHERE slug = "estampas"')->fetchColumn();
        $filha = $this->categoria('Animais', 'animais', $raiz);

        $neta = $this->request('POST', '/admin/categorias', [
            'name' => 'Marinhos',
            'is_subcategory' => '1',
            'parent_id' => (string) $filha,
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $this->assertSame(200, $neta['status']);
        $this->assertStringContainsString('Subcategoria não pode ter subcategoria', $neta['body']);
    }

    public function testUpdateCategoryRenamesSlugAndVisibility(): void
    {
        $id = $this->categoria('Antiga', 'antiga');

        $painel = $this->page('/admin/categorias?categoria=' . $id, $this->adminCookie);

        $resposta = $this->request('POST', '/admin/categorias/' . $id, [
            'name' => 'Nova',
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $this->assertSame(303, $resposta['status']);
        $this->assertSame('/admin/categorias?categoria=' . $id, $resposta['location']);

        $registro = $this->pdo->query('SELECT action, target_id FROM admin_audit_logs ORDER BY id DESC LIMIT 1')->fetch();

        $this->assertIsArray($registro);
        $this->assertSame('categoria.editada', (string) $registro['action']);
        $this->assertSame($id, (int) $registro['target_id']);

        $linha = $this->pdo->query('SELECT * FROM categories WHERE id = ' . $id)->fetch();

        $this->assertIsArray($linha);
        $this->assertSame('Nova', $linha['name']);
        $this->assertSame('nova', $linha['slug']);
        $this->assertSame(0, (int) $linha['is_active'], 'Sem a caixa marcada a categoria sai da loja.');

        $categorias = $this->page('/admin/categorias?categoria=' . $id, $this->adminCookie);

        $this->assertSame('Categoria "Nova" salva.', $this->flash($categorias['body']));
    }

    public function testUpdateCategoryRejectsItselfAndAParentWithChildren(): void
    {
        $raiz = $this->categoria('Estampas', 'estampas');
        $this->categoria('Animais', 'animais', $raiz);
        $outra = $this->categoria('Inverno', 'inverno');

        $painel = $this->page('/admin/categorias?categoria=' . $raiz, $this->adminCookie);

        $dentroDeSi = $this->request('POST', '/admin/categorias/' . $raiz, [
            'name' => 'Estampas',
            'parent_id' => (string) $raiz,
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $this->assertSame(200, $dentroDeSi['status']);
        $this->assertStringContainsString('A categoria não pode ficar dentro dela mesma.', $dentroDeSi['body']);

        $comFilhas = $this->request('POST', '/admin/categorias/' . $raiz, [
            'name' => 'Estampas',
            'parent_id' => (string) $outra,
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $this->assertSame(200, $comFilhas['status']);
        $this->assertStringContainsString(
            'Esta categoria tem subcategorias e precisa continuar principal.',
            $comFilhas['body']
        );

        $linha = $this->pdo->query('SELECT parent_id, name FROM categories WHERE id = ' . $raiz)->fetch();

        $this->assertIsArray($linha);
        $this->assertNull($linha['parent_id']);
        $this->assertSame('Estampas', $linha['name']);
    }

    public function testMoveCategoryUpAndDownAmongSiblings(): void
    {
        $a = $this->categoria('A', 'a', null, 0);
        $b = $this->categoria('B', 'b', null, 1);
        $c = $this->categoria('C', 'c', null, 2);

        $painel = $this->page('/admin/categorias?categoria=' . $b, $this->adminCookie);

        $sobe = $this->request('POST', '/admin/categorias/' . $b . '/subir', [
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $this->assertSame(303, $sobe['status']);
        $this->assertSame([$b, $a, $c], $this->ordemDasCategorias());

        $desce = $this->request('POST', '/admin/categorias/' . $b . '/descer', [
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $this->assertSame(303, $desce['status']);
        $this->assertSame([$a, $b, $c], $this->ordemDasCategorias());
    }

    public function testDeleteOnlyRemovesAnEmptyCategory(): void
    {
        $vazia = $this->categoria('Vazia', 'vazia');
        $comFilha = $this->categoria('Com filha', 'com-filha');
        $this->categoria('Filha', 'filha', $comFilha);
        $comProduto = Fixtures::product($this->pdo)['product_id'];
        $categoriaDoProduto = (int) $this->pdo->query('SELECT category_id FROM products WHERE id = ' . $comProduto)->fetchColumn();

        $painel = $this->page('/admin/categorias', $this->adminCookie);

        $apagar = $this->request('POST', '/admin/categorias/apagar', [
            'categoria_apagar' => (string) $vazia,
            'voltar_para' => '/admin/categorias',
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $this->assertSame(303, $apagar['status']);
        $this->assertSame('/admin/categorias', $apagar['location']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM categories WHERE id = ' . $vazia)->fetchColumn());

        $bloqueada = $this->request('POST', '/admin/categorias/apagar', [
            'categoria_apagar' => (string) $comFilha,
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $this->assertSame(303, $bloqueada['status']);

        $categorias = $this->page('/admin/categorias', $this->adminCookie);

        $this->assertSame(
            'A categoria "Com filha" tem 1 subcategoria. Apague ela antes.',
            $this->flash($categorias['body'])
        );

        $this->request('POST', '/admin/categorias/apagar', [
            'categoria_apagar' => (string) $categoriaDoProduto,
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $categorias = $this->page('/admin/categorias', $this->adminCookie);

        $this->assertSame(
            'A categoria "Teste 1" não pode ser apagada: 1 produto usa ela.',
            $this->flash($categorias['body'])
        );
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM categories WHERE id = ' . $categoriaDoProduto)->fetchColumn()
        );
    }

    public function testCategoryRoutesRequireAdminAndCsrf(): void
    {
        $semSessao = $this->request('POST', '/admin/categorias', ['name' => 'Invasora']);

        $this->assertSame(303, $semSessao['status']);
        $this->assertSame('/admin/login', $semSessao['location']);

        $semToken = $this->request('POST', '/admin/categorias', [
            'name' => 'Sem token',
        ], [], $this->adminCookie);

        $this->assertSame(403, $semToken['status']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn());

        $painel = $this->page('/admin/categorias', $this->adminCookie);
        $id = $this->categoria('Existe', 'existe');

        $semTokenNaEdicao = $this->request('POST', '/admin/categorias/' . $id, [
            'name' => 'Alterada',
        ], [], $this->adminCookie);

        $this->assertSame(403, $semTokenNaEdicao['status']);
        $this->assertSame(
            'Existe',
            (string) $this->pdo->query('SELECT name FROM categories WHERE id = ' . $id)->fetchColumn()
        );
        $this->assertNotSame('', $painel['csrf']);
    }

    private function categoria(string $nome, string $slug, ?int $pai = null, int $posicao = 0): int
    {
        $this->pdo->prepare(
            'INSERT INTO categories (name, slug, parent_id, position) VALUES (:nome, :slug, :pai, :posicao)'
        )->execute([':nome' => $nome, ':slug' => $slug, ':pai' => $pai, ':posicao' => $posicao]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return list<int>
     */
    private function ordemDasCategorias(): array
    {
        return array_map(
            'intval',
            $this->pdo->query('SELECT id FROM categories ORDER BY position, id')->fetchAll(\PDO::FETCH_COLUMN)
        );
    }
}

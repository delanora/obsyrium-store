<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * CRUD de produtos pelas rotas do painel: criação com tamanhos, saldo e foto,
 * validações, edição de campos e vínculos de categoria, permissão e CSRF.
 *
 * Os arquivos criados no upload são apagados no fim — só os que não existiam
 * antes, para nunca tocar nas fotos de verdade da loja.
 */
final class AdminProductCrudHttpTest extends HttpTestCase
{
    private string $adminCookie = '';

    private int $raiz = 0;

    private int $filha = 0;

    /** @var list<string> */
    private array $arquivosAntes = [];

    protected function setUp(): void
    {
        parent::setUp();

        Fixtures::admin($this->pdo);
        $this->adminCookie = $this->loginAsAdmin();
        $this->arquivosAntes = $this->arquivosDeUpload();

        $this->raiz = $this->categoria('Estampas', 'estampas');
        $this->filha = $this->categoria('Animais', 'animais', $this->raiz);
    }

    protected function tearDown(): void
    {
        foreach (array_diff($this->arquivosDeUpload(), $this->arquivosAntes) as $arquivo) {
            @unlink($arquivo);
        }

        parent::tearDown();
    }

    public function testCreateProductWithSizesStockCategoryAndPhoto(): void
    {
        $painel = $this->page('/admin/estoque/novo', $this->adminCookie);

        // A tela é a própria página do item: campos no lugar do texto da loja.
        $this->assertStringContainsString('data-pdp', $painel['body']);
        $this->assertStringContainsString('admin-pdp__title', $painel['body']);
        $this->assertStringContainsString('data-upload', $painel['body']);

        $resposta = $this->request('POST', '/admin/estoque/novo', array_merge($this->formulario(), [
            'sizes' => ['P', 'M'],
            'initial_stock' => '7',
            'is_active' => '1',
            '_token' => $painel['csrf'],
        ]), [
            'photos[]' => ['name' => 'oceano.png', 'type' => 'image/png', 'content' => self::png()],
        ], $this->adminCookie);

        $this->assertSame(303, $resposta['status']);

        $produto = $this->pdo->query('SELECT * FROM products LIMIT 1')->fetch();

        $this->assertIsArray($produto, 'O produto deveria ter sido criado.');
        $this->assertStringStartsWith('/admin/estoque/produto/' . $produto['id'], $resposta['location']);
        $this->assertSame('Camiseta Oceano', $produto['name']);
        $this->assertSame('camiseta-oceano', $produto['slug']);
        $this->assertSame(12990, (int) $produto['price_cents']);
        $this->assertSame(15990, (int) $produto['compare_price_cents']);
        $this->assertSame(350, (int) $produto['weight_grams']);
        $this->assertSame(1, (int) $produto['is_active']);
        $this->assertSame($this->filha, (int) $produto['category_id'], 'A subcategoria escolhida vira a principal.');

        $this->assertSame(
            [$this->filha],
            array_map('intval', $this->pdo->query('SELECT category_id FROM product_categories')->fetchAll(\PDO::FETCH_COLUMN))
        );

        $variacoes = $this->pdo->query(
            'SELECT v.size, v.sku, s.quantity
               FROM product_variants v
               JOIN stock s ON s.variant_id = v.id
              ORDER BY v.size'
        )->fetchAll();

        $this->assertSame(['M', 'P'], array_map(static fn (array $linha): string => (string) $linha['size'], $variacoes));
        $this->assertSame([7, 7], array_map(static fn (array $linha): int => (int) $linha['quantity'], $variacoes));
        $this->assertSame('CAMISETA-OCEANO-P', (string) $variacoes[1]['sku']);

        $imagem = $this->pdo->query('SELECT * FROM product_images LIMIT 1')->fetch();

        $this->assertIsArray($imagem);
        $this->assertStringStartsWith('/uploads/produtos/', (string) $imagem['path']);
        $this->assertFileExists(dirname(__DIR__, 2) . '/public' . (string) $imagem['path']);
        $this->assertStringContainsString('Camiseta Oceano', (string) $imagem['alt']);

        $editor = $this->page($resposta['location'], $this->adminCookie);

        $this->assertSame('Modelo criado com 1 foto.', $this->flash($editor['body']));
    }

    public function testCreatingAProductIsAudited(): void
    {
        $painel = $this->page('/admin/estoque/novo', $this->adminCookie);

        $resposta = $this->request('POST', '/admin/estoque/novo', array_merge($this->formulario(), [
            'sizes' => ['P'],
            '_token' => $painel['csrf'],
        ]), [], $this->adminCookie);

        $this->assertSame(303, $resposta['status']);

        $id = (int) $this->pdo->query('SELECT id FROM products LIMIT 1')->fetchColumn();
        $registro = $this->pdo->query('SELECT action, target_type, target_id, description FROM admin_audit_logs ORDER BY id DESC LIMIT 1')->fetch();

        $this->assertIsArray($registro);
        $this->assertSame('produto.criado', (string) $registro['action']);
        $this->assertSame('produto', (string) $registro['target_type']);
        $this->assertSame($id, (int) $registro['target_id']);
        $this->assertStringContainsString('Produto #' . $id, (string) $registro['description']);
    }

    public function testCreateProductValidatesFieldsBeforeWriting(): void
    {
        $painel = $this->page('/admin/estoque/novo', $this->adminCookie);

        $invalido = $this->request('POST', '/admin/estoque/novo', [
            'name' => 'A',
            'slug' => 'Endereço Inválido',
            'color' => 'X',
            'material' => '',
            'weight' => 'abc',
            'price' => '0',
            'initial_stock' => '999999',
            '_token' => $painel['csrf'],
        ], [], $this->adminCookie);

        $this->assertSame(200, $invalido['status']);
        $this->assertStringContainsString('O nome precisa ter de 3 a 120 caracteres.', $invalido['body']);
        $this->assertStringContainsString('O endereço do produto aceita apenas letras minúsculas', $invalido['body']);
        $this->assertStringContainsString('Informe a cor do produto', $invalido['body']);
        $this->assertStringContainsString('O material precisa ter de 2 a 80 caracteres.', $invalido['body']);
        $this->assertStringContainsString('O peso do pacote vai de 1 a 30000 gramas.', $invalido['body']);
        $this->assertStringContainsString('Informe o preço em reais', $invalido['body']);
        $this->assertStringContainsString('Escolha pelo menos uma categoria.', $invalido['body']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM products')->fetchColumn());

        $semTamanho = $this->request('POST', '/admin/estoque/novo', array_merge($this->formulario(), [
            'initial_stock' => '0',
            '_token' => $painel['csrf'],
        ]), [], $this->adminCookie);

        $this->assertSame(200, $semTamanho['status']);
        $this->assertStringContainsString('Escolha pelo menos um tamanho.', $semTamanho['body']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM products')->fetchColumn());

        $saldoInvalido = $this->request('POST', '/admin/estoque/novo', array_merge($this->formulario(), [
            'sizes' => ['P'],
            'initial_stock' => '999999',
            '_token' => $painel['csrf'],
        ]), [], $this->adminCookie);

        $this->assertSame(200, $saldoInvalido['status']);
        $this->assertStringContainsString('O saldo inicial vai de 0 a', $saldoInvalido['body']);
    }

    public function testCreateProductRejectsASlugFromAnotherProduct(): void
    {
        Fixtures::product($this->pdo);

        $painel = $this->page('/admin/estoque/novo', $this->adminCookie);

        $resposta = $this->request('POST', '/admin/estoque/novo', array_merge($this->formulario(), [
            'slug' => 'camiseta-teste-1',
            'sizes' => ['P'],
            '_token' => $painel['csrf'],
        ]), [], $this->adminCookie);

        $this->assertSame(200, $resposta['status']);
        $this->assertStringContainsString(
            'O endereço "camiseta-teste-1" já é de outro produto.',
            html_entity_decode($resposta['body'], ENT_QUOTES, 'UTF-8')
        );
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM products')->fetchColumn());
    }

    public function testCreateProductKeepsTheProductWhenThePhotoIsRefused(): void
    {
        $painel = $this->page('/admin/estoque/novo', $this->adminCookie);

        $resposta = $this->request('POST', '/admin/estoque/novo', array_merge($this->formulario(), [
            'sizes' => ['P'],
            '_token' => $painel['csrf'],
        ]), [
            'photos[]' => [
                'name' => 'falsa.png',
                'type' => 'image/png',
                'content' => '<?php echo "nao sou imagem";',
            ],
        ], $this->adminCookie);

        $this->assertSame(303, $resposta['status']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM products')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM product_images')->fetchColumn());

        $editor = $this->page($resposta['location'], $this->adminCookie);

        $this->assertSame(
            'Modelo criado, mas as fotos ficaram: O arquivo enviado não é uma imagem válida.',
            $this->flash($editor['body'])
        );
    }

    public function testUpdateProductSavesFieldsAndMovesTheCategory(): void
    {
        $produto = Fixtures::product($this->pdo, 5);

        $nova = $this->categoria('Inverno', 'inverno');

        $editor = $this->page('/admin/estoque/produto/' . $produto['product_id'], $this->adminCookie);

        $resposta = $this->request('POST', '/admin/estoque/produto/' . $produto['product_id'], [
            'name' => 'Camiseta Atualizada',
            'slug' => 'camiseta-atualizada',
            'color' => 'Verde',
            'material' => 'algodão 100%',
            'weight' => '400',
            'price' => '149,90',
            'compare_price' => '',
            'description' => 'Modelo novo',
            'categories' => [(string) $nova],
            '_token' => $editor['csrf'],
        ], [], $this->adminCookie);

        $this->assertSame(303, $resposta['status']);

        $linha = $this->pdo->query('SELECT * FROM products WHERE id = ' . $produto['product_id'])->fetch();

        $this->assertIsArray($linha);
        $this->assertSame('Camiseta Atualizada', $linha['name']);
        $this->assertSame('camiseta-atualizada', $linha['slug']);
        $this->assertSame('Verde', $linha['color']);
        $this->assertSame(400, (int) $linha['weight_grams']);
        $this->assertSame(14990, (int) $linha['price_cents']);
        $this->assertNull($linha['compare_price_cents']);
        $this->assertSame(0, (int) $linha['is_active'], 'Sem a caixa marcada o produto sai da loja.');
        $this->assertSame($nova, (int) $linha['category_id']);
        $this->assertSame(
            [$nova],
            array_map('intval', $this->pdo->query('SELECT category_id FROM product_categories')->fetchAll(\PDO::FETCH_COLUMN))
        );

        $editor = $this->page($resposta['location'], $this->adminCookie);

        $this->assertSame('Produto atualizado.', $this->flash($editor['body']));
    }

    public function testUpdateProductRejectsCategoriesThatDoNotMatch(): void
    {
        $produto = Fixtures::product($this->pdo);

        $editor = $this->page('/admin/estoque/produto/' . $produto['product_id'], $this->adminCookie);

        $subcategoriaComoRaiz = $this->request('POST', '/admin/estoque/produto/' . $produto['product_id'], array_merge($this->formulario(), [
            'categories' => [(string) $this->filha],
            '_token' => $editor['csrf'],
        ]), [], $this->adminCookie);

        $this->assertSame(200, $subcategoriaComoRaiz['status']);
        $this->assertStringContainsString('Uma das categorias escolhidas não existe mais.', $subcategoriaComoRaiz['body']);

        $filhaDeOutraMae = $this->request('POST', '/admin/estoque/produto/' . $produto['product_id'], array_merge($this->formulario(), [
            'subcategorias' => [(string) $this->raiz => '999'],
            '_token' => $editor['csrf'],
        ]), [], $this->adminCookie);

        $this->assertSame(200, $filhaDeOutraMae['status']);
        $this->assertStringContainsString('A subcategoria escolhida não pertence à categoria marcada.', $filhaDeOutraMae['body']);

        $this->assertSame(
            'Camiseta Teste 1',
            (string) $this->pdo->query('SELECT name FROM products WHERE id = ' . $produto['product_id'])->fetchColumn(),
            'Formulário recusado não pode gravar.'
        );
    }

    public function testProductRoutesRequireAdminAndCsrf(): void
    {
        $semSessao = $this->request('POST', '/admin/estoque/novo', $this->formulario());

        $this->assertSame(303, $semSessao['status']);
        $this->assertSame('/admin/login', $semSessao['location']);

        $semToken = $this->request('POST', '/admin/estoque/novo', array_merge($this->formulario(), [
            'sizes' => ['P'],
        ]), [], $this->adminCookie);

        $this->assertSame(403, $semToken['status']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM products')->fetchColumn());

        $produto = Fixtures::product($this->pdo);

        $editor = $this->page('/admin/estoque/produto/' . $produto['product_id'], $this->adminCookie);

        $semTokenNaEdicao = $this->request('POST', '/admin/estoque/produto/' . $produto['product_id'], [
            'name' => 'Invadido',
        ], [], $this->adminCookie);

        $this->assertSame(403, $semTokenNaEdicao['status']);
        $this->assertSame(
            'Camiseta Teste 1',
            (string) $this->pdo->query('SELECT name FROM products WHERE id = ' . $produto['product_id'])->fetchColumn()
        );
        $this->assertNotSame('', $editor['csrf']);
    }

    /**
     * @return array<string, mixed>
     */
    private function formulario(): array
    {
        return [
            'name' => 'Camiseta Oceano',
            'slug' => 'camiseta-oceano',
            'color' => 'Azul',
            'material' => 'algodão 100%',
            'weight' => '350',
            'price' => '129,90',
            'compare_price' => '159,90',
            'description' => 'Camiseta azul de algodão.',
            'categories' => [(string) $this->raiz],
            'subcategorias' => [(string) $this->raiz => (string) $this->filha],
            'initial_stock' => '0',
        ];
    }

    private function categoria(string $nome, string $slug, ?int $pai = null): int
    {
        $this->pdo->prepare(
            'INSERT INTO categories (name, slug, parent_id, position) VALUES (:nome, :slug, :pai, 0)'
        )->execute([':nome' => $nome, ':slug' => $slug, ':pai' => $pai]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return list<string>
     */
    private function arquivosDeUpload(): array
    {
        $arquivos = [];

        foreach (glob(dirname(__DIR__, 2) . '/public/uploads/produtos/*') ?: [] as $arquivo) {
            if (is_file($arquivo)) {
                $arquivos[] = $arquivo;
            }
        }

        sort($arquivos);

        return $arquivos;
    }

    /**
     * PNG 1x1 válido montado na mão: é o conteúdo que `getimagesize()` e o
     * finfo precisam reconhecer.
     */
    private static function png(): string
    {
        $cabecalho = pack('NNCCCCC', 1, 1, 8, 6, 0, 0, 0);
        $dados = gzcompress("\x00\xff\x00\x00\xff", 9);

        $bloco = static function (string $tipo, string $conteudo): string {
            return pack('N', strlen($conteudo)) . $tipo . $conteudo . pack('N', crc32($tipo . $conteudo));
        };

        return "\x89PNG\r\n\x1a\n"
            . $bloco('IHDR', $cabecalho)
            . $bloco('IDAT', $dados)
            . $bloco('IEND', '');
    }
}

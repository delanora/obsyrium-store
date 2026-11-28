<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Upload de imagens pela pilha HTTP real: é o único jeito de exercitar
 * `is_uploaded_file()` e o POST multipart que o painel usa.
 *
 * Os arquivos criados durante cada teste são apagados no fim — só os que não
 * existiam antes, para nunca tocar nas fotos de verdade da loja.
 */
final class UploadHttpTest extends HttpTestCase
{
    /** @var array{product_id: int, variant_id: int} */
    private array $produto = ['product_id' => 0, 'variant_id' => 0];

    private string $adminCookie = '';

    /** @var list<string> */
    private array $arquivosAntes = [];

    protected function setUp(): void
    {
        parent::setUp();

        Fixtures::admin($this->pdo);
        $this->produto = Fixtures::product($this->pdo, 5);
        $this->adminCookie = $this->loginAsAdmin();
        $this->arquivosAntes = $this->arquivosDeUpload();
    }

    protected function tearDown(): void
    {
        foreach (array_diff($this->arquivosDeUpload(), $this->arquivosAntes) as $arquivo) {
            @unlink($arquivo);
        }

        parent::tearDown();
    }

    public function testProductPhotoUploadStoresTheFileAndTheAltAndRemovalCleansBoth(): void
    {
        $id = $this->produto['product_id'];

        $resposta = $this->enviarFotoProduto($id, self::png(), 'camiseta.png', 'image/png');

        $this->assertSame(303, $resposta['status']);

        $imagem = $this->pdo->query('SELECT * FROM product_images ORDER BY id LIMIT 1')->fetch();

        $this->assertIsArray($imagem, 'A foto enviada deveria ter criado a linha.');
        $this->assertStringStartsWith('/uploads/produtos/', (string) $imagem['path']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{16}\.png$/', basename((string) $imagem['path']));
        $this->assertFileExists($this->caminhoPublico((string) $imagem['path']));
        $this->assertStringContainsString('Camiseta Teste 1', (string) $imagem['alt']);
        $this->assertSame(0, (int) $imagem['position']);

        $token = $this->csrfOf($this->page('/admin/estoque/produto/' . $id, $this->adminCookie)['body']);
        $altOriginal = (string) $imagem['alt'];

        $longa = $this->request('POST', '/admin/estoque/produto/' . $id . '/foto/' . $imagem['id'], [
            'alt' => str_repeat('a', 161),
            '_token' => $token,
        ], [], $this->adminCookie);

        $this->assertSame(303, $longa['status']);
        $this->assertSame(
            $altOriginal,
            (string) $this->pdo->query('SELECT alt FROM product_images WHERE id = ' . (int) $imagem['id'])->fetchColumn(),
            'A descrição acima do limite não pode ser gravada.'
        );

        $this->request('POST', '/admin/estoque/produto/' . $id . '/foto/' . $imagem['id'], [
            'alt' => 'Camiseta preta vista de frente',
            '_token' => $token,
        ], [], $this->adminCookie);

        $this->assertSame(
            'Camiseta preta vista de frente',
            (string) $this->pdo->query('SELECT alt FROM product_images WHERE id = ' . (int) $imagem['id'])->fetchColumn()
        );

        $remocao = $this->request('POST', '/admin/estoque/produto/' . $id . '/foto/remover', [
            'image_id' => (string) $imagem['id'],
            '_token' => $token,
        ], [], $this->adminCookie);

        $this->assertSame(303, $remocao['status']);
        $this->assertSame(0, $this->quantidadeDeFotos());

        clearstatcache();
        $this->assertFileDoesNotExist($this->caminhoPublico((string) $imagem['path']));
    }

    public function testProductPhotoRejectsFakeContentAndTheNinthPhoto(): void
    {
        $id = $this->produto['product_id'];

        $falsa = $this->enviarFotoProduto($id, '<?php echo "nao sou imagem";', 'foto.png', 'image/png');

        $this->assertSame(303, $falsa['status']);
        $this->assertSame(0, $this->quantidadeDeFotos());

        $aviso = $this->page('/admin/estoque/produto/' . $id, $this->adminCookie);

        $this->assertSame('O arquivo enviado não é uma imagem válida.', $this->flash($aviso['body']));

        for ($posicao = 0; $posicao < 8; $posicao++) {
            $this->pdo->prepare(
                'INSERT INTO product_images (product_id, path, alt, position) VALUES (:id, :path, :alt, :position)'
            )->execute([
                ':id' => $id,
                ':path' => '/uploads/produtos/teste-' . $posicao . '.png',
                ':alt' => 'Foto de teste',
                ':position' => $posicao,
            ]);
        }

        $this->enviarFotoProduto($id, self::png(), 'nona.png', 'image/png');

        $this->assertSame(8, $this->quantidadeDeFotos(), 'O nono envio não pode passar do limite.');

        $cheio = $this->page('/admin/estoque/produto/' . $id, $this->adminCookie);

        $this->assertSame('Este produto já tem 8 fotos: apague uma antes de enviar outra.', $this->flash($cheio['body']));
    }

    public function testProductPhotoOrderMovesUpAndDown(): void
    {
        $id = $this->produto['product_id'];

        $this->enviarFotoProduto($id, self::png(), 'primeira.png', 'image/png');
        $this->enviarFotoProduto($id, self::png(), 'segunda.png', 'image/png');

        $ids = array_map('intval', $this->pdo->query('SELECT id FROM product_images ORDER BY position, id')->fetchAll(\PDO::FETCH_COLUMN));

        $this->assertCount(2, $ids);

        $token = $this->csrfOf($this->page('/admin/estoque/produto/' . $id, $this->adminCookie)['body']);

        $this->request('POST', '/admin/estoque/produto/' . $id . '/foto/' . $ids[1] . '/subir', [
            '_token' => $token,
        ], [], $this->adminCookie);

        $this->assertSame(
            [$ids[1], $ids[0]],
            array_map('intval', $this->pdo->query('SELECT id FROM product_images ORDER BY position, id')->fetchAll(\PDO::FETCH_COLUMN))
        );

        $this->request('POST', '/admin/estoque/produto/' . $id . '/foto/' . $ids[1] . '/descer', [
            '_token' => $token,
        ], [], $this->adminCookie);

        $this->assertSame(
            [$ids[0], $ids[1]],
            array_map('intval', $this->pdo->query('SELECT id FROM product_images ORDER BY position, id')->fetchAll(\PDO::FETCH_COLUMN))
        );
    }

    public function testHeroUploadAddsAPhotoAndRespectsTheLimit(): void
    {
        $pagina = $this->page('/admin/pagina-inicial', $this->adminCookie);

        $envio = $this->request('POST', '/admin/pagina-inicial/foto', [
            '_token' => $pagina['csrf'],
        ], [
            'imagem' => ['name' => 'topo.png', 'type' => 'image/png', 'content' => self::png()],
        ], $this->adminCookie);

        $this->assertSame(303, $envio['status']);

        $slide = $this->pdo->query('SELECT * FROM hero_slides ORDER BY id LIMIT 1')->fetch();

        $this->assertIsArray($slide, 'A foto do topo deveria ter criado o slide.');
        $this->assertStringStartsWith('/uploads/hero/', (string) $slide['image']);
        $this->assertFileExists($this->caminhoPublico((string) $slide['image']));
        $this->assertSame(1, (int) $slide['is_active']);

        for ($posicao = 1; $posicao < 6; $posicao++) {
            $this->pdo->prepare('INSERT INTO hero_slides (image, position) VALUES (:image, :position)')
                ->execute([':image' => '/uploads/hero/teste-' . $posicao . '.png', ':position' => $posicao]);
        }

        $this->request('POST', '/admin/pagina-inicial/foto', [
            '_token' => $pagina['csrf'],
        ], [
            'imagem' => ['name' => 'extra.png', 'type' => 'image/png', 'content' => self::png()],
        ], $this->adminCookie);

        $this->assertSame(6, (int) $this->pdo->query('SELECT COUNT(*) FROM hero_slides')->fetchColumn());

        $depois = $this->page('/admin/pagina-inicial', $this->adminCookie);

        $this->assertSame('O topo já tem 6 fotos: apague uma antes de enviar outra.', $this->flash($depois['body']));
    }

    /**
     * @return array{status: int, location: string, cookie: string, body: string}
     */
    private function enviarFotoProduto(int $id, string $conteudo, string $nome, string $tipo): array
    {
        $token = $this->csrfOf($this->page('/admin/estoque/produto/' . $id, $this->adminCookie)['body']);

        return $this->request('POST', '/admin/estoque/produto/' . $id . '/foto', [
            '_token' => $token,
        ], [
            'imagens' => ['name' => $nome, 'type' => $tipo, 'content' => $conteudo],
        ], $this->adminCookie);
    }

    private function quantidadeDeFotos(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM product_images')->fetchColumn();
    }

    private function caminhoPublico(string $caminho): string
    {
        return dirname(__DIR__, 2) . '/public' . $caminho;
    }

    /**
     * @return list<string>
     */
    private function arquivosDeUpload(): array
    {
        $raiz = dirname(__DIR__, 2) . '/public/uploads';
        $arquivos = [];

        foreach (['produtos', 'hero'] as $pasta) {
            foreach (glob($raiz . '/' . $pasta . '/*') ?: [] as $arquivo) {
                if (is_file($arquivo)) {
                    $arquivos[] = $arquivo;
                }
            }
        }

        sort($arquivos);

        return $arquivos;
    }

    /**
     * PNG 1x1 válido montado na mão: sem GD no servidor, é o conteúdo que
     * `getimagesize()` e o finfo precisam reconhecer.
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

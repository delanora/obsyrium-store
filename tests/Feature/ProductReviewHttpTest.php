<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\OrderService;
use App\Services\ReviewService;
use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Avaliação pela página do produto: visitante cai no login, cliente logado
 * envia e a avaliação só aparece depois da aprovação.
 */
final class ProductReviewHttpTest extends HttpTestCase
{
    private const SLUG = 'camiseta-teste-1';

    private const COMENTARIO = 'Tecido leve e o caimento ficou ótimo.';

    private int $produtoId = 0;

    private int $usuarioId = 0;

    private int $variantId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->usuarioId = Fixtures::user($this->pdo);

        $produto = Fixtures::product($this->pdo, 5);
        $this->produtoId = $produto['product_id'];
        $this->variantId = $produto['variant_id'];

        // Avaliar exige compra: o cenário já comprou a peça.
        $this->comprar($this->usuarioId);
    }

    public function testWithoutPurchaseTheFormIsNotOffered(): void
    {
        $outro = Fixtures::user($this->pdo, 'outro@obsyrium.test', true, '11144477735', 'Outro Cliente');
        $cookie = $this->loginAsCustomer('outro@obsyrium.test');

        $pagina = $this->page('/produto/' . self::SLUG, $cookie);

        $this->assertStringContainsString('Só quem já comprou esta peça pode avaliar.', $pagina['body']);
        $this->assertStringNotContainsString('Avaliar esta peça', $pagina['body']);
        $this->assertIsInt($outro);
    }

    public function testGuestCannotReviewAndGoesToLogin(): void
    {
        $pagina = $this->page('/produto/' . self::SLUG);

        $resposta = $this->request('POST', '/produto/' . self::SLUG . '/avaliacao', [
            'rating' => '5',
            'comment' => self::COMENTARIO,
            '_token' => $pagina['csrf'],
        ], [], $pagina['cookie']);

        $this->assertSame(303, $resposta['status']);
        $this->assertSame('/login', $resposta['location']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM product_reviews')->fetchColumn());
    }

    public function testCustomerReviewIsStoredPendingAndHiddenFromThePage(): void
    {
        $cookie = $this->loginAsCustomer();
        $pagina = $this->page('/produto/' . self::SLUG, $cookie);

        $this->assertStringContainsString('Avaliar esta peça', $pagina['body']);
        $this->assertStringContainsString('Nenhuma avaliação aprovada ainda', $pagina['body']);

        $resposta = $this->request('POST', '/produto/' . self::SLUG . '/avaliacao', [
            'rating' => '5',
            'comment' => self::COMENTARIO,
            '_token' => $pagina['csrf'],
        ], [], $cookie);

        $this->assertSame(303, $resposta['status'], $resposta['body']);
        $this->assertSame('/produto/' . self::SLUG . '#avaliacoes', $resposta['location']);

        $linha = $this->pdo->query('SELECT * FROM product_reviews')->fetch();

        $this->assertIsArray($linha);
        $this->assertSame(5, (int) $linha['rating']);
        $this->assertSame(ReviewService::PENDING, (string) $linha['status']);

        $depois = $this->page('/produto/' . self::SLUG, $resposta['cookie']);

        $this->assertSame('Avaliação enviada. Ela aparece na página depois da aprovação.', $this->flash($depois['body']));
        $this->assertStringNotContainsString(self::COMENTARIO, $depois['body']);
        $this->assertStringContainsString('Você já avaliou esta peça.', $depois['body']);
        $this->assertStringNotContainsString('Avaliar esta peça', $depois['body']);
    }

    public function testApprovedReviewAppearsWithAverage(): void
    {
        $servico = new ReviewService($this->pdo);
        $revisao = $servico->submit($this->usuarioId, $this->produtoId, [
            'rating' => '4',
            'comment' => self::COMENTARIO,
        ]);

        $servico->moderate($revisao['id'], ReviewService::APPROVED);

        $pagina = $this->page('/produto/' . self::SLUG);

        $this->assertStringContainsString(self::COMENTARIO, $pagina['body']);
        $this->assertStringContainsString('Avaliações', $pagina['body']);
        $this->assertStringContainsString('4,0', $pagina['body']);
        $this->assertStringContainsString('1 avaliação aprovada', $pagina['body']);
        $this->assertStringContainsString('Cliente', $pagina['body'], 'O nome público é só o primeiro nome.');
    }

    public function testInvalidReviewShowsTheReason(): void
    {
        $cookie = $this->loginAsCustomer();
        $pagina = $this->page('/produto/' . self::SLUG, $cookie);

        $resposta = $this->request('POST', '/produto/' . self::SLUG . '/avaliacao', [
            'rating' => '5',
            'comment' => 'bom',
            '_token' => $pagina['csrf'],
        ], [], $cookie);

        $this->assertSame(303, $resposta['status']);

        $depois = $this->page('/produto/' . self::SLUG, $resposta['cookie']);

        $this->assertStringContainsString('precisa de ao menos 10 caracteres', $this->flash($depois['body']));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM product_reviews')->fetchColumn());
    }

    public function testCustomerCannotReviewTwice(): void
    {
        $servico = new ReviewService($this->pdo);
        $servico->submit($this->usuarioId, $this->produtoId, ['rating' => '3', 'comment' => self::COMENTARIO]);

        $cookie = $this->loginAsCustomer();
        $pagina = $this->page('/produto/' . self::SLUG, $cookie);

        $resposta = $this->request('POST', '/produto/' . self::SLUG . '/avaliacao', [
            'rating' => '1',
            'comment' => 'Segunda tentativa de avaliação.',
            '_token' => $pagina['csrf'],
        ], [], $cookie);

        $this->assertSame(303, $resposta['status']);

        $depois = $this->page('/produto/' . self::SLUG, $resposta['cookie']);

        $this->assertStringContainsString('Você já avaliou esta peça.', $this->flash($depois['body']));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM product_reviews')->fetchColumn());
    }

    public function testPostWithoutCsrfIsForbidden(): void
    {
        $cookie = $this->loginAsCustomer();

        $resposta = $this->request('POST', '/produto/' . self::SLUG . '/avaliacao', [
            'rating' => '5',
            'comment' => self::COMENTARIO,
        ], [], $cookie);

        $this->assertSame(403, $resposta['status']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM product_reviews')->fetchColumn());
    }

    private function comprar(int $usuario): void
    {
        Fixtures::cartItem($this->pdo, $usuario, $this->variantId, 1);

        $pedido = (new OrderService($this->pdo))->place($usuario, Fixtures::address($this->pdo, $usuario), '');

        $this->assertArrayHasKey('number', $pedido, 'O cenário precisa de uma compra: ' . (string) ($pedido['error'] ?? ''));
    }

    public function testUnknownProductIsNotFound(): void
    {
        $cookie = $this->loginAsCustomer();
        $pagina = $this->page('/produto/' . self::SLUG, $cookie);

        $resposta = $this->request('POST', '/produto/nao-existe/avaliacao', [
            'rating' => '5',
            'comment' => self::COMENTARIO,
            '_token' => $pagina['csrf'],
        ], [], $cookie);

        $this->assertSame(404, $resposta['status']);
    }
}

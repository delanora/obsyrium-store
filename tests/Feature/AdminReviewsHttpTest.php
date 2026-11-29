<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\OrderService;
use App\Services\ReviewService;
use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Painel de avaliações: filtro por situação, aprovação, recusa, permissão e
 * auditoria. Só a aprovada aparece na página do produto.
 */
final class AdminReviewsHttpTest extends HttpTestCase
{
    private const COMENTARIO = 'Chegou bem embalada e o tecido é firme.';

    private string $cookie = '';

    private int $avaliacaoId = 0;

    private int $produtoId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Fixtures::admin($this->pdo);
        $this->cookie = $this->loginAsAdmin();

        $usuario = Fixtures::user($this->pdo);
        $produto = Fixtures::product($this->pdo, 5);
        $this->produtoId = $produto['product_id'];

        // A avaliação exige compra: o cliente do cenário comprou a peça.
        Fixtures::cartItem($this->pdo, $usuario, $produto['variant_id'], 1);
        (new OrderService($this->pdo))->place($usuario, Fixtures::address($this->pdo, $usuario), '');

        $this->avaliacaoId = (new ReviewService($this->pdo))->submit($usuario, $this->produtoId, [
            'rating' => '5',
            'comment' => self::COMENTARIO,
        ])['id'];
    }

    public function testPendingReviewsAreListedByDefault(): void
    {
        $pagina = $this->page('/admin/avaliacoes', $this->cookie);

        $this->assertStringContainsString('Avaliações', $pagina['body']);
        $this->assertStringContainsString(self::COMENTARIO, $pagina['body']);
        $this->assertStringContainsString('Camiseta Teste 1', $pagina['body']);
        $this->assertStringContainsString('Pendente', $pagina['body']);
        $this->assertStringContainsString('aria-current="page"', $pagina['body']);
    }

    public function testApprovePublishesTheReviewAndAuditsIt(): void
    {
        $pagina = $this->page('/admin/avaliacoes', $this->cookie);

        $resposta = $this->request('POST', '/admin/avaliacoes/' . $this->avaliacaoId . '/aprovar', [
            '_token' => $pagina['csrf'],
        ], [], $this->cookie);

        $this->assertSame(303, $resposta['status'], $resposta['body']);
        $this->assertSame('/admin/avaliacoes', $resposta['location']);
        $this->assertSame(ReviewService::APPROVED, (string) $this->pdo->query(
            'SELECT status FROM product_reviews WHERE id = ' . $this->avaliacaoId
        )->fetchColumn());

        $depois = $this->page('/admin/avaliacoes', $resposta['cookie']);
        $this->assertSame('Avaliação aprovada.', $this->flash($depois['body']));

        $publica = $this->page('/produto/camiseta-teste-1');
        $this->assertStringContainsString(self::COMENTARIO, $publica['body']);

        $registro = $this->pdo->query(
            "SELECT action, target_type, target_id FROM admin_audit_logs WHERE action = 'avaliacao.aprovada'"
        )->fetch();

        $this->assertIsArray($registro);
        $this->assertSame('avaliacao', (string) $registro['target_type']);
        $this->assertSame($this->avaliacaoId, (int) $registro['target_id']);
    }

    public function testRejectKeepsTheReviewOutOfThePage(): void
    {
        $pagina = $this->page('/admin/avaliacoes', $this->cookie);

        $resposta = $this->request('POST', '/admin/avaliacoes/' . $this->avaliacaoId . '/recusar', [
            '_token' => $pagina['csrf'],
        ], [], $this->cookie);

        $this->assertSame(303, $resposta['status']);
        $this->assertSame(ReviewService::REJECTED, (string) $this->pdo->query(
            'SELECT status FROM product_reviews WHERE id = ' . $this->avaliacaoId
        )->fetchColumn());

        $publica = $this->page('/produto/camiseta-teste-1');
        $this->assertStringNotContainsString(self::COMENTARIO, $publica['body']);

        $recusadas = $this->page('/admin/avaliacoes?status=recusado', $this->cookie);
        $this->assertStringContainsString(self::COMENTARIO, $recusadas['body']);
    }

    public function testOperatorCanModerate(): void
    {
        Fixtures::admin($this->pdo, 'operador@obsyrium.test', true, 'Operadora');
        $this->pdo->exec("UPDATE admins SET role = 'operador' WHERE email = 'operador@obsyrium.test'");

        $cookie = $this->loginAsAdmin('operador@obsyrium.test');

        $pagina = $this->page('/admin/avaliacoes', $cookie);
        $this->assertStringContainsString(self::COMENTARIO, $pagina['body']);

        $resposta = $this->request('POST', '/admin/avaliacoes/' . $this->avaliacaoId . '/aprovar', [
            '_token' => $pagina['csrf'],
        ], [], $cookie);

        $this->assertSame(303, $resposta['status']);
    }

    public function testUnknownReviewIsNotFound(): void
    {
        $pagina = $this->page('/admin/avaliacoes', $this->cookie);

        $resposta = $this->request('POST', '/admin/avaliacoes/999/aprovar', [
            '_token' => $pagina['csrf'],
        ], [], $this->cookie);

        $this->assertSame(404, $resposta['status']);
    }

    public function testPostsRequireCsrf(): void
    {
        $resposta = $this->request('POST', '/admin/avaliacoes/' . $this->avaliacaoId . '/aprovar', [], [], $this->cookie);

        $this->assertSame(403, $resposta['status']);
        $this->assertSame(ReviewService::PENDING, (string) $this->pdo->query(
            'SELECT status FROM product_reviews WHERE id = ' . $this->avaliacaoId
        )->fetchColumn());
    }

    public function testPageRequiresAdminSession(): void
    {
        $resposta = $this->request('GET', '/admin/avaliacoes');

        $this->assertSame(303, $resposta['status']);
        $this->assertSame('/admin/login', $resposta['location']);
    }
}

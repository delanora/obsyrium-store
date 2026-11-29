<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\OrderService;
use App\Services\ReviewService;
use Tests\Support\Fixtures;
use Tests\Support\TestCase;

/**
 * Regras da avaliação: nota, tamanho do comentário, uma por cliente, moderação e
 * a média que a página do produto mostra.
 */
final class ReviewTest extends TestCase
{
    public function testRatingAndCommentAreValidated(): void
    {
        $servico = new ReviewService($this->pdo);
        $produto = Fixtures::product($this->pdo, 5);
        $usuario = Fixtures::user($this->pdo);

        $this->comprar($usuario, $produto['variant_id']);

        $semNota = $servico->submit($usuario, $produto['product_id'], ['rating' => '0', 'comment' => 'Comentário longo o bastante.']);
        $curto = $servico->submit($usuario, $produto['product_id'], ['rating' => '5', 'comment' => 'bom']);

        $this->assertSame(['Escolha uma nota de 1 a 5.'], $semNota['errors']);
        $this->assertSame(
            ['Conte um pouco mais: o comentário precisa de ao menos 10 caracteres.'],
            $curto['errors']
        );
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM product_reviews')->fetchColumn());
    }

    public function testLongCommentIsRefused(): void
    {
        $servico = new ReviewService($this->pdo);
        $produto = Fixtures::product($this->pdo, 5);
        $usuario = Fixtures::user($this->pdo);

        $this->comprar($usuario, $produto['variant_id']);

        $longo = $servico->submit($usuario, $produto['product_id'], [
            'rating' => '4',
            'comment' => str_repeat('a', ReviewService::MAX_COMMENT + 1),
        ]);

        $this->assertSame(
            ['O comentário passa de 1000 caracteres. Resuma um pouco.'],
            $longo['errors']
        );
    }

    public function testReviewStartsPendingAndOnePerCustomer(): void
    {
        $servico = new ReviewService($this->pdo);
        $produto = Fixtures::product($this->pdo, 5);
        $usuario = Fixtures::user($this->pdo);

        $this->comprar($usuario, $produto['variant_id']);

        $primeira = $servico->submit($usuario, $produto['product_id'], [
            'rating' => '5',
            'comment' => 'Caiu muito bem, tecido leve.',
        ]);

        $this->assertSame([], $primeira['errors']);
        $this->assertSame(ReviewService::PENDING, (string) $this->pdo->query(
            'SELECT status FROM product_reviews WHERE id = ' . $primeira['id']
        )->fetchColumn());

        $segunda = $servico->submit($usuario, $produto['product_id'], [
            'rating' => '3',
            'comment' => 'Mudando de ideia sobre a peça.',
        ]);

        $this->assertSame(['Você já avaliou esta peça.'], $segunda['errors']);
        $this->assertTrue($servico->hasReviewed($usuario, $produto['product_id']));
    }

    public function testOnlyApprovedReviewsReachThePageAndTheAverage(): void
    {
        $servico = new ReviewService($this->pdo);
        $produto = Fixtures::product($this->pdo, 5);
        $ana = Fixtures::user($this->pdo, 'ana@obsyrium.test', true, '52998224725', 'Ana Souza');
        $bruno = Fixtures::user($this->pdo, 'bruno@obsyrium.test', true, '11144477735', 'Bruno Lima');

        $this->comprar($ana, $produto['variant_id']);
        $this->comprar($bruno, $produto['variant_id']);

        $aprovada = $servico->submit($ana, $produto['product_id'], ['rating' => '5', 'comment' => 'Perfeita, chegou rápido.']);
        $pendente = $servico->submit($bruno, $produto['product_id'], ['rating' => '1', 'comment' => 'Não serviu em mim.']);

        $servico->moderate($aprovada['id'], ReviewService::APPROVED);

        $resumo = $servico->forProduct($produto['product_id']);

        $this->assertSame(1, $resumo['count']);
        $this->assertSame(5.0, $resumo['average']);
        $this->assertSame('Ana', $resumo['reviews'][0]['author'], 'O público vê só o primeiro nome.');
        $this->assertSame(ReviewService::PENDING, (string) $this->pdo->query(
            'SELECT status FROM product_reviews WHERE id = ' . $pendente['id']
        )->fetchColumn());
    }

    public function testModerationMovesTheReviewBetweenFiltersAndCounts(): void
    {
        $servico = new ReviewService($this->pdo);
        $produto = Fixtures::product($this->pdo, 5);
        $usuario = Fixtures::user($this->pdo);

        $this->comprar($usuario, $produto['variant_id']);

        $id = $servico->submit($usuario, $produto['product_id'], [
            'rating' => '4',
            'comment' => 'Boa peça, só demorou um pouco.',
        ])['id'];

        $this->assertCount(1, $servico->listForAdmin(ReviewService::PENDING));
        $this->assertSame(1, $servico->pendingCount());

        $servico->moderate($id, ReviewService::REJECTED);

        $this->assertSame(0, $servico->pendingCount());
        $this->assertCount(1, $servico->listForAdmin(ReviewService::REJECTED));
        $this->assertCount(1, $servico->listForAdmin(''));

        $contagem = $servico->counts();

        $this->assertSame(0, $contagem[ReviewService::PENDING]);
        $this->assertSame(1, $contagem[ReviewService::REJECTED]);
        $this->assertSame(1, $contagem['todas']);
        $this->assertNotNull($servico->find($id));
    }

    public function testOnlyBuyersCanReview(): void
    {
        $servico = new ReviewService($this->pdo);
        $produto = Fixtures::product($this->pdo, 5);
        $usuario = Fixtures::user($this->pdo);

        $this->assertFalse($servico->hasPurchased($usuario, $produto['product_id']));

        $recusada = $servico->submit($usuario, $produto['product_id'], [
            'rating' => '5',
            'comment' => 'Não comprei, mas quero opinar.',
        ]);

        $this->assertSame(['Só quem já comprou esta peça pode avaliar.'], $recusada['errors']);

        $this->comprar($usuario, $produto['variant_id']);

        $this->assertTrue($servico->hasPurchased($usuario, $produto['product_id']));
    }

    public function testAnonymousCannotReview(): void
    {
        $servico = new ReviewService($this->pdo);
        $produto = Fixtures::product($this->pdo, 5);

        $resultado = $servico->submit(0, $produto['product_id'], [
            'rating' => '5',
            'comment' => 'Comentário de visitante.',
        ]);

        $this->assertSame(['Entre na sua conta para avaliar esta peça.'], $resultado['errors']);
    }

    private function comprar(int $usuario, int $variante): void
    {
        Fixtures::cartItem($this->pdo, $usuario, $variante, 1);

        $pedido = (new OrderService($this->pdo))->place($usuario, Fixtures::address($this->pdo, $usuario), '');

        $this->assertArrayHasKey('number', $pedido, (string) ($pedido['error'] ?? ''));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\OrderService;
use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Detalhe do pedido: a linha de etapas mostra o caminho até a entrega e destaca
 * onde o pedido está. Pedido cancelado troca a linha pela faixa de aviso, porque
 * o fluxo normal não vale mais.
 */
final class AdminOrderDetailHttpTest extends HttpTestCase
{
    private string $cookie = '';

    private string $numero = '';

    protected function setUp(): void
    {
        parent::setUp();

        Fixtures::admin($this->pdo);
        $this->cookie = $this->loginAsAdmin();

        $usuario = Fixtures::user($this->pdo, 'cliente@obsyrium.test', true, '52998224725', 'Aracely Teste');
        $endereco = Fixtures::address($this->pdo, $usuario);
        $produto = Fixtures::product($this->pdo, 10);

        Fixtures::cartItem($this->pdo, $usuario, $produto['variant_id'], 1);

        $pedido = (new OrderService($this->pdo))->place($usuario, $endereco);

        $this->numero = (string) $pedido['number'];
    }

    public function testStepsShowTheCurrentStage(): void
    {
        (new OrderService($this->pdo))->changeStatus($this->numero, 'pago');

        $pagina = $this->page('/admin/pedidos/' . $this->numero, $this->cookie);

        $this->assertStringContainsString('admin-flow__step--atual', $pagina['body']);
        $this->assertStringContainsString('aria-current="step"', $pagina['body']);
        $this->assertStringContainsString('Aguardando pagamento', $pagina['body']);
        $this->assertStringContainsString('Entregue', $pagina['body']);
        $this->assertStringContainsString('mailto:cliente@obsyrium.test', $pagina['body']);
    }

    public function testCancelledOrderReplacesTheStepsWithTheWarning(): void
    {
        (new OrderService($this->pdo))->changeStatus($this->numero, 'cancelado', 'Pedido de teste');

        $pagina = $this->page('/admin/pedidos/' . $this->numero, $this->cookie);

        $this->assertStringContainsString('admin-flow__cancelled', $pagina['body']);
        $this->assertStringNotContainsString('admin-flow__step--atual', $pagina['body']);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\OrderService;
use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Cartão do pedido nas telas do cliente.
 *
 * O cartão é compartilhado por Compras, detalhe do pedido e confirmação do
 * checkout, mas cada tela entrega os dados com outro nome de variável. O teste
 * garante que o retrato gravado no fechamento (itens, endereço, valores e
 * situação) aparece de verdade — antes, o detalhe e a confirmação abriam com o
 * painel vazio.
 */
final class AccountOrderHttpTest extends HttpTestCase
{
    public function testOrderDetailShowsTheSnapshotWithItemsAddressAndTotals(): void
    {
        $numero = $this->pedidoFechado();

        $cookie = $this->loginAsCustomer();

        $pagina = $this->page('/conta/compras/' . $numero, $cookie);

        $this->assertStringContainsString('class="order__number"', $pagina['body']);
        $this->assertStringContainsString('Camiseta Teste 1', $pagina['body']);
        $this->assertStringContainsString('Rua Teste, 100', $pagina['body']);
        $this->assertStringContainsString('São Paulo/SP', $pagina['body']);
        $this->assertStringContainsString('Aguardando pagamento', $pagina['body']);
        $this->assertStringContainsString('Precisa cancelar este pedido?', $pagina['body']);
        $this->assertStringContainsString('R$', $pagina['body']);
    }

    public function testCheckoutConfirmationShowsTheSameCard(): void
    {
        $numero = $this->pedidoFechado();

        $cookie = $this->loginAsCustomer();

        $pagina = $this->page('/pedido/' . $numero . '/confirmacao', $cookie);

        $this->assertStringContainsString('class="order__number"', $pagina['body']);
        $this->assertStringContainsString('Camiseta Teste 1', $pagina['body']);
        $this->assertStringContainsString('Rua Teste, 100', $pagina['body']);
        $this->assertStringContainsString('Aguardando pagamento', $pagina['body']);
    }

    /**
     * Fecha um pedido pelo serviço para ter o retrato real gravado no banco.
     */
    private function pedidoFechado(): string
    {
        $usuario = Fixtures::user($this->pdo);
        $endereco = Fixtures::address($this->pdo, $usuario);
        $variante = Fixtures::product($this->pdo, 5)['variant_id'];

        Fixtures::cartItem($this->pdo, $usuario, $variante, 1);

        $pedido = (new OrderService($this->pdo))->place($usuario, $endereco);

        $this->assertArrayNotHasKey('error', $pedido, (string) ($pedido['error'] ?? ''));

        return (string) $pedido['number'];
    }
}

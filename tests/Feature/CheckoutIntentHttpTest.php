<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Quem estava comprando não pode cair na home depois de entrar.
 *
 * Se o visitante já tinha peças no carrinho — mesmo chegando pelo link do
 * cabeçalho, sem `?compra=1` —, entrar ou criar conta junta o carrinho e leva
 * direto ao checkout. Sem carrinho, o destino continua sendo a home.
 */
final class CheckoutIntentHttpTest extends HttpTestCase
{
    public function testLoginWithGuestCartGoesStraightToCheckout(): void
    {
        $usuario = Fixtures::user($this->pdo);

        [$cookie] = $this->clienteComItem();

        $login = $this->page('/login', $cookie);

        $resposta = $this->request('POST', '/login', [
            'email' => 'cliente@obsyrium.test',
            'password' => Fixtures::PASSWORD,
            '_token' => $login['csrf'],
        ], [], $login['cookie']);

        $this->assertSame(303, $resposta['status'], $resposta['body']);
        $this->assertSame('/checkout', $resposta['location']);

        $this->assertSame(
            1,
            (int) $this->pdo->query(
                'SELECT COUNT(*) FROM cart_items ci INNER JOIN carts c ON c.id = ci.cart_id WHERE c.user_id = ' . $usuario
            )->fetchColumn(),
            'O item do visitante precisa ir para o carrinho da conta.'
        );

        $checkout = $this->page('/checkout', $resposta['cookie']);

        $this->assertStringContainsString('Camiseta Teste 1', $checkout['body']);
        $this->assertSame('Bem-vindo de volta. Os itens do seu carrinho continuam aqui.', $this->flash($checkout['body']));
    }

    public function testRegisterFromTheGateGoesStraightToCheckout(): void
    {
        [$cookie] = $this->clienteComItem();

        $gate = $this->page('/login?compra=1', $cookie);

        $resposta = $this->request('POST', '/cadastro?compra=1', [
            'name' => 'Nova Cliente Teste',
            'cpf' => '52998224725',
            'phone' => '11999998888',
            'email' => 'nova@obsyrium.test',
            'password' => 'SenhaForte123!',
            'password_confirmation' => 'SenhaForte123!',
            'terms' => '1',
            '_token' => $gate['csrf'],
        ], [], $cookie);

        $this->assertSame(303, $resposta['status'], $resposta['body']);
        $this->assertSame('/checkout', $resposta['location']);

        $checkout = $this->page('/checkout', $resposta['cookie']);

        $this->assertStringContainsString('Camiseta Teste 1', $checkout['body']);
        $this->assertSame(
            'Conta criada. Você já está conectado. Os itens do seu carrinho continuam aqui.',
            $this->flash($checkout['body'])
        );
    }

    public function testLoginWithoutCartStillGoesHome(): void
    {
        Fixtures::user($this->pdo);

        $login = $this->page('/login');

        $resposta = $this->request('POST', '/login', [
            'email' => 'cliente@obsyrium.test',
            'password' => Fixtures::PASSWORD,
            '_token' => $login['csrf'],
        ], [], $login['cookie']);

        $this->assertSame(303, $resposta['status']);
        $this->assertSame('/', $resposta['location']);
    }

    /**
     * @return array{0: string} cookie com o item de visitante já no carrinho
     */
    private function clienteComItem(): array
    {
        $variante = Fixtures::product($this->pdo, 5)['variant_id'];

        $produto = $this->page('/produto/camiseta-teste-1');

        $adicao = $this->request('POST', '/carrinho/adicionar', [
            'variant_id' => (string) $variante,
            'quantity' => '1',
            'slug' => 'camiseta-teste-1',
            '_token' => $produto['csrf'],
        ], [], $produto['cookie']);

        $this->assertSame(303, $adicao['status'], $adicao['body']);

        return [$adicao['cookie']];
    }
}

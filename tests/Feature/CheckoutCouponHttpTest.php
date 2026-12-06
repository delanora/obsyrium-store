<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CouponService;
use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Cupom de desconto no checkout: aplicar, recusar, remover e fechar o pedido.
 *
 * O desconto que vale é o que o servidor calcula no fechamento; a tela só
 * mostra a prévia. Cada pedido com cupom deixa uma linha em
 * `coupon_redemptions`, que é o que alimenta o limite de usos.
 */
final class CheckoutCouponHttpTest extends HttpTestCase
{
    public function testCouponIsAppliedAndShownInTheSummary(): void
    {
        [, $endereco] = $this->scenario();

        $cookie = $this->loginAsCustomer();
        $checkout = $this->page('/checkout', $cookie);

        $aplicado = $this->request('POST', '/checkout/cupom', [
            'code' => 'teste10',
            '_token' => $checkout['csrf'],
        ], [], $cookie);

        $this->assertSame(303, $aplicado['status']);
        $this->assertSame('/checkout', $aplicado['location']);

        $pagina = $this->page('/checkout', $aplicado['cookie']);

        $this->assertSame('Cupom TESTE10 aplicado.', $this->flash($pagina['body']));
        $this->assertStringContainsString('TESTE10', $pagina['body']);
        $this->assertStringContainsString('9,90', $pagina['body']);
        $this->assertIsInt($endereco);
    }

    public function testUnknownCouponIsRefusedAndNothingIsKept(): void
    {
        $this->scenario();

        $cookie = $this->loginAsCustomer();
        $checkout = $this->page('/checkout', $cookie);

        $recusado = $this->request('POST', '/checkout/cupom', [
            'code' => 'NAOEXISTE',
            '_token' => $checkout['csrf'],
        ], [], $cookie);

        $this->assertSame(303, $recusado['status']);

        $pagina = $this->page('/checkout', $recusado['cookie']);

        $this->assertSame('Cupom não encontrado. Confira o código.', $this->flash($pagina['body']));
        $this->assertStringNotContainsString('checkout-discount-value', $pagina['body']);
    }

    public function testPlaceWithCouponStoresTheDiscountAndTheRedemption(): void
    {
        [, $endereco] = $this->scenario();

        $cookie = $this->loginAsCustomer();
        $checkout = $this->page('/checkout', $cookie);

        $aplicado = $this->request('POST', '/checkout/cupom', [
            'code' => 'TESTE10',
            '_token' => $checkout['csrf'],
        ], [], $cookie);

        $checkout = $this->page('/checkout', $aplicado['cookie']);

        $pedido = $this->request('POST', '/checkout', [
            'address_id' => (string) $endereco,
            'checkout_token' => $this->checkoutTokenOf($checkout['body']),
            '_token' => $checkout['csrf'],
        ], [], $aplicado['cookie']);

        $this->assertSame(303, $pedido['status'], $pedido['body']);
        $this->assertSame(1, preg_match('#^/pedido/(OBS-\d{6})/confirmacao$#', $pedido['location'], $achado));

        $linha = $this->pdo->query('SELECT * FROM orders ORDER BY id LIMIT 1')->fetch();

        $this->assertIsArray($linha);
        $this->assertSame('TESTE10', (string) $linha['coupon_code']);
        $this->assertSame(990, (int) $linha['discount_cents']);
        $this->assertSame(
            (int) $linha['subtotal_cents'] - 990 + (int) $linha['shipping_cents'],
            (int) $linha['total_cents']
        );

        $uso = $this->pdo->query('SELECT coupon_id, user_id FROM coupon_redemptions')->fetch();

        $this->assertIsArray($uso);
        $this->assertSame((int) $linha['coupon_id'], (int) $uso['coupon_id']);

        $confirmacao = $this->page('/pedido/' . $achado[1] . '/confirmacao', $aplicado['cookie']);

        $this->assertStringContainsString('Desconto (TESTE10)', $confirmacao['body']);
        $this->assertStringContainsString('− R$ 9,90', $confirmacao['body']);
    }

    public function testCouponThatStopsBeingValidIsDroppedWithoutSwallowingThePendingFlash(): void
    {
        $this->scenario();

        $cookie = $this->loginAsCustomer();
        $checkout = $this->page('/checkout', $cookie);

        $this->request('POST', '/checkout/cupom', [
            'code' => 'TESTE10',
            '_token' => $checkout['csrf'],
        ], [], $cookie);

        $this->pdo->exec("UPDATE coupons SET ends_at = '2020-01-01 00:00:00' WHERE code = 'TESTE10'");

        $pagina = $this->page('/checkout', $cookie);

        // O aviso pendente (no fluxo real, o de boas-vindas do login/cadastro)
        // continua na frente; o cupom vencido sai sem trocar a mensagem.
        $this->assertSame('Cupom TESTE10 aplicado.', $this->flash($pagina['body']));
        $this->assertStringNotContainsString('Cupom expirou', $pagina['body']);
        $this->assertStringNotContainsString('checkout-discount-value', $pagina['body']);

        $seguinte = $this->page('/checkout', $cookie);

        $this->assertStringNotContainsString('flash__message', $seguinte['body']);
        $this->assertStringNotContainsString('checkout-discount-value', $seguinte['body']);
    }

    public function testExpiredCouponIsShownInTheSummaryWhenTheWelcomeFlashIsInFront(): void
    {
        $this->scenario();

        $cookie = $this->loginAsCustomer();
        $checkout = $this->page('/checkout', $cookie);

        $this->request('POST', '/checkout/cupom', [
            'code' => 'TESTE10',
            '_token' => $checkout['csrf'],
        ], [], $cookie);

        // Abre o checkout uma vez para o aviso de "cupom aplicado" sair da
        // frente; o código continua guardado na sessão.
        $checkout = $this->page('/checkout', $cookie);

        $this->pdo->exec("UPDATE coupons SET ends_at = '2020-01-01 00:00:00' WHERE code = 'TESTE10'");

        // O cliente entra de novo na mesma sessão: o aviso de boas-vindas vai
        // ocupar o único slot de flash quando o checkout abrir.
        $novoLogin = $this->request('POST', '/login?compra=1', [
            'email' => 'cliente@obsyrium.test',
            'password' => Fixtures::PASSWORD,
            '_token' => $checkout['csrf'],
        ], [], $cookie);

        $this->assertSame(303, $novoLogin['status'], $novoLogin['body']);
        $this->assertSame('/checkout', $novoLogin['location']);

        $pagina = $this->page('/checkout', $novoLogin['cookie']);

        $this->assertSame('Bem-vindo de volta.', $this->flash($pagina['body']));
        $this->assertStringContainsString(
            'O cupom TESTE10 saiu do pedido. Este cupom expirou.',
            $pagina['body']
        );
        $this->assertStringNotContainsString('checkout-discount-value', $pagina['body']);
    }

    public function testCouponCanBeRemoved(): void
    {
        $this->scenario();

        $cookie = $this->loginAsCustomer();
        $checkout = $this->page('/checkout', $cookie);

        $aplicado = $this->request('POST', '/checkout/cupom', [
            'code' => 'TESTE10',
            '_token' => $checkout['csrf'],
        ], [], $cookie);

        $checkout = $this->page('/checkout', $aplicado['cookie']);

        $removido = $this->request('POST', '/checkout/cupom/remover', [
            '_token' => $checkout['csrf'],
        ], [], $aplicado['cookie']);

        $this->assertSame(303, $removido['status']);

        $pagina = $this->page('/checkout', $removido['cookie']);

        $this->assertSame('Cupom removido.', $this->flash($pagina['body']));
        $this->assertStringNotContainsString('checkout-discount-value', $pagina['body']);
    }

    public function testRepeatedWrongCodesBlockEvenTheValidOne(): void
    {
        $this->scenario();

        $cookie = $this->loginAsCustomer();
        $checkout = $this->page('/checkout', $cookie);

        for ($i = 0; $i < 8; $i++) {
            $this->request('POST', '/checkout/cupom', [
                'code' => 'TENTATIVA' . $i,
                '_token' => $checkout['csrf'],
            ], [], $cookie);
        }

        $bloqueado = $this->request('POST', '/checkout/cupom', [
            'code' => 'TESTE10',
            '_token' => $checkout['csrf'],
        ], [], $cookie);

        $this->assertSame(303, $bloqueado['status']);

        $pagina = $this->page('/checkout', $bloqueado['cookie']);

        $this->assertStringContainsString('Muitas tentativas de cupom.', $this->flash($pagina['body']));
        $this->assertStringNotContainsString('checkout-discount-value', $pagina['body']);
    }

    public function testCouponPostsRequireCsrf(): void
    {
        $this->scenario();

        $cookie = $this->loginAsCustomer();

        $aplicar = $this->request('POST', '/checkout/cupom', ['code' => 'TESTE10'], [], $cookie);
        $remover = $this->request('POST', '/checkout/cupom/remover', [], [], $cookie);

        $this->assertSame(403, $aplicar['status']);
        $this->assertSame(403, $remover['status']);
    }

    public function testCouponChangedBetweenPresentationAndConfirmationIsRejected(): void
    {
        [, $endereco] = $this->scenario();

        $cookie = $this->loginAsCustomer();
        $checkout = $this->page('/checkout', $cookie);

        $aplicado = $this->request('POST', '/checkout/cupom', [
            'code' => 'TESTE10',
            '_token' => $checkout['csrf'],
        ], [], $cookie);

        // A página mostra 10% de desconto e guarda esse valor no retrato.
        $checkout = $this->page('/checkout', $aplicado['cookie']);

        $this->assertStringContainsString('R$ 9,90', $checkout['body']);

        // A loja mudou o cupom para 50% depois que o cliente viu o total.
        $this->pdo->exec("UPDATE coupons SET value = 50 WHERE code = 'TESTE10'");

        $pedido = $this->request('POST', '/checkout', [
            'address_id' => (string) $endereco,
            'checkout_token' => $this->checkoutTokenOf($checkout['body']),
            '_token' => $checkout['csrf'],
        ], [], $aplicado['cookie']);

        $this->assertSame(303, $pedido['status']);
        $this->assertSame('/checkout', $pedido['location']);

        $pagina = $this->page('/checkout', $pedido['cookie']);

        $this->assertStringContainsString(
            'O desconto do pedido mudou desde o checkout. Confira o cupom e finalize de novo.',
            $this->flash($pagina['body'])
        );
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM coupon_redemptions')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn());
        $this->assertSame(10, (int) $this->pdo->query('SELECT quantity FROM stock WHERE variant_id = 1')->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM cart_items')->fetchColumn());
    }

    public function testCouponEqualToWhatWasShownClosesTheOrderWithConsistentTotals(): void
    {
        [, $endereco] = $this->scenario();

        $cookie = $this->loginAsCustomer();
        $checkout = $this->page('/checkout', $cookie);

        $aplicado = $this->request('POST', '/checkout/cupom', [
            'code' => 'TESTE10',
            '_token' => $checkout['csrf'],
        ], [], $cookie);

        $checkout = $this->page('/checkout', $aplicado['cookie']);

        $pedido = $this->request('POST', '/checkout', [
            'address_id' => (string) $endereco,
            'checkout_token' => $this->checkoutTokenOf($checkout['body']),
            '_token' => $checkout['csrf'],
        ], [], $aplicado['cookie']);

        $this->assertSame(303, $pedido['status'], $pedido['body']);

        $linha = $this->pdo->query('SELECT subtotal_cents, discount_cents, shipping_cents, total_cents FROM orders')->fetch();

        $this->assertIsArray($linha);
        $this->assertSame(9900, (int) $linha['subtotal_cents']);
        $this->assertSame(990, (int) $linha['discount_cents']);
        $this->assertSame(0, (int) $linha['shipping_cents']);
        $this->assertSame(8910, (int) $linha['total_cents']);
        $this->assertSame(
            (int) $linha['subtotal_cents'],
            (int) $this->pdo->query('SELECT SUM(line_total_cents) FROM order_items')->fetchColumn()
        );
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function scenario(): array
    {
        $usuario = Fixtures::user($this->pdo);
        $endereco = Fixtures::address($this->pdo, $usuario);
        $variantId = Fixtures::product($this->pdo, 10)['variant_id'];

        Fixtures::cartItem($this->pdo, $usuario, $variantId, 1);

        (new CouponService($this->pdo))->create([
            'code' => 'TESTE10',
            'kind' => 'percent',
            'value' => '10',
        ]);

        return [$usuario, $endereco];
    }
}

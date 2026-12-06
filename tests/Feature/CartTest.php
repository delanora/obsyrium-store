<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Repositories\CartRepository;
use App\Services\CartService;
use App\Services\SessionCartStorage;
use App\Support\Price;
use App\Support\Session;
use Tests\Support\Fixtures;
use Tests\Support\TestCase;

final class CartTest extends TestCase
{
    public function testGuestCannotPassTheLimitPerItem(): void
    {
        $variantId = Fixtures::product($this->pdo, 10)['variant_id'];
        $carrinho = $this->guestCart();

        $this->assertNull($carrinho->add($variantId, CartService::MAX_PER_ITEM));
        $this->assertSame(5, $this->guestQuantity($variantId));

        $this->assertSame(
            'Você já tem 5 no carrinho e o limite é 5 por item.',
            $carrinho->add($variantId, 1)
        );

        $this->assertSame(
            'O limite é de 5 unidades do mesmo item.',
            $carrinho->add($variantId, CartService::MAX_PER_ITEM + 1)
        );
        $this->assertSame(5, $this->guestQuantity($variantId));
    }

    public function testAddRefusesMoreThanAvailableAfterReservations(): void
    {
        $variantId = Fixtures::product($this->pdo, 5)['variant_id'];

        $this->pdo->exec('UPDATE stock SET reserved = 2 WHERE variant_id = 1');

        $carrinho = $this->guestCart();

        $this->assertSame('Restam 3 unidades do tamanho M.', $carrinho->add($variantId, 4));
        $this->assertSame(0, $this->guestQuantity($variantId));

        $this->assertNull($carrinho->add($variantId, 3));
        $this->assertSame(3, $this->guestQuantity($variantId));

        $this->pdo->exec('UPDATE stock SET reserved = 5 WHERE variant_id = 1');

        $this->assertSame('O tamanho M está esgotado.', $carrinho->add($variantId, 1));
        $this->assertSame(3, $this->guestQuantity($variantId));
    }

    public function testUpdateValidatesLimitQuantityAndPresence(): void
    {
        $variantId = Fixtures::product($this->pdo, 10)['variant_id'];
        $outroVariant = Fixtures::product($this->pdo, 10, suffix: '2')['variant_id'];

        $carrinho = $this->guestCart();

        $this->assertSame('Informe uma quantidade válida.', $carrinho->update($variantId, 0));
        $this->assertSame('Este item não está no carrinho.', $carrinho->update($variantId, 1));

        $this->assertNull($carrinho->add($variantId, 2));
        $this->assertSame('O limite é de 5 unidades do mesmo item.', $carrinho->update($variantId, 6));
        $this->assertNull($carrinho->update($variantId, 3));
        $this->assertSame(3, $this->guestQuantity($variantId));

        $this->assertSame('Este item não está no carrinho.', $carrinho->update($outroVariant, 1));
    }

    public function testInactiveProductCannotEnterTheCart(): void
    {
        $variantId = Fixtures::product($this->pdo, 10)['variant_id'];

        $this->pdo->exec('UPDATE products SET is_active = 0');

        $this->assertSame('Este item não está disponível.', $this->guestCart()->add($variantId, 1));
        $this->assertSame(0, $this->guestQuantity($variantId));
    }

    public function testLoggedCustomerCartPersistsInDatabase(): void
    {
        $variantId = Fixtures::product($this->pdo, 10)['variant_id'];
        $usuario = Fixtures::user($this->pdo);

        Session::login($usuario);

        $carrinho = CartService::forCurrentUser($this->pdo);

        $this->assertNull($carrinho->add($variantId, 2));
        $this->assertSame(2, $this->userQuantity($usuario, $variantId));

        $outraSessao = CartService::forCurrentUser($this->pdo);

        $this->assertSame(2, $outraSessao->total());
    }

    public function testGuestCartMergesWithoutLosingOrDuplicatingItems(): void
    {
        $usuario = Fixtures::user($this->pdo);

        $primeiro = Fixtures::product($this->pdo, 10, suffix: '1')['variant_id'];
        $segundo = Fixtures::product($this->pdo, 10, suffix: '2')['variant_id'];
        $terceiro = Fixtures::product($this->pdo, 1, suffix: '3')['variant_id'];

        Session::login($usuario);

        $carrinho = CartService::forCurrentUser($this->pdo);

        $this->assertNull($carrinho->add($primeiro, 2));

        $visitante = new SessionCartStorage();
        $visitante->setQuantity($primeiro, 2);
        $visitante->setQuantity($segundo, 1);
        $visitante->setQuantity($terceiro, 4);

        $this->assertSame(3, $carrinho->mergeGuestCart());

        $this->assertSame(4, $this->userQuantity($usuario, $primeiro));
        $this->assertSame(1, $this->userQuantity($usuario, $segundo));
        $this->assertSame(1, $this->userQuantity($usuario, $terceiro));
        $this->assertSame(1, $this->linhasDoCarrinho($usuario, $primeiro));
        $this->assertSame([], (new SessionCartStorage())->quantities());

        $this->assertSame(0, $carrinho->mergeGuestCart());
        $this->assertSame(4, $this->userQuantity($usuario, $primeiro));

        // O limite também vale na fusão: 4 no banco + 5 do visitante vira 5.
        $visitante->setQuantity($primeiro, 5);
        $this->assertSame(1, $carrinho->mergeGuestCart());
        $this->assertSame(5, $this->userQuantity($usuario, $primeiro));
        $this->assertSame(1, $this->linhasDoCarrinho($usuario, $primeiro));

        // E o estoque disponível manda mais que o limite: 1 no banco + 5,
        // com 8 reservadas de 10, cabe só até 2.
        $this->pdo->exec('UPDATE stock SET reserved = 8 WHERE variant_id = ' . (int) $segundo);
        $visitante->setQuantity($segundo, 5);

        $this->assertSame(1, $carrinho->mergeGuestCart());
        $this->assertSame(2, $this->userQuantity($usuario, $segundo));
    }

    public function testGuestCannotMergeWithoutBeingLoggedIn(): void
    {
        $variantId = Fixtures::product($this->pdo, 10)['variant_id'];
        $visitante = new SessionCartStorage();
        $visitante->setQuantity($variantId, 2);

        $this->assertSame(0, $this->guestCart()->mergeGuestCart());
        $this->assertSame(2, $this->guestQuantity($variantId));
    }

    public function testDisplayedItemsKeepCentsAndAddUpToTheSubtotal(): void
    {
        $primeiro = Fixtures::product($this->pdo, 10, 1999)['variant_id'];
        $segundo = Fixtures::product($this->pdo, 10, 450, true, '2')['variant_id'];

        $carrinho = $this->guestCart();

        $this->assertNull($carrinho->add($primeiro, 2));
        $this->assertNull($carrinho->add($segundo, 3));

        $itens = $carrinho->itemsForDisplay();
        $precos = array_column($itens, 'price');

        $this->assertCount(2, $itens);
        $this->assertContains('R$ 19,99', $precos);
        $this->assertContains('R$ 4,50', $precos);
        $this->assertSame(3998, Price::lineTotal(1999, 2));
        $this->assertSame(5348, Price::subtotal($itens), 'Subtotal das linhas, com centavos, sem arredondar.');
    }

    private function guestCart(): CartService
    {
        return new CartService($this->pdo, new CartRepository($this->pdo), new SessionCartStorage());
    }

    private function guestQuantity(int $variantId): int
    {
        return (new SessionCartStorage())->quantity($variantId);
    }

    private function userQuantity(int $userId, int $variantId): int
    {
        $consulta = $this->pdo->prepare(
            'SELECT COALESCE(ci.quantity, 0)
               FROM carts c
               LEFT JOIN cart_items ci ON ci.cart_id = c.id AND ci.variant_id = :variant
              WHERE c.user_id = :user
              LIMIT 1'
        );

        $consulta->execute([':variant' => $variantId, ':user' => $userId]);

        return (int) $consulta->fetchColumn();
    }

    private function linhasDoCarrinho(int $userId, int $variantId): int
    {
        $consulta = $this->pdo->prepare(
            'SELECT COUNT(*)
               FROM cart_items ci
               INNER JOIN carts c ON c.id = ci.cart_id
              WHERE c.user_id = :user AND ci.variant_id = :variant'
        );

        $consulta->execute([':user' => $userId, ':variant' => $variantId]);

        return (int) $consulta->fetchColumn();
    }
}

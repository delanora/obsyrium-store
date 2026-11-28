<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Repositories\AddressRepository;
use App\Repositories\UserRepository;
use PDO;

/**
 * Dados mínimos para os testes: cliente, administrador, produto com estoque,
 * endereço e item de carrinho.
 */
final class Fixtures
{
    public const PASSWORD = 'SenhaForte1!';

    public static function user(
        PDO $pdo,
        string $email = 'cliente@obsyrium.test',
        bool $active = true,
        string $cpf = '52998224725',
        string $name = 'Cliente Teste'
    ): int {
        $id = (new UserRepository($pdo))->create([
            'name' => $name,
            'cpf' => $cpf,
            'phone' => '11999998888',
            'email' => $email,
            'password' => password_hash(self::PASSWORD, PASSWORD_ARGON2ID),
        ]);

        if (!$active) {
            $pdo->prepare('UPDATE users SET is_active = 0 WHERE id = :id')->execute([':id' => $id]);
        }

        return $id;
    }

    public static function admin(
        PDO $pdo,
        string $email = 'admin@obsyrium.test',
        bool $active = true,
        string $name = 'Felipe Delanora'
    ): int {
        $consulta = $pdo->prepare(
            'INSERT INTO admins (name, email, password, is_active)
             VALUES (:name, :email, :password, :active)'
        );

        $consulta->execute([
            ':name' => $name,
            ':email' => $email,
            ':password' => password_hash(self::PASSWORD, PASSWORD_ARGON2ID),
            ':active' => $active ? 1 : 0,
        ]);

        return (int) $pdo->lastInsertId();
    }

    /**
     * @return array{product_id: int, variant_id: int}
     */
    public static function product(
        PDO $pdo,
        int $stock = 10,
        int $price = 9900,
        bool $active = true,
        string $suffix = '1'
    ): array {
        $pdo->prepare(
            'INSERT INTO categories (name, slug, position) VALUES (:name, :slug, 1)'
        )->execute([':name' => 'Teste ' . $suffix, ':slug' => 'teste-' . $suffix]);

        $categoryId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            'INSERT INTO products (category_id, name, slug, color, price_cents, is_active)
             VALUES (:category, :name, :slug, :cor, :price, :active)'
        )->execute([
            ':category' => $categoryId,
            ':name' => 'Camiseta Teste ' . $suffix,
            ':slug' => 'camiseta-teste-' . $suffix,
            ':cor' => 'Preto',
            ':price' => $price,
            ':active' => $active ? 1 : 0,
        ]);

        $productId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            'INSERT INTO product_variants (product_id, size, sku) VALUES (:product, :size, :sku)'
        )->execute([':product' => $productId, ':size' => 'M', ':sku' => 'TESTE-' . $suffix]);

        $variantId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            'INSERT INTO stock (variant_id, quantity, reserved) VALUES (:variant, :quantity, 0)'
        )->execute([':variant' => $variantId, ':quantity' => $stock]);

        return ['product_id' => $productId, 'variant_id' => $variantId];
    }

    public static function address(PDO $pdo, int $userId): int
    {
        return (new AddressRepository($pdo))->create($userId, [
            'label' => 'Casa',
            'recipient' => 'Cliente Teste',
            'postal_code' => '01001000',
            'street' => 'Rua Teste',
            'number' => '100',
            'complement' => '',
            'district' => 'Centro',
            'city' => 'São Paulo',
            'state' => 'SP',
            'is_default' => true,
        ]);
    }

    public static function cartItem(PDO $pdo, int $userId, int $variantId, int $quantity = 1): void
    {
        $consulta = $pdo->prepare('SELECT id FROM carts WHERE user_id = :user LIMIT 1');
        $consulta->execute([':user' => $userId]);
        $cartId = $consulta->fetchColumn();

        if ($cartId === false) {
            $pdo->prepare('INSERT INTO carts (user_id) VALUES (:user)')->execute([':user' => $userId]);
            $cartId = (int) $pdo->lastInsertId();
        }

        $pdo->prepare(
            'INSERT INTO cart_items (cart_id, variant_id, quantity) VALUES (:cart, :variant, :quantity)'
        )->execute([':cart' => (int) $cartId, ':variant' => $variantId, ':quantity' => $quantity]);
    }
}

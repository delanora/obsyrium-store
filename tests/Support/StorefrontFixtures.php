<?php

declare(strict_types=1);

namespace Tests\Support;

use PDO;

/**
 * Dados da vitrine: categorias com subcategorias, produtos ligados por
 * `product_categories`, tamanhos com saldo, imagens e páginas institucionais.
 *
 * As fixtures antigas criam o mínimo para carrinho e pedido; estas imitam o que
 * o painel grava, para o catálogo ser exercitado do jeito que a loja lê.
 */
final class StorefrontFixtures
{
    public static function category(
        PDO $pdo,
        string $name,
        string $slug,
        ?int $parentId = null,
        bool $active = true,
        int $position = 0
    ): int {
        $pdo->prepare(
            'INSERT INTO categories (parent_id, name, slug, position, is_active)
             VALUES (:parent, :name, :slug, :position, :active)'
        )->execute([
            ':parent' => $parentId,
            ':name' => $name,
            ':slug' => $slug,
            ':position' => $position,
            ':active' => $active ? 1 : 0,
        ]);

        return (int) $pdo->lastInsertId();
    }

    /**
     * @param array{
     *     name: string,
     *     slug: string,
     *     category: int,
     *     price?: int,
     *     compare?: int|null,
     *     color?: string,
     *     material?: string,
     *     description?: string,
     *     active?: bool,
     *     sizes?: array<string, int>,
     *     categories?: list<int>,
     *     createdAt?: string
     * } $dados
     */
    public static function product(PDO $pdo, array $dados): int
    {
        $pdo->prepare(
            'INSERT INTO products (category_id, name, slug, color, material, description, price_cents, compare_price_cents, is_active, created_at)
             VALUES (:category, :name, :slug, :color, :material, :description, :price, :compare, :active, :created)'
        )->execute([
            ':category' => $dados['category'],
            ':name' => $dados['name'],
            ':slug' => $dados['slug'],
            ':color' => $dados['color'] ?? 'Preta',
            ':material' => $dados['material'] ?? 'algodão 100%',
            ':description' => $dados['description'] ?? null,
            ':price' => $dados['price'] ?? 9900,
            ':compare' => $dados['compare'] ?? null,
            ':active' => ($dados['active'] ?? true) ? 1 : 0,
            ':created' => $dados['createdAt'] ?? date('Y-m-d H:i:s'),
        ]);

        $productId = (int) $pdo->lastInsertId();

        $prefixoSku = mb_strtoupper($dados['slug']) . '-';

        $variacao = $pdo->prepare('INSERT INTO product_variants (product_id, size, sku) VALUES (:product, :size, :sku)');
        $estoque = $pdo->prepare('INSERT INTO stock (variant_id, quantity) VALUES (:variant, :quantity)');

        foreach ($dados['sizes'] ?? ['M' => 10] as $tamanho => $quantidade) {
            $variacao->execute([
                ':product' => $productId,
                ':size' => $tamanho,
                ':sku' => $prefixoSku . $tamanho,
            ]);

            $estoque->execute([
                ':variant' => (int) $pdo->lastInsertId(),
                ':quantity' => $quantidade,
            ]);
        }

        self::link($pdo, $productId, [(int) $dados['category'], ...($dados['categories'] ?? [])]);

        return $productId;
    }

    /**
     * Liga o produto às categorias informadas, sem repetir vínculo.
     *
     * @param list<int> $categorias
     */
    public static function link(PDO $pdo, int $productId, array $categorias): void
    {
        $inserir = $pdo->prepare(
            'INSERT IGNORE INTO product_categories (product_id, category_id, position) VALUES (:product, :category, :position)'
        );

        foreach (array_values(array_unique($categorias)) as $posicao => $categoria) {
            $inserir->execute([
                ':product' => $productId,
                ':category' => $categoria,
                ':position' => $posicao,
            ]);
        }
    }

    public static function image(PDO $pdo, int $productId, string $path, string $alt = '', int $position = 0): int
    {
        $pdo->prepare(
            'INSERT INTO product_images (product_id, path, alt, position) VALUES (:product, :path, :alt, :position)'
        )->execute([
            ':product' => $productId,
            ':path' => $path,
            ':alt' => $alt,
            ':position' => $position,
        ]);

        return (int) $pdo->lastInsertId();
    }

    public static function hero(PDO $pdo, string $image, bool $active = true, int $position = 0, string $title = ''): int
    {
        $pdo->prepare(
            'INSERT INTO hero_slides (image, image_alt, title, is_active, position)
             VALUES (:image, :alt, :title, :active, :position)'
        )->execute([
            ':image' => $image,
            ':alt' => 'Foto de teste',
            ':title' => $title,
            ':active' => $active ? 1 : 0,
            ':position' => $position,
        ]);

        return (int) $pdo->lastInsertId();
    }

    public static function page(PDO $pdo, string $slug, string $title, string $intro = '', string $layout = 'blocks'): int
    {
        $pdo->prepare(
            'INSERT INTO pages (slug, eyebrow, title, intro, layout) VALUES (:slug, :eyebrow, :title, :intro, :layout)'
        )->execute([
            ':slug' => $slug,
            ':eyebrow' => 'Teste',
            ':title' => $title,
            ':intro' => $intro,
            ':layout' => $layout,
        ]);

        return (int) $pdo->lastInsertId();
    }

    public static function block(
        PDO $pdo,
        int $pageId,
        string $heading,
        string $body,
        string $linkLabel = '',
        string $linkHref = '',
        int $position = 0
    ): int {
        $pdo->prepare(
            'INSERT INTO page_blocks (page_id, position, heading, body, link_label, link_href)
             VALUES (:page, :position, :heading, :body, :label, :href)'
        )->execute([
            ':page' => $pageId,
            ':position' => $position,
            ':heading' => $heading,
            ':body' => $body,
            ':label' => $linkLabel,
            ':href' => $linkHref,
        ]);

        return (int) $pdo->lastInsertId();
    }
}

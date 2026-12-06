<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Papéis do painel e o que cada um pode fazer.
 *
 * A permissão é por capacidade (`pedidos.gerir`), não por rota: o mapa abaixo
 * liga cada ação do `AdminController` a uma capacidade, e o controller confere
 * isso em `admin()`. Assim uma rota nova sem permissão declarada é negada — o
 * erro aparece no teste de cobertura do mapa, não em produção.
 */
final class AdminRole
{
    public const ADMIN = 'admin';

    public const OPERATOR = 'operador';

    /**
     * @var array<string, string>
     */
    public const LABELS = [
        self::ADMIN => 'Administrador',
        self::OPERATOR => 'Operador',
    ];

    /**
     * @var array<string, list<string>>
     */
    private const GRANTS = [
        'painel.ver' => [self::ADMIN, self::OPERATOR],
        'pedidos.ver' => [self::ADMIN, self::OPERATOR],
        'pedidos.gerir' => [self::ADMIN, self::OPERATOR],
        'estoque.ver' => [self::ADMIN, self::OPERATOR],
        'estoque.gerir' => [self::ADMIN, self::OPERATOR],
        'mensagens.gerir' => [self::ADMIN, self::OPERATOR],
        'clientes.ver' => [self::ADMIN, self::OPERATOR],
        'clientes.gerir' => [self::ADMIN],
        'catalogo.gerir' => [self::ADMIN],
        'conteudo.gerir' => [self::ADMIN],
        'frete.gerir' => [self::ADMIN],
        'loja.gerir' => [self::ADMIN],
        'cupons.gerir' => [self::ADMIN],
        'pagamentos.gerir' => [self::ADMIN],
        'avaliacoes.gerir' => [self::ADMIN, self::OPERATOR],
        'equipe.gerir' => [self::ADMIN],
        'auditoria.ver' => [self::ADMIN],
    ];

    /**
     * Ação pública do `AdminController` => capacidade exigida.
     *
     * @var array<string, string>
     */
    private const ACTION_PERMISSIONS = [
        'dashboard' => 'painel.ver',
        'orders' => 'pedidos.ver',
        'exportOrders' => 'pedidos.ver',
        'pickList' => 'pedidos.ver',
        'shippingLabel' => 'pedidos.ver',
        'order' => 'pedidos.ver',
        'changeStatus' => 'pedidos.gerir',
        'saveTracking' => 'pedidos.gerir',
        'stock' => 'estoque.ver',
        'stockMovements' => 'estoque.ver',
        'saveStock' => 'estoque.gerir',
        'discontinue' => 'estoque.gerir',
        'restore' => 'estoque.gerir',
        'saveProductStock' => 'estoque.gerir',
        'newProduct' => 'catalogo.gerir',
        'createProduct' => 'catalogo.gerir',
        'product' => 'catalogo.gerir',
        'saveProduct' => 'catalogo.gerir',
        'uploadPhoto' => 'catalogo.gerir',
        'updatePhoto' => 'catalogo.gerir',
        'movePhotoUp' => 'catalogo.gerir',
        'movePhotoDown' => 'catalogo.gerir',
        'removePhoto' => 'catalogo.gerir',
        'deleteColor' => 'catalogo.gerir',
        'categories' => 'catalogo.gerir',
        'createCategory' => 'catalogo.gerir',
        'updateCategory' => 'catalogo.gerir',
        'moveCategoryUp' => 'catalogo.gerir',
        'moveCategoryDown' => 'catalogo.gerir',
        'deleteCategory' => 'catalogo.gerir',
        'pages' => 'conteudo.gerir',
        'savePage' => 'conteudo.gerir',
        'addPageBlock' => 'conteudo.gerir',
        'updatePageBlock' => 'conteudo.gerir',
        'removePageBlock' => 'conteudo.gerir',
        'movePageBlockUp' => 'conteudo.gerir',
        'movePageBlockDown' => 'conteudo.gerir',
        'sizeGuide' => 'conteudo.gerir',
        'saveSizeGuide' => 'conteudo.gerir',
        'home' => 'conteudo.gerir',
        'uploadHero' => 'conteudo.gerir',
        'replaceHeroPhoto' => 'conteudo.gerir',
        'saveHero' => 'conteudo.gerir',
        'removeHero' => 'conteudo.gerir',
        'moveHeroUp' => 'conteudo.gerir',
        'moveHeroDown' => 'conteudo.gerir',
        'contact' => 'conteudo.gerir',
        'saveContact' => 'conteudo.gerir',
        'messages' => 'mensagens.gerir',
        'markMessage' => 'mensagens.gerir',
        'trashMessage' => 'mensagens.gerir',
        'restoreMessage' => 'mensagens.gerir',
        'deleteMessage' => 'mensagens.gerir',
        'shipping' => 'frete.gerir',
        'saveShipping' => 'frete.gerir',
        'connectMelhorEnvio' => 'frete.gerir',
        'testMelhorEnvio' => 'frete.gerir',
        'melhorEnvioCallback' => 'frete.gerir',
        'disconnectMelhorEnvio' => 'frete.gerir',
        'store' => 'loja.gerir',
        'saveStore' => 'loja.gerir',
        'customers' => 'clientes.ver',
        'customer' => 'clientes.ver',
        'toggleCustomer' => 'clientes.gerir',
        'team' => 'equipe.gerir',
        'createTeamMember' => 'equipe.gerir',
        'updateTeamRole' => 'equipe.gerir',
        'toggleTeamMember' => 'equipe.gerir',
        'audit' => 'auditoria.ver',
        'account' => 'painel.ver',
        'updatePassword' => 'painel.ver',
        'coupons' => 'cupons.gerir',
        'saveCoupon' => 'cupons.gerir',
        'toggleCoupon' => 'cupons.gerir',
        'reviews' => 'avaliacoes.gerir',
        'approveReview' => 'avaliacoes.gerir',
        'rejectReview' => 'avaliacoes.gerir',
    ];

    public static function allows(string $role, string $permission): bool
    {
        return in_array($role, self::GRANTS[$permission] ?? [], true);
    }

    public static function permissionFor(string $action): ?string
    {
        return self::ACTION_PERMISSIONS[$action] ?? null;
    }

    /**
     * @return array<string, string>
     */
    public static function actionMap(): array
    {
        return self::ACTION_PERMISSIONS;
    }

    public static function isValid(string $role): bool
    {
        return array_key_exists($role, self::LABELS);
    }

    public static function label(string $role): string
    {
        return self::LABELS[$role] ?? $role;
    }
}

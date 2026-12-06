<?php

declare(strict_types=1);

use App\Controllers\AccountController;
use App\Controllers\AdminController;
use App\Controllers\AuthController;
use App\Controllers\CartController;
use App\Controllers\CatalogController;
use App\Controllers\CheckoutController;
use App\Controllers\GoogleAuthController;
use App\Controllers\HomeController;
use App\Controllers\PageController;
use App\Controllers\PasswordResetController;
use App\Controllers\PaymentSettingsController;
use App\Controllers\ProductController;
use App\Controllers\ReviewController;
use App\Controllers\SitemapController;
use App\Routing\Router;

/*
 * Registro das rotas da aplicação.
 *
 * Retorna um callable que recebe o dispatcher; o front controller em
 * public/index.php executa esse callable antes do despacho.
 */

return static function (Router $router): void {
    $router->get('/', [HomeController::class, 'index']);
    $router->get('/catalogo', [CatalogController::class, 'index']);
    $router->get('/categoria/{slug}', [CatalogController::class, 'category']);
    $router->get('/categoria/{categoria}/{sub}', [CatalogController::class, 'subcategory']);
    $router->get('/produto/{slug}', [ProductController::class, 'show']);
    $router->post('/produto/{slug}/avaliacao', [ReviewController::class, 'store']);
    $router->get('/sitemap.xml', [SitemapController::class, 'sitemap']);
    $router->get('/robots.txt', [SitemapController::class, 'robots']);

    $router->get('/sobre', [PageController::class, 'about']);
    $router->post('/ideia', [HomeController::class, 'requestIdea']);

    $router->get('/contato', [PageController::class, 'contact']);
    $router->post('/contato', [PageController::class, 'sendMessage']);

    $router->get('/perguntas-frequentes', [PageController::class, 'faq']);
    $router->get('/entrega', [PageController::class, 'delivery']);
    $router->get('/pagamento', [PageController::class, 'payment']);
    $router->get('/termos', [PageController::class, 'terms']);
    $router->get('/privacidade', [PageController::class, 'privacy']);

    $router->get('/carrinho', [CartController::class, 'show']);

    $router->post('/carrinho/adicionar', [CartController::class, 'add']);
    $router->post('/carrinho/atualizar', [CartController::class, 'update']);
    $router->post('/carrinho/remover', [CartController::class, 'remove']);

    $router->get('/checkout', [CheckoutController::class, 'show']);
    $router->post('/checkout', [CheckoutController::class, 'place']);
    $router->post('/checkout/cupom', [CheckoutController::class, 'applyCoupon']);
    $router->post('/checkout/cupom/remover', [CheckoutController::class, 'removeCoupon']);
    $router->get('/pedido/{number}/confirmacao', [CheckoutController::class, 'confirmation']);

    $router->get('/conta', [AccountController::class, 'show']);
    $router->post('/conta', [AccountController::class, 'saveProfile']);
    $router->post('/conta/email', [AccountController::class, 'saveEmail']);
    $router->post('/conta/senha', [AccountController::class, 'savePassword']);
    $router->post('/conta/dados', [AccountController::class, 'exportData']);
    $router->post('/conta/excluir', [AccountController::class, 'deleteAccount']);

    $router->get('/conta/enderecos', [AccountController::class, 'addresses']);
    $router->post('/conta/enderecos/salvar', [AccountController::class, 'saveAddress']);
    $router->post('/conta/enderecos/remover', [AccountController::class, 'removeAddress']);
    $router->post('/conta/enderecos/padrao', [AccountController::class, 'defaultAddress']);
    $router->get('/conta/enderecos/{id}', [AccountController::class, 'editAddress']);

    $router->get('/conta/compras', [AccountController::class, 'orders']);
    $router->get('/conta/compras/{number}', [AccountController::class, 'order']);
    $router->post('/conta/compras/cancelar', [AccountController::class, 'cancelOrder']);

    $router->get('/cadastro', [AuthController::class, 'showRegister']);
    $router->post('/cadastro', [AuthController::class, 'register']);

    // Conclusão do cadastro pelo Google: só existe depois do consentimento de
    // um e-mail verificado que ainda não tem conta na loja.
    $router->get('/cadastro/google', [AuthController::class, 'showGoogleSignup']);
    $router->post('/cadastro/google', [AuthController::class, 'registerWithGoogle']);
    $router->get('/login', [AuthController::class, 'showLogin']);
    $router->post('/login', [AuthController::class, 'login']);

    // Login com Google (OAuth): só funciona com as credenciais configuradas.
    $router->get('/login/google', [GoogleAuthController::class, 'start']);
    $router->get('/login/google/callback', [GoogleAuthController::class, 'callback']);
    $router->post('/logout', [AuthController::class, 'logout']);

    $router->get('/esqueci-a-senha', [PasswordResetController::class, 'showRequest']);
    $router->post('/esqueci-a-senha', [PasswordResetController::class, 'request']);
    $router->get('/redefinir-senha/{token}', [PasswordResetController::class, 'showReset']);
    $router->post('/redefinir-senha', [PasswordResetController::class, 'reset']);

    $router->get('/admin', [AdminController::class, 'dashboard']);
    $router->get('/admin/login', [AdminController::class, 'showLogin']);
    $router->post('/admin/login', [AdminController::class, 'login']);
    $router->post('/admin/logout', [AdminController::class, 'logout']);
    $router->get('/admin/clientes', [AdminController::class, 'customers']);
    $router->get('/admin/clientes/{id}', [AdminController::class, 'customer']);
    $router->post('/admin/clientes/{id}/situacao', [AdminController::class, 'toggleCustomer']);
    $router->get('/admin/equipe', [AdminController::class, 'team']);
    $router->post('/admin/equipe', [AdminController::class, 'createTeamMember']);
    $router->post('/admin/equipe/{id}/papel', [AdminController::class, 'updateTeamRole']);
    $router->post('/admin/equipe/{id}/situacao', [AdminController::class, 'toggleTeamMember']);
    $router->get('/admin/auditoria', [AdminController::class, 'audit']);

    // Conta de quem está no painel: dados de leitura e troca da própria senha.
    $router->get('/admin/conta', [AdminController::class, 'account']);
    $router->post('/admin/conta/senha', [AdminController::class, 'updatePassword']);

    // Cupons de desconto: lista e cadastro na mesma tela, sem remoção.
    $router->get('/admin/cupons', [AdminController::class, 'coupons']);
    $router->post('/admin/cupons', [AdminController::class, 'saveCoupon']);
    $router->post('/admin/cupons/{id}/situacao', [AdminController::class, 'toggleCoupon']);

    // Moderação das avaliações de produto.
    $router->get('/admin/avaliacoes', [AdminController::class, 'reviews']);
    $router->post('/admin/avaliacoes/{id}/aprovar', [AdminController::class, 'approveReview']);
    $router->post('/admin/avaliacoes/{id}/recusar', [AdminController::class, 'rejectReview']);
    $router->get('/admin/pedidos', [AdminController::class, 'orders']);
    $router->get('/admin/pedidos/exportar', [AdminController::class, 'exportOrders']);
    $router->get('/admin/pedidos/{number}/separacao', [AdminController::class, 'pickList']);
    $router->get('/admin/pedidos/{number}/etiqueta', [AdminController::class, 'shippingLabel']);
    $router->get('/admin/pedidos/{number}', [AdminController::class, 'order']);
    $router->post('/admin/pedidos/{number}/status', [AdminController::class, 'changeStatus']);
    $router->post('/admin/pedidos/{number}/rastreio', [AdminController::class, 'saveTracking']);
    $router->get('/admin/frete', [AdminController::class, 'shipping']);
    $router->post('/admin/frete', [AdminController::class, 'saveShipping']);
    $router->get('/admin/frete/melhor-envio/conectar', [AdminController::class, 'connectMelhorEnvio']);
    $router->get('/admin/frete/melhor-envio/callback', [AdminController::class, 'melhorEnvioCallback']);
    $router->post('/admin/frete/melhor-envio/desconectar', [AdminController::class, 'disconnectMelhorEnvio']);
    $router->post('/admin/frete/melhor-envio/testar', [AdminController::class, 'testMelhorEnvio']);

    // Condições comerciais de pagamento: Pix, cartão e parcelamento anunciados.
    $router->get('/admin/pagamentos', [PaymentSettingsController::class, 'index']);
    $router->post('/admin/pagamentos', [PaymentSettingsController::class, 'save']);

    // Dados oficiais da loja: razão social, documento e endereço do remetente.
    $router->get('/admin/loja', [AdminController::class, 'store']);
    $router->post('/admin/loja', [AdminController::class, 'saveStore']);
    $router->get('/admin/estoque', [AdminController::class, 'stock']);
    $router->get('/admin/estoque/movimentacoes', [AdminController::class, 'stockMovements']);
    $router->post('/admin/estoque/saldo', [AdminController::class, 'saveStock']);
    $router->post('/admin/estoque/fora-de-linha', [AdminController::class, 'discontinue']);
    $router->post('/admin/estoque/voltar', [AdminController::class, 'restore']);
    $router->get('/admin/estoque/novo', [AdminController::class, 'newProduct']);
    $router->post('/admin/estoque/novo', [AdminController::class, 'createProduct']);
    $router->get('/admin/pagina-inicial', [AdminController::class, 'home']);
    $router->post('/admin/pagina-inicial/foto', [AdminController::class, 'uploadHero']);
    $router->post('/admin/pagina-inicial/{id}/foto', [AdminController::class, 'replaceHeroPhoto']);
    $router->post('/admin/pagina-inicial/{id}/subir', [AdminController::class, 'moveHeroUp']);
    $router->post('/admin/pagina-inicial/{id}/descer', [AdminController::class, 'moveHeroDown']);
    $router->post('/admin/pagina-inicial/{id}', [AdminController::class, 'saveHero']);
    $router->post('/admin/pagina-inicial/{id}/remover', [AdminController::class, 'removeHero']);
    $router->get('/admin/contato', [AdminController::class, 'contact']);
    $router->post('/admin/contato', [AdminController::class, 'saveContact']);
    $router->get('/admin/mensagens', [AdminController::class, 'messages']);
    $router->post('/admin/mensagens/ler', [AdminController::class, 'markMessage']);
    $router->post('/admin/mensagens/lixeira', [AdminController::class, 'trashMessage']);
    $router->post('/admin/mensagens/restaurar', [AdminController::class, 'restoreMessage']);
    $router->post('/admin/mensagens/apagar', [AdminController::class, 'deleteMessage']);
    $router->get('/admin/categorias', [AdminController::class, 'categories']);
    $router->post('/admin/categorias', [AdminController::class, 'createCategory']);
    $router->post('/admin/categorias/apagar', [AdminController::class, 'deleteCategory']);
    $router->post('/admin/categorias/{id}/subir', [AdminController::class, 'moveCategoryUp']);
    $router->post('/admin/categorias/{id}/descer', [AdminController::class, 'moveCategoryDown']);
    $router->post('/admin/categorias/{id}', [AdminController::class, 'updateCategory']);
    $router->get('/admin/guia-de-medidas', [AdminController::class, 'sizeGuide']);
    $router->post('/admin/guia-de-medidas', [AdminController::class, 'saveSizeGuide']);
    $router->get('/admin/paginas', [AdminController::class, 'pages']);
    $router->post('/admin/paginas/{id}/blocos', [AdminController::class, 'addPageBlock']);
    $router->post('/admin/paginas/{id}/blocos/{block}/subir', [AdminController::class, 'movePageBlockUp']);
    $router->post('/admin/paginas/{id}/blocos/{block}/descer', [AdminController::class, 'movePageBlockDown']);
    $router->post('/admin/paginas/{id}/blocos/{block}/remover', [AdminController::class, 'removePageBlock']);
    $router->post('/admin/paginas/{id}/blocos/{block}', [AdminController::class, 'updatePageBlock']);
    $router->post('/admin/paginas/{id}', [AdminController::class, 'savePage']);
    $router->get('/admin/estoque/produto/{id}', [AdminController::class, 'product']);
    $router->post('/admin/estoque/produto/{id}', [AdminController::class, 'saveProduct']);
    $router->post('/admin/estoque/produto/{id}/saldo', [AdminController::class, 'saveProductStock']);
    $router->post('/admin/estoque/produto/{id}/foto', [AdminController::class, 'uploadPhoto']);
    $router->post('/admin/estoque/produto/{id}/foto/remover', [AdminController::class, 'removePhoto']);
    $router->post('/admin/estoque/produto/{id}/foto/{image}/subir', [AdminController::class, 'movePhotoUp']);
    $router->post('/admin/estoque/produto/{id}/foto/{image}/descer', [AdminController::class, 'movePhotoDown']);
    $router->post('/admin/estoque/produto/{id}/foto/{image}', [AdminController::class, 'updatePhoto']);
    $router->post('/admin/estoque/novo/cor/apagar', [AdminController::class, 'deleteColor']);
    $router->post('/admin/estoque/produto/{id}/cor/apagar', [AdminController::class, 'deleteColor']);
};

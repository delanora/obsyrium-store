<?php

declare(strict_types=1);

use App\Support\AdminRole;
use App\Support\Csrf;

/*
 * Layout do painel: barra no topo (marca e saída) e navegação lateral agrupada
 * por área — vendas, catálogo, conteúdo, operação e conta. Cada item tem ícone
 * e o grupo ativo fica destacado.
 *
 * No celular a lateral vira uma gaveta: o botão "Menu" abre, o fundo escuro ou
 * o "Fechar" fecha. A gaveta é um checkbox escondido, então funciona sem
 * JavaScript; no desktop ela fica sempre visível.
 *
 * @var string $content Caminho da view de conteúdo.
 * @var string|null $title Título do documento.
 * @var array<string, mixed>|null $adminAtual
 * @var string $adminAba 'dashboard', 'pedidos', 'estoque', 'categorias', 'contato' ou 'mensagens'
 * @var int $adminMensagensNaoLidas Quantidade exibida ao lado da aba Mensagens
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

// Cada arquivo estático entra na página com a data de modificação na URL: mudou
// o arquivo, muda o endereço e o navegador não fica com CSS/JS velho no cache.
$asset = static function (string $caminho): string {
    $arquivo = dirname(__DIR__, 3) . '/public' . $caminho;
    $versao = is_file($arquivo) ? (string) filemtime($arquivo) : '';

    return $caminho . ($versao !== '' ? '?v=' . $versao : '');
};

$flash = App\Support\Session::takeFlash();

$adminAba = $adminAba ?? 'dashboard';
$adminMensagensNaoLidas = (int) ($adminMensagensNaoLidas ?? 0);

$papel = (string) ($adminAtual['role'] ?? AdminRole::ADMIN);

// Ícones de traço, no mesmo desenho em todos os itens: o menu fica mais fácil
// de varrer do que uma lista de palavras em maiúsculas.
$adminIcones = [
	'dashboard' => '<rect x="3" y="3" width="7" height="9" rx="1.2"/><rect x="14" y="3" width="7" height="5" rx="1.2"/><rect x="14" y="12" width="7" height="9" rx="1.2"/><rect x="3" y="16" width="7" height="5" rx="1.2"/>',
	'home' => '<path d="M4 10.5 12 4l8 6.5"/><path d="M6 9.5V20h12V9.5"/><path d="M10 20v-5h4v5"/>',
	'pedidos' => '<path d="M3.5 7.5 12 3l8.5 4.5v9L12 21l-8.5-4.5z"/><path d="M3.5 7.5 12 12l8.5-4.5"/><path d="M12 12v9"/>',
	'clientes' => '<circle cx="9" cy="8" r="3.2"/><path d="M3.5 20c0-3 2.5-5 5.5-5s5.5 2 5.5 5"/><path d="M16 5.5a3 3 0 0 1 0 5.5"/><path d="M17.5 15.2c2 .5 3.5 2.2 3.5 4.8"/>',
	'frete' => '<path d="M3 6.5h10v9H3z"/><path d="M13 10h4l3 3v2.5h-7z"/><circle cx="7" cy="18" r="1.6"/><circle cx="17" cy="18" r="1.6"/>',
	'loja' => '<path d="M4 10v10h16V10"/><path d="M3 10 4.8 4h14.4L21 10"/><path d="M9 20v-6h6v6"/>',
	'estoque' => '<path d="m12 3 8.5 4.5L12 12 3.5 7.5 12 3Z"/><path d="m3.5 12 8.5 4.5 8.5-4.5"/><path d="m3.5 16.5 8.5 4.5 8.5-4.5"/>',
	'categorias' => '<path d="M3.5 7.5a2 2 0 0 1 2-2h4l2 2.5h7a2 2 0 0 1 2 2V18a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2z"/>',
	'paginas' => '<path d="M6 3.5h7l5 5V20.5H6z"/><path d="M13 3.5v5h5"/>',
	'medidas' => '<path d="m4 15.5 11.5-11.5 4.5 4.5L8.5 20 4 15.5Z"/><path d="m8 12 2 2"/><path d="m11 9 2 2"/><path d="m14 6 2 2"/>',
	'contato' => '<circle cx="12" cy="12" r="3.5"/><path d="M15.5 12v1.5a2.5 2.5 0 0 0 5 0V12a8.5 8.5 0 1 0-3.3 6.8"/>',
	'mensagens' => '<path d="M3.5 12.5 6 5h12l2.5 7.5V20h-17z"/><path d="M3.5 12.5h4l1.5 2.5h6l1.5-2.5h4"/>',
	'equipe' => '<path d="M12 3.5 19 6v6c0 4-3 7-7 8.5-4-1.5-7-4.5-7-8.5V6z"/><circle cx="12" cy="10.5" r="2"/><path d="M8.8 16c.6-1.6 1.8-2.4 3.2-2.4s2.6.8 3.2 2.4"/>',
	'auditoria' => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
	'cupons' => '<path d="M3.5 8.5V6h17v2.5a3 3 0 0 0 0 6V17h-17v-2.5a3 3 0 0 0 0-6Z"/><path d="M9 6v11" stroke-dasharray="2 2"/>',
	'pagamentos' => '<rect x="2.5" y="5" width="19" height="14" rx="2.5"/><path d="M2.5 9.5h19"/><path d="M6 15h4"/>',
	'avaliacoes' => '<path d="m12 3.5 2.7 5.5 6 .9-4.3 4.2 1 6-5.4-2.8-5.4 2.8 1-6L3.3 9.9l6-.9z"/>',
	'conta' => '<circle cx="12" cy="8" r="3.5"/><path d="M5 20c0-3.5 3-6 7-6s7 2.5 7 6"/>',
];

// A ordem dos grupos é a ordem do menu; o que não existe no papel do usuário
// já sai no array_filter abaixo.
$adminItens = [
	'dashboard' => ['rotulo' => 'Dashboard', 'href' => '/admin', 'permissao' => 'painel.ver', 'grupo' => 'Visão geral', 'icone' => 'dashboard'],
	'pedidos' => ['rotulo' => 'Pedidos', 'href' => '/admin/pedidos', 'permissao' => 'pedidos.ver', 'grupo' => 'Vendas', 'icone' => 'pedidos'],
	'clientes' => ['rotulo' => 'Clientes', 'href' => '/admin/clientes', 'permissao' => 'clientes.ver', 'grupo' => 'Vendas', 'icone' => 'clientes'],
	'cupons' => ['rotulo' => 'Cupons', 'href' => '/admin/cupons', 'permissao' => 'cupons.gerir', 'grupo' => 'Vendas', 'icone' => 'cupons'],
	'avaliacoes' => ['rotulo' => 'Avaliações', 'href' => '/admin/avaliacoes', 'permissao' => 'avaliacoes.gerir', 'grupo' => 'Vendas', 'icone' => 'avaliacoes'],
	'estoque' => ['rotulo' => 'Estoque', 'href' => '/admin/estoque', 'permissao' => 'estoque.ver', 'grupo' => 'Catálogo', 'icone' => 'estoque'],
	'categorias' => ['rotulo' => 'Categorias', 'href' => '/admin/categorias', 'permissao' => 'catalogo.gerir', 'grupo' => 'Catálogo', 'icone' => 'categorias'],
	'medidas' => ['rotulo' => 'Guia de medidas', 'href' => '/admin/guia-de-medidas', 'permissao' => 'conteudo.gerir', 'grupo' => 'Catálogo', 'icone' => 'medidas'],
	'home' => ['rotulo' => 'Página inicial', 'href' => '/admin/pagina-inicial', 'permissao' => 'conteudo.gerir', 'grupo' => 'Conteúdo', 'icone' => 'home'],
	'paginas' => ['rotulo' => 'Páginas', 'href' => '/admin/paginas', 'permissao' => 'conteudo.gerir', 'grupo' => 'Conteúdo', 'icone' => 'paginas'],
	'contato' => ['rotulo' => 'Contato', 'href' => '/admin/contato', 'permissao' => 'conteudo.gerir', 'grupo' => 'Conteúdo', 'icone' => 'contato'],
	'mensagens' => ['rotulo' => 'Mensagens', 'href' => '/admin/mensagens', 'permissao' => 'mensagens.gerir', 'grupo' => 'Conteúdo', 'icone' => 'mensagens'],
	'frete' => ['rotulo' => 'Frete', 'href' => '/admin/frete', 'permissao' => 'frete.gerir', 'grupo' => 'Operação', 'icone' => 'frete'],
	'pagamentos' => ['rotulo' => 'Pagamentos', 'href' => '/admin/pagamentos', 'permissao' => 'pagamentos.gerir', 'grupo' => 'Operação', 'icone' => 'pagamentos'],
	'loja' => ['rotulo' => 'Loja', 'href' => '/admin/loja', 'permissao' => 'loja.gerir', 'grupo' => 'Operação', 'icone' => 'loja'],
	'equipe' => ['rotulo' => 'Equipe', 'href' => '/admin/equipe', 'permissao' => 'equipe.gerir', 'grupo' => 'Operação', 'icone' => 'equipe'],
	'auditoria' => ['rotulo' => 'Auditoria', 'href' => '/admin/auditoria', 'permissao' => 'auditoria.ver', 'grupo' => 'Operação', 'icone' => 'auditoria'],
	'conta' => ['rotulo' => 'Minha conta', 'href' => '/admin/conta', 'permissao' => 'painel.ver', 'grupo' => 'Conta', 'icone' => 'conta'],
];

// Só aparece o que o papel da conta pode abrir: a permissão é a mesma que o
// controller confere, então esconder o link é conveniência, não a proteção.
$adminItens = array_filter(
	$adminItens,
	static fn (array $item): bool => AdminRole::allows($papel, (string) $item['permissao'])
);

$adminGrupos = [];

foreach ($adminItens as $chave => $item) {
	$adminGrupos[(string) $item['grupo']][$chave] = $item;
}
?><!DOCTYPE html>
<html lang="pt-BR">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?= $escape($title ?? 'Administração Obsyrium') ?></title>
	<meta name="robots" content="noindex, nofollow">
	<link rel="icon" href="/favicon.ico" sizes="any">
	<link rel="icon" type="image/png" sizes="32x32" href="/assets/images/favicon-32.png">
	<link rel="icon" type="image/png" sizes="16x16" href="/assets/images/favicon-16.png">
	<link rel="apple-touch-icon" href="/assets/images/apple-touch-icon.png">
	<link rel="stylesheet" href="<?= $asset('/assets/css/tokens.css') ?>">
	<link rel="stylesheet" href="<?= $asset('/assets/css/base.css') ?>">
	<link rel="stylesheet" href="<?= $asset('/assets/css/components.css') ?>">
	<link rel="stylesheet" href="<?= $asset('/assets/css/admin.css') ?>">
</head>
<body class="admin-body">
	<div class="admin-shell">
		<?php if ($adminAtual !== null): ?>
			<?php // A gaveta do celular é um checkbox: abre e fecha sem depender de JavaScript. ?>
			<input
				class="admin-menu__toggle"
				type="checkbox"
				id="admin-menu-toggle"
				aria-label="Abrir o menu do painel"
				autocomplete="off"
			>
		<?php endif; ?>

		<header class="admin-bar">
			<?php if ($adminAtual !== null): ?>
				<label class="admin-menu__button" for="admin-menu-toggle">
					<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16"/><path d="M4 12h16"/><path d="M4 17h16"/></svg>
					<span>Menu</span>
				</label>
			<?php endif; ?>

			<a class="admin-bar__brand" href="/admin">Obsyrium <span>Admin</span></a>

			<?php if ($adminAtual !== null): ?>
				<div class="admin-bar__user">
					<span class="admin-bar__name"><?= $escape((string) $adminAtual['name']) ?><?= $papel !== AdminRole::ADMIN ? ' · ' . $escape(AdminRole::label($papel)) : '' ?></span>

					<form action="/admin/logout" method="post">
						<?= Csrf::field() ?>
						<button class="admin-bar__out" type="submit">Sair</button>
					</form>
				</div>
			<?php endif; ?>
		</header>

		<?php if ($adminAtual !== null): ?>
			<label class="admin-menu__backdrop" for="admin-menu-toggle" aria-hidden="true"></label>

			<aside class="admin-side" id="admin-side">
				<div class="admin-side__head">
					<p class="admin-side__title">Menu</p>
					<label class="admin-side__close" for="admin-menu-toggle">
						Fechar
						<span aria-hidden="true">×</span>
					</label>
				</div>

				<nav class="admin-nav" aria-label="Seções do painel">
					<?php foreach ($adminGrupos as $grupo => $itens): ?>
						<div class="admin-nav__group">
							<p class="admin-nav__label"><?= $escape($grupo) ?></p>

							<?php foreach ($itens as $chave => $item): ?>
								<a class="admin-nav__link" href="<?= $escape($item['href']) ?>"<?= $adminAba === $chave ? ' aria-current="page"' : '' ?>>
									<svg class="admin-nav__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?= $adminIcones[$item['icone']] ?></svg>
									<span class="admin-nav__text"><?= $escape($item['rotulo']) ?></span>
									<?php if ($chave === 'mensagens' && $adminMensagensNaoLidas > 0): ?><span class="admin-nav__count"><?= $adminMensagensNaoLidas ?></span><?php endif; ?>
								</a>
							<?php endforeach; ?>
						</div>
					<?php endforeach; ?>
				</nav>

				<a class="admin-side__shop" href="/" rel="noopener">
					Ver loja
					<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 4h6v6"/><path d="M20 4 11 13"/><path d="M18 14v6H4V6h6"/></svg>
				</a>
			</aside>
		<?php endif; ?>

		<main class="admin-main" id="conteudo">
			<?php require __DIR__ . '/../partials/flash.php'; ?>

			<?php require $content; ?>
		</main>

		<script src="<?= $asset('/assets/js/flash.js') ?>" defer></script>
		<script src="<?= $asset('/assets/js/admin.js') ?>" defer></script>
	</div>
</body>
</html>

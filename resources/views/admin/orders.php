<?php

declare(strict_types=1);

use App\Services\OrderService;

/*
 * Lista de pedidos do painel: busca por número, cliente ou e-mail, filtro por
 * período e por situação, numa página de 25.
 *
 * Os filtros vivem na query string e são repetidos nos links das abas e da
 * paginação, para que trocar de página ou de situação não perca a busca. O
 * serviço devolve os valores já normalizados — data inválida volta vazia — e é
 * deles que o formulário se preenche.
 *
 * @var array<string, mixed> $adminPedidos
 * @var string $adminFiltro
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$pagina = (int) $adminPedidos['pagina'];
$filtros = [
	'status' => (string) $adminPedidos['status'],
	'q' => (string) $adminPedidos['busca'],
	'de' => (string) $adminPedidos['de'],
	'ate' => (string) $adminPedidos['ate'],
];

$comFiltro = $filtros['status'] !== '' || $filtros['q'] !== '' || $filtros['de'] !== '' || $filtros['ate'] !== '';

$link = static function (array $extra) use ($filtros): string {
	$parametros = array_filter(
		array_merge($filtros, $extra),
		static fn (mixed $valor): bool => $valor !== null && $valor !== ''
	);

	return $parametros === [] ? '/admin/pedidos' : '/admin/pedidos?' . http_build_query($parametros);
};

$linkStatus = static fn (string $chave): string => $link(['status' => $chave]);
$linkPagina = static fn (int $numero): string => $link(['pagina' => $numero === 1 ? null : $numero]);

// O CSV leva os mesmos filtros, mas sem paginação: baixa o que a busca achou.
$linkExportacao = '/admin/pedidos/exportar' . ($comFiltro
	? '?' . http_build_query(array_filter($filtros, static fn (string $valor): bool => $valor !== ''))
	: '');

// Números da paginação: até 7 páginas aparecem todas; acima disso entra
// primeira, atual, última e vizinhas, com reticências no lugar do resto.
$paginasVisiveis = [];

if ((int) $adminPedidos['paginas'] <= 7) {
	$paginasVisiveis = range(1, (int) $adminPedidos['paginas']);
} else {
	$paginasVisiveis = [1];

	if ($pagina > 3) {
		$paginasVisiveis[] = null;
	}

	for ($numero = max(2, $pagina - 1); $numero <= min((int) $adminPedidos['paginas'] - 1, $pagina + 1); $numero++) {
		$paginasVisiveis[] = $numero;
	}

	if ($pagina < (int) $adminPedidos['paginas'] - 2) {
		$paginasVisiveis[] = null;
	}

	$paginasVisiveis[] = (int) $adminPedidos['paginas'];
}
?>
<header class="admin-head">
	<div>
		<p class="admin-head__eyebrow">Vendas</p>
		<h1 class="admin-head__title">Pedidos</h1>
		<p class="admin-head__text">Busque por número, cliente ou e-mail e filtre por período e situação. Abra um pedido para mudar a situação — cancelar devolve as peças ao estoque.</p>
	</div>
</header>

<form class="admin-orders__filters" method="get" action="/admin/pedidos" role="search">
	<?php if ($filtros['status'] !== ''): ?>
		<input type="hidden" name="status" value="<?= $escape($filtros['status']) ?>">
	<?php endif; ?>

	<div class="field">
		<label class="field__label" for="pedidos-busca">Buscar</label>
		<input class="field__input" id="pedidos-busca" name="q" type="search" maxlength="80" autocomplete="off" placeholder="OBS-000042, nome ou e-mail" value="<?= $escape($filtros['q']) ?>">
	</div>

	<div class="field">
		<label class="field__label" for="pedidos-de">De</label>
		<input class="field__input" id="pedidos-de" name="de" type="date" value="<?= $escape($filtros['de']) ?>">
	</div>

	<div class="field">
		<label class="field__label" for="pedidos-ate">Até</label>
		<input class="field__input" id="pedidos-ate" name="ate" type="date" value="<?= $escape($filtros['ate']) ?>">
	</div>

	<p class="admin-orders__actions">
		<button class="button" type="submit">Filtrar</button>
		<?php if ($comFiltro): ?>
			<a class="admin-link-button" href="/admin/pedidos">Limpar</a>
		<?php endif; ?>
		<a class="admin-link-button" href="<?= $escape($linkExportacao) ?>">Exportar CSV</a>
	</p>
</form>

<nav class="admin-filters" aria-label="Filtrar por situação">
	<a class="admin-filter<?= $adminFiltro === '' ? ' admin-filter--ativo' : '' ?>" href="<?= $escape($linkStatus('')) ?>"<?= $adminFiltro === '' ? ' aria-current="true"' : '' ?>>Todos</a>

	<?php foreach (OrderService::STATUS_LABELS as $chave => $rotulo): ?>
		<a class="admin-filter<?= $adminFiltro === $chave ? ' admin-filter--ativo' : '' ?>" href="<?= $escape($linkStatus($chave)) ?>"<?= $adminFiltro === $chave ? ' aria-current="true"' : '' ?>><?= $escape($rotulo) ?></a>
	<?php endforeach; ?>
</nav>

<?php if ($adminPedidos['itens'] === []): ?>
	<?php
	$vazio = [
		'titulo' => $comFiltro ? 'Nenhum pedido com esses filtros' : 'Nenhum pedido ainda',
		'texto' => $comFiltro ? 'Tire um filtro ou amplie o período para ver mais pedidos.' : 'Assim que a primeira compra for feita, o pedido aparece aqui.',
		'acao' => $comFiltro ? ['rotulo' => 'Limpar filtros', 'href' => '/admin/pedidos'] : null,
		'icone' => $comFiltro ? 'busca' : 'caixa',
	];
	require __DIR__ . '/../partials/admin-empty.php';
	?>
<?php else: ?>
	<div class="admin-table-wrap admin-table-wrap--cards">
		<table class="admin-table admin-table--pedidos">
			<thead>
				<tr>
					<th scope="col">Pedido</th>
					<th scope="col">Cliente</th>
					<th scope="col">Data</th>
					<th scope="col">Peças</th>
					<th scope="col">Total</th>
					<th scope="col">Situação</th>
					<th scope="col"><span class="admin-visually-hidden">Abrir</span></th>
				</tr>
			</thead>

			<tbody>
				<?php foreach ($adminPedidos['itens'] as $pedido): ?>
					<tr>
						<td class="admin-table__number">
							<a href="/admin/pedidos/<?= $escape((string) $pedido['number']) ?>"><?= $escape((string) $pedido['number']) ?></a>
						</td>
						<td>
							<?= $escape((string) $pedido['customer']['name']) ?>
							<span class="admin-table__meta"><?= $escape((string) $pedido['customer']['email']) ?></span>
						</td>
						<td class="admin-table__muted"><?= $escape((string) $pedido['date']) ?></td>
						<td class="admin-table__muted"><?= (int) $pedido['pieces'] ?></td>
						<td class="admin-table__total"><?= $escape((string) $pedido['total']) ?></td>
						<td>
							<span class="admin-status admin-status--<?= $escape((string) $pedido['status']) ?>"><?= $escape((string) $pedido['status_label']) ?></span>
						</td>
						<td>
							<a class="admin-table__open" href="/admin/pedidos/<?= $escape((string) $pedido['number']) ?>">Abrir</a>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>

	<nav class="admin-pagination" aria-label="Paginação dos pedidos">
		<p class="admin-pagination__info">
			Mostrando <?= (int) $adminPedidos['inicio'] ?>–<?= (int) $adminPedidos['fim'] ?> de <?= (int) $adminPedidos['total'] ?> pedido<?= (int) $adminPedidos['total'] === 1 ? '' : 's' ?>
		</p>

		<?php if ((int) $adminPedidos['paginas'] > 1): ?>
			<ul class="admin-pagination__list">
				<li>
					<?php if ($pagina > 1): ?>
						<a class="admin-pagination__link" href="<?= $escape($linkPagina($pagina - 1)) ?>" rel="prev">Anterior</a>
					<?php else: ?>
						<span class="admin-pagination__link admin-pagination__link--off">Anterior</span>
					<?php endif; ?>
				</li>

				<?php foreach ($paginasVisiveis as $numero): ?>
					<li>
						<?php if ($numero === null): ?>
							<span class="admin-pagination__gap" aria-hidden="true">…</span>
						<?php elseif ($numero === $pagina): ?>
							<span class="admin-pagination__link admin-pagination__link--atual" aria-current="page"><?= $numero ?></span>
						<?php else: ?>
							<a class="admin-pagination__link" href="<?= $escape($linkPagina($numero)) ?>"><?= $numero ?></a>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>

				<li>
					<?php if ($pagina < (int) $adminPedidos['paginas']): ?>
						<a class="admin-pagination__link" href="<?= $escape($linkPagina($pagina + 1)) ?>" rel="next">Próxima</a>
					<?php else: ?>
						<span class="admin-pagination__link admin-pagination__link--off">Próxima</span>
					<?php endif; ?>
				</li>
			</ul>
		<?php endif; ?>
	</nav>
<?php endif; ?>

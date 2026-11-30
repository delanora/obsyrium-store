<?php

declare(strict_types=1);

/*
 * Lista de clientes: busca por nome ou e-mail, com pedidos e total gasto por
 * pessoa. Conta excluída pelo cliente aparece como tal, sem botão de ação.
 *
 * @var array<string, mixed> $adminClientes
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$dinheiro = static fn (int $centavos): string => 'R$ ' . number_format($centavos / 100, 2, ',', '.');
$data = static fn (string $valor): string => $valor !== '' ? date('d/m/Y', strtotime($valor)) : '—';

$pagina = (int) $adminClientes['pagina'];
$busca = (string) $adminClientes['busca'];

$link = static function (array $extra) use ($busca): string {
	$parametros = array_filter(
		array_merge(['q' => $busca], $extra),
		static fn (mixed $valor): bool => $valor !== null && $valor !== ''
	);

	return $parametros === [] ? '/admin/clientes' : '/admin/clientes?' . http_build_query($parametros);
};
?><header class="admin-head">
	<div>
		<p class="admin-head__eyebrow">Vendas</p>
		<h1 class="admin-head__title">Clientes</h1>
		<p class="admin-head__text">Busque por nome ou e-mail. A ficha mostra pedidos, endereços e situação da conta — CPF e telefone aparecem mascarados.</p>
	</div>
</header>

<form class="admin-orders__filters admin-orders__filters--simples" method="get" action="/admin/clientes" role="search">
	<div class="field">
		<label class="field__label" for="clientes-busca">Buscar</label>
		<input class="field__input" id="clientes-busca" name="q" type="search" maxlength="80" autocomplete="off" placeholder="Nome ou e-mail" value="<?= $escape($busca) ?>">
	</div>

	<p class="admin-orders__actions">
		<button class="button" type="submit">Buscar</button>
		<?php if ($busca !== ''): ?>
			<a class="admin-link-button" href="/admin/clientes">Limpar</a>
		<?php endif; ?>
	</p>
</form>

<?php if ($adminClientes['itens'] === []): ?>
	<?php
	$vazio = [
		'titulo' => $busca !== '' ? 'Nenhum cliente encontrado' : 'Nenhum cliente cadastrado ainda',
		'texto' => $busca !== '' ? 'Tente outro nome, e-mail ou CPF.' : 'Quem criar conta na loja aparece nesta lista.',
		'acao' => $busca !== '' ? ['rotulo' => 'Limpar busca', 'href' => '/admin/clientes'] : null,
		'icone' => $busca !== '' ? 'busca' : 'gente',
	];
	require __DIR__ . '/../partials/admin-empty.php';
	?>
<?php else: ?>
	<div class="admin-table-wrap admin-table-wrap--cards">
		<table class="admin-table admin-table--clientes">
			<thead>
				<tr>
					<th scope="col">Cliente</th>
					<th scope="col">Pedidos</th>
					<th scope="col">Total</th>
					<th scope="col">Cliente desde</th>
					<th scope="col">Situação</th>
					<th scope="col"><span class="admin-visually-hidden">Abrir</span></th>
				</tr>
			</thead>

			<tbody>
				<?php foreach ($adminClientes['itens'] as $cliente): ?>
					<tr>
						<td>
							<?= $escape((string) $cliente['name']) ?>
							<span class="admin-table__meta"><?= $escape((string) $cliente['email']) ?></span>
						</td>
						<td class="admin-table__muted"><?= (int) $cliente['orders_count'] ?></td>
						<td class="admin-table__total"><?= $escape($dinheiro((int) $cliente['total_cents'])) ?></td>
						<td class="admin-table__muted"><?= $escape($data((string) $cliente['created_at'])) ?></td>
						<td class="admin-table__muted">
							<?php if ($cliente['deleted_at'] !== null): ?>
								Conta excluída
							<?php else: ?>
								<?= $cliente['is_active'] ? 'Ativo' : 'Desativado' ?>
							<?php endif; ?>
						</td>
						<td>
							<a class="admin-table__open" href="/admin/clientes/<?= (int) $cliente['id'] ?>">Abrir</a>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>

	<nav class="admin-pagination" aria-label="Paginação dos clientes">
		<p class="admin-pagination__info">
			Mostrando <?= (int) $adminClientes['inicio'] ?>–<?= (int) $adminClientes['fim'] ?> de <?= (int) $adminClientes['total'] ?> cliente<?= (int) $adminClientes['total'] === 1 ? '' : 's' ?>
		</p>

		<?php if ((int) $adminClientes['paginas'] > 1): ?>
			<ul class="admin-pagination__list">
				<li>
					<?php if ($pagina > 1): ?>
						<a class="admin-pagination__link" href="<?= $escape($link(['pagina' => $pagina - 1])) ?>" rel="prev">Anterior</a>
					<?php else: ?>
						<span class="admin-pagination__link admin-pagination__link--off">Anterior</span>
					<?php endif; ?>
				</li>
				<li>
					<span class="admin-pagination__link admin-pagination__link--atual" aria-current="page"><?= $pagina ?> de <?= (int) $adminClientes['paginas'] ?></span>
				</li>
				<li>
					<?php if ($pagina < (int) $adminClientes['paginas']): ?>
						<a class="admin-pagination__link" href="<?= $escape($link(['pagina' => $pagina + 1])) ?>" rel="next">Próxima</a>
					<?php else: ?>
						<span class="admin-pagination__link admin-pagination__link--off">Próxima</span>
					<?php endif; ?>
				</li>
			</ul>
		<?php endif; ?>
	</nav>
<?php endif; ?>

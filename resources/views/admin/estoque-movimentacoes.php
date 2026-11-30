<?php

declare(strict_types=1);

use App\Repositories\StockMovementRepository;

/*
 * Histórico do estoque: cada venda, cancelamento e ajuste manual com a
 * quantidade, o saldo que ficou, o motivo, o responsável e a data.
 *
 * @var array{
 *     itens: list<array<string, mixed>>,
 *     total: int,
 *     pagina: int,
 *     paginas: int,
 *     inicio: int,
 *     fim: int
 * } $adminMovimentos
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$tipos = [
    StockMovementRepository::SALE => 'Venda',
    StockMovementRepository::CANCELLATION => 'Cancelamento',
    StockMovementRepository::ADJUSTMENT => 'Ajuste',
];

$pagina = (int) $adminMovimentos['pagina'];
$paginas = (int) $adminMovimentos['paginas'];

$linkDaPagina = static fn (int $numero): string => '/admin/estoque/movimentacoes?' . http_build_query(['pagina' => $numero]);
?>
<header class="admin-head admin-head--row">
	<div>
		<p class="admin-head__eyebrow">Catálogo</p>
		<h1 class="admin-head__title">Movimentações de estoque</h1>
		<p class="admin-head__text">Vendas, cancelamentos e ajustes manuais, do mais novo para o mais antigo, com a quantidade, o motivo, quem mexeu e quando.</p>
	</div>

	<p class="admin-head__actions">
		<a class="admin-link-button" href="/admin/estoque">Voltar ao estoque</a>
	</p>
</header>

<?php if ($adminMovimentos['itens'] === []): ?>
	<?php
	$vazio = [
		'titulo' => 'Nenhuma movimentação registrada',
		'texto' => 'Vendas, cancelamentos e ajustes de saldo aparecem aqui, com autor e data.',
		'icone' => 'caixa',
	];
	require __DIR__ . '/../partials/admin-empty.php';
	?>
<?php else: ?>
	<div class="admin-table-wrap">
		<table class="admin-table admin-table--movimentos">
			<thead>
				<tr>
					<th scope="col">Data</th>
					<th scope="col">Produto</th>
					<th scope="col">Movimento</th>
					<th scope="col">Qtd.</th>
					<th scope="col">Saldo</th>
					<th scope="col">Motivo</th>
					<th scope="col">Responsável</th>
					<th scope="col">Pedido</th>
				</tr>
			</thead>

			<tbody>
				<?php foreach ($adminMovimentos['itens'] as $movimento): ?>
					<?php
					$tipo = (string) $movimento['type'];
					$delta = (int) $movimento['delta'];
					$responsavel = match ((string) $movimento['actor']) {
						'loja' => (string) $movimento['actor_name'] !== '' ? (string) $movimento['actor_name'] : 'Loja',
						'cliente' => 'Cliente',
						default => 'Sistema',
					};
					?>
					<tr>
						<td class="admin-table__muted"><?= $escape(date('d/m/Y H:i', (int) strtotime((string) $movimento['date']))) ?></td>
						<td>
							<?= $escape((string) $movimento['product']) ?>
							<span class="admin-table__muted"> · <?= $escape((string) $movimento['size']) ?> (<?= $escape((string) $movimento['sku']) ?>)</span>
						</td>
						<td>
							<span class="admin-status admin-status--mov-<?= $escape($tipo) ?>"><?= $escape($tipos[$tipo] ?? $tipo) ?></span>
						</td>
						<td class="stock-history__delta stock-history__delta--<?= $delta > 0 ? 'in' : 'out' ?>">
							<?= $delta > 0 ? '+' : '−' ?><?= abs($delta) ?>
						</td>
						<td class="admin-table__muted"><?= (int) $movimento['balance'] ?></td>
						<td class="stock-history__reason"><?= $escape((string) $movimento['reason'] !== '' ? (string) $movimento['reason'] : '—') ?></td>
						<td><?= $escape($responsavel) ?></td>
						<td>
							<?php if ((string) $movimento['order_number'] !== ''): ?>
								<a class="stock-history__order" href="/admin/pedidos/<?= $escape(rawurlencode((string) $movimento['order_number'])) ?>"><?= $escape((string) $movimento['order_number']) ?></a>
							<?php else: ?>
								<span class="admin-table__muted">—</span>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>

	<nav class="admin-pagination" aria-label="Paginação das movimentações">
		<p class="admin-pagination__info">
			Mostrando <?= (int) $adminMovimentos['inicio'] ?>–<?= (int) $adminMovimentos['fim'] ?> de <?= (int) $adminMovimentos['total'] ?>
		</p>

		<?php if ($paginas > 1): ?>
			<ul class="admin-pagination__list">
				<li>
					<?php if ($pagina > 1): ?>
						<a class="admin-pagination__link" href="<?= $escape($linkDaPagina($pagina - 1)) ?>" rel="prev">Anterior</a>
					<?php else: ?>
						<span class="admin-pagination__link admin-pagination__link--off">Anterior</span>
					<?php endif; ?>
				</li>
				<li>
					<?php if ($pagina < $paginas): ?>
						<a class="admin-pagination__link" href="<?= $escape($linkDaPagina($pagina + 1)) ?>" rel="next">Próxima</a>
					<?php else: ?>
						<span class="admin-pagination__link admin-pagination__link--off">Próxima</span>
					<?php endif; ?>
				</li>
			</ul>
		<?php endif; ?>
	</nav>
<?php endif; ?>

<?php

declare(strict_types=1);

use App\Services\ReviewService;
use App\Support\Csrf;

/*
 * Moderação das avaliações de produto.
 *
 * Cada linha mostra a nota, o comentário e quem escreveu. Aprovar coloca a
 * avaliação na página do produto; recusar mantém o registro no banco, fora da
 * vitrine. O filtro padrão é "pendente" — é o que precisa de decisão.
 *
 * @var list<array<string, mixed>> $adminAvaliacoes
 * @var string $adminAvaliacaoFiltro
 * @var array<string, int> $adminAvaliacaoContagem
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$abas = [
	['chave' => '', 'rotulo' => 'Todas'],
	['chave' => ReviewService::PENDING, 'rotulo' => 'Pendentes'],
	['chave' => ReviewService::APPROVED, 'rotulo' => 'Aprovadas'],
	['chave' => ReviewService::REJECTED, 'rotulo' => 'Recusadas'],
];
?><p class="admin-crumb">
	<a href="/admin">Painel</a>
	<span aria-hidden="true">/</span>
	<span aria-current="page">Avaliações</span>
</p>

<header class="admin-head admin-head--row">
	<div>
		<p class="admin-head__eyebrow">Vendas</p>
		<h1 class="admin-head__title">Avaliações</h1>
		<p class="admin-head__text">Comentários enviados pelos clientes. Só as aprovadas aparecem na página do produto.</p>
	</div>
</header>

<nav class="admin-tabs" aria-label="Filtrar avaliações">
	<?php foreach ($abas as $aba): ?>
		<?php $total = $aba['chave'] === '' ? (int) ($adminAvaliacaoContagem['todas'] ?? 0) : (int) ($adminAvaliacaoContagem[$aba['chave']] ?? 0); ?>

		<a
			class="admin-tab<?= $adminAvaliacaoFiltro === $aba['chave'] ? ' admin-tab--ativo' : '' ?>"
			href="/admin/avaliacoes<?= $aba['chave'] === '' ? '' : '?status=' . $escape($aba['chave']) ?>"
			<?= $adminAvaliacaoFiltro === $aba['chave'] ? 'aria-current="page"' : '' ?>
		>
			<?= $escape($aba['rotulo']) ?>
			<span class="admin-tab__count"><?= $total ?></span>
		</a>
	<?php endforeach; ?>
</nav>

<section class="admin-panel" aria-labelledby="avaliacoes-lista">
	<h2 class="admin-panel__title" id="avaliacoes-lista">Avaliações</h2>

	<?php if ($adminAvaliacoes === []): ?>
		<?php
		$vazio = [
			'titulo' => 'Nenhuma avaliação neste filtro',
			'texto' => 'Troque a aba acima para ver as demais — as pendentes são as que esperam decisão.',
			'icone' => 'estrela',
		];
		require __DIR__ . '/../partials/admin-empty.php';
		?>
	<?php else: ?>
		<div class="admin-table-wrap">
			<table class="admin-table">
				<thead>
					<tr>
						<th scope="col">Produto</th>
						<th scope="col">Cliente</th>
						<th scope="col">Nota</th>
						<th scope="col">Comentário</th>
						<th scope="col">Data</th>
						<th scope="col">Situação</th>
						<th scope="col"><span class="visually-hidden">Ações</span></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ($adminAvaliacoes as $avaliacao): ?>
						<tr>
							<td>
								<a href="/produto/<?= $escape(rawurlencode((string) $avaliacao['product_slug'])) ?>">
									<?= $escape((string) $avaliacao['product_name']) ?>
								</a>
							</td>
							<td>
								<?= $escape((string) $avaliacao['customer']) ?><br>
								<span class="admin-note"><?= $escape((string) $avaliacao['customer_email']) ?></span>
							</td>
							<?php $nota = max(0, min(5, (int) $avaliacao['rating'])); ?>
							<td>
								<span class="admin-stars" role="img" aria-label="Nota <?= $nota ?> de 5">
									<?= str_repeat('★', $nota) ?><span class="admin-stars__off"><?= str_repeat('★', 5 - $nota) ?></span>
								</span>
							</td>
							<td><?= nl2br($escape((string) $avaliacao['comment'])) ?></td>
							<td><?= $escape((string) $avaliacao['date']) ?></td>
							<td>
								<span class="admin-status admin-status--avaliacao-<?= $escape((string) $avaliacao['status']) ?>"><?= $escape((string) $avaliacao['status_label']) ?></span>
							</td>
							<td>
								<div class="admin-actions">
								<?php if ($avaliacao['status'] !== ReviewService::APPROVED): ?>
									<form method="post" action="/admin/avaliacoes/<?= (int) $avaliacao['id'] ?>/aprovar">
										<?= Csrf::field() ?>
										<button class="admin-link-button" type="submit">Aprovar</button>
									</form>
								<?php endif; ?>

								<?php if ($avaliacao['status'] !== ReviewService::REJECTED): ?>
									<form method="post" action="/admin/avaliacoes/<?= (int) $avaliacao['id'] ?>/recusar">
										<?= Csrf::field() ?>
										<button class="admin-link-button" type="submit">Recusar</button>
									</form>
								<?php endif; ?>
								</div>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	<?php endif; ?>
</section>

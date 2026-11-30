<?php

declare(strict_types=1);

use App\Services\AuditService;

/*
 * Auditoria: o que a equipe mudou, com autor, hora, IP e descrição. O filtro
 * por tipo de ação vive na query string.
 *
 * @var array<string, mixed> $adminAuditoria
 * @var list<array{chave: string, rotulo: string}> $adminAcoes
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$quando = static fn (string $valor): string => $valor !== '' ? date('d/m/Y H:i', strtotime($valor)) : '—';

$pagina = (int) $adminAuditoria['pagina'];
$acao = (string) $adminAuditoria['acao'];

$link = static function (array $extra) use ($acao): string {
	$parametros = array_filter(
		array_merge(['acao' => $acao], $extra),
		static fn (mixed $valor): bool => $valor !== null && $valor !== ''
	);

	return $parametros === [] ? '/admin/auditoria' : '/admin/auditoria?' . http_build_query($parametros);
};
?><header class="admin-head">
	<div>
		<p class="admin-head__eyebrow">Operação</p>
		<h1 class="admin-head__title">Auditoria</h1>
		<p class="admin-head__text">Toda mudança feita pelo painel fica registrada com autor, horário, IP e descrição. O histórico é só de acréscimo.</p>
	</div>
</header>

<?php if ($adminAcoes !== []): ?>
	<nav class="admin-filters" aria-label="Filtrar por tipo de ação">
		<a class="admin-filter<?= $acao === '' ? ' admin-filter--ativo' : '' ?>" href="/admin/auditoria"<?= $acao === '' ? ' aria-current="true"' : '' ?>>Tudo</a>

		<?php foreach ($adminAcoes as $tipo): ?>
			<a class="admin-filter<?= $acao === $tipo['chave'] ? ' admin-filter--ativo' : '' ?>" href="<?= $escape($link(['acao' => $tipo['chave']])) ?>"<?= $acao === $tipo['chave'] ? ' aria-current="true"' : '' ?>><?= $escape($tipo['rotulo']) ?></a>
		<?php endforeach; ?>
	</nav>
<?php endif; ?>

<?php if ($adminAuditoria['itens'] === []): ?>
	<?php
	$vazio = [
		'titulo' => $acao !== '' ? 'Nada registrado neste tipo de ação' : 'Nenhuma ação registrada ainda',
		'texto' => 'Mudanças de situação, ajustes de estoque e edições do painel aparecem aqui, com autor e data.',
		'icone' => 'caixa',
	];
	require __DIR__ . '/../partials/admin-empty.php';
	?>
<?php else: ?>
	<div class="admin-table-wrap admin-table-wrap--cards">
		<table class="admin-table">
			<thead>
				<tr>
					<th scope="col">Quando</th>
					<th scope="col">Quem</th>
					<th scope="col">Ação</th>
					<th scope="col">Descrição</th>
					<th scope="col">IP</th>
				</tr>
			</thead>

			<tbody>
				<?php foreach ($adminAuditoria['itens'] as $registro): ?>
					<tr>
						<td class="admin-table__muted"><?= $escape($quando((string) $registro['created_at'])) ?></td>
						<td>
							<?= $escape((string) $registro['admin_email']) ?>
							<span class="admin-table__meta">#<?= (int) ($registro['admin_id'] ?? 0) ?></span>
						</td>
						<td class="admin-table__muted"><?= $escape(AuditService::LABELS[$registro['action']] ?? (string) $registro['action']) ?></td>
						<td><?= $escape((string) $registro['description']) ?></td>
						<td class="admin-table__muted"><?= $escape((string) $registro['ip']) ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>

	<nav class="admin-pagination" aria-label="Paginação da auditoria">
		<p class="admin-pagination__info">
			Mostrando <?= (int) $adminAuditoria['inicio'] ?>–<?= (int) $adminAuditoria['fim'] ?> de <?= (int) $adminAuditoria['total'] ?> registro<?= (int) $adminAuditoria['total'] === 1 ? '' : 's' ?>
		</p>

		<?php if ((int) $adminAuditoria['paginas'] > 1): ?>
			<ul class="admin-pagination__list">
				<li>
					<?php if ($pagina > 1): ?>
						<a class="admin-pagination__link" href="<?= $escape($link(['pagina' => $pagina - 1])) ?>" rel="prev">Anterior</a>
					<?php else: ?>
						<span class="admin-pagination__link admin-pagination__link--off">Anterior</span>
					<?php endif; ?>
				</li>
				<li>
					<span class="admin-pagination__link admin-pagination__link--atual" aria-current="page"><?= $pagina ?> de <?= (int) $adminAuditoria['paginas'] ?></span>
				</li>
				<li>
					<?php if ($pagina < (int) $adminAuditoria['paginas']): ?>
						<a class="admin-pagination__link" href="<?= $escape($link(['pagina' => $pagina + 1])) ?>" rel="next">Próxima</a>
					<?php else: ?>
						<span class="admin-pagination__link admin-pagination__link--off">Próxima</span>
					<?php endif; ?>
				</li>
			</ul>
		<?php endif; ?>
	</nav>
<?php endif; ?>

<?php

declare(strict_types=1);

use App\Support\AdminRole;
use App\Support\Csrf;

/*
 * Ficha do cliente: contato (CPF e telefone mascarados), números, endereços e
 * os últimos pedidos. Desativar a conta derruba a sessão do cliente na próxima
 * requisição; nada é apagado.
 *
 * @var array<string, mixed> $adminCliente
 * @var array<string, mixed> $adminAtual
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$dinheiro = static fn (int $centavos): string => 'R$ ' . number_format($centavos / 100, 2, ',', '.');
$data = static fn (string $valor): string => $valor !== '' ? date('d/m/Y', strtotime($valor)) : '—';

$podeGerir = AdminRole::allows((string) ($adminAtual['role'] ?? AdminRole::ADMIN), 'clientes.gerir');
$excluida = $adminCliente['deleted_at'] !== null;
?><header class="admin-head admin-head--row">
	<div>
		<p class="admin-head__eyebrow"><a class="admin-crumb" href="/admin/clientes">Clientes</a></p>
		<h1 class="admin-head__title"><?= $escape((string) $adminCliente['name']) ?></h1>
		<p class="admin-head__text"><?= $escape((string) $adminCliente['email']) ?></p>
	</div>

	<p class="admin-head__actions">
		<a class="admin-link-button" href="mailto:<?= $escape((string) $adminCliente['email']) ?>">Enviar e-mail</a>
	</p>
</header>

<section class="admin-stats" aria-label="Resumo do cliente">
	<article class="admin-stat">
		<p class="admin-stat__label">Pedidos</p>
		<p class="admin-stat__value"><?= (int) $adminCliente['orders_count'] ?></p>
	</article>
	<article class="admin-stat">
		<p class="admin-stat__label">Total comprado</p>
		<p class="admin-stat__value"><?= $escape($dinheiro((int) $adminCliente['total_cents'])) ?></p>
	</article>
	<article class="admin-stat">
		<p class="admin-stat__label">Cliente desde</p>
		<p class="admin-stat__value"><?= $escape($data((string) $adminCliente['created_at'])) ?></p>
	</article>
	<article class="admin-stat">
		<p class="admin-stat__label">Último acesso</p>
		<p class="admin-stat__value"><?= $escape($data((string) ($adminCliente['last_login_at'] ?? ''))) ?></p>
	</article>
</section>

<section class="admin-panel">
	<h2 class="admin-panel__title">Contato</h2>

	<dl class="admin-pairs">
		<div class="admin-pairs__row">
			<dt>E-mail</dt>
			<dd><?= $escape((string) $adminCliente['email']) ?></dd>
		</div>
		<div class="admin-pairs__row">
			<dt>CPF</dt>
			<dd><?= $adminCliente['cpf'] !== '' ? $escape((string) $adminCliente['cpf']) : '—' ?></dd>
		</div>
		<div class="admin-pairs__row">
			<dt>Telefone</dt>
			<dd><?= $adminCliente['phone'] !== '' ? $escape((string) $adminCliente['phone']) : '—' ?></dd>
		</div>
		<div class="admin-pairs__row">
			<dt>Situação</dt>
			<dd>
				<?php if ($excluida): ?>
					Conta excluída pelo cliente
				<?php else: ?>
					<?= $adminCliente['is_active'] ? 'Ativa' : 'Desativada' ?>
				<?php endif; ?>
			</dd>
		</div>
	</dl>

	<?php if (!$excluida): ?>
		<?php if ($podeGerir): ?>
			<form class="admin-actions" method="post" action="/admin/clientes/<?= (int) $adminCliente['id'] ?>/situacao">
				<?= Csrf::field() ?>
				<input type="hidden" name="is_active" value="<?= $adminCliente['is_active'] ? '0' : '1' ?>">
				<button class="admin-link-button<?= $adminCliente['is_active'] ? ' admin-link-button--danger' : '' ?>" type="submit">
					<?= $adminCliente['is_active'] ? 'Desativar conta' : 'Reativar conta' ?>
				</button>
			</form>
			<p class="admin-note">Desativar impede o login e encerra a sessão atual do cliente. Os pedidos continuam preservados.</p>
		<?php else: ?>
			<p class="admin-note">Seu papel só consulta clientes; desativar conta é ação de administrador.</p>
		<?php endif; ?>
	<?php endif; ?>
</section>

<section class="admin-panel">
	<h2 class="admin-panel__title">Endereços</h2>

	<?php if ($adminCliente['addresses'] === []): ?>
		<?php
		$vazio = [
			'titulo' => 'Nenhum endereço cadastrado',
			'texto' => 'O cliente cadastra o endereço na própria conta, na hora do checkout.',
			'icone' => 'caixa',
		];
		require __DIR__ . '/../partials/admin-empty.php';
		?>
	<?php else: ?>
		<ul class="admin-items">
			<?php foreach ($adminCliente['addresses'] as $endereco): ?>
				<li class="admin-item">
					<p class="admin-item__title"><?= $escape((string) $endereco['label']) ?><?= $endereco['is_default'] ? ' · principal' : '' ?></p>
					<p class="admin-item__text">
						<?= $escape((string) $endereco['recipient']) ?> ·
						<?= $escape((string) $endereco['street']) ?>, <?= $escape((string) $endereco['number']) ?>
						<?= $endereco['complement'] !== '' ? ' — ' . $escape((string) $endereco['complement']) : '' ?>
					</p>
					<p class="admin-item__text"><?= $escape((string) $endereco['district']) ?> · <?= $escape((string) $endereco['city']) ?>/<?= $escape((string) $endereco['state']) ?> · CEP <?= $escape((string) $endereco['postal_code']) ?></p>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</section>

<section class="admin-panel">
	<h2 class="admin-panel__title">Pedidos</h2>

	<?php if ($adminCliente['orders'] === []): ?>
		<?php
		$vazio = [
			'titulo' => 'Este cliente ainda não comprou',
			'texto' => 'Quando o primeiro pedido for feito, ele aparece aqui com situação e total.',
			'icone' => 'caixa',
		];
		require __DIR__ . '/../partials/admin-empty.php';
		?>
	<?php else: ?>
		<div class="admin-table-wrap">
			<table class="admin-table">
				<thead>
					<tr>
						<th scope="col">Pedido</th>
						<th scope="col">Data</th>
						<th scope="col">Peças</th>
						<th scope="col">Total</th>
						<th scope="col">Situação</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ($adminCliente['orders'] as $pedido): ?>
						<tr>
							<td class="admin-table__number">
								<a href="/admin/pedidos/<?= $escape((string) $pedido['number']) ?>"><?= $escape((string) $pedido['number']) ?></a>
							</td>
							<td class="admin-table__muted"><?= $escape($data((string) $pedido['created_at'])) ?></td>
							<td class="admin-table__muted"><?= (int) $pedido['pieces'] ?></td>
							<td class="admin-table__total"><?= $escape($dinheiro((int) $pedido['total_cents'])) ?></td>
							<td>
								<span class="admin-status admin-status--<?= $escape((string) $pedido['status']) ?>"><?= $escape((string) $pedido['status_label']) ?></span>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	<?php endif; ?>
</section>

<?php

declare(strict_types=1);

use App\Support\AdminRole;
use App\Support\Csrf;

/*
 * Equipe do painel: criar acesso, trocar papel e ativar/desativar conta.
 *
 * O próprio administrador não vê os controles da própria linha: o servidor
 * recusa de qualquer forma, mas o botão não precisa existir.
 *
 * @var list<array<string, mixed>> $adminEquipe
 * @var array<string, string> $adminErros
 * @var array<string, string> $adminValores
 * @var array<string, mixed> $adminAtual
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$erro = static fn (string $campo): string => isset($adminErros[$campo])
	? '<p class="field__error">' . $escape($adminErros[$campo]) . '</p>'
	: '';

$meuId = (int) ($adminAtual['id'] ?? 0);
$data = static fn (string $valor): string => $valor !== '' ? date('d/m/Y H:i', strtotime($valor)) : '—';
?><header class="admin-head">
	<div>
		<p class="admin-head__eyebrow">Operação</p>
		<h1 class="admin-head__title">Equipe</h1>
		<p class="admin-head__text">Administrador abre tudo. Operador cuida de pedidos, estoque, mensagens e da leitura de clientes.</p>
	</div>
</header>

<section class="admin-panel">
	<h2 class="admin-panel__title">Quem tem acesso</h2>

	<div class="admin-table-wrap admin-table-wrap--cards">
		<table class="admin-table admin-table--equipe">
			<thead>
				<tr>
					<th scope="col">Pessoa</th>
					<th scope="col" class="admin-table__only-wide">Papel</th>
					<th scope="col" class="admin-table__only-wide">Último acesso</th>
					<th scope="col">Situação</th>
					<th scope="col"><span class="admin-visually-hidden">Ações</span></th>
				</tr>
			</thead>

			<tbody>
				<?php foreach ($adminEquipe as $membro): ?>
					<tr>
						<td>
							<?= $escape((string) $membro['name']) ?><?= (int) $membro['id'] === $meuId ? ' (você)' : '' ?>
							<span class="admin-table__meta"><?= $escape((string) $membro['email']) ?></span>
						</td>
						<td class="admin-table__muted admin-table__only-wide"><?= $escape(AdminRole::label((string) $membro['role'])) ?></td>
						<td class="admin-table__muted admin-table__only-wide"><?= $escape($data((string) ($membro['last_login_at'] ?? ''))) ?></td>
						<td class="admin-table__muted"><?= $membro['is_active'] ? 'Ativo' : 'Desativado' ?></td>
						<td class="admin-team__acoes">
							<?php if ((int) $membro['id'] !== $meuId): ?>
								<form class="admin-actions" method="post" action="/admin/equipe/<?= (int) $membro['id'] ?>/papel">
									<?= Csrf::field() ?>
									<label class="admin-visually-hidden" for="papel-<?= (int) $membro['id'] ?>">Papel de <?= $escape((string) $membro['name']) ?></label>
									<select class="field__input" id="papel-<?= (int) $membro['id'] ?>" name="role">
										<?php foreach (AdminRole::LABELS as $chave => $rotulo): ?>
											<option value="<?= $escape($chave) ?>"<?= $membro['role'] === $chave ? ' selected' : '' ?>><?= $escape($rotulo) ?></option>
										<?php endforeach; ?>
									</select>
									<button class="admin-link-button" type="submit">Salvar papel</button>
								</form>

								<form class="admin-actions" method="post" action="/admin/equipe/<?= (int) $membro['id'] ?>/situacao">
									<?= Csrf::field() ?>
									<button class="admin-link-button<?= $membro['is_active'] ? ' admin-link-button--danger' : '' ?>" type="submit">
										<?= $membro['is_active'] ? 'Desativar' : 'Reativar' ?>
									</button>
								</form>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
</section>

<section class="admin-panel">
	<h2 class="admin-panel__title">Novo acesso</h2>

	<form class="admin-form" method="post" action="/admin/equipe" novalidate>
		<?= Csrf::field() ?>

		<div class="admin-field-row">
			<div class="field">
				<label class="field__label" for="equipe-nome">Nome</label>
				<input class="field__input" id="equipe-nome" name="name" type="text" maxlength="120" required value="<?= $escape((string) ($adminValores['name'] ?? '')) ?>">
				<?= $erro('name') ?>
			</div>

			<div class="field">
				<label class="field__label" for="equipe-email">E-mail</label>
				<input class="field__input" id="equipe-email" name="email" type="email" maxlength="190" required value="<?= $escape((string) ($adminValores['email'] ?? '')) ?>">
				<?= $erro('email') ?>
			</div>
		</div>

		<div class="admin-field-row">
			<div class="field">
				<label class="field__label" for="equipe-papel">Papel</label>
				<select class="field__input" id="equipe-papel" name="role">
					<?php foreach (AdminRole::LABELS as $chave => $rotulo): ?>
						<option value="<?= $escape($chave) ?>"<?= ($adminValores['role'] ?? AdminRole::OPERATOR) === $chave ? ' selected' : '' ?>><?= $escape($rotulo) ?></option>
					<?php endforeach; ?>
				</select>
				<?= $erro('role') ?>
			</div>

			<div class="field">
				<label class="field__label" for="equipe-senha">Senha</label>
				<input class="field__input" id="equipe-senha" name="password" type="password" minlength="8" autocomplete="new-password" required>
				<?= $erro('password') ?>
			</div>

			<div class="field">
				<label class="field__label" for="equipe-senha-2">Repita a senha</label>
				<input class="field__input" id="equipe-senha-2" name="password_confirmation" type="password" minlength="8" autocomplete="new-password" required>
				<?= $erro('password_confirmation') ?>
			</div>
		</div>

		<p class="admin-note">A senha é gravada como hash. Quem entra com esta conta vê só as seções do papel escolhido.</p>

		<p class="admin-actions">
			<button class="button" type="submit">Criar acesso</button>
		</p>
	</form>
</section>

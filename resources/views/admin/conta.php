<?php

declare(strict_types=1);

use App\Support\AdminRole;
use App\Support\Csrf;

/*
 * Minha conta: quem está no painel e a troca da própria senha.
 *
 * A senha atual é exigida mesmo com a sessão aberta — é o que trava alguém que
 * encontrou o navegador destravado. O nome, o e-mail e o papel não são
 * editáveis aqui: mudar papel é assunto da aba Equipe, e trocar e-mail de
 * acesso ainda não é permitido no painel.
 *
 * @var array<string, mixed> $adminAtual
 * @var list<string> $adminErros
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
?><p class="admin-crumb">
	<a href="/admin">Painel</a>
	<span aria-hidden="true">/</span>
	<span aria-current="page">Minha conta</span>
</p>

<header class="admin-head admin-head--row">
	<div>
		<p class="admin-head__eyebrow">Painel</p>
		<h1 class="admin-head__title">Minha conta</h1>
		<p class="admin-head__text">Seus dados de acesso e a troca da senha do painel.</p>
	</div>
</header>

<?php if ($adminErros !== []): ?>
	<div class="admin-alert" role="alert">
		<p class="admin-alert__title">Não deu para trocar a senha:</p>
		<ul class="admin-alert__list">
			<?php foreach ($adminErros as $erro): ?>
				<li><?= $escape($erro) ?></li>
			<?php endforeach; ?>
		</ul>
	</div>
<?php endif; ?>

<section class="admin-panel" aria-labelledby="conta-dados">
	<h2 class="admin-panel__title" id="conta-dados">Acesso</h2>

	<div class="admin-frete__regras">
		<div class="field">
			<p class="field__label">Nome</p>
			<p class="admin-note"><?= $escape((string) ($adminAtual['name'] ?? '')) ?></p>
		</div>

		<div class="field">
			<p class="field__label">E-mail</p>
			<p class="admin-note"><?= $escape((string) ($adminAtual['email'] ?? '')) ?></p>
		</div>

		<div class="field">
			<p class="field__label">Papel</p>
			<p class="admin-note"><?= $escape(AdminRole::label((string) ($adminAtual['role'] ?? AdminRole::ADMIN))) ?></p>
		</div>
	</div>

	<p class="admin-note">
		O papel e o acesso da equipe são alterados em <a href="/admin/equipe">Equipe</a>.
		A verificação em duas etapas ainda não existe no painel.
	</p>
</section>

<form class="admin-frete" method="post" action="/admin/conta/senha">
	<?= Csrf::field() ?>

	<section class="admin-panel" aria-labelledby="conta-senha">
		<h2 class="admin-panel__title" id="conta-senha">Trocar senha</h2>

		<div class="admin-frete__regras">
			<div class="field">
				<label class="field__label" for="current-password">Senha atual</label>
				<input
					class="field__input"
					id="current-password"
					name="current_password"
					type="password"
					autocomplete="current-password"
					required
				>
			</div>

			<div class="field">
				<label class="field__label" for="new-password">Senha nova</label>
				<input
					class="field__input"
					id="new-password"
					name="password"
					type="password"
					autocomplete="new-password"
					minlength="8"
					required
				>
				<p class="field__hint">Ao menos 8 caracteres, diferente da senha atual.</p>
			</div>

			<div class="field">
				<label class="field__label" for="password-confirmation">Repita a senha nova</label>
				<input
					class="field__input"
					id="password-confirmation"
					name="password_confirmation"
					type="password"
					autocomplete="new-password"
					minlength="8"
					required
				>
			</div>
		</div>
	</section>

	<p class="admin-frete__salvar">
		<button class="button" type="submit">Trocar senha</button>
	</p>
</form>

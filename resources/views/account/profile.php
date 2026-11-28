<?php

declare(strict_types=1);

use App\Support\Csrf;

/*
 * Aba "Meus dados" do perfil do cliente.
 *
 * Três blocos independentes, cada um com o próprio formulário e token CSRF:
 * nome/telefone, e-mail de acesso e senha. Toda troca de e-mail ou senha pede
 * a senha atual, conferida no AccountService. O CPF continua só de leitura e
 * chega mascarado do controller.
 *
 * Os campos de senha nunca voltam preenchidos, nem quando a validação falha.
 *
 * @var array<string, mixed> $contaUsuario
 * @var string $contaAba
 * @var string $contaCpf
 * @var string $contaTelefone
 * @var array<string, string> $errors
 * @var array<string, mixed> $old
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$valor = static fn (string $campo, string $padrao = ''): string => $escape((string) ($old[$campo] ?? $padrao));
$primeiroNome = explode(' ', trim((string) $contaUsuario['name']))[0];
$erroExclusao = isset($errors['delete_account']) || isset($errors['delete_password']) || isset($errors['confirmation']);
?>
<section class="account">
	<div class="container account__inner">
		<header class="account__header">
			<p class="account__eyebrow">Minha conta</p>
			<h1 class="account__title">Meus dados</h1>
			<p class="account__text">Olá, <?= $escape($primeiroNome) ?>. Confira seus dados de contato e mantenha o e-mail de acesso e a senha atualizados.</p>
		</header>

		<div class="account__layout">
			<?php require __DIR__ . '/../partials/account-nav.php'; ?>

			<div class="account__panel">
				<section class="account__section">
					<h2 class="account__section-title">Dados de contato</h2>

					<form class="account__form" method="post" action="/conta" novalidate>
						<?= Csrf::field() ?>

						<div class="field">
							<label class="field__label" for="name">Nome completo</label>
							<input class="field__input" id="name" name="name" type="text" autocomplete="name" required value="<?= $valor('name', (string) $contaUsuario['name']) ?>">
							<?php if (isset($errors['name'])): ?>
								<p class="field__error"><?= $escape($errors['name']) ?></p>
							<?php endif; ?>
						</div>

						<div class="field">
							<label class="field__label" for="phone">Telefone</label>
							<input class="field__input" id="phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="15" placeholder="(11) 91234-5678" data-phone-mask value="<?= $valor('phone', $contaTelefone) ?>">
							<p class="field__hint">Com DDD. Serve para avisos sobre a entrega e fica cifrado no banco.</p>
							<?php if (isset($errors['phone'])): ?>
								<p class="field__error"><?= $escape($errors['phone']) ?></p>
							<?php endif; ?>
						</div>

						<div class="account__actions">
							<button class="button" type="submit">Salvar alterações</button>
							<a class="button button--ghost" href="/conta/enderecos">Meus endereços</a>
						</div>
					</form>
				</section>

				<section class="account__section account__section--form">
					<h2 class="account__section-title">E-mail de acesso</h2>
					<p class="account__text">É o e-mail que você usa para entrar na loja. Ao trocar, confirme com a sua senha atual.</p>

					<form class="account__form" method="post" action="/conta/email" novalidate>
						<?= Csrf::field() ?>

						<div class="field">
							<label class="field__label" for="account-email">Novo e-mail</label>
							<input class="field__input" id="account-email" name="email" type="email" inputmode="email" autocomplete="email" maxlength="190" placeholder="voce@exemplo.com" required value="<?= $valor('email', (string) $contaUsuario['email']) ?>">
							<p class="field__hint">E-mail em uso hoje: <strong><?= $escape((string) $contaUsuario['email']) ?></strong></p>
							<?php if (isset($errors['email'])): ?>
								<p class="field__error"><?= $escape($errors['email']) ?></p>
							<?php endif; ?>
						</div>

						<div class="field">
							<label class="field__label" for="account-email-password">Senha atual</label>
							<input class="field__input" id="account-email-password" name="email_password" type="password" autocomplete="current-password" placeholder="Sua senha" required>
							<?php if (isset($errors['email_password'])): ?>
								<p class="field__error"><?= $escape($errors['email_password']) ?></p>
							<?php endif; ?>
						</div>

						<div class="account__actions">
							<button class="button" type="submit">Trocar e-mail</button>
						</div>
					</form>

					<div class="account__info">
						<p class="account__info-item">
							<span class="account__info-label">CPF</span>
							<strong class="account__info-value"><?= $escape($contaCpf) ?></strong>
						</p>
						<p class="account__info-note">O CPF não muda pelo site. Precisa de correção? Fale com o atendimento.</p>
					</div>
				</section>

				<section class="account__section account__section--form">
					<h2 class="account__section-title">Senha</h2>
					<p class="account__text">Use pelo menos 8 caracteres. A nova senha precisa ser diferente da atual.</p>

					<form class="account__form" method="post" action="/conta/senha" novalidate>
						<?= Csrf::field() ?>

						<div class="field">
							<label class="field__label" for="current-password">Senha atual</label>
							<input class="field__input" id="current-password" name="current_password" type="password" autocomplete="current-password" placeholder="Sua senha" required>
							<?php if (isset($errors['current_password'])): ?>
								<p class="field__error"><?= $escape($errors['current_password']) ?></p>
							<?php endif; ?>
						</div>

						<div class="field">
							<label class="field__label" for="new-password">Nova senha</label>
							<input class="field__input" id="new-password" name="password" type="password" autocomplete="new-password" placeholder="Sua nova senha" minlength="8" required>
							<?php if (isset($errors['password'])): ?>
								<p class="field__error"><?= $escape($errors['password']) ?></p>
							<?php endif; ?>
						</div>

						<div class="field">
							<label class="field__label" for="new-password-confirmation">Repita a nova senha</label>
							<input class="field__input" id="new-password-confirmation" name="password_confirmation" type="password" autocomplete="new-password" placeholder="Repita a nova senha" minlength="8" required>
							<?php if (isset($errors['password_confirmation'])): ?>
								<p class="field__error"><?= $escape($errors['password_confirmation']) ?></p>
							<?php endif; ?>
						</div>

						<div class="account__actions">
							<button class="button" type="submit">Trocar senha</button>
						</div>
					</form>
				</section>

				<section class="account__section account__section--form">
					<h2 class="account__section-title">Privacidade e seus dados</h2>
					<p class="account__text">Você pode levar uma cópia dos dados que a loja guarda sobre você e encerrar a conta quando quiser.</p>

					<form class="account__form" method="post" action="/conta/dados">
						<?= Csrf::field() ?>

						<div class="account__actions">
							<button class="button button--ghost" type="submit">Baixar meus dados (JSON)</button>
						</div>

						<p class="field__hint">O arquivo traz seus dados de contato, os endereços salvos e o histórico de compras.</p>
					</form>

					<div class="account__danger">
						<h3 class="account__danger-title">Excluir conta</h3>
						<p class="account__danger-text">Ao excluir, seu nome, CPF, telefone, e-mail e senha são apagados, os endereços salvos são removidos e o endereço copiado em cada pedido vira um texto genérico. Os pedidos continuam como registro da venda, sem os seus dados. Pedidos em andamento seguram a exclusão: os aguardando pagamento podem ser cancelados no próprio pedido, em Compras; os já pagos ou enviados só depois da entrega.</p>

						<?php if (isset($errors['delete_account'])): ?>
							<p class="field__error"><?= $escape($errors['delete_account']) ?></p>
						<?php endif; ?>

						<details class="account__danger-details"<?= $erroExclusao ? ' open' : '' ?>>
							<summary class="account__danger-summary">Quero excluir minha conta</summary>

							<form class="account__danger-form" method="post" action="/conta/excluir" novalidate>
								<?= Csrf::field() ?>

								<div class="field">
									<label class="field__label" for="delete-password">Senha atual</label>
									<input class="field__input" id="delete-password" name="delete_password" type="password" autocomplete="current-password" placeholder="Sua senha" required>
									<?php if (isset($errors['delete_password'])): ?>
										<p class="field__error"><?= $escape($errors['delete_password']) ?></p>
									<?php endif; ?>
								</div>

								<div class="field">
									<label class="field__label" for="delete-confirmation">Confirmação</label>
									<input class="field__input" id="delete-confirmation" name="confirmation" type="text" autocomplete="off" maxlength="10" placeholder="Digite EXCLUIR" required>
									<p class="field__hint">Precisa ser exatamente <strong>EXCLUIR</strong>, em maiúsculas.</p>
									<?php if (isset($errors['confirmation'])): ?>
										<p class="field__error"><?= $escape($errors['confirmation']) ?></p>
									<?php endif; ?>
								</div>

								<div class="account__actions">
									<button class="button account__danger-button" type="submit">Excluir conta</button>
								</div>
							</form>
						</details>
					</div>
				</section>
			</div>
		</div>
	</div>
</section>

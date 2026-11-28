<?php

declare(strict_types=1);

use App\Support\Csrf;

/*
 * Pedido do link de redefinição. A resposta é sempre a mesma, com ou sem conta
 * cadastrada — quem decide isso é o PasswordResetService, não a tela.
 *
 * @var array<string, string> $errors
 * @var array<string, mixed> $old
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$valor = static fn (string $campo): string => $escape((string) ($old[$campo] ?? ''));
?>
<section class="auth">
	<div class="container auth__inner">
		<div class="auth__card">
			<p class="auth__eyebrow">Minha conta</p>
			<h1 class="auth__title">Recuperar senha</h1>
			<p class="auth__text">Informe o e-mail da sua conta. Enviamos um link para você criar uma senha nova.</p>

			<?php if (isset($errors['email'])): ?>
				<p class="auth__alert" role="alert"><?= $escape($errors['email']) ?></p>
			<?php endif; ?>

			<form class="auth__form" method="post" action="/esqueci-a-senha" novalidate>
				<?= Csrf::field() ?>

				<div class="field">
					<label class="field__label" for="email">E-mail</label>
					<input class="field__input" id="email" name="email" type="email" autocomplete="email" placeholder="seuemail@exemplo.com" required value="<?= $valor('email') ?>">
					<p class="field__hint">O link vale por 60 minutos e só pode ser usado uma vez.</p>
				</div>

				<button class="button auth__submit" type="submit">Enviar link</button>
			</form>

			<p class="auth__switch">Lembrou a senha? <a href="/login">Entrar</a></p>
			<p class="auth__switch">Ainda não tem conta? <a href="/cadastro">Criar conta</a></p>
		</div>
	</div>
</section>

<?php

declare(strict_types=1);

use App\Support\Csrf;

/*
 * Definição da senha nova. O token vem da URL, vai no campo escondido e é
 * conferido de novo no serviço no POST: abrir a tela não gasta o link, usar,
 * sim.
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
			<h1 class="auth__title">Nova senha</h1>
			<p class="auth__text">Escolha a senha que vai usar para entrar na loja. Use pelo menos 8 caracteres.</p>

			<?php if ($errors !== []): ?>
				<p class="auth__alert" role="alert">Confira os campos abaixo para concluir.</p>
			<?php endif; ?>

			<form class="auth__form" method="post" action="/redefinir-senha" novalidate>
				<?= Csrf::field() ?>
				<input type="hidden" name="token" value="<?= $valor('token') ?>">

				<div class="field">
					<label class="field__label" for="password">Senha nova</label>
					<input class="field__input" id="password" name="password" type="password" autocomplete="new-password" placeholder="Mínimo de 8 caracteres" required>
					<?php if (isset($errors['password'])): ?>
						<p class="field__error"><?= $escape($errors['password']) ?></p>
					<?php endif; ?>
				</div>

				<div class="field">
					<label class="field__label" for="password_confirmation">Repetir a senha</label>
					<input class="field__input" id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" placeholder="A mesma senha" required>
					<?php if (isset($errors['password_confirmation'])): ?>
						<p class="field__error"><?= $escape($errors['password_confirmation']) ?></p>
					<?php endif; ?>
				</div>

				<button class="button auth__submit" type="submit">Salvar senha</button>
			</form>

			<p class="auth__switch">O link venceu? <a href="/esqueci-a-senha">Pedir outro</a></p>
		</div>
	</div>
</section>

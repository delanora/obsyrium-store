<?php

declare(strict_types=1);

use App\Support\Csrf;

/*
 * Conclusão do cadastro pelo Google. O e-mail já foi confirmado pelo provedor
 * e fica fora do formulário: aqui só entram os dados que o Google não tem —
 * CPF, telefone — e o aceite dos termos. A senha nasce aleatória porque a
 * entrada desta conta é pelo Google; quem quiser senha usa a recuperação.
 *
 * @var array<string, string> $errors
 * @var array<string, mixed> $old
 * @var string $googleSignupEmail
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$valor = static fn (string $campo): string => $escape((string) ($old[$campo] ?? ''));
?>
<section class="auth">
	<div class="container auth__inner">
		<div class="auth__card">
			<p class="auth__eyebrow">Minha conta</p>
			<h1 class="auth__title">Concluir cadastro</h1>
			<p class="auth__text">O Google confirmou seu e-mail. Falta só o que a loja precisa para emitir a nota e enviar o pedido. CPF e telefone ficam cifrados.</p>

			<p class="auth__identity">
				<span class="auth__identity-label">E-mail confirmado</span>
				<strong><?= $escape($googleSignupEmail) ?></strong>
			</p>

			<?php if (isset($errors['email'])): ?>
				<p class="auth__alert" role="alert"><?= $escape($errors['email']) ?></p>
			<?php endif; ?>

			<form class="auth__form" method="post" action="/cadastro/google" novalidate>
				<?= Csrf::field() ?>

				<div class="field">
					<label class="field__label" for="name">Nome completo</label>
					<input class="field__input" id="name" name="name" type="text" autocomplete="name" placeholder="Nome e sobrenome" required value="<?= $valor('name') ?>">
					<?php if (isset($errors['name'])): ?>
						<p class="field__error"><?= $escape($errors['name']) ?></p>
					<?php endif; ?>
				</div>

				<div class="field">
					<label class="field__label" for="cpf">CPF</label>
					<input class="field__input" id="cpf" name="cpf" type="text" inputmode="numeric" autocomplete="off" maxlength="14" placeholder="000.000.000-00" data-cpf-mask required value="<?= $valor('cpf') ?>">
					<?php if (isset($errors['cpf'])): ?>
						<p class="field__error"><?= $escape($errors['cpf']) ?></p>
					<?php endif; ?>
				</div>

				<div class="field">
					<label class="field__label" for="phone">Telefone com DDD</label>
					<input class="field__input" id="phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="15" placeholder="(11) 98765-4321" data-phone-mask required value="<?= $valor('phone') ?>">
					<?php if (isset($errors['phone'])): ?>
						<p class="field__error"><?= $escape($errors['phone']) ?></p>
					<?php endif; ?>
				</div>

				<div class="field field--check">
					<input class="field__check" id="terms" name="terms" type="checkbox" value="1"<?= $valor('terms') !== '' ? ' checked' : '' ?>>
					<label class="field__check-label" for="terms">Li e aceito os <a href="/termos">termos de uso</a> e a <a href="/privacidade">política de privacidade</a> da Obsyrium Store.</label>
				</div>
				<?php if (isset($errors['terms'])): ?>
					<p class="field__error"><?= $escape($errors['terms']) ?></p>
				<?php endif; ?>

				<p class="field__hint">Você entra sempre com o Google. Para também usar senha, peça uma nova em <a href="/esqueci-a-senha">Esqueci minha senha</a>.</p>

				<button class="button auth__submit" type="submit">Criar conta e continuar</button>
			</form>

			<p class="auth__switch">Não é você? <a href="/login/google">Entrar com outra conta Google</a></p>
		</div>
	</div>
</section>

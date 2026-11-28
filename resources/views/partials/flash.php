<?php

declare(strict_types=1);

/*
 * Aviso de retorno: cadastro concluído, senha trocada, erro de formulário.
 *
 * É um toast fixo no canto do cabeçalho, com ícone, título e a mensagem. O
 * sucesso fecha sozinho depois de sete segundos e mostra a barra de progresso;
 * o erro fica até o cliente fechar, porque esconder um erro sozinho esconde
 * justamente o que ele precisa ler. O tipo `cart` tem o toast próprio do
 * carrinho e nunca chega aqui.
 *
 * @var array{type: string, message: string}|null $flash
 */

if ($flash === null || $flash['type'] === 'cart') {
    return;
}

$flashSucesso = $flash['type'] !== 'error';
?>
<div
	class="flash flash--<?= $escape($flash['type']) ?>"
	role="<?= $flashSucesso ? 'status' : 'alert' ?>"
	aria-live="<?= $flashSucesso ? 'polite' : 'assertive' ?>"
	data-flash<?= $flashSucesso ? ' data-flash-autoclose' : '' ?>
>
	<span class="flash__icon" aria-hidden="true">
		<?php if ($flashSucesso): ?>
			<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 13l4 4L19 7"/></svg>
		<?php else: ?>
			<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 7.5v5.5"/><path d="M12 16.5h.01"/></svg>
		<?php endif; ?>
	</span>

	<div class="flash__body">
		<p class="flash__title"><?= $flashSucesso ? 'Tudo certo' : 'Atenção' ?></p>
		<p class="flash__message"><?= $escape($flash['message']) ?></p>
	</div>

	<button class="flash__close" type="button" data-flash-close aria-label="Fechar aviso">
		<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
	</button>

	<?php if ($flashSucesso): ?>
		<span class="flash__progress" aria-hidden="true"></span>
	<?php endif; ?>
</div>

<?php

declare(strict_types=1);

use App\Support\Csrf;

/*
 * Detalhe de um pedido do cliente.
 *
 * O cartão mostra o retrato gravado no fechamento. O cancelamento mora no fim
 * da página, dentro de um bloco recolhido: quem chegou até aqui foi procurar,
 * e quem só veio conferir o pedido não tropeça no botão.
 *
 * @var string $contaAba
 * @var array<string, mixed> $contaPedido
 */

$pedidoAberto = true;
$campoMotivo = 'motivo-cancelamento-' . preg_replace('/\D+/', '', (string) $contaPedido['number']);

// O cartão compartilhado lê `$pedido`; a área do cliente entrega `$contaPedido`.
$pedido = $contaPedido;
?>
<section class="account">
	<div class="container account__inner">
		<header class="account__header">
			<p class="account__eyebrow">Minha conta</p>
			<h1 class="account__title">Pedido <?= $escape((string) $contaPedido['number']) ?></h1>
			<p class="account__text">O que ficou gravado no fechamento da compra: itens, valores, entrega e situação.</p>
		</header>

		<div class="account__layout">
			<?php require __DIR__ . '/../partials/account-nav.php'; ?>

			<div class="account__panel">
				<p class="account__back">
					<a href="/conta/compras">Voltar para Compras</a>
				</p>

				<ul class="order-list">
					<?php require __DIR__ . '/../partials/order-card.php'; ?>
				</ul>

				<?php if ((string) $contaPedido['status'] === 'aguardando_pagamento'): ?>
					<details class="order-cancel">
						<summary class="order-cancel__summary">Precisa cancelar este pedido?</summary>

						<form class="order__cancel" method="post" action="/conta/compras/cancelar">
							<?= Csrf::field() ?>
							<input type="hidden" name="number" value="<?= $escape((string) $contaPedido['number']) ?>">

							<div class="order__cancel-field">
								<label class="order__cancel-label" for="<?= $escape($campoMotivo) ?>">Motivo do cancelamento</label>
								<textarea class="order__cancel-input" id="<?= $escape($campoMotivo) ?>" name="reason" rows="2" minlength="3" maxlength="200" required placeholder="Ex.: comprei o tamanho errado."></textarea>
							</div>

							<div class="order__cancel-actions">
								<button class="order__cancel-button" type="submit">Cancelar pedido</button>
								<span class="order__cancel-hint">Enquanto o pagamento não sai, cancelar devolve as peças ao estoque. O motivo fica guardado no histórico do pedido.</span>
							</div>
						</form>
					</details>
				<?php endif; ?>
			</div>
		</div>
	</div>
</section>

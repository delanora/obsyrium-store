<?php

declare(strict_types=1);

use App\Support\Csrf;

/*
 * Condições comerciais de pagamento: o que a vitrine anuncia hoje.
 *
 * Só os campos comerciais são editáveis. Provedor, moeda, validade do Pix e a
 * ausência de boleto nesta etapa são fixos e aparecem como leitura, junto com o
 * aviso de que o gateway ainda não está integrado — nada aqui cobra o cliente.
 *
 * @var array<string, bool|int> $adminPagamento
 * @var array<string, string|int|bool> $adminPagamentoFixo
 * @var array{desconto: int, parcelas: int, dinheiro: int} $adminPagamentoLimites
 * @var list<string> $adminErros
 * @var array<string, bool|int> $adminValores
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$reais = static fn (int $centavos): string => number_format($centavos / 100, 2, ',', '');

$pix = (bool) ($adminValores['pix_enabled'] ?? $adminPagamento['pix_enabled']);
$cartao = (bool) ($adminValores['card_enabled'] ?? $adminPagamento['card_enabled']);
$desconto = (string) ($adminValores['pix_discount'] ?? $adminPagamento['pix_discount']);
$parcelas = (string) ($adminValores['max_installments'] ?? $adminPagamento['max_installments']);
$minimo = $reais((int) ($adminValores['min_installment'] ?? $adminPagamento['min_installment']));
$acumular = (bool) ($adminValores['stack_pix_coupon'] ?? $adminPagamento['stack_pix_coupon']);

$provedor = (string) $adminPagamentoFixo['provider_label'];
$moeda = (string) $adminPagamentoFixo['currency'];
$validade = (int) $adminPagamentoFixo['pix_expires_minutes'];
?><p class="admin-crumb">
	<a href="/admin">Painel</a>
	<span aria-hidden="true">/</span>
	<span aria-current="page">Pagamentos</span>
</p>

<header class="admin-head admin-head--row">
	<div>
		<p class="admin-head__eyebrow">Configurações</p>
		<h1 class="admin-head__title">Condições de pagamento</h1>
		<p class="admin-head__text">
			O que a vitrine, o carrinho e o checkout anunciam. Mudar aqui altera os preços exibidos na loja — pedidos já gravados não são recalculados.
		</p>
	</div>
</header>

<section class="admin-panel" aria-labelledby="pagamento-aviso">
	<h2 class="admin-panel__title" id="pagamento-aviso">
		O gateway ainda não está integrado
		<span class="admin-status admin-status--off">Informativo</span>
	</h2>
	<p class="admin-note">
		Estas configurações são comerciais e informativas. Nenhuma cobrança real é feita nesta etapa: o checkout atual continua
		gravando o pedido sem pagamento. A integração com o <?= $escape($provedor) ?> entra nas próximas etapas do roadmap.
	</p>
</section>

<?php if ($adminErros !== []): ?>
	<div class="admin-alert" role="alert">
		<p class="admin-alert__title">Confira as condições de pagamento:</p>
		<ul class="admin-alert__list">
			<?php foreach ($adminErros as $erro): ?>
				<li><?= $escape($erro) ?></li>
			<?php endforeach; ?>
		</ul>
	</div>
<?php endif; ?>

<form class="admin-frete" method="post" action="/admin/pagamentos">
	<?= Csrf::field() ?>

	<section class="admin-panel" aria-labelledby="pagamento-modalidades">
		<h2 class="admin-panel__title" id="pagamento-modalidades">Modalidades comerciais</h2>
		<p class="admin-note">
			Deixe pelo menos uma modalidade ligada. Uma modalidade desligada some da vitrine e da página do produto — não é só uma etiqueta escondida.
		</p>

		<input type="hidden" name="pix_enabled" value="0">
		<label class="admin-check">
			<input type="checkbox" name="pix_enabled" value="1"<?= $pix ? ' checked' : '' ?>>
			<span>Oferecer desconto no Pix</span>
		</label>

		<div class="admin-frete__regras">
			<div class="field">
				<label class="field__label" for="pix-discount">Desconto no Pix (%)</label>
				<input
					class="field__input"
					id="pix-discount"
					name="pix_discount"
					type="text"
					inputmode="numeric"
					maxlength="3"
					autocomplete="off"
					placeholder="5"
					value="<?= $escape($desconto) ?>"
				>
				<p class="field__hint">Número inteiro de 0 a <?= $adminPagamentoLimites['desconto'] ?>. Zero esconde o desconto, mantendo o Pix ligado.</p>
			</div>
		</div>

		<input type="hidden" name="card_enabled" value="0">
		<label class="admin-check">
			<input type="checkbox" name="card_enabled" value="1"<?= $cartao ? ' checked' : '' ?>>
			<span>Oferecer cartão de crédito</span>
		</label>

		<div class="admin-frete__regras">
			<div class="field">
				<label class="field__label" for="max-installments">Máximo de parcelas sem juros</label>
				<input
					class="field__input"
					id="max-installments"
					name="max_installments"
					type="text"
					inputmode="numeric"
					maxlength="2"
					autocomplete="off"
					placeholder="3"
					value="<?= $escape($parcelas) ?>"
				>
				<p class="field__hint">De 1 a <?= $adminPagamentoLimites['parcelas'] ?>. Com 1, o parcelamento não é anunciado.</p>
			</div>

			<div class="field">
				<label class="field__label" for="min-installment">Parcela mínima (R$)</label>
				<input
					class="field__input"
					id="min-installment"
					name="min_installment"
					type="text"
					inputmode="decimal"
					autocomplete="off"
					placeholder="30,00"
					value="<?= $escape($minimo) ?>"
				>
				<p class="field__hint">A loja só anuncia parcelas a partir deste valor. Pagar à vista continua valendo abaixo dele.</p>
			</div>
		</div>

		<input type="hidden" name="stack_pix_coupon" value="0">
		<label class="admin-check">
			<input type="checkbox" name="stack_pix_coupon" value="1"<?= $acumular ? ' checked' : '' ?>>
			<span>Acumular o desconto do Pix com cupons</span>
		</label>
		<p class="admin-note">
			O desconto do Pix incide só sobre os produtos, nunca sobre o frete. Com a acumulação desligada, o checkout aplica o cupom ou o Pix — não os dois.
		</p>
	</section>

	<section class="admin-panel" aria-labelledby="pagamento-provedor">
		<h2 class="admin-panel__title" id="pagamento-provedor">Provedor e regras fixas</h2>
		<p class="admin-note">Definidos nesta etapa pelo roadmap; a tela mostra para conferência, sem edição.</p>

		<dl class="admin-frete__regras">
			<div class="field">
				<dt class="field__label">Provedor</dt>
				<dd class="field__hint"><?= $escape($provedor) ?></dd>
			</div>

			<div class="field">
				<dt class="field__label">Moeda</dt>
				<dd class="field__hint"><?= $escape($moeda) ?></dd>
			</div>

			<div class="field">
				<dt class="field__label">Validade do Pix</dt>
				<dd class="field__hint"><?= $validade ?> minutos</dd>
			</div>

			<div class="field">
				<dt class="field__label">Boleto</dt>
				<dd class="field__hint">Fora do escopo desta etapa</dd>
			</div>
		</dl>
	</section>

	<p class="admin-save admin-save--page">
		<button class="button" type="submit">Salvar pagamentos</button>
	</p>
</form>

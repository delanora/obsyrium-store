<?php

declare(strict_types=1);

use App\Support\Csrf;

/*
 * Cupons de desconto: o que já existe, quanto cada um foi usado e o cadastro.
 *
 * Desconto em porcentagem ou valor fixo, mínimo de compra, janela de datas,
 * limite de usos e a opção de valer só na primeira compra. O cupom não é
 * removido: desativar tira do checkout e mantém o histórico dos pedidos.
 *
 * @var list<array<string, mixed>> $adminCupons
 * @var list<string> $adminErros
 * @var array<string, mixed> $adminValores
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$campo = static fn (string $nome): string => (string) ($adminValores[$nome] ?? '');
$dataCurta = static function (?string $data): string {
	if ($data === null || $data === '') {
		return '—';
	}

	$timestamp = strtotime($data);

	return $timestamp === false ? '—' : date('d/m/Y', $timestamp);
};
?><p class="admin-crumb">
	<a href="/admin">Painel</a>
	<span aria-hidden="true">/</span>
	<span aria-current="page">Cupons</span>
</p>

<header class="admin-head admin-head--row">
	<div>
		<p class="admin-head__eyebrow">Vendas</p>
		<h1 class="admin-head__title">Cupons</h1>
		<p class="admin-head__text">Códigos de desconto do checkout, com regra de uso e situação.</p>
	</div>
</header>

<section class="admin-panel" aria-labelledby="cupons-lista">
	<h2 class="admin-panel__title" id="cupons-lista">Cupons cadastrados</h2>

	<?php if ($adminCupons === []): ?>
		<?php
		$vazio = [
			'titulo' => 'Nenhum cupom cadastrado',
			'texto' => 'O primeiro código sai do formulário logo abaixo.',
			'icone' => 'caixa',
		];
		require __DIR__ . '/../partials/admin-empty.php';
		?>
	<?php else: ?>
		<div class="admin-table-wrap">
			<table class="admin-table">
				<thead>
					<tr>
						<th scope="col">Código</th>
						<th scope="col">Desconto</th>
						<th scope="col">Mínimo</th>
						<th scope="col">Usos</th>
						<th scope="col">Validade</th>
						<th scope="col">Só 1ª compra</th>
						<th scope="col">Situação</th>
						<th scope="col"><span class="visually-hidden">Ações</span></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ($adminCupons as $cupom): ?>
						<tr>
							<td><strong><?= $escape((string) $cupom['code']) ?></strong></td>
							<td><?= $escape((string) $cupom['value_label']) ?></td>
							<td><?= (int) $cupom['min_subtotal_cents'] > 0 ? $escape((string) $cupom['min_subtotal']) : '—' ?></td>
							<td>
								<?= (int) $cupom['uses'] ?><?= $cupom['max_uses'] !== null ? ' / ' . (int) $cupom['max_uses'] : '' ?>
							</td>
							<td>
								<?= $escape($dataCurta($cupom['starts_at'] === null ? null : (string) $cupom['starts_at'])) ?>
								até
								<?= $escape($dataCurta($cupom['ends_at'] === null ? null : (string) $cupom['ends_at'])) ?>
							</td>
							<td><?= $cupom['first_order_only'] ? 'Sim' : 'Não' ?></td>
							<td><?= $cupom['is_active'] ? 'Ativo' : 'Desativado' ?></td>
							<td>
								<form method="post" action="/admin/cupons/<?= (int) $cupom['id'] ?>/situacao">
									<?= Csrf::field() ?>
									<button class="admin-link-button" type="submit">
										<?= $cupom['is_active'] ? 'Desativar' : 'Ativar' ?>
									</button>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	<?php endif; ?>
</section>

<?php if ($adminErros !== []): ?>
	<div class="admin-alert" role="alert">
		<p class="admin-alert__title">Não deu para salvar o cupom:</p>
		<ul class="admin-alert__list">
			<?php foreach ($adminErros as $erro): ?>
				<li><?= $escape($erro) ?></li>
			<?php endforeach; ?>
		</ul>
	</div>
<?php endif; ?>

<form class="admin-frete" method="post" action="/admin/cupons">
	<?= Csrf::field() ?>

	<section class="admin-panel" aria-labelledby="cupom-novo">
		<h2 class="admin-panel__title" id="cupom-novo">Novo cupom</h2>

		<div class="admin-frete__regras">
			<div class="field">
				<label class="field__label" for="coupon-code">Código</label>
				<input
					class="field__input"
					id="coupon-code"
					name="code"
					type="text"
					maxlength="40"
					value="<?= $escape($campo('code')) ?>"
					autocomplete="off"
					spellcheck="false"
					required
				>
				<p class="field__hint">Letras, números e hífen. Vira maiúsculo.</p>
			</div>

			<div class="field">
				<label class="field__label" for="coupon-kind">Tipo de desconto</label>
				<select class="field__input" id="coupon-kind" name="kind">
					<option value="percent" <?= $campo('kind') !== 'fixed' ? 'selected' : '' ?>>Porcentagem</option>
					<option value="fixed" <?= $campo('kind') === 'fixed' ? 'selected' : '' ?>>Valor fixo</option>
				</select>
			</div>

			<div class="field">
				<label class="field__label" for="coupon-value">Valor</label>
				<input
					class="field__input"
					id="coupon-value"
					name="value"
					type="text"
					inputmode="decimal"
					value="<?= $escape($campo('value')) ?>"
					required
				>
				<p class="field__hint">Porcentagem (1 a 90) ou reais, como 20,00.</p>
			</div>

			<div class="field">
				<label class="field__label" for="coupon-min">Mínimo de compra</label>
				<input
					class="field__input"
					id="coupon-min"
					name="min_subtotal"
					type="text"
					inputmode="decimal"
					value="<?= $escape($campo('min_subtotal')) ?>"
				>
				<p class="field__hint">Em reais. Vazio vale para qualquer valor.</p>
			</div>

			<div class="field">
				<label class="field__label" for="coupon-max">Limite de usos</label>
				<input
					class="field__input"
					id="coupon-max"
					name="max_uses"
					type="text"
					inputmode="numeric"
					value="<?= $escape($campo('max_uses')) ?>"
				>
				<p class="field__hint">Vazio não tem limite.</p>
			</div>

			<div class="field">
				<label class="field__label" for="coupon-start">Começa em</label>
				<input
					class="field__input"
					id="coupon-start"
					name="starts_at"
					type="date"
					value="<?= $escape($campo('starts_at')) ?>"
				>
			</div>

			<div class="field">
				<label class="field__label" for="coupon-end">Termina em</label>
				<input
					class="field__input"
					id="coupon-end"
					name="ends_at"
					type="date"
					value="<?= $escape($campo('ends_at')) ?>"
				>
				<p class="field__hint">Vale até o fim do dia escolhido.</p>
			</div>

			<div class="field">
				<label class="field__label" for="coupon-first">
					<input type="checkbox" id="coupon-first" name="first_order_only" value="1" <?= $campo('first_order_only') !== '' ? 'checked' : '' ?>>
					Só na primeira compra
				</label>
				<p class="field__hint">Recusa quem já tem pedido na loja.</p>
			</div>
		</div>
	</section>

	<p class="admin-frete__salvar">
		<button class="button" type="submit">Criar cupom</button>
	</p>
</form>

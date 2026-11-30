<?php

declare(strict_types=1);

use App\Support\Csrf;

/*
 * Dados oficiais da loja: quem envia, com qual documento e de qual endereço.
 *
 * Não é a mesma coisa que a tabela de frete (que tem o CEP de origem para
 * cotação): aqui é o remetente que vai impresso na etiqueta, para o pacote
 * voltar se a entrega falhar. Sem esses dados a etiqueta ainda sai, mas só com
 * o destinatário.
 *
 * @var array<string, string> $adminLoja
 * @var bool $adminLojaCompleta
 * @var list<string> $adminEstados
 * @var list<string> $adminErros
 * @var array<string, string> $adminValores
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$valores = $adminValores;
$loja = $adminLoja;
$campo = static function (string $nome) use ($valores, $loja): string {
	return $valores[$nome] ?? $loja[$nome] ?? '';
};
?><p class="admin-crumb">
	<a href="/admin">Painel</a>
	<span aria-hidden="true">/</span>
	<span aria-current="page">Loja</span>
</p>

<header class="admin-head admin-head--row">
	<div>
		<p class="admin-head__eyebrow">Operação</p>
		<h1 class="admin-head__title">Dados da loja</h1>
		<p class="admin-head__text">
			Razão social, documento e endereço do remetente, usados na etiqueta de envio.
			<?= $adminLojaCompleta
				? 'Hoje a etiqueta sai com o bloco de devolução preenchido.'
				: 'Falta preencher o essencial para o bloco de devolução sair na etiqueta.' ?>
		</p>
	</div>

	<p class="admin-head__actions">
		<a class="admin-link-button" href="/admin/frete">Tabela de frete</a>
	</p>
</header>

<?php if ($adminErros !== []): ?>
	<div class="admin-alert" role="alert">
		<p class="admin-alert__title">Confira os dados da loja:</p>
		<ul class="admin-alert__list">
			<?php foreach ($adminErros as $erro): ?>
				<li><?= $escape($erro) ?></li>
			<?php endforeach; ?>
		</ul>
	</div>
<?php endif; ?>

<form class="admin-frete" method="post" action="/admin/loja">
	<?= Csrf::field() ?>

	<section class="admin-panel" aria-labelledby="loja-identificacao">
		<h2 class="admin-panel__title" id="loja-identificacao">Identificação</h2>

		<div class="admin-frete__regras">
			<div class="field">
				<label class="field__label" for="legal-name">Razão social ou nome</label>
				<input
					class="field__input"
					id="legal-name"
					name="legal_name"
					type="text"
					maxlength="120"
					autocomplete="organization"
					value="<?= $escape($campo('legal_name')) ?>"
					required
				>
				<p class="field__hint">Como a loja aparece no remetente da etiqueta.</p>
			</div>

			<div class="field">
				<label class="field__label" for="document">CNPJ ou CPF</label>
				<input
					class="field__input"
					id="document"
					name="document"
					type="text"
					inputmode="numeric"
					maxlength="18"
					autocomplete="off"
					placeholder="Opcional"
					value="<?= $escape($campo('document')) ?>"
				>
				<p class="field__hint">Opcional. Só dígitos ou com pontuação; conferimos os dígitos verificadores.</p>
			</div>

			<div class="field">
				<label class="field__label" for="store-phone">Telefone</label>
				<input
					class="field__input"
					id="store-phone"
					name="phone"
					type="tel"
					inputmode="numeric"
					maxlength="13"
					autocomplete="off"
					placeholder="Opcional"
					value="<?= $escape($campo('phone')) ?>"
				>
				<p class="field__hint">Com DDD, só dígitos. Aparece embaixo do remetente.</p>
			</div>
		</div>
	</section>

	<section class="admin-panel" aria-labelledby="loja-endereco">
		<h2 class="admin-panel__title" id="loja-endereco">Endereço do remetente</h2>
		<p class="admin-note">
			É o endereço de devolução impresso na etiqueta. Não muda o CEP usado para
			calcular o frete — esse fica na aba <a href="/admin/frete">Frete</a>.
		</p>

		<div class="admin-frete__regras">
			<div class="field">
				<label class="field__label" for="postal-code">CEP</label>
				<input
					class="field__input"
					id="postal-code"
					name="postal_code"
					type="text"
					inputmode="numeric"
					maxlength="9"
					autocomplete="postal-code"
					placeholder="01234-567"
					value="<?= $escape($campo('postal_code')) ?>"
					required
				>
			</div>

			<div class="field">
				<label class="field__label" for="street">Rua</label>
				<input
					class="field__input"
					id="street"
					name="street"
					type="text"
					maxlength="120"
					autocomplete="address-line1"
					value="<?= $escape($campo('street')) ?>"
					required
				>
			</div>

			<div class="field">
				<label class="field__label" for="street-number">Número</label>
				<input
					class="field__input"
					id="street-number"
					name="number"
					type="text"
					maxlength="20"
					autocomplete="off"
					value="<?= $escape($campo('number')) ?>"
					required
				>
			</div>

			<div class="field">
				<label class="field__label" for="complement">Complemento</label>
				<input
					class="field__input"
					id="complement"
					name="complement"
					type="text"
					maxlength="80"
					autocomplete="address-line2"
					placeholder="Opcional"
					value="<?= $escape($campo('complement')) ?>"
				>
			</div>

			<div class="field">
				<label class="field__label" for="district">Bairro</label>
				<input
					class="field__input"
					id="district"
					name="district"
					type="text"
					maxlength="120"
					autocomplete="address-level3"
					value="<?= $escape($campo('district')) ?>"
					required
				>
			</div>

			<div class="field">
				<label class="field__label" for="city">Cidade</label>
				<input
					class="field__input"
					id="city"
					name="city"
					type="text"
					maxlength="120"
					autocomplete="address-level2"
					value="<?= $escape($campo('city')) ?>"
					required
				>
			</div>

			<div class="field">
				<label class="field__label" for="state">UF</label>
				<select class="field__input" id="state" name="state" autocomplete="address-level1" required>
					<option value="">Escolha</option>
					<?php foreach ($adminEstados as $uf): ?>
						<option value="<?= $escape($uf) ?>"<?= $campo('state') === $uf ? ' selected' : '' ?>><?= $escape($uf) ?></option>
					<?php endforeach; ?>
				</select>
			</div>
		</div>
	</section>

	<p class="admin-frete__salvar">
		<button class="button" type="submit">Salvar dados da loja</button>
	</p>
</form>

<?php

declare(strict_types=1);

/*
 * Etiqueta de envio: a folha que vai colada no pacote.
 *
 * Fonte grande no destinatário porque quem separa na transportadora lê de
 * longe; o remetente fica pequeno, no rodapé do bloco, para devolução. Sai pelo
 * layout de impressão, aberta em outra aba pelo detalhe do pedido.
 *
 * @var array<string, mixed> $adminPedido
 * @var list<string> $adminRemetente
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$cepLabel = static function (string $cep): string {
	$digitos = preg_replace('/\D+/', '', $cep) ?? '';

	return strlen($digitos) === 8 ? substr($digitos, 0, 5) . '-' . substr($digitos, 5) : $cep;
};

$endereco = $adminPedido['address'];
$complemento = trim((string) $endereco['complement']);

$linhaEndereco = sprintf(
	'%s, %s%s',
	(string) $endereco['street'],
	(string) $endereco['number'],
	$complemento !== '' ? ' — ' . $complemento : ''
);

$pecas = (int) $adminPedido['pieces'];
$entrega = trim((string) $adminPedido['shipping_label']);
$rastreio = trim((string) $adminPedido['tracking_code']);
?><main class="sheet sheet--label">
	<header class="label__top">
		<p class="sheet__brand">Obsyrium</p>
		<p class="label__kind">Etiqueta de envio</p>
	</header>

	<section class="label__recipient">
		<p class="sheet__label">Destinatário</p>
		<p class="label__name"><?= $escape((string) $endereco['recipient']) ?></p>
		<p class="label__address">
			<?= $escape($linhaEndereco) ?><br>
			<?= $escape((string) $endereco['district']) ?><br>
			<?= $escape((string) $endereco['city']) ?>/<?= $escape((string) $endereco['state']) ?><br>
			<span class="label__cep">CEP <?= $escape($cepLabel((string) $endereco['postal_code'])) ?></span>
		</p>
	</section>

	<section class="label__meta">
		<p class="label__meta-item">
			<span class="sheet__label">Pedido</span>
			<strong><?= $escape((string) $adminPedido['number']) ?></strong>
		</p>
		<p class="label__meta-item">
			<span class="sheet__label">Peças</span>
			<strong><?= $pecas ?></strong>
		</p>
		<p class="label__meta-item">
			<span class="sheet__label">Entrega</span>
			<strong><?= $escape($entrega !== '' ? $entrega : 'a combinar') ?></strong>
		</p>
		<p class="label__meta-item">
			<span class="sheet__label">Rastreio</span>
			<strong><?= $escape($rastreio !== '' ? $rastreio : '—') ?></strong>
		</p>
	</section>

	<table class="sheet-table label__items">
		<thead>
			<tr>
				<th scope="col">Peça</th>
				<th scope="col">Tamanho</th>
				<th scope="col" class="sheet-table__qty">Qtd.</th>
			</tr>
		</thead>

		<tbody>
			<?php foreach ($adminPedido['items'] as $item): ?>
				<tr>
					<td><?= $escape((string) $item['name']) ?></td>
					<td><?= $escape((string) $item['size']) ?></td>
					<td class="sheet-table__qty"><?= (int) $item['quantity'] ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>

	<section class="label__sender">
		<p class="sheet__label">Remetente (devolução)</p>

		<?php if ($adminRemetente === []): ?>
			<p class="label__missing">
				Cadastre os dados da loja em <strong>/admin/loja</strong> para o remetente sair nesta etiqueta.
			</p>
		<?php else: ?>
			<p class="label__sender-lines">
				<?php foreach ($adminRemetente as $indice => $linha): ?>
					<?= $indice > 0 ? '<br>' : '' ?><?= $escape($linha) ?>
				<?php endforeach; ?>
			</p>
		<?php endif; ?>
	</section>

	<p class="sheet__hint">Para imprimir, use Ctrl+P (⌘P no Mac). Esta faixa não sai no papel.</p>
</main>

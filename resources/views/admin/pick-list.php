<?php

declare(strict_types=1);

/*
 * Lista de separação: o que o painel imprime para separar e conferir as peças
 * de um pedido. Uma folha só, sem preço — o objetivo é achar a peça certa no
 * estoque e riscar cada linha.
 *
 * Sai pelo layout de impressão (`layouts/print.php`), aberta em outra aba pelo
 * botão do detalhe do pedido, para não perder o painel.
 *
 * @var array<string, mixed> $adminPedido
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
$entregas = array_filter([
	(string) $adminPedido['shipping_label'],
	(string) $adminPedido['tracking_code'] !== '' ? 'Rastreio ' . (string) $adminPedido['tracking_code'] : '',
]);
?>
<main class="sheet">
	<header class="sheet__head">
		<p class="sheet__brand">Obsyrium</p>

		<div class="sheet__heading">
			<p class="sheet__kicker">Lista de separação</p>
			<h1 class="sheet__title"><?= $escape((string) $adminPedido['number']) ?></h1>
			<p class="sheet__meta">
				<?= $escape((string) $adminPedido['date']) ?> ·
				<?= $escape((string) $adminPedido['status_label']) ?> ·
				<?= $pecas ?> <?= $pecas === 1 ? 'peça' : 'peças' ?>
				<?php if ($entregas !== []): ?>
					· <?= $escape(implode(' · ', $entregas)) ?>
				<?php endif; ?>
			</p>
		</div>
	</header>

	<section class="sheet__block">
		<p class="sheet__label">Destinatário</p>
		<p class="sheet__address">
			<strong><?= $escape((string) $endereco['recipient']) ?></strong><br>
			<?= $escape($linhaEndereco) ?><br>
			<?= $escape((string) $endereco['district']) ?> · <?= $escape((string) $endereco['city']) ?>/<?= $escape((string) $endereco['state']) ?><br>
			CEP <?= $escape($cepLabel((string) $endereco['postal_code'])) ?>
		</p>
	</section>

	<table class="sheet-table sheet-table--pick">
		<thead>
			<tr>
				<th scope="col"><span class="sheet-visually-hidden">Conferido</span></th>
				<th scope="col">Peça</th>
				<th scope="col">Tamanho</th>
				<th scope="col">SKU</th>
				<th scope="col" class="sheet-table__qty">Qtd.</th>
			</tr>
		</thead>

		<tbody>
			<?php foreach ($adminPedido['items'] as $item): ?>
				<tr>
					<td><span class="sheet-check" aria-hidden="true"></span></td>
					<td><?= $escape((string) $item['name']) ?></td>
					<td><?= $escape((string) $item['size']) ?></td>
					<td class="sheet-table__sku"><?= $escape((string) $item['sku']) ?></td>
					<td class="sheet-table__qty"><?= (int) $item['quantity'] ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>

		<tfoot>
			<tr>
				<td colspan="4">Total de peças</td>
				<td class="sheet-table__qty"><?= $pecas ?></td>
			</tr>
		</tfoot>
	</table>

	<section class="sheet__sign">
		<p class="sheet__line">Separado por</p>
		<p class="sheet__line">Conferido por</p>
		<p class="sheet__line">Data</p>
	</section>

	<p class="sheet__hint">Para imprimir, use Ctrl+P (⌘P no Mac) e escolha a impressora. Esta faixa não sai no papel.</p>
</main>

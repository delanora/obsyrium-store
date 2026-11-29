<?php

declare(strict_types=1);

/*
 * Resumo do pedido dentro dos e-mails transacionais: itens, frete e total.
 *
 * @var list<array<string, mixed>> $itens
 * @var string $subtotal
 * @var string $frete
 * @var string $total
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
?>
<tr>
	<td style="padding:24px 36px 0;">
		<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;border-top:1px solid #2a241f;">
			<tr>
				<td style="padding:12px 0;border-bottom:1px solid #2a241f;font-family:Arial,Helvetica,sans-serif;font-size:9px;letter-spacing:0.2em;text-transform:uppercase;color:#7a6f63;">Itens</td>
				<td align="center" style="padding:12px 0 12px 8px;border-bottom:1px solid #2a241f;font-family:Arial,Helvetica,sans-serif;font-size:9px;letter-spacing:0.2em;text-transform:uppercase;color:#7a6f63;">Qtd</td>
				<td align="right" style="padding:12px 0 12px 8px;border-bottom:1px solid #2a241f;font-family:Arial,Helvetica,sans-serif;font-size:9px;letter-spacing:0.2em;text-transform:uppercase;color:#7a6f63;">Valor</td>
			</tr>

			<?php foreach ($itens as $item): ?>
				<tr>
					<td style="padding:12px 0;border-bottom:1px solid #221d19;font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.5;color:#d8cfc2;">
						<?= $escape((string) ($item['name'] ?? '')) ?><br>
						<span style="font-size:11px;color:#7a6f63;">Tamanho <?= $escape((string) ($item['size'] ?? '')) ?></span>
					</td>
					<td align="center" style="padding:12px 0 12px 8px;border-bottom:1px solid #221d19;font-family:Arial,Helvetica,sans-serif;font-size:13px;color:#a89b8b;"><?= (int) ($item['quantity'] ?? 0) ?></td>
					<td align="right" style="padding:12px 0 12px 8px;border-bottom:1px solid #221d19;font-family:Arial,Helvetica,sans-serif;font-size:13px;white-space:nowrap;color:#d8cfc2;"><?= $escape((string) ($item['line_total'] ?? '')) ?></td>
				</tr>
			<?php endforeach; ?>

			<tr>
				<td colspan="2" style="padding:10px 0 0;font-family:Arial,Helvetica,sans-serif;font-size:12px;color:#7a6f63;">Subtotal</td>
				<td align="right" style="padding:10px 0 0;font-family:Arial,Helvetica,sans-serif;font-size:12px;white-space:nowrap;color:#a89b8b;"><?= $escape($subtotal) ?></td>
			</tr>
			<?php if (($desconto ?? '') !== '' && ($desconto ?? '') !== 'R$ 0,00'): ?>
				<tr>
					<td colspan="2" style="padding:6px 0 0;font-family:Arial,Helvetica,sans-serif;font-size:12px;color:#7a6f63;">Desconto<?= ($cupom ?? '') !== '' ? ' (' . $escape((string) $cupom) . ')' : '' ?></td>
					<td align="right" style="padding:6px 0 0;font-family:Arial,Helvetica,sans-serif;font-size:12px;white-space:nowrap;color:#c9a063;">− <?= $escape((string) $desconto) ?></td>
				</tr>
			<?php endif; ?>

			<tr>
				<td colspan="2" style="padding:6px 0 0;font-family:Arial,Helvetica,sans-serif;font-size:12px;color:#7a6f63;">Entrega</td>
				<td align="right" style="padding:6px 0 0;font-family:Arial,Helvetica,sans-serif;font-size:12px;white-space:nowrap;color:#a89b8b;"><?= $escape($frete) ?></td>
			</tr>
			<tr>
				<td colspan="2" style="padding:12px 0 0;border-top:1px solid #2a241f;font-family:Arial,Helvetica,sans-serif;font-size:11px;letter-spacing:0.14em;text-transform:uppercase;color:#7a6f63;">Total</td>
				<td align="right" style="padding:12px 0 0;border-top:1px solid #2a241f;font-family:Georgia,'Times New Roman',serif;font-size:18px;white-space:nowrap;color:#c9a063;"><?= $escape($total) ?></td>
			</tr>
		</table>
	</td>
</tr>

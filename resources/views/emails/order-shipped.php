<?php

declare(strict_types=1);

/*
 * Corpo do e-mail de pedido enviado. O código de rastreio aparece quando o
 * painel já o salvou; sem código, a mensagem não inventa um.
 *
 * @var string $numero
 * @var list<array<string, mixed>> $itens
 * @var string $subtotal
 * @var string $frete
 * @var string $total
 * @var string $entrega
 * @var string $rastreio
 * @var string $baseUrl
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$site = rtrim($baseUrl, '/');
?>
<tr>
	<td style="padding:18px 36px 0;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.7;color:#a89b8b;">
		<p style="margin:0 0 14px;">O pedido <span style="color:#c9a063;"><?= $escape($numero) ?></span> saiu da loja e está a caminho.</p>
	</td>
</tr>

<?php if ($rastreio !== ''): ?>
	<tr>
		<td style="padding:20px 36px 0;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.7;color:#7a6f63;">
			<p style="margin:0 0 10px;"><span style="letter-spacing:0.16em;text-transform:uppercase;font-size:9px;">Código de rastreio</span></p>
		</td>
	</tr>

	<tr>
		<td style="padding:0 36px;">
			<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;background-color:#0e0c0b;border:1px solid #2a241f;border-radius:4px;">
				<tr>
					<td style="padding:13px 15px;font-family:'Courier New',Courier,monospace;font-size:13px;line-height:1.6;letter-spacing:0.06em;color:#c9a063;word-break:break-all;"><?= $escape($rastreio) ?></td>
				</tr>
			</table>
		</td>
	</tr>
<?php endif; ?>

<?php if ($entrega !== ''): ?>
	<tr>
		<td style="padding:20px 36px 0;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.7;color:#7a6f63;">
			<p style="margin:0;"><span style="letter-spacing:0.16em;text-transform:uppercase;font-size:9px;">Entrega</span><br><span style="color:#a89b8b;"><?= $escape($entrega) ?></span></p>
		</td>
	</tr>
<?php endif; ?>

<?php require __DIR__ . '/partials/order-summary.php'; ?>

<tr>
	<td align="left" style="padding:26px 36px 0;">
		<table role="presentation" cellpadding="0" cellspacing="0" border="0">
			<tr>
				<td align="center" bgcolor="#c9a063" style="border-radius:4px;">
					<a href="<?= $escape($site . '/conta/compras') ?>" style="display:inline-block;padding:15px 30px;font-family:Arial,Helvetica,sans-serif;font-size:12px;font-weight:bold;line-height:1;letter-spacing:0.16em;text-transform:uppercase;text-decoration:none;color:#080707;">Acompanhar pedido</a>
				</td>
			</tr>
		</table>
	</td>
</tr>

<!-- Aviso -->
<tr>
	<td style="padding:24px 36px 36px;">
		<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;border-left:2px solid #463c32;">
			<tr>
				<td style="padding:2px 0 2px 14px;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.7;color:#7a6f63;">
					<?= $rastreio !== ''
						? 'Acompanhe a entrega no site da transportadora com o código acima. O prazo começa a contar a partir da postagem.'
						: 'O código de rastreio aparece em Minha conta assim que a transportadora o informar.' ?>
				</td>
			</tr>
		</table>
	</td>
</tr>

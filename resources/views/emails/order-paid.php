<?php

declare(strict_types=1);

/*
 * Corpo do e-mail de pagamento aprovado: o pedido saiu de "aguardando
 * pagamento" e entra na separação.
 *
 * @var string $numero
 * @var list<array<string, mixed>> $itens
 * @var string $subtotal
 * @var string $frete
 * @var string $total
 * @var string $entrega
 * @var string $baseUrl
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$site = rtrim($baseUrl, '/');
?>
<tr>
	<td style="padding:18px 36px 0;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.7;color:#a89b8b;">
		<p style="margin:0 0 14px;">O pagamento do pedido <span style="color:#c9a063;"><?= $escape($numero) ?></span> foi aprovado. Já estamos separando as suas peças.</p>
	</td>
</tr>

<?php require __DIR__ . '/partials/order-summary.php'; ?>

<?php if ($entrega !== ''): ?>
	<tr>
		<td style="padding:20px 36px 0;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.7;color:#7a6f63;">
			<p style="margin:0;"><span style="letter-spacing:0.16em;text-transform:uppercase;font-size:9px;">Entrega</span><br><span style="color:#a89b8b;"><?= $escape($entrega) ?></span></p>
		</td>
	</tr>
<?php endif; ?>

<tr>
	<td align="left" style="padding:26px 36px 0;">
		<table role="presentation" cellpadding="0" cellspacing="0" border="0">
			<tr>
				<td align="center" bgcolor="#c9a063" style="border-radius:4px;">
					<a href="<?= $escape($site . '/conta/compras') ?>" style="display:inline-block;padding:15px 30px;font-family:Arial,Helvetica,sans-serif;font-size:12px;font-weight:bold;line-height:1;letter-spacing:0.16em;text-transform:uppercase;text-decoration:none;color:#080707;">Ver pedido</a>
				</td>
			</tr>
		</table>
	</td>
</tr>

<!-- Próximo passo -->
<tr>
	<td style="padding:24px 36px 36px;">
		<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;border-left:2px solid #463c32;">
			<tr>
				<td style="padding:2px 0 2px 14px;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.7;color:#7a6f63;">
					O próximo aviso chega quando o pedido sair para entrega, com o código de rastreio.
				</td>
			</tr>
		</table>
	</td>
</tr>

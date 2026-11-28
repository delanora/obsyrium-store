<?php

declare(strict_types=1);

/*
 * Corpo do e-mail de pedido cancelado. O motivo vem do histórico do pedido,
 * seja ele contado pelo cliente ou pela loja, e aparece antes do resumo para
 * quem abriu a mensagem entender o desfecho de imediato.
 *
 * @var string $numero
 * @var list<array<string, mixed>> $itens
 * @var string $subtotal
 * @var string $frete
 * @var string $total
 * @var string $entrega
 * @var string $motivo
 * @var bool $pelaLoja
 * @var string $baseUrl
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$site = rtrim($baseUrl, '/');
?>
<tr>
	<td style="padding:18px 36px 0;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.7;color:#a89b8b;">
		<p style="margin:0 0 14px;">O pedido <span style="color:#c9a063;"><?= $escape($numero) ?></span> foi cancelado<?= $pelaLoja ? ' pela loja' : '' ?>. As peças voltaram ao estoque.</p>
	</td>
</tr>

<?php if ($motivo !== ''): ?>
	<tr>
		<td style="padding:20px 36px 0;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.7;color:#7a6f63;">
			<p style="margin:0;"><span style="letter-spacing:0.16em;text-transform:uppercase;font-size:9px;">Motivo registrado</span></p>
		</td>
	</tr>

	<tr>
		<td style="padding:10px 36px 0;">
			<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;background-color:#0e0c0b;border:1px solid #2a241f;border-left:2px solid #c9a063;border-radius:4px;">
				<tr>
					<td style="padding:13px 15px;font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.7;color:#d8cfc2;"><?= $escape($motivo) ?></td>
				</tr>
			</table>
		</td>
	</tr>
<?php endif; ?>

<?php require __DIR__ . '/partials/order-summary.php'; ?>

<tr>
	<td align="left" style="padding:26px 36px 0;">
		<table role="presentation" cellpadding="0" cellspacing="0" border="0">
			<tr>
				<td align="center" bgcolor="#c9a063" style="border-radius:4px;">
					<a href="<?= $escape($site . '/conta/compras') ?>" style="display:inline-block;padding:15px 30px;font-family:Arial,Helvetica,sans-serif;font-size:12px;font-weight:bold;line-height:1;letter-spacing:0.16em;text-transform:uppercase;text-decoration:none;color:#080707;">Ver meus pedidos</a>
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
					<?= $pelaLoja
						? 'Se o pagamento já tinha sido combinado, responda este e-mail para acertarmos a devolução. O motivo acima também ficou no histórico do pedido.'
						: 'Nenhuma cobrança será feita por este pedido. O motivo acima também ficou no histórico do pedido.' ?>
				</td>
			</tr>
		</table>
	</td>
</tr>

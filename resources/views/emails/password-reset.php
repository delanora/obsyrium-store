<?php

declare(strict_types=1);

/*
 * Corpo do e-mail de recuperação de senha. A moldura (emblema, card e rodapé)
 * fica em `layout.php`.
 *
 * @var string $nome
 * @var string $link
 * @var int $validade
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$primeiroNome = trim(explode(' ', trim($nome))[0] ?? '');
$saudacao = $primeiroNome !== '' ? 'Olá, ' . $primeiroNome . '.' : 'Olá.';
?>
<tr>
	<td style="padding:18px 36px 0;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.7;color:#a89b8b;">
		<p style="margin:0 0 14px;color:#d8cfc2;"><?= $escape($saudacao) ?></p>
		<p style="margin:0;">Recebemos um pedido para redefinir a senha da sua conta na Obsyrium Store. Toque no botão abaixo para escolher uma senha nova.</p>
	</td>
</tr>

<tr>
	<td align="left" style="padding:26px 36px 0;">
		<table role="presentation" cellpadding="0" cellspacing="0" border="0">
			<tr>
				<td align="center" bgcolor="#c9a063" style="border-radius:4px;">
					<a href="<?= $escape($link) ?>" style="display:inline-block;padding:15px 30px;font-family:Arial,Helvetica,sans-serif;font-size:12px;font-weight:bold;line-height:1;letter-spacing:0.16em;text-transform:uppercase;text-decoration:none;color:#080707;">Criar senha nova</a>
				</td>
			</tr>
		</table>
	</td>
</tr>

<tr>
	<td style="padding:22px 36px 0;font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.7;color:#7a6f63;">
		<p style="margin:0;">O link vale por <span style="color:#a89b8b;"><?= (int) $validade ?> minutos</span> e só pode ser usado uma vez.</p>
	</td>
</tr>

<!-- Separador -->
<tr>
	<td style="padding:28px 36px 0;">
		<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;">
			<tr>
				<td style="height:1px;line-height:1px;font-size:0;background-color:#2a241f;">&nbsp;</td>
			</tr>
		</table>
	</td>
</tr>

<tr>
	<td style="padding:20px 36px 0;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.7;color:#7a6f63;">
		<p style="margin:0 0 10px;">Se o botão não abrir, copie este endereço no navegador:</p>
	</td>
</tr>

<tr>
	<td style="padding:0 36px;">
		<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;background-color:#0e0c0b;border:1px solid #2a241f;border-radius:4px;">
			<tr>
				<td style="padding:13px 15px;font-family:'Courier New',Courier,monospace;font-size:12px;line-height:1.6;color:#c9a063;word-break:break-all;">
					<a href="<?= $escape($link) ?>" style="color:#c9a063;text-decoration:none;word-break:break-all;"><?= $escape($link) ?></a>
				</td>
			</tr>
		</table>
	</td>
</tr>

<!-- Aviso de segurança -->
<tr>
	<td style="padding:24px 36px 36px;">
		<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;border-left:2px solid #463c32;">
			<tr>
				<td style="padding:2px 0 2px 14px;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.7;color:#7a6f63;">
					Se não foi você que pediu, ignore este e-mail: sua senha continua a mesma e nada muda na sua conta.
				</td>
			</tr>
		</table>
	</td>
</tr>

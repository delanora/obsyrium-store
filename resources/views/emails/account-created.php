<?php

declare(strict_types=1);

/*
 * Corpo do e-mail de boas-vindas. A conta nasce já conectada, então o botão
 * leva direto para a loja; o caminho de volta é Minha conta.
 *
 * @var string $nome
 * @var string $email
 * @var string $baseUrl
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$site = rtrim($baseUrl, '/');
$primeiroNome = trim(explode(' ', trim($nome))[0] ?? '');
$saudacao = $primeiroNome !== '' ? 'Olá, ' . $primeiroNome . '.' : 'Olá.';
?>
<tr>
	<td style="padding:18px 36px 0;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.7;color:#a89b8b;">
		<p style="margin:0 0 14px;color:#d8cfc2;"><?= $escape($saudacao) ?></p>
		<p style="margin:0 0 14px;">Sua conta na Obsyrium Store foi criada. O endereço <span style="color:#d8cfc2;"><?= $escape($email) ?></span> é o seu acesso daqui em diante.</p>
		<p style="margin:0;">Em Minha conta ficam seus pedidos, endereços e dados de cadastro.</p>
	</td>
</tr>

<tr>
	<td align="left" style="padding:26px 36px 0;">
		<table role="presentation" cellpadding="0" cellspacing="0" border="0">
			<tr>
				<td align="center" bgcolor="#c9a063" style="border-radius:4px;">
					<a href="<?= $escape($site . '/') ?>" style="display:inline-block;padding:15px 30px;font-family:Arial,Helvetica,sans-serif;font-size:12px;font-weight:bold;line-height:1;letter-spacing:0.16em;text-transform:uppercase;text-decoration:none;color:#080707;">Conhecer a loja</a>
				</td>
			</tr>
		</table>
	</td>
</tr>

<tr>
	<td style="padding:24px 36px 0;">
		<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;border-top:1px solid #2a241f;">
			<tr>
				<td style="padding-top:18px;font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.8;color:#7a6f63;">
					<p style="margin:0 0 8px;"><a href="<?= $escape($site . '/catalogo') ?>" style="color:#c9a063;text-decoration:none;">Ver o catálogo</a></p>
					<p style="margin:0;"><a href="<?= $escape($site . '/conta') ?>" style="color:#c9a063;text-decoration:none;">Abrir Minha conta</a></p>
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
					Não reconhece este cadastro? Responda este e-mail e falamos com você.
				</td>
			</tr>
		</table>
	</td>
</tr>

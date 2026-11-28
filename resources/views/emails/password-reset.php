<?php

declare(strict_types=1);

/*
 * E-mail de recuperação de senha.
 *
 * HTML de e-mail é tabela e estilo na mão: Gmail e Outlook descartam <style> e
 * boa parte do CSS moderno. O texto alternativo fica em MailService.
 *
 * @var string $nome
 * @var string $link
 * @var int $validade
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$primeiroNome = trim(explode(' ', trim($nome))[0] ?? '');
$saudacao = $primeiroNome !== '' ? 'Olá, ' . $primeiroNome . '.' : 'Olá.';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Redefinir sua senha — Obsyrium Store</title>
</head>
<body style="margin:0;padding:0;background-color:#0f0d0b;">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#0f0d0b;padding:32px 16px;">
		<tr>
			<td align="center">
				<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background-color:#1b1611;border:1px solid #463c32;border-radius:10px;">
					<tr>
						<td style="padding:32px 32px 8px;">
							<p style="margin:0 0 12px;font-family:Georgia,'Times New Roman',serif;font-size:13px;letter-spacing:0.16em;text-transform:uppercase;color:#c9a063;">Obsyrium Store</p>
							<h1 style="margin:0;font-family:Georgia,'Times New Roman',serif;font-size:24px;line-height:1.3;font-weight:normal;color:#f2ece3;">Redefinir sua senha</h1>
						</td>
					</tr>

					<tr>
						<td style="padding:16px 32px 0;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.6;color:#d8cfc2;">
							<p style="margin:0 0 16px;"><?= $escape($saudacao) ?></p>
							<p style="margin:0 0 16px;">Recebemos um pedido para redefinir a senha da sua conta na Obsyrium Store. Para escolher uma senha nova, use o botão abaixo.</p>
						</td>
					</tr>

					<tr>
						<td align="left" style="padding:8px 32px 0;">
							<a href="<?= $escape($link) ?>" style="display:inline-block;padding:14px 24px;background-color:#c9a063;border-radius:6px;color:#14110e;font-family:Arial,Helvetica,sans-serif;font-size:14px;letter-spacing:0.08em;text-decoration:none;">Criar senha nova</a>
						</td>
					</tr>

					<tr>
						<td style="padding:24px 32px 0;font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.6;color:#9c9184;">
							<p style="margin:0 0 8px;">Se o botão não abrir, copie o endereço abaixo:</p>
							<p style="margin:0 0 16px;word-break:break-all;"><a href="<?= $escape($link) ?>" style="color:#c9a063;text-decoration:underline;"><?= $escape($link) ?></a></p>
							<p style="margin:0;">O link vale por <?= (int) $validade ?> minutos e só pode ser usado uma vez.</p>
						</td>
					</tr>

					<tr>
						<td style="padding:24px 32px 32px;">
							<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-top:1px solid #463c32;">
								<tr>
									<td style="padding-top:16px;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.6;color:#7f7568;">
										Se não foi você que pediu, ignore este e-mail: sua senha continua a mesma e nada muda na sua conta.
									</td>
								</tr>
							</table>
						</td>
					</tr>
				</table>

				<p style="margin:16px 0 0;font-family:Arial,Helvetica,sans-serif;font-size:11px;color:#7f7568;">Obsyrium Store · loja.obsyrium.com.br</p>
			</td>
		</tr>
	</table>
</body>
</html>

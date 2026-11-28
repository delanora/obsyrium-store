<?php

declare(strict_types=1);

/*
 * E-mail de recuperação de senha.
 *
 * HTML de e-mail é tabela e estilo na mão: Gmail e Outlook descartam <style> e
 * boa parte do CSS moderno. As cores e as fontes repetem os tokens do site
 * (`public/assets/css/tokens.css`): preto quente, card de mármore, borda
 * discreta e o dourado bronze como único acento. A serifada é Georgia, que é o
 * que sobra do Cinzel quando a fonte da marca não é baixada. O texto
 * alternativo fica em MailService.
 *
 * @var string $nome
 * @var string $link
 * @var int $validade
 * @var string $baseUrl
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$primeiroNome = trim(explode(' ', trim($nome))[0] ?? '');
$saudacao = $primeiroNome !== '' ? 'Olá, ' . $primeiroNome . '.' : 'Olá.';

$site = rtrim($baseUrl, '/');
$logo = $site . '/assets/images/logo-128.png';
$inicio = $site . '/';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="color-scheme" content="dark light">
	<meta name="supported-color-schemes" content="dark light">
	<title>Redefinir sua senha — Obsyrium Store</title>
</head>
<body style="margin:0;padding:0;background-color:#080707;">
	<div style="display:none;font-size:1px;color:#080707;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;">Use o link para criar uma senha nova na Obsyrium Store.</div>

	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;background-color:#080707;">
		<tr>
			<td align="center" style="padding:40px 16px 32px;">

				<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:560px;">

					<!-- Emblema + assinatura da marca, fora do card -->
					<tr>
						<td align="center" style="padding:0 0 24px;">
							<a href="<?= $escape($inicio) ?>" style="text-decoration:none;">
								<img src="<?= $escape($logo) ?>" width="56" height="56" alt="Obsyrium" style="display:block;width:56px;height:56px;border:0;outline:none;margin:0 auto 14px;">
							</a>
							<p style="margin:0;font-family:Georgia,'Times New Roman',serif;font-size:17px;line-height:1;letter-spacing:0.34em;text-transform:uppercase;color:#f2ece3;">Obsyrium</p>
							<p style="margin:8px 0 0;font-family:Arial,Helvetica,sans-serif;font-size:9px;line-height:1;letter-spacing:0.42em;text-transform:uppercase;color:#c9a063;">Store</p>
						</td>
					</tr>

					<!-- Card -->
					<tr>
						<td style="background-color:#141110;border:1px solid #2a241f;border-radius:8px;overflow:hidden;">
							<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;">

								<!-- Fio dourado no topo do card -->
								<tr>
									<td style="height:3px;line-height:3px;font-size:0;background-color:#c9a063;">&nbsp;</td>
								</tr>

								<tr>
									<td style="padding:36px 36px 0;">
										<p style="margin:0 0 12px;font-family:Arial,Helvetica,sans-serif;font-size:10px;line-height:1;letter-spacing:0.24em;text-transform:uppercase;color:#c9a063;">Minha conta</p>
										<h1 style="margin:0;font-family:Georgia,'Times New Roman',serif;font-size:27px;line-height:1.25;font-weight:normal;letter-spacing:0.02em;color:#f2ece3;">Redefinir sua senha</h1>
									</td>
								</tr>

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

							</table>
						</td>
					</tr>

					<!-- Rodapé -->
					<tr>
						<td align="center" style="padding:24px 8px 0;font-family:Arial,Helvetica,sans-serif;font-size:11px;line-height:1.8;color:#5f574d;">
							<p style="margin:0 0 4px;letter-spacing:0.16em;text-transform:uppercase;color:#7a6f63;">Obsyrium Store</p>
							<p style="margin:0;">
								<a href="<?= $escape($inicio) ?>" style="color:#c9a063;text-decoration:none;">loja.obsyrium.com.br</a>
							</p>
							<p style="margin:10px 0 0;color:#4b443c;">Você recebeu este e-mail porque alguém pediu a redefinição de senha desta conta.</p>
						</td>
					</tr>

				</table>

			</td>
		</tr>
	</table>
</body>
</html>

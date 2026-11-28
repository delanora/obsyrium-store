<?php

declare(strict_types=1);

/*
 * Moldura comum dos e-mails transacionais da Obsyrium Store.
 *
 * Repete os tokens do site (`public/assets/css/tokens.css`): preto quente,
 * card de mármore, borda discreta e o dourado bronze como único acento, com o
 * emblema e a assinatura da marca no topo. É tabela e estilo na mão porque
 * Gmail e Outlook descartam <style> e boa parte do CSS moderno. A serifada é
 * Georgia, que é o que sobra do Cinzel quando a fonte da marca não é baixada.
 *
 * Cada e-mail entra em `$content` como linhas de tabela já com o próprio
 * espaçamento; o assunto do topo do card fica aqui, igual em todos.
 *
 * @var string $content   linhas <tr> do corpo do e-mail
 * @var string $preheader texto que aparece na lista da caixa de entrada
 * @var string $eyebrow   rótulo pequeno em caixa alta acima do título
 * @var string $title     título do e-mail
 * @var string $baseUrl   domínio da loja, sem barra no fim
 * @var string $footerNote linha do rodapé explicando por que o e-mail chegou
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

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
	<title><?= $escape($title) ?> — Obsyrium Store</title>
</head>
<body style="margin:0;padding:0;background-color:#080707;">
	<div style="display:none;font-size:1px;color:#080707;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;"><?= $escape($preheader) ?></div>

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
										<p style="margin:0 0 12px;font-family:Arial,Helvetica,sans-serif;font-size:10px;line-height:1;letter-spacing:0.24em;text-transform:uppercase;color:#c9a063;"><?= $escape($eyebrow) ?></p>
										<h1 style="margin:0;font-family:Georgia,'Times New Roman',serif;font-size:27px;line-height:1.25;font-weight:normal;letter-spacing:0.02em;color:#f2ece3;"><?= $escape($title) ?></h1>
									</td>
								</tr>

								<?= $content ?>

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
							<p style="margin:10px 0 0;color:#4b443c;"><?= $escape($footerNote) ?></p>
						</td>
					</tr>

				</table>

			</td>
		</tr>
	</table>
</body>
</html>

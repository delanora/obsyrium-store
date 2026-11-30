<?php

declare(strict_types=1);

/*
 * Moldura das páginas de erro (403, 404, 405 e 500).
 *
 * Os erros podem acontecer antes da sessão, do carrinho ou de qualquer dado da
 * loja estar disponível, então esta página não usa o layout do site: carrega só
 * os tokens, a base e os componentes, repete a marca no topo e leva o cliente
 * de volta para a vitrine. Nada de consulta ao banco aqui.
 *
 * @var int $errorStatus
 * @var string $errorEyebrow
 * @var string $errorTitle
 * @var string $errorMessage
 * @var string $errorHint
 */

$errorEscape = static fn (string $valor): string => htmlspecialchars($valor, ENT_QUOTES, 'UTF-8');

$errorBasePath = dirname(__DIR__, 3);

$errorAsset = static function (string $caminho) use ($errorBasePath): string {
    $arquivo = $errorBasePath . '/public' . $caminho;
    $versao = is_file($arquivo) ? (string) filemtime($arquivo) : '';

    return $caminho . ($versao !== '' ? '?v=' . $versao : '');
};
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<title><?= $errorEscape($errorTitle) ?> — Obsyrium Store</title>
	<link rel="icon" href="/favicon.ico" sizes="any">
	<link rel="icon" type="image/png" sizes="32x32" href="/assets/images/favicon-32.png">
	<link rel="icon" type="image/png" sizes="16x16" href="/assets/images/favicon-16.png">
	<link rel="apple-touch-icon" href="/assets/images/apple-touch-icon.png">
	<link rel="stylesheet" href="<?= $errorEscape($errorAsset('/assets/css/tokens.css')) ?>">
	<link rel="stylesheet" href="<?= $errorEscape($errorAsset('/assets/css/base.css')) ?>">
	<link rel="stylesheet" href="<?= $errorEscape($errorAsset('/assets/css/components.css')) ?>">
	<link rel="stylesheet" href="<?= $errorEscape($errorAsset('/assets/css/errors.css')) ?>">
</head>
<body class="error-page">
	<header class="error-page__bar">
		<a class="error-page__brand" href="/">
			<img src="/assets/images/logo-128.png" width="36" height="36" alt="">
			<span>Obsyrium</span>
		</a>
	</header>

	<main class="error-page__main" id="conteudo">
		<div class="error-card">
			<p class="error-card__code" aria-hidden="true"><?= $errorEscape((string) $errorStatus) ?></p>
			<p class="error-card__eyebrow"><?= $errorEscape($errorEyebrow) ?></p>
			<h1 class="error-card__title"><?= $errorEscape($errorTitle) ?></h1>
			<div class="error-card__rule" aria-hidden="true"></div>
			<p class="error-card__text"><?= $errorEscape($errorMessage) ?></p>
			<p class="error-card__hint"><?= $errorEscape($errorHint) ?></p>

			<div class="error-card__actions">
				<a class="button" href="/">Voltar para a vitrine</a>
				<a class="button button--ghost" href="/contato">Falar com a loja</a>
			</div>
		</div>
	</main>

	<footer class="error-page__footer">
		<p>Obsyrium Store · <?= date('Y') ?></p>
	</footer>
</body>
</html>

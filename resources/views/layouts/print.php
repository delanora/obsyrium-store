<?php

declare(strict_types=1);

/*
 * Layout de impressão: folha branca, sem barra nem menu do painel, para o que
 * sai no papel (hoje a lista de separação do pedido).
 *
 * Não carrega tokens nem o CSS escuro do painel: a folha é clara de propósito,
 * para imprimir sem gastar tinta e sem fundo preto.
 *
 * @var string $content Caminho da view de conteúdo.
 * @var string|null $title Título do documento.
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$asset = static function (string $caminho): string {
	$arquivo = dirname(__DIR__, 3) . '/public' . $caminho;
	$versao = is_file($arquivo) ? (string) filemtime($arquivo) : '';

	return $caminho . ($versao !== '' ? '?v=' . $versao : '');
};
?><!DOCTYPE html>
<html lang="pt-BR">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?= $escape($title ?? 'Impressão — Obsyrium') ?></title>
	<meta name="robots" content="noindex, nofollow">
	<link rel="icon" href="/favicon.ico" sizes="any">
	<link rel="stylesheet" href="<?= $asset('/assets/css/print.css') ?>">
</head>
<body class="sheet-body">
	<?php require $content; ?>
</body>
</html>

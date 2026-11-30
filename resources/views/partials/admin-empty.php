<?php

declare(strict_types=1);

/*
 * Estado vazio do painel: ícone, título curto e, quando faz sentido, o próximo
 * passo em botão. As telas montam o array antes do require.
 *
 * @var array{titulo: string, texto?: string|null, acao?: array{rotulo: string, href: string}|null, icone?: string} $vazio
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$icones = [
	'inbox' => '<path d="M3.5 12.5 6 5h12l2.5 7.5V20h-17z"/><path d="M3.5 12.5h4l1.5 2.5h6l1.5-2.5h4"/>',
	'busca' => '<circle cx="11" cy="11" r="6.5"/><path d="m20 20-4.2-4.2"/>',
	'caixa' => '<path d="M3.5 7.5 12 3l8.5 4.5v9L12 21l-8.5-4.5z"/><path d="M3.5 7.5 12 12l8.5-4.5"/><path d="M12 12v9"/>',
	'estrela' => '<path d="m12 3.5 2.7 5.5 6 .9-4.3 4.2 1 6-5.4-2.8-5.4 2.8 1-6L3.3 9.9l6-.9z"/>',
	'gente' => '<circle cx="9" cy="8" r="3.2"/><path d="M3.5 20c0-3 2.5-5 5.5-5s5.5 2 5.5 5"/><path d="M16 5.5a3 3 0 0 1 0 5.5"/><path d="M17.5 15.2c2 .5 3.5 2.2 3.5 4.8"/>',
	'pasta' => '<path d="M3.5 7.5a2 2 0 0 1 2-2h4l2 2.5h7a2 2 0 0 1 2 2V18a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2z"/>',
	'imagem' => '<rect x="3.5" y="5" width="17" height="14" rx="2"/><circle cx="9" cy="10" r="1.6"/><path d="m4 17 5-4.5 4 3.5 3-2.5 4 3.5"/>',
];

$titulo = (string) ($vazio['titulo'] ?? '');
$texto = isset($vazio['texto']) ? (string) $vazio['texto'] : '';
$acao = $vazio['acao'] ?? null;
$icone = $icones[(string) ($vazio['icone'] ?? 'inbox')] ?? $icones['inbox'];
?>
<div class="admin-empty">
	<span class="admin-empty__icon" aria-hidden="true">
		<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"><?= $icone ?></svg>
	</span>

	<p class="admin-empty__title"><?= $escape($titulo) ?></p>

	<?php if ($texto !== ''): ?>
		<p class="admin-empty__text"><?= $escape($texto) ?></p>
	<?php endif; ?>

	<?php if (is_array($acao) && isset($acao['href'], $acao['rotulo'])): ?>
		<a class="admin-link-button admin-empty__action" href="<?= $escape((string) $acao['href']) ?>"><?= $escape((string) $acao['rotulo']) ?></a>
	<?php endif; ?>
</div>

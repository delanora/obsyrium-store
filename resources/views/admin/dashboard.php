<?php

declare(strict_types=1);

/*
 * Dashboard do painel: cards numéricos de peças e clientes, barras de vendas
 * por mês e linha do faturamento mensal.
 *
 * Os gráficos são SVG montado aqui, sem biblioteca: alturas e pontos saem do
 * próprio dado e acompanham a largura do cartão (viewBox fixo).
 *
 * @var array<string, mixed> $adminResumo
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$meses = $adminResumo['meses'];
$totalMeses = max(1, count($meses));

// Avisos de estoque: contagem completa e os primeiros tamanhos de cada lista.
$estoque = $adminResumo['estoque'];
$tamanhos = static fn (int $quantidade): string => $quantidade === 1 ? 'tamanho' : 'tamanhos';

$avisos = [
	[
		'titulo' => 'Estoque baixo',
		'texto' => $estoque['baixo']['contagem'] === 0
			? 'Nenhum tamanho com estoque baixo.'
			: sprintf(
				'%d %s com até %d peças disponíveis na loja.',
				$estoque['baixo']['contagem'],
				$tamanhos($estoque['baixo']['contagem']),
				(int) $estoque['limite']
			),
		'itens' => $estoque['baixo']['itens'],
		'contagem' => (int) $estoque['baixo']['contagem'],
		'link' => '/admin/estoque?aba=estoque&ordem=disponivel&direcao=asc',
	],
	[
		'titulo' => 'Sem saldo',
		'texto' => $estoque['esgotados']['contagem'] === 0
			? 'Nenhum tamanho esgotado.'
			: sprintf(
				'%d %s sem nenhuma peça disponível.',
				$estoque['esgotados']['contagem'],
				$tamanhos($estoque['esgotados']['contagem'])
			),
		'itens' => $estoque['esgotados']['itens'],
		'contagem' => (int) $estoque['esgotados']['contagem'],
		'link' => '/admin/estoque?aba=esgotados',
	],
];

$maxPedidos = 1;
$maxFaturamento = 1;

foreach ($meses as $mes) {
    $maxPedidos = max($maxPedidos, (int) $mes['pedidos']);
    $maxFaturamento = max($maxFaturamento, (int) $mes['faturamento']);
}

// Barras: 600 de largura útil, base em 170 e topo em 30.
$larguraBarra = 600 / $totalMeses;
$barras = [];

foreach ($meses as $indice => $mes) {
    $altura = ((int) $mes['pedidos'] / $maxPedidos) * 140;
    $x = $indice * $larguraBarra + $larguraBarra * 0.2;
    $largura = $larguraBarra * 0.6;

    $barras[] = [
        'x' => round($x, 1),
        'largura' => round($largura, 1),
        'y' => round(170 - max(2, $altura), 1),
        'altura' => round(max(2, $altura), 1),
        'centro' => round($x + $largura / 2, 1),
        'rotulo' => (string) $mes['rotulo'],
        'valor' => (int) $mes['pedidos'],
    ];
}

// Linha: pontos de 30 a 570, com 20 de folga no topo.
$passo = $totalMeses > 1 ? 540 / ($totalMeses - 1) : 0;
$pontos = [];

foreach ($meses as $indice => $mes) {
    $x = 30 + $indice * $passo;
    $y = 170 - ((int) $mes['faturamento'] / $maxFaturamento) * 150;

    $pontos[] = [
        'x' => round($x, 1),
        'y' => round($y, 1),
        'rotulo' => (string) $mes['rotulo'],
        'valor' => (string) $mes['faturamento_label'],
        'faturamento' => (int) $mes['faturamento'],
    ];
}

$linha = implode(' ', array_map(static fn (array $p): string => $p['x'] . ',' . $p['y'], $pontos));
$area = sprintf('30,170 %s 570,170', $linha);
?>
<header class="admin-head">
	<p class="admin-head__eyebrow">Visão geral</p>
	<h1 class="admin-head__title">Dashboard</h1>
	<p class="admin-head__text">Vendas dos últimos seis meses, peças e clientes. Só entra na conta o pedido pago, enviado ou entregue — aguardando pagamento e cancelado ficam fora.</p>
</header>

<section class="admin-quick" aria-label="Ações rápidas">
	<a class="admin-quick__item" href="/admin/estoque/novo">
		<span class="admin-quick__icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14"/><path d="M5 12h14"/></svg></span>
		<span class="admin-quick__text">
			<span class="admin-quick__label">Novo modelo</span>
			<span class="admin-quick__note">Cadastrar camiseta</span>
		</span>
	</a>

	<a class="admin-quick__item" href="/admin/pedidos">
		<span class="admin-quick__icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M3.5 7.5 12 3l8.5 4.5v9L12 21l-8.5-4.5z"/><path d="M3.5 7.5 12 12l8.5-4.5"/><path d="M12 12v9"/></svg></span>
		<span class="admin-quick__text">
			<span class="admin-quick__label">Pedidos</span>
			<span class="admin-quick__note">Ver e separar</span>
		</span>
	</a>

	<a class="admin-quick__item" href="/admin/estoque">
		<span class="admin-quick__icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="m12 3 8.5 4.5L12 12 3.5 7.5 12 3Z"/><path d="m3.5 12 8.5 4.5 8.5-4.5"/><path d="m3.5 16.5 8.5 4.5 8.5-4.5"/></svg></span>
		<span class="admin-quick__text">
			<span class="admin-quick__label">Estoque</span>
			<span class="admin-quick__note">Ajustar saldo</span>
		</span>
	</a>

	<a class="admin-quick__item" href="/admin/mensagens">
		<span class="admin-quick__icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M3.5 12.5 6 5h12l2.5 7.5V20h-17z"/><path d="M3.5 12.5h4l1.5 2.5h6l1.5-2.5h4"/></svg></span>
		<span class="admin-quick__text">
			<span class="admin-quick__label">Mensagens</span>
			<span class="admin-quick__note">Caixa de entrada</span>
		</span>
		<?php if ($adminMensagensNaoLidas > 0): ?>
			<span class="admin-quick__count"><?= $adminMensagensNaoLidas ?></span>
		<?php endif; ?>
	</a>
</section>

<section class="admin-stats" aria-label="Números da loja">
	<article class="admin-stat">
		<p class="admin-stat__label">Peças vendidas</p>
		<p class="admin-stat__value"><?= (int) $adminResumo['pecas'] ?></p>
		<p class="admin-stat__note">Somando <?= (int) $adminResumo['pedidos'] ?> <?= (int) $adminResumo['pedidos'] === 1 ? 'pedido' : 'pedidos' ?></p>
	</article>

	<article class="admin-stat">
		<p class="admin-stat__label">Clientes</p>
		<p class="admin-stat__value"><?= (int) $adminResumo['clientes'] ?></p>
		<p class="admin-stat__note">Contas ativas na loja</p>
	</article>

	<article class="admin-stat admin-stat--wide">
		<p class="admin-stat__label">Faturamento acumulado</p>
		<p class="admin-stat__value admin-stat__value--money"><?= $escape((string) $adminResumo['faturamento_label']) ?></p>
		<p class="admin-stat__note">Sem frete e sem pedidos cancelados</p>
	</article>
</section>

<section class="admin-charts admin-alerts" aria-label="Avisos de estoque">
	<?php foreach ($avisos as $aviso): ?>
		<article class="admin-panel">
			<div class="admin-panel__head">
				<h2 class="admin-panel__title"><?= $escape($aviso['titulo']) ?></h2>
				<p class="admin-panel__text"><?= $escape($aviso['texto']) ?></p>
			</div>

			<?php if ($aviso['itens'] !== []): ?>
				<ul class="admin-lowstock">
					<?php foreach ($aviso['itens'] as $item): ?>
						<li class="admin-lowstock__item">
							<span class="admin-lowstock__name"><?= $escape($item['produto']) ?></span>
							<span class="admin-lowstock__meta">Tamanho <?= $escape($item['tamanho']) ?></span>
							<span class="admin-lowstock__count<?= $item['disponivel'] === 0 ? ' admin-lowstock__count--zero' : '' ?>"><?= $item['disponivel'] === 0 ? 'Sem saldo' : (int) $item['disponivel'] . ' disp.' ?></span>
						</li>
					<?php endforeach; ?>
				</ul>

				<?php if ($aviso['contagem'] > count($aviso['itens'])): ?>
					<p class="admin-lowstock__more">e mais <?= $aviso['contagem'] - count($aviso['itens']) ?> <?= $tamanhos($aviso['contagem'] - count($aviso['itens'])) ?> na central de estoque.</p>
				<?php endif; ?>

				<a class="admin-link-button admin-lowstock__link" href="<?= $escape($aviso['link']) ?>">Ver no estoque</a>
			<?php endif; ?>
		</article>
	<?php endforeach; ?>
</section>

<section class="admin-charts">
	<article class="admin-panel">
		<div class="admin-panel__head">
			<h2 class="admin-panel__title">Vendas por mês</h2>
			<p class="admin-panel__text">Pedidos fechados em cada mês.</p>
		</div>

		<svg class="chart" viewBox="0 0 600 210" role="img" aria-label="Pedidos fechados por mês nos últimos seis meses">
			<title>Pedidos fechados por mês</title>

			<line class="chart__axis" x1="0" y1="170" x2="600" y2="170"></line>

			<?php foreach ($barras as $barra): ?>
				<rect class="chart__bar" x="<?= $barra['x'] ?>" y="<?= $barra['y'] ?>" width="<?= $barra['largura'] ?>" height="<?= $barra['altura'] ?>" rx="3"></rect>
				<text class="chart__value" x="<?= $barra['centro'] ?>" y="<?= round(max(16, (float) $barra['y'] - 8), 1) ?>" text-anchor="middle"><?= $barra['valor'] ?></text>
				<text class="chart__label" x="<?= $barra['centro'] ?>" y="196" text-anchor="middle"><?= $escape($barra['rotulo']) ?></text>
			<?php endforeach; ?>
		</svg>
	</article>

	<article class="admin-panel">
		<div class="admin-panel__head">
			<h2 class="admin-panel__title">Faturamento mensal</h2>
			<p class="admin-panel__text">Crescimento da loja, mês a mês.</p>
		</div>

		<svg class="chart" viewBox="0 0 600 210" role="img" aria-label="Faturamento por mês nos últimos seis meses">
			<title>Faturamento por mês</title>

			<?php foreach ([170, 132.5, 95, 57.5, 20] as $y): ?>
				<line class="chart__grid" x1="0" y1="<?= $y ?>" x2="600" y2="<?= $y ?>"></line>
			<?php endforeach; ?>

			<polygon class="chart__area" points="<?= $area ?>"></polygon>
			<polyline class="chart__line" points="<?= $linha ?>"></polyline>

			<?php foreach ($pontos as $ponto): ?>
				<circle class="chart__dot" cx="<?= $ponto['x'] ?>" cy="<?= $ponto['y'] ?>" r="4"></circle>
				<text class="chart__label" x="<?= $ponto['x'] ?>" y="196" text-anchor="middle"><?= $escape($ponto['rotulo']) ?></text>
			<?php endforeach; ?>
		</svg>

		<ul class="chart-legend">
			<?php foreach ($pontos as $ponto): ?>
				<li class="chart-legend__item">
					<span class="chart-legend__month"><?= $escape($ponto['rotulo']) ?></span>
					<span class="chart-legend__value"><?= $escape($ponto['valor']) ?></span>
				</li>
			<?php endforeach; ?>
		</ul>
	</article>
</section>

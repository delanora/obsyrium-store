<?php

declare(strict_types=1);

use App\Services\StockService;
use App\Support\Csrf;
use App\Support\Price;

/*
 * Cadastro e edição de um modelo: a tela é a própria página do item na loja.
 * Cada campo fica onde o texto aparece — nome no título, cor e material na
 * linha de apoio, preço no lugar do preço, tamanhos nas pílulas, descrição em
 * "Detalhes" e a foto na moldura da galeria. O que não aparece na página
 * (endereço, peso e se está na loja) fica em "Ajustes do catálogo", no fim.
 *
 * Na edição a moldura dá lugar à galeria de fotos (com a ordem, a descrição de
 * cada foto e o envio de novas) e a tabela de tamanhos fica logo abaixo do
 * cartão: é o saldo de cada tamanho, o mesmo da tela de estoque.
 *
 * @var array<string, mixed>|null $adminProduto
 * @var list<array<string, mixed>> $adminCategorias
 * @var list<int> $adminCategoriasMarcadas
 * @var array<int, int> $adminSubcategoriasMarcadas
 * @var list<string> $adminTamanhos
 * @var list<string> $adminTamanhosMarcados
 * @var list<string> $adminErros
 * @var array<string, mixed> $adminValores
 * @var array<string, mixed> $adminPrecos
 * @var array<string, mixed> $adminVoltar
 * @var string $adminLimiteFotos
 * @var int $adminMaxFotos
 * @var list<string> $adminCores
 * @var array<string, bool|int> $adminPagamento
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

// A prévia do Pix segue o que está configurado no painel: sem desconto, a linha
// não aparece na página.
$adminPixPercent = (bool) ($adminPagamento['pix_enabled'] ?? true)
	? (int) ($adminPagamento['pix_discount'] ?? 0)
	: 0;

$novo = $adminProduto === null;
$idProduto = $novo ? 0 : (int) $adminProduto['id'];

$urlDoEstoque = '/admin/estoque?' . http_build_query($adminVoltar);
$urlDoProduto = $novo ? '/admin/estoque/novo' : '/admin/estoque/produto/' . $idProduto;

$valor = static function (string $campo, string $padrao = '') use ($adminValores): string {
    return $adminValores !== [] && array_key_exists($campo, $adminValores)
        ? (string) $adminValores[$campo]
        : $padrao;
};

$precoAtual = $novo ? '' : number_format($adminProduto['price_cents'] / 100, 2, ',', '');
$comparativoAtual = $novo || $adminProduto['compare_price_cents'] === null
    ? ''
    : number_format($adminProduto['compare_price_cents'] / 100, 2, ',', '');

$principal = $novo ? null : ($adminProduto['images'][0] ?? null);
$totalFotos = $novo ? 0 : count($adminProduto['images']);
$estoqueTotal = 0;

if (!$novo) {
    foreach ($adminProduto['variants'] as $variacao) {
        $estoqueTotal += (int) $variacao['quantity'];
    }
}

$marcadas = $adminValores !== []
    ? array_map('intval', (array) ($adminValores['categorias'] ?? []))
    : $adminCategoriasMarcadas;
$subs = $adminValores !== []
    ? (array) ($adminValores['subcategorias'] ?? [])
    : $adminSubcategoriasMarcadas;
$tamanhosMarcados = $adminValores !== []
    ? (array) ($adminValores['tamanhos'] ?? [])
    : $adminTamanhosMarcados;

if ($novo && $tamanhosMarcados === []) {
    $tamanhosMarcados = $adminTamanhos;
}

$corAtual = $valor('color', $novo ? '' : (string) $adminProduto['color']);
$pesoAtual = $valor('weight', $novo ? '300' : (string) $adminProduto['weight_grams']);

$raizMarcada = static function (int $raiz) use ($marcadas, $subs): bool {
    if (in_array($raiz, $marcadas, true)) {
        return true;
    }

    foreach (array_keys($subs) as $pai) {
        if ((int) $pai === $raiz) {
            return true;
        }
    }

    return false;
};
?>
<p class="admin-crumb">
	<a href="<?= $escape($urlDoEstoque) ?>">Estoque</a>
	<span aria-hidden="true">/</span>
	<span aria-current="page"><?= $novo ? 'Novo modelo' : $escape((string) $adminProduto['name']) ?></span>
</p>

<header class="admin-head admin-head--row">
	<div>
		<p class="admin-head__eyebrow">Catálogo</p>
		<h1 class="admin-head__title"><?= $novo ? 'Novo modelo' : 'Editar modelo' ?></h1>

		<?php if ($novo || $adminPrecos === []): ?>
			<p class="admin-head__text">A tela é a página do item: digite direto onde o texto vai aparecer na loja.</p>
		<?php else: ?>
			<p class="admin-head__text">
				<?= $escape((string) $adminPrecos['price']) ?>
				<?php if ($adminPrecos['old'] !== null): ?>
					<span class="admin-product__old"><?= $escape((string) $adminPrecos['old']) ?></span>
					<span class="admin-table__off">-<?= (int) $adminPrecos['discount'] ?>%</span>
				<?php endif; ?>
				· <?= (int) $estoqueTotal ?> peça<?= $estoqueTotal === 1 ? '' : 's' ?> em estoque
				· <?= $adminProduto['is_active'] ? 'na loja' : 'fora de linha' ?>
			</p>
		<?php endif; ?>
	</div>

	<p class="admin-head__actions">
		<?php if (!$novo && $adminProduto['is_active']): ?>
			<a class="admin-link-button" href="/produto/<?= $escape((string) $adminProduto['slug']) ?>" target="_blank" rel="noopener">Ver na loja</a>
		<?php endif; ?>
		<a class="admin-link-button" href="<?= $escape($urlDoEstoque) ?>">Voltar ao estoque</a>
	</p>
</header>

<?php if ($adminErros !== []): ?>
	<div class="admin-alert" role="alert">
		<p class="admin-alert__title">Confira o formulário:</p>
		<ul class="admin-alert__list">
			<?php foreach ($adminErros as $erro): ?>
				<li><?= $escape($erro) ?></li>
			<?php endforeach; ?>
		</ul>
	</div>
<?php endif; ?>

<div class="admin-pdp" data-pdp>
	<div class="admin-pdp__grid">
		<div class="admin-pdp__media<?= $novo ? ' admin-pdp__media--nova' : '' ?>">
			<span class="admin-pdp__off" data-pdp-off hidden>-0%</span>

			<?php if ($novo): ?>
				<div class="admin-drop admin-drop--pdp" data-upload>
					<div class="admin-drop__zone">
						<span class="admin-drop__badge" aria-hidden="true">+</span>
						<span class="admin-drop__title">Foto da peça</span>
						<span class="admin-drop__hint">
							Arraste ou clique. JPG, PNG ou WebP, até <?= $escape($adminLimiteFotos) ?>,
							no máximo <?= (int) $adminMaxFotos ?> fotos — a primeira é a da vitrine.
						</span>
						<input
							class="admin-drop__input"
							id="fotos"
							name="photos[]"
							type="file"
							accept="image/jpeg,image/png,image/webp"
							multiple
							form="produto-form"
							aria-label="Fotos da peça"
						>
					</div>

					<ul class="admin-drop__files" data-upload-preview hidden></ul>
					<p class="admin-drop__count" data-upload-count hidden></p>
				</div>
			<?php else: ?>
				<section class="admin-pdp__gallery" aria-labelledby="fotos-titulo">
					<h2 class="admin-pdp__label" id="fotos-titulo">Fotos do item</h2>

					<?php if ($principal === null): ?>
						<p class="admin-product__empty">Nenhuma foto enviada ainda. A loja mostra a imagem padrão até a primeira foto.</p>
					<?php else: ?>
						<figure class="admin-product__main">
							<img src="<?= $escape((string) $principal['path']) ?>" alt="<?= $escape((string) $principal['alt']) ?>" width="600" height="800">
							<figcaption class="admin-product__caption">Foto principal</figcaption>
						</figure>

						<p class="field__hint">A primeira foto é a principal. As setas mudam a ordem e a descrição é lida por quem usa leitor de tela (e aparece na busca de imagens).</p>

						<ol class="admin-photos">
							<?php foreach ($adminProduto['images'] as $indice => $foto): ?>
								<?php $campoAlt = 'foto-alt-' . (int) $foto['id']; ?>
								<li class="admin-photos__item">
									<img src="<?= $escape((string) $foto['path']) ?>" alt="<?= $escape((string) $foto['alt']) ?>" width="160" height="200" loading="lazy">

									<span class="admin-photos__label">
										<?= $indice === 0 ? 'Foto principal' : 'Foto ' . ($indice + 1) ?>
									</span>

									<div class="admin-photos__tools">
										<form method="post" action="<?= $escape($urlDoProduto . '/foto/' . (int) $foto['id'] . '/subir') ?>">
											<?= Csrf::field() ?>
											<?php foreach ($adminVoltar as $campo => $info): ?>
												<input type="hidden" name="<?= $escape((string) $campo) ?>" value="<?= $escape((string) $info) ?>">
											<?php endforeach; ?>

											<button class="admin-photos__arrow" type="submit" aria-label="Subir a foto <?= $indice + 1 ?>" title="Subir"<?= $indice === 0 ? ' disabled' : '' ?>>↑</button>
										</form>

										<form method="post" action="<?= $escape($urlDoProduto . '/foto/' . (int) $foto['id'] . '/descer') ?>">
											<?= Csrf::field() ?>
											<?php foreach ($adminVoltar as $campo => $info): ?>
												<input type="hidden" name="<?= $escape((string) $campo) ?>" value="<?= $escape((string) $info) ?>">
											<?php endforeach; ?>

											<button class="admin-photos__arrow" type="submit" aria-label="Descer a foto <?= $indice + 1 ?>" title="Descer"<?= $indice === $totalFotos - 1 ? ' disabled' : '' ?>>↓</button>
										</form>

										<form method="post" action="<?= $escape($urlDoProduto . '/foto/remover') ?>">
											<?= Csrf::field() ?>
											<input type="hidden" name="image_id" value="<?= (int) $foto['id'] ?>">
											<?php foreach ($adminVoltar as $campo => $info): ?>
												<input type="hidden" name="<?= $escape((string) $campo) ?>" value="<?= $escape((string) $info) ?>">
											<?php endforeach; ?>

											<button
												class="admin-icon-button admin-icon-button--danger"
												type="submit"
												aria-label="<?= $indice === 0 ? 'Apagar a foto principal' : 'Apagar esta foto' ?>"
												title="Apagar foto"
											>
												<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16"/><path d="M9.5 7V5h5v2"/><path d="M6.5 7l1 13h9l1-13"/><path d="M10.5 11v5.5"/><path d="M13.5 11v5.5"/></svg>
											</button>
										</form>
									</div>

									<form class="admin-photos__alt" method="post" action="<?= $escape($urlDoProduto . '/foto/' . (int) $foto['id']) ?>">
										<?= Csrf::field() ?>
										<?php foreach ($adminVoltar as $campo => $info): ?>
											<input type="hidden" name="<?= $escape((string) $campo) ?>" value="<?= $escape((string) $info) ?>">
										<?php endforeach; ?>

										<label class="field__label" for="<?= $escape($campoAlt) ?>">Descrição</label>
										<input class="field__input" id="<?= $escape($campoAlt) ?>" name="alt" type="text" maxlength="160" value="<?= $escape((string) $foto['alt']) ?>">
										<button class="admin-link-button" type="submit">Salvar descrição</button>
									</form>
								</li>
							<?php endforeach; ?>
						</ol>
					<?php endif; ?>

					<form class="admin-drop admin-drop--pdp" data-upload method="post" action="<?= $escape($urlDoProduto . '/foto') ?>" enctype="multipart/form-data">
						<?= Csrf::field() ?>
						<?php foreach ($adminVoltar as $campo => $info): ?>
							<input type="hidden" name="<?= $escape((string) $campo) ?>" value="<?= $escape((string) $info) ?>">
						<?php endforeach; ?>

						<div class="admin-drop__zone">
							<span class="admin-drop__badge" aria-hidden="true">+</span>
							<span class="admin-drop__title">Arraste as fotos para cá ou clique para escolher</span>
							<span class="admin-drop__hint">
								JPG, PNG ou WebP, até <?= $escape($adminLimiteFotos) ?>.
								<?= $totalFotos ?> de <?= (int) $adminMaxFotos ?> fotos usadas — a primeira é a da vitrine.
							</span>
							<input
								class="admin-drop__input"
								id="foto"
								name="imagens[]"
								type="file"
								accept="image/jpeg,image/png,image/webp"
								multiple
								required
								aria-label="Enviar fotos do produto"
							>
						</div>

						<ul class="admin-drop__files" data-upload-preview hidden></ul>
						<p class="admin-drop__count" data-upload-count hidden></p>

						<button class="button" type="submit" data-upload-submit>Enviar fotos</button>
					</form>
				</section>
			<?php endif; ?>
		</div>

		<form class="admin-pdp__info" id="produto-form" method="post" action="<?= $escape($urlDoProduto) ?>" enctype="multipart/form-data">
			<?= Csrf::field() ?>
			<?php foreach ($adminVoltar as $campo => $info): ?>
				<input type="hidden" name="<?= $escape((string) $campo) ?>" value="<?= $escape((string) $info) ?>">
			<?php endforeach; ?>

			<input type="hidden" name="voltar_para" value="<?= $escape($urlDoProduto) ?>">

			<fieldset class="admin-pdp__eyebrow" data-categories-field>
				<legend class="admin-visually-hidden">Categoria</legend>

				<details class="field__combo" data-categories-menu>
					<summary class="admin-pdp__eyebrow-trigger">
						<span data-categories-summary>Escolha as categorias</span>
						<svg viewBox="0 0 12 8" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 1.5 6 6.5l5-5"/></svg>
					</summary>

					<ul class="field__combo__panel" role="listbox" aria-multiselectable="true" aria-label="Categorias">
						<?php foreach ($adminCategorias as $categoria): ?>
							<?php $raiz = (int) $categoria['id']; ?>
							<li class="field__combo__item">
								<label class="field__combo__option">
									<input
										class="field__combo__check"
										type="checkbox"
										name="categories[]"
										value="<?= $raiz ?>"
										data-category-toggle
										data-category-name="<?= $escape((string) $categoria['name']) ?>"
										<?= $raizMarcada($raiz) ? 'checked' : '' ?>
									>
									<span class="field__combo__check-mark" aria-hidden="true">
										<svg viewBox="0 0 12 10" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 5.5 4.5 9 11 1.5"/></svg>
									</span>
									<span><?= $escape((string) $categoria['name']) ?></span>
								</label>
							</li>
						<?php endforeach; ?>
					</ul>
				</details>

				<ul class="field__chips" data-categories-chips></ul>

				<?php foreach ($adminCategorias as $categoria): ?>
					<?php if ($categoria['children'] === []) {
						continue;
					} ?>
					<?php
						$raiz = (int) $categoria['id'];
						$filhoAtual = (int) ($subs[$raiz] ?? 0);
					?>
					<div class="field__subcategory" data-category-sub-for="<?= $raiz ?>" <?= $raizMarcada($raiz) ? '' : 'hidden' ?>>
						<label class="admin-visually-hidden" for="sub-<?= $raiz ?>">Subcategoria de <?= $escape((string) $categoria['name']) ?></label>
						<select class="field__input field__input--inline" id="sub-<?= $raiz ?>" name="subcategorias[<?= $raiz ?>]">
							<option value="">Fica em <?= $escape((string) $categoria['name']) ?></option>
							<?php foreach ($categoria['children'] as $filho): ?>
								<option value="<?= (int) $filho['id'] ?>" <?= $filhoAtual === (int) $filho['id'] ? 'selected' : '' ?>><?= $escape((string) $filho['name']) ?></option>
							<?php endforeach; ?>
						</select>
					</div>
				<?php endforeach; ?>
			</fieldset>

			<label class="admin-visually-hidden" for="name">Nome da peça</label>
			<input
				class="admin-pdp__title"
				id="name"
				name="name"
				type="text"
				maxlength="120"
				required
				placeholder="Nome da peça"
				value="<?= $escape($valor('name', $novo ? '' : (string) $adminProduto['name'])) ?>"
			>

			<p class="admin-pdp__meta">
				<label class="admin-pdp__inline">
					<span class="admin-visually-hidden">Cor</span>
					<input
						class="admin-pdp__field admin-pdp__field--meta"
						id="color"
						name="color"
						type="text"
						maxlength="40"
						required
						placeholder="cor"
						list="admin-pdp-cores"
						autocomplete="off"
						value="<?= $escape($corAtual) ?>"
					>
				</label>

				<span class="admin-pdp__dot" aria-hidden="true">·</span>

				<label class="admin-pdp__inline">
					<span class="admin-visually-hidden">Material</span>
					<input
						class="admin-pdp__field admin-pdp__field--meta"
						id="material"
						name="material"
						type="text"
						maxlength="80"
						required
						placeholder="material"
						value="<?= $escape($valor('material', $novo ? 'algodão 100%' : (string) $adminProduto['material'])) ?>"
					>
				</label>
			</p>

			<datalist id="admin-pdp-cores">
				<?php foreach ($adminCores as $cor): ?>
					<option value="<?= $escape($cor) ?>"></option>
				<?php endforeach; ?>
			</datalist>

			<p class="admin-pdp__prices">
				<label class="admin-pdp__inline">
					<span class="admin-visually-hidden">Preço cheio</span>
					<input
						class="admin-pdp__field admin-pdp__field--old"
						id="compare_price"
						name="compare_price"
						type="text"
						inputmode="decimal"
						placeholder="preço cheio"
						value="<?= $escape($valor('compare_price', $comparativoAtual)) ?>"
					>
				</label>

				<label class="admin-pdp__inline admin-pdp__inline--price">
					<span class="admin-pdp__currency" aria-hidden="true">R$</span>
					<span class="admin-visually-hidden">Preço</span>
					<input
						class="admin-pdp__field admin-pdp__field--price"
						id="price"
						name="price"
						type="text"
						inputmode="decimal"
						required
						placeholder="0,00"
						value="<?= $escape($valor('price', $precoAtual)) ?>"
					>
				</label>
			</p>

			<?php if ($adminPixPercent > 0): ?>
				<p class="admin-pdp__pix"><span data-pdp-pix data-pix-discount="<?= $adminPixPercent ?>">R$ 0,00</span> no pix <span class="admin-pdp__pix-off">(<?= $escape('-' . $adminPixPercent . '%') ?>)</span></p>
			<?php endif; ?>

			<?php if ($novo): ?>
				<fieldset class="admin-pdp__sizes">
					<legend class="admin-pdp__label">Tamanho</legend>

					<div class="admin-choices admin-choices--pdp">
						<?php foreach ($adminTamanhos as $tamanho): ?>
							<?php $campoTamanho = 'tamanho-' . mb_strtolower($tamanho); ?>
							<input
								class="admin-choice__input"
								type="checkbox"
								id="<?= $escape($campoTamanho) ?>"
								name="sizes[]"
								value="<?= $escape($tamanho) ?>"
								<?= in_array($tamanho, $tamanhosMarcados, true) ? 'checked' : '' ?>
							>
							<label class="admin-choice admin-choice--pdp" for="<?= $escape($campoTamanho) ?>"><?= $escape($tamanho) ?></label>
						<?php endforeach; ?>
					</div>
				</fieldset>

				<p class="admin-pdp__stock">
					<label class="admin-pdp__inline">
						<span class="admin-visually-hidden">Saldo inicial por tamanho</span>
						<input
							class="admin-pdp__field admin-pdp__field--stock"
							id="initial_stock"
							name="initial_stock"
							type="number"
							min="0"
							max="<?= StockService::MAX_QUANTITY ?>"
							step="1"
							inputmode="numeric"
							value="<?= $escape($valor('initial_stock', '0')) ?>"
						>
						<span class="admin-pdp__stock-label">peças por tamanho</span>
					</label>
				</p>
			<?php else: ?>
				<div class="admin-pdp__sizes">
					<p class="admin-pdp__label">Tamanho</p>

					<div class="admin-choices admin-choices--pdp">
						<?php foreach ($adminProduto['variants'] as $variacao): ?>
							<span class="admin-choice admin-choice--pdp"><?= $escape((string) $variacao['size']) ?></span>
						<?php endforeach; ?>
					</div>
				</div>

				<p class="admin-pdp__stock">
					<span class="admin-pdp__stock-label"><?= (int) $estoqueTotal ?> peça<?= $estoqueTotal === 1 ? '' : 's' ?> no estoque — o saldo de cada tamanho está na tabela abaixo.</span>
				</p>
			<?php endif; ?>

			<div class="admin-pdp__details">
				<label class="admin-pdp__label" for="description">Detalhes</label>
				<textarea
					class="admin-pdp__description"
					id="description"
					name="description"
					rows="4"
					maxlength="2000"
					placeholder="Conte o tecido, a modelagem, a estampa e os cuidados."
				><?= $escape($valor('description', $novo ? '' : (string) $adminProduto['description'])) ?></textarea>
			</div>

			<p class="admin-save admin-save--pdp">
				<button class="button" type="submit"><?= $novo ? 'Criar modelo' : 'Salvar alterações' ?></button>
			</p>

			<details class="admin-pdp__config">
				<summary class="admin-pdp__config-summary">Ajustes do catálogo <span>endereço, peso e publicação</span></summary>

				<div class="admin-pdp__config-body">
					<div class="admin-field-row">
						<div class="field">
							<label class="field__label" for="slug">Endereço na loja</label>
							<input class="field__input" id="slug" name="slug" type="text" maxlength="140" placeholder="gerado pelo nome" value="<?= $escape($valor('slug', $novo ? '' : (string) $adminProduto['slug'])) ?>">
							<p class="field__hint">Fica em /produto/<?= $escape($valor('slug') !== '' ? $valor('slug') : 'nome-do-modelo') ?>. Deixe vazio para gerar pelo nome.</p>
						</div>

						<div class="field">
							<label class="field__label" for="weight">Peso do pacote (gramas)</label>
							<input class="field__input" id="weight" name="weight" type="text" inputmode="numeric" pattern="[0-9]*" maxlength="5" value="<?= $escape($pesoAtual) ?>">
							<p class="field__hint">Entra no frete dos Correios. Mínimo de 300 g.</p>
						</div>
					</div>

					<label class="field field--check">
						<input class="field__check" type="checkbox" name="is_active" value="1" <?= $valor('is_active', $novo || $adminProduto['is_active'] ? '1' : '0') === '1' ? 'checked' : '' ?>>
						<span class="field__check-label"><?= $novo ? 'Na loja (desmarcado já nasce fora de linha)' : 'Na loja (desmarcado deixa o produto fora de linha)' ?></span>
					</label>

					<?php if (!$novo && $adminCores !== []): ?>
						<div class="field">
							<p class="field__label">Cores já usadas</p>
							<ul class="admin-pdp__cores">
								<?php foreach ($adminCores as $cor): ?>
									<li class="admin-pdp__cor">
										<span><?= $escape($cor) ?></span>
										<button
											class="admin-icon-button admin-icon-button--danger"
											type="submit"
											formaction="<?= $escape($urlDoProduto . '/cor/apagar') ?>"
											formnovalidate
											name="cor_apagar"
											value="<?= $escape($cor) ?>"
											aria-label="Apagar a cor <?= $escape($cor) ?> da lista"
											title="Apagar <?= $escape($cor) ?>"
										>
											<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12"/><path d="M18 6L6 18"/></svg>
										</button>
									</li>
								<?php endforeach; ?>
							</ul>
							<p class="field__hint">O × tira a cor da lista — só se não houver peça em estoque com ela.</p>
						</div>
					<?php endif; ?>
				</div>
			</details>
		</form>
	</div>

	<?php if (!$novo): ?>
		<section class="admin-pdp__variants" aria-labelledby="tamanhos-titulo">
			<h2 class="admin-pdp__label" id="tamanhos-titulo">Saldo por tamanho</h2>
			<p class="field__hint">Digite o saldo e salve. É o mesmo saldo da tela de estoque, tamanho por tamanho.</p>

			<div class="admin-table-wrap">
				<table class="admin-table">
					<thead>
						<tr>
							<th scope="col">Tamanho</th>
							<th scope="col">SKU</th>
							<th scope="col">Saldo</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ($adminProduto['variants'] as $variacao): ?>
							<?php $campoSaldo = 'saldo-tamanho-' . (int) $variacao['id']; ?>
							<tr>
								<td><?= $escape((string) $variacao['size']) ?></td>
								<td class="admin-table__muted admin-table__sku"><?= $escape((string) $variacao['sku']) ?></td>
								<td>
									<form class="stock-form" method="post" action="<?= $escape($urlDoProduto . '/saldo') ?>">
										<?= Csrf::field() ?>
										<input type="hidden" name="variant_id" value="<?= (int) $variacao['id'] ?>">
										<input type="hidden" name="atual" value="<?= (int) $variacao['quantity'] ?>">
										<?php foreach ($adminVoltar as $campo => $info): ?>
											<input type="hidden" name="<?= $escape((string) $campo) ?>" value="<?= $escape((string) $info) ?>">
										<?php endforeach; ?>

										<label class="admin-visually-hidden" for="<?= $escape($campoSaldo) ?>">Saldo do tamanho <?= $escape((string) $variacao['size']) ?></label>
										<input class="stock-form__input" id="<?= $escape($campoSaldo) ?>" name="quantity" type="number" min="0" max="<?= StockService::MAX_QUANTITY ?>" step="1" inputmode="numeric" value="<?= (int) $variacao['quantity'] ?>" required>

										<?php $campoMotivo = 'motivo-tamanho-' . (int) $variacao['id']; ?>
										<label class="admin-visually-hidden" for="<?= $escape($campoMotivo) ?>">Motivo do ajuste do tamanho <?= $escape((string) $variacao['size']) ?></label>
										<input class="stock-form__reason" id="<?= $escape($campoMotivo) ?>" name="reason" type="text" maxlength="120" placeholder="Motivo" autocomplete="off">

										<button class="stock-form__save" type="submit">Salvar</button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</section>
	<?php endif; ?>
</div>

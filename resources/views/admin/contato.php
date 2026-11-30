<?php

declare(strict_types=1);

use App\Support\Csrf;

/*
 * Contato no painel: os dois canais que a página pública exibe.
 *
 * O WhatsApp é gravado só com dígitos (país + DDD + número) e o Instagram sem o
 * @; a página pública monta o link e o rótulo a partir disso. As mensagens do
 * formulário ficam na aba própria, Mensagens.
 *
 * @var array{whatsapp: string, instagram: string} $adminContato
 * @var list<string> $adminErros
 * @var array<string, string> $adminValores
 */

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$whatsapp = (string) ($adminValores['whatsapp'] ?? $adminContato['whatsapp'] ?? '');
$instagram = (string) ($adminValores['instagram'] ?? $adminContato['instagram'] ?? '');
$data = static fn (string $valor): string => $valor !== '' ? date('d/m/Y H:i', strtotime($valor)) : '—';

// A caixa completa vive em Mensagens; aqui ficam as cinco mais recentes.
$recentes = array_slice($adminMensagens, 0, 5);
?>
<p class="admin-crumb">
	<a href="/admin">Dashboard</a>
	<span aria-hidden="true">/</span>
	<span aria-current="page">Contato</span>
</p>

<header class="admin-head admin-head--row">
	<div>
		<p class="admin-head__eyebrow">Conteúdo</p>
		<h1 class="admin-head__title">Contato</h1>
		<p class="admin-head__text">Canais exibidos na página Contato da loja.</p>
	</div>

	<p class="admin-head__actions">
		<a class="admin-link-button" href="/admin/mensagens">Ver mensagens</a>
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

<section class="admin-panel" aria-labelledby="contato-canais-titulo">
	<h2 class="admin-panel__title" id="contato-canais-titulo">Canais de atendimento</h2>
	<p class="admin-panel__text">O que aparece na página de contato da loja. As mensagens do formulário ficam logo abaixo.</p>

	<form class="admin-contact__form" action="/admin/contato" method="post">
		<?= Csrf::field() ?>

		<div class="field">
			<label class="field__label" for="contato-whatsapp">WhatsApp</label>
			<input class="field__input" id="contato-whatsapp" name="whatsapp" type="tel" maxlength="20" placeholder="11999999999" value="<?= $escape($whatsapp) ?>">
			<p class="field__hint">Só números, com DDD. O país (55) é opcional — ex.: 11999999999.</p>
		</div>

		<div class="field">
			<label class="field__label" for="contato-instagram">Instagram</label>
			<input class="field__input" id="contato-instagram" name="instagram" type="text" maxlength="31" placeholder="obsyrium.store" value="<?= $escape($instagram) ?>">
			<p class="field__hint">Só o @, sem link — ex.: obsyrium.store.</p>
		</div>

		<p class="admin-contact__actions">
			<button class="button" type="submit">Salvar canais</button>
		</p>
	</form>
</section>

<section class="admin-panel" aria-labelledby="contato-mensagens-titulo">
	<h2 class="admin-panel__title" id="contato-mensagens-titulo">
		Mensagens recebidas
		<span class="admin-cats__count"><?= (int) ($adminMensagensContagem['todas'] ?? 0) ?></span>
	</h2>

	<p class="admin-panel__text">As cinco mais recentes. A caixa completa, com lixeira e filtros, fica em <a href="/admin/mensagens">Mensagens</a>.</p>

	<?php if ($recentes === []): ?>
		<?php
		$vazio = [
			'titulo' => 'Nenhuma mensagem recebida ainda',
			'texto' => 'O formulário de contato da loja entrega as mensagens aqui.',
			'icone' => 'inbox',
		];
		require __DIR__ . '/../partials/admin-empty.php';
		?>
	<?php else: ?>
		<div class="admin-table-wrap">
			<table class="admin-table">
				<thead>
					<tr>
						<th scope="col">Quando</th>
						<th scope="col">Contato</th>
						<th scope="col">Mensagem</th>
					</tr>
				</thead>

				<tbody>
					<?php foreach ($recentes as $mensagem): ?>
						<tr>
							<td class="admin-contact__date"><?= $escape($data($mensagem['created_at'])) ?></td>
							<td>
								<strong><?= $escape($mensagem['name']) ?></strong><br>
								<a href="mailto:<?= $escape($mensagem['email']) ?>"><?= $escape($mensagem['email']) ?></a>
							</td>
							<td class="admin-contact__message"><?= nl2br($escape($mensagem['message'])) ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<?php if (count($adminMensagens) > count($recentes)): ?>
			<p class="admin-panel__text"><a class="admin-link-button" href="/admin/mensagens">Ver todas as <?= count($adminMensagens) ?> mensagens</a></p>
		<?php endif; ?>
	<?php endif; ?>
</section>

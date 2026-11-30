<?php

declare(strict_types=1);

/*
 * 405: o caminho existe, mas não atende o método pedido. O cabeçalho `Allow`
 * da resposta diz quais métodos valem; a tela só explica o que houve.
 */

$errorStatus = 405;
$errorEyebrow = 'Erro 405';
$errorTitle = 'Método não permitido';
$errorMessage = 'Esta página não aceita esse tipo de envio.';
$errorHint = 'Volte para a vitrine e siga pelos links e formulários da loja.';

require __DIR__ . '/layout.php';

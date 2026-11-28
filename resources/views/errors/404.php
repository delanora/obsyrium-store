<?php

declare(strict_types=1);

/*
 * 404: endereço que não existe mais ou nunca existiu. Sem detalhes de rota ou
 * de banco na tela; o caminho de volta fica nos botões.
 */

$errorStatus = 404;
$errorEyebrow = 'Erro 404';
$errorTitle = 'Página não encontrada';
$errorMessage = 'O endereço que você abriu não existe ou foi movido de lugar.';
$errorHint = 'Confira o link ou volte para a vitrine para continuar comprando.';

require __DIR__ . '/layout.php';

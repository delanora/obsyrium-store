<?php

declare(strict_types=1);

/*
 * 500: falha inesperada. O detalhe técnico fica no log; a tela diz apenas o
 * necessário e oferece a vitrine e o contato.
 */

$errorStatus = 500;
$errorEyebrow = 'Erro 500';
$errorTitle = 'Algo saiu do esperado';
$errorMessage = 'Não foi possível concluir esta página agora. O erro ficou registrado para a loja.';
$errorHint = 'Tente de novo em alguns instantes. Se continuar, fale com a loja.';

require __DIR__ . '/layout.php';

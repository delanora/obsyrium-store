<?php

declare(strict_types=1);

/*
 * 403: envio sem token CSRF válido, conta sem permissão ou acesso que a sessão
 * não confirma. O cliente precisa saber que o problema é o envio, não ele.
 */

$errorStatus = 403;
$errorEyebrow = 'Erro 403';
$errorTitle = 'Acesso negado';
$errorMessage = 'Não foi possível validar este envio. A página pode ter ficado aberta por muito tempo ou a sua sessão expirou.';
$errorHint = 'Recarregue a página e envie de novo.';

require __DIR__ . '/layout.php';

<?php

declare(strict_types=1);

/*
 * Router do servidor embutido usado nos testes HTTP.
 *
 * Carrega o ambiente normal e troca só o nome do banco para o descartável
 * antes de entregar a requisição ao front controller. Assim as rotas, o
 * middleware e as sessões rodam de verdade, sem tocar na base da loja.
 *
 * Uso (a partir da raiz):
 *   php -S 127.0.0.1:<porta> -t public tests/Support/http-router.php
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Config\Env;

Env::load(dirname(__DIR__, 2) . '/.env');

// Mesmo isolamento do bootstrap: o servidor de teste não enxerga as
// credenciais reais do Google, só as que o teste passar por putenv().
Env::load(dirname(__DIR__, 2) . '/tests/env.testing', true);

$teste = getenv('TEST_DB_DATABASE');

if ($teste === false || $teste === '') {
    $teste = 'obsyrium_store_test';
}

$producao = (string) Env::get('DB_DATABASE', '');

if (!str_ends_with($teste, '_test') || $teste === $producao) {
    fwrite(STDERR, sprintf(
        "http-router: banco de testes inválido (%s). Use um banco terminado em _test e diferente de DB_DATABASE.\n",
        $teste
    ));
    exit(1);
}

$propriedade = new ReflectionProperty(Env::class, 'values');
$propriedade->setAccessible(true);

$valores = $propriedade->getValue();
$valores['DB_DATABASE'] = $teste;

/*
 * E-mail nunca sai para a internet nos testes HTTP. Com TEST_SMTP_PORT, o
 * envio vai para o SMTP local do teste; sem ele, o SMTP fica incompleto e o
 * MailService falha antes de qualquer conexão.
 */
$smtp = getenv('TEST_SMTP_PORT');

if ($smtp !== false && $smtp !== '') {
    $valores['MAIL_HOST'] = '127.0.0.1';
    $valores['MAIL_PORT'] = (string) (int) $smtp;
    $valores['MAIL_ENCRYPTION'] = 'none';
    $valores['MAIL_USERNAME'] = 'teste@obsyrium.test';
    $valores['MAIL_PASSWORD'] = 'segredo';
    $valores['MAIL_FROM_ADDRESS'] = 'no-reply@obsyrium.test';
    $valores['MAIL_FROM_NAME'] = 'Obsyrium Store';
} else {
    $valores['MAIL_HOST'] = '';
    $valores['MAIL_USERNAME'] = '';
    $valores['MAIL_PASSWORD'] = '';
    $valores['MAIL_FROM_ADDRESS'] = '';
}

/*
 * O endereço público do servidor de teste vale como APP_URL para as telas que
 * montam link absoluto (canônico, retorno do OAuth). Sem isso o teste de
 * conexão do Melhor Envio cairia no domínio de produção.
 */
$appUrl = getenv('TEST_APP_URL');

if ($appUrl !== false && $appUrl !== '') {
    $valores['APP_URL'] = rtrim($appUrl, '/');
}

$propriedade->setValue(null, $valores);

require dirname(__DIR__, 2) . '/public/index.php';

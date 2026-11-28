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
$propriedade->setValue(null, $valores);

require dirname(__DIR__, 2) . '/public/index.php';

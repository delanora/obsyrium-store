<?php

declare(strict_types=1);

/*
 * Google falso para os testes de OAuth: responde ao endpoint de token e ao de
 * userinfo com o formato do Google de verdade. Roda com `php -S 127.0.0.1:porta
 * fake-google.php`, apontado por GOOGLE_TOKEN_URL e GOOGLE_USERINFO_URL.
 *
 * Não é código de produção: existe só para o teste do fluxo completo sem
 * credenciais reais.
 */

header('Content-Type: application/json; charset=UTF-8');

$caminho = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

if ($caminho === '/token') {
    parse_str((string) file_get_contents('php://input'), $corpo);

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
        || ($corpo['grant_type'] ?? '') !== 'authorization_code'
        || ($corpo['code'] ?? '') === ''
        || ($corpo['client_secret'] ?? '') === ''
    ) {
        http_response_code(400);
        echo '{"error":"invalid_request"}';

        return;
    }

    echo json_encode(['access_token' => 'token-falso', 'token_type' => 'Bearer', 'expires_in' => 3600]);

    return;
}

if ($caminho === '/userinfo') {
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer token-falso') {
        http_response_code(401);
        echo '{"error":"invalid_token"}';

        return;
    }

    // O e-mail vem na URL para o mesmo servidor falso servir contas diferentes
    // (cliente existente, e-mail novo no cadastro) sem reiniciar processo.
    echo json_encode([
        'sub' => '1234567890',
        'email' => (string) ($_GET['email'] ?? 'cliente@obsyrium.test'),
        'email_verified' => true,
        'name' => (string) ($_GET['name'] ?? 'Cliente Teste'),
    ]);

    return;
}

http_response_code(404);
echo '{"error":"not_found"}';

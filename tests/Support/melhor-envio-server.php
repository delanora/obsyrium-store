<?php

declare(strict_types=1);

/*
 * API falsa do Melhor Envio para os testes.
 *
 * Reproduz só o que a loja usa: a troca do código de autorização, a renovação
 * do token, a verificação das credenciais e o cálculo do frete. Assim o OAuth
 * é testado de ponta a ponta sem uma chamada real e sem depender de rede.
 *
 * Uso:
 *   php -S 127.0.0.1:<porta> tests/Support/melhor-envio-server.php
 */

header('Content-Type: application/json; charset=UTF-8');

/**
 * @param array<string, mixed> $dados
 */
function responder(int $status, array $dados): never
{
    http_response_code($status);
    echo json_encode($dados, JSON_UNESCAPED_UNICODE);

    exit;
}

$caminho = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$corpo = json_decode((string) file_get_contents('php://input'), true);
$corpo = is_array($corpo) ? $corpo : [];

if ($caminho === '/oauth/token') {
    $concessao = (string) ($corpo['grant_type'] ?? '');
    $segredo = (string) ($corpo['client_secret'] ?? '');

    if ($segredo !== 'segredo-bom') {
        responder(401, [
            'error' => 'invalid_client',
            'error_description' => 'Client Secret recusado',
        ]);
    }

    if ($concessao === 'authorization_code') {
        if ((string) ($corpo['code'] ?? '') === 'credencial-recusada') {
            responder(401, [
                'error' => 'invalid_client',
                'error_description' => 'Credenciais do aplicativo recusadas',
            ]);
        }

        if ((string) ($corpo['code'] ?? '') === 'codigo-bom') {
            responder(200, [
                'access_token' => 'acesso-1',
                'refresh_token' => 'renovacao-1',
                'expires_in' => 2592000,
            ]);
        }

        responder(400, [
            'error' => 'invalid_grant',
            'error_description' => 'Código de autorização já usado',
        ]);
    }

    if ($concessao === 'refresh_token') {
        $renovacao = (string) ($corpo['refresh_token'] ?? '');

        if ($renovacao === 'verificacao-de-credenciais') {
            responder(400, [
                'error' => 'invalid_grant',
                'error_description' => 'Refresh token de verificação',
            ]);
        }

        if ($renovacao === 'renovacao-boa') {
            responder(200, [
                'access_token' => 'acesso-renovado',
                'refresh_token' => 'renovacao-2',
                'expires_in' => 2592000,
            ]);
        }

        responder(401, [
            'error' => 'invalid_client',
            'error_description' => 'Refresh token expirado',
        ]);
    }

    responder(400, ['error' => 'unsupported_grant_type']);
}

if ($caminho === '/api/v2/me/shipment/calculate') {
    $autorizacao = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');

    if (!in_array($autorizacao, ['Bearer acesso-1', 'Bearer acesso-renovado'], true)) {
        responder(401, ['message' => 'Token de acesso inválido']);
    }

    if ((string) ($corpo['to']['postal_code'] ?? '') === '00000000') {
        responder(422, ['message' => 'CEP de destino inválido']);
    }

    responder(200, [
        [
            'id' => 1,
            'name' => 'PAC',
            'price' => '25,90',
            'delivery_time' => 5,
            'company' => ['name' => 'Correios'],
        ],
        [
            'id' => 2,
            'name' => 'SEDEX',
            'custom_price' => '40.00',
            'custom_delivery_time' => 2,
            'company' => ['name' => 'Correios'],
        ],
        ['id' => 3, 'name' => 'Sem preço', 'price' => '0'],
        ['message' => 'Serviço indisponível para este trecho'],
    ]);
}

responder(404, ['message' => 'Rota não encontrada']);

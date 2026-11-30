<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\HttpTestCase;

/**
 * Métodos HTTP pela pilha real: 405 com o cabeçalho `Allow` quando o caminho
 * existe para outro método, HEAD respondendo como o GET sem corpo e 404 quando
 * não há rota nenhuma.
 */
final class HttpMethodsTest extends HttpTestCase
{
    public function testMethodNotAllowedComesWithTheAllowList(): void
    {
        $resposta = $this->request('DELETE', '/robots.txt');

        $this->assertSame(405, $resposta['status']);
        $this->assertSame('GET, HEAD', $resposta['headers']['allow'] ?? '');
        $this->assertStringContainsString('Erro 405', $resposta['body'], 'A página de erro 405 deveria ser renderizada.');
    }

    public function testPostOnlyRouteRefusesGet(): void
    {
        $resposta = $this->request('GET', '/ideia');

        $this->assertSame(405, $resposta['status']);
        $this->assertSame('POST', $resposta['headers']['allow'] ?? '');
    }

    public function testUnknownPathIs404WithoutAllow(): void
    {
        $resposta = $this->request('GET', '/nao-existe');

        $this->assertSame(404, $resposta['status']);
        $this->assertArrayNotHasKey('allow', $resposta['headers'], 'Caminho inexistente não diz quais métodos aceita.');
    }

    public function testHeadAnswersLikeGetWithoutABody(): void
    {
        $get = $this->request('GET', '/robots.txt');
        $head = $this->request('HEAD', '/robots.txt');

        $this->assertSame(200, $get['status']);
        $this->assertSame(200, $head['status'], 'HEAD deveria ser atendido pela rota de leitura.');
        $this->assertSame('', $head['body'], 'HEAD não envia corpo.');
        $this->assertSame($get['contentType'], $head['contentType']);
        $this->assertSame((string) strlen($get['body']), $head['headers']['content-length'] ?? '');
    }

    public function testHeadOnUnknownPathIs404WithoutBody(): void
    {
        $resposta = $this->request('HEAD', '/nao-existe');

        $this->assertSame(404, $resposta['status']);
        $this->assertSame('', $resposta['body']);
    }
}

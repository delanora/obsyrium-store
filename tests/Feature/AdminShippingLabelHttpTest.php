<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\OrderService;
use App\Services\StoreSettingsService;
use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Etiqueta de envio: folha de impressão com remetente, destinatário, peças e
 * rastreio, aberta pelo detalhe do pedido.
 *
 * O operador imprime (a capacidade é `pedidos.ver`, a mesma da lista de
 * separação); pedido inexistente responde 404, e sem sessão a rota manda para o
 * login do painel.
 */
final class AdminShippingLabelHttpTest extends HttpTestCase
{
    private string $cookie = '';

    private string $numero = '';

    protected function setUp(): void
    {
        parent::setUp();

        Fixtures::admin($this->pdo);
        $this->cookie = $this->loginAsAdmin();

        $usuario = Fixtures::user($this->pdo, 'cliente@obsyrium.test', true, '52998224725', 'Aracely Teste');
        $endereco = Fixtures::address($this->pdo, $usuario);
        $produto = Fixtures::product($this->pdo, 10);

        Fixtures::cartItem($this->pdo, $usuario, $produto['variant_id'], 2);

        $pedido = (new OrderService($this->pdo))->place($usuario, $endereco);

        $this->numero = (string) $pedido['number'];

        (new StoreSettingsService($this->pdo))->save([
            'legal_name' => 'Obsyrium Vestuário Ltda',
            'document' => '11.222.333/0001-81',
            'street' => 'Rua do Ateliê',
            'number' => '42',
            'complement' => '',
            'district' => 'Vila Madalena',
            'city' => 'São Paulo',
            'state' => 'SP',
            'postal_code' => '05432-000',
            'phone' => '',
        ]);
    }

    public function testLabelBringsSenderRecipientItemsAndCep(): void
    {
        $resposta = $this->request('GET', '/admin/pedidos/' . $this->numero . '/etiqueta', [], [], $this->cookie);

        $this->assertSame(200, $resposta['status']);
        $this->assertStringContainsString('text/html', $resposta['contentType']);
        $this->assertSame('no-store', $resposta['headers']['cache-control'] ?? '', 'Etiqueta não pode ficar em cache.');

        $this->assertStringContainsString('Etiqueta de envio', $resposta['body']);
        $this->assertStringContainsString('Cliente Teste', $resposta['body'], 'Destinatário é o nome copiado do endereço do pedido.');
        $this->assertStringContainsString('Rua Teste, 100', $resposta['body']);
        $this->assertStringContainsString('São Paulo/SP', $resposta['body']);
        $this->assertStringContainsString('CEP 01001-000', $resposta['body']);
        $this->assertStringContainsString('Obsyrium Vestuário Ltda', $resposta['body'], 'Remetente vem dos dados da loja.');
        $this->assertStringContainsString('CNPJ/CPF 11.222.333/0001-81', $resposta['body']);
        $this->assertStringContainsString($this->numero, $resposta['body']);
        $this->assertStringContainsString('Camiseta Teste 1', $resposta['body']);
    }

    public function testLabelShowsTrackingWhenTheOrderHasIt(): void
    {
        $this->assertNull((new OrderService($this->pdo))->changeStatus($this->numero, 'pago'));
        $this->assertNull((new OrderService($this->pdo))->changeStatus($this->numero, 'enviado'));
        $this->assertNull((new OrderService($this->pdo))->saveTracking($this->numero, 'AA123456789BR'));

        $resposta = $this->request('GET', '/admin/pedidos/' . $this->numero . '/etiqueta', [], [], $this->cookie);

        $this->assertSame(200, $resposta['status']);
        $this->assertStringContainsString('AA123456789BR', $resposta['body']);
    }

    public function testLabelWithoutStoreDataStillPrintsTheRecipient(): void
    {
        $this->pdo->exec("DELETE FROM settings WHERE name LIKE 'store\\_%'");

        $resposta = $this->request('GET', '/admin/pedidos/' . $this->numero . '/etiqueta', [], [], $this->cookie);

        $this->assertSame(200, $resposta['status']);
        $this->assertStringContainsString('Cliente Teste', $resposta['body']);
        $this->assertStringContainsString('Cadastre os dados da loja', $resposta['body']);
    }

    public function testOperatorCanPrintTheLabel(): void
    {
        Fixtures::admin($this->pdo, 'operador@obsyrium.test', true, 'Operadora');
        $this->pdo->exec("UPDATE admins SET role = 'operador' WHERE email = 'operador@obsyrium.test'");

        $cookie = $this->loginAsAdmin('operador@obsyrium.test');
        $resposta = $this->request('GET', '/admin/pedidos/' . $this->numero . '/etiqueta', [], [], $cookie);

        $this->assertSame(200, $resposta['status']);
    }

    public function testUnknownOrderAnswers404(): void
    {
        $resposta = $this->request('GET', '/admin/pedidos/OBS-999999/etiqueta', [], [], $this->cookie);

        $this->assertSame(404, $resposta['status']);
    }

    public function testLabelRequiresAdminSession(): void
    {
        $resposta = $this->request('GET', '/admin/pedidos/' . $this->numero . '/etiqueta');

        $this->assertSame(303, $resposta['status']);
        $this->assertSame('/admin/login', $resposta['location']);
    }
}

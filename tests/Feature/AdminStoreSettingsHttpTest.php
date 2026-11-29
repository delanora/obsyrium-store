<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Tela de dados da loja: formulário, validação, auditoria e permissão.
 *
 * A capacidade `loja.gerir` é só do administrador — o operador toca pedidos,
 * estoque e clientes, mas não muda o remetente que sai na etiqueta.
 */
final class AdminStoreSettingsHttpTest extends HttpTestCase
{
    private string $cookie = '';

    protected function setUp(): void
    {
        parent::setUp();

        Fixtures::admin($this->pdo);
        $this->cookie = $this->loginAsAdmin();
    }

    /**
     * @return array<string, string>
     */
    private function dados(): array
    {
        return [
            'legal_name' => 'Obsyrium Vestuário Ltda',
            'document' => '11.222.333/0001-81',
            'street' => 'Rua do Ateliê',
            'number' => '42',
            'complement' => '',
            'district' => 'Vila Madalena',
            'city' => 'São Paulo',
            'state' => 'SP',
            'postal_code' => '05432-000',
            'phone' => '(11) 99999-8888',
        ];
    }

    public function testPageShowsTheFormAndTheMissingState(): void
    {
        $pagina = $this->page('/admin/loja', $this->cookie);

        $this->assertStringContainsString('Dados da loja', $pagina['body']);
        $this->assertStringContainsString('Falta preencher o essencial', $pagina['body']);
        $this->assertStringContainsString('Endereço do remetente', $pagina['body']);
    }

    public function testSavingTheStoreDataIsAudited(): void
    {
        $painel = $this->page('/admin/loja', $this->cookie);

        $resposta = $this->request('POST', '/admin/loja', array_merge($this->dados(), [
            '_token' => $painel['csrf'],
        ]), [], $this->cookie);

        $this->assertSame(303, $resposta['status'], $resposta['body']);
        $this->assertSame('/admin/loja', $resposta['location']);
        $this->assertSame('Dados da loja salvos.', $this->flash($this->page('/admin/loja', $this->cookie)['body']));

        $depois = $this->page('/admin/loja', $this->cookie);

        $this->assertStringContainsString('Hoje a etiqueta sai com o bloco de devolução preenchido.', $depois['body']);
        $this->assertStringContainsString('Obsyrium Vestuário Ltda', $depois['body']);

        $registro = $this->pdo->query(
            'SELECT action, target_type, target_id, description FROM admin_audit_logs ORDER BY id DESC LIMIT 1'
        )->fetch();

        $this->assertIsArray($registro);
        $this->assertSame('loja.dados', (string) $registro['action']);
        $this->assertSame('loja', (string) $registro['target_type']);
        $this->assertNull($registro['target_id'], 'Dados da loja são configuração única, sem id de alvo.');
        $this->assertStringContainsString('Obsyrium', (string) $registro['description']);
    }

    public function testInvalidCepKeepsTheFormOpen(): void
    {
        $painel = $this->page('/admin/loja', $this->cookie);

        $resposta = $this->request('POST', '/admin/loja', array_merge($this->dados(), [
            'postal_code' => '123',
            '_token' => $painel['csrf'],
        ]), [], $this->cookie);

        $this->assertSame(200, $resposta['status']);
        $this->assertStringContainsString('CEP: informe os oito dígitos.', $resposta['body']);
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM settings WHERE name = 'store_legal_name'")->fetchColumn()
        );
    }

    public function testPostWithoutCsrfIsRefused(): void
    {
        $resposta = $this->request('POST', '/admin/loja', $this->dados(), [], $this->cookie);

        $this->assertSame(403, $resposta['status']);
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM settings WHERE name = 'store_legal_name'")->fetchColumn()
        );
    }

    public function testOperatorCannotOpenTheStoreSettings(): void
    {
        Fixtures::admin($this->pdo, 'operador@obsyrium.test', true, 'Operadora');
        $this->pdo->exec("UPDATE admins SET role = 'operador' WHERE email = 'operador@obsyrium.test'");

        $cookie = $this->loginAsAdmin('operador@obsyrium.test');
        $resposta = $this->request('GET', '/admin/loja', [], [], $cookie);

        $this->assertSame(403, $resposta['status']);
    }
}

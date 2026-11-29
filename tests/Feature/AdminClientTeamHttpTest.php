<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Clientes, equipe e auditoria pelas rotas do painel.
 *
 * CPF e telefone aparecem mascarados na ficha; desativar conta não apaga nada e
 * deixa rastro na auditoria; ninguém rebaixa ou desativa a própria conta.
 */
final class AdminClientTeamHttpTest extends HttpTestCase
{
    private string $cookie = '';

    private int $adminId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminId = Fixtures::admin($this->pdo);
        $this->cookie = $this->loginAsAdmin();
    }

    public function testClientListAndDetailMaskDocumentAndPhone(): void
    {
        $usuario = Fixtures::user($this->pdo);
        Fixtures::address($this->pdo, $usuario);

        $lista = $this->page('/admin/clientes', $this->cookie)['body'];

        $this->assertStringContainsString('cliente@obsyrium.test', $lista);
        $this->assertStringContainsString('Cliente Teste', $lista);

        $ficha = $this->page('/admin/clientes/' . $usuario, $this->cookie)['body'];

        $this->assertStringContainsString('***.***.***-25', $ficha);
        $this->assertStringContainsString('(11) *****-8888', $ficha);
        $this->assertStringNotContainsString('52998224725', $ficha);
        $this->assertStringNotContainsString('11999998888', $ficha);
        $this->assertStringContainsString('Rua Teste', $ficha);
        $this->assertStringContainsString('São Paulo', $ficha);
    }

    public function testDeactivatingAndReactivatingAClientLeavesAuditTrail(): void
    {
        $usuario = Fixtures::user($this->pdo);
        $ficha = $this->page('/admin/clientes/' . $usuario, $this->cookie);

        $desativar = $this->request(
            'POST',
            '/admin/clientes/' . $usuario . '/situacao',
            ['is_active' => '0', '_token' => $ficha['csrf']],
            [],
            $this->cookie
        );

        $this->assertSame(303, $desativar['status']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT is_active FROM users WHERE id = ' . $usuario)->fetchColumn());
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM users WHERE id = ' . $usuario)->fetchColumn(),
            'Desativar não apaga a conta.'
        );

        $registro = $this->pdo->query('SELECT action, description FROM admin_audit_logs ORDER BY id DESC LIMIT 1')->fetch();

        $this->assertIsArray($registro);
        $this->assertSame('cliente.situacao', (string) $registro['action']);
        $this->assertStringContainsString('desativado', (string) $registro['description']);

        $ficha = $this->page('/admin/clientes/' . $usuario, $this->cookie);

        $reativar = $this->request(
            'POST',
            '/admin/clientes/' . $usuario . '/situacao',
            ['is_active' => '1', '_token' => $ficha['csrf']],
            [],
            $this->cookie
        );

        $this->assertSame(303, $reativar['status']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT is_active FROM users WHERE id = ' . $usuario)->fetchColumn());
        $this->assertStringContainsString('Cliente reativado.', $this->flash($this->page('/admin/clientes/' . $usuario, $this->cookie)['body']));
    }

    public function testAuditPageListsAndFiltersTheActions(): void
    {
        $usuario = Fixtures::user($this->pdo);
        $ficha = $this->page('/admin/clientes/' . $usuario, $this->cookie);

        $this->request(
            'POST',
            '/admin/clientes/' . $usuario . '/situacao',
            ['is_active' => '0', '_token' => $ficha['csrf']],
            [],
            $this->cookie
        );

        $pagina = $this->page('/admin/auditoria', $this->cookie)['body'];

        $this->assertStringContainsString('Situação do cliente', $pagina);
        $this->assertStringContainsString('admin@obsyrium.test', $pagina);
        $this->assertStringContainsString('desativado', $pagina);

        $filtrada = $this->page('/admin/auditoria?acao=cliente.situacao', $this->cookie)['body'];

        $this->assertStringContainsString('Situação do cliente', $filtrada);
        $this->assertStringNotContainsString('Nada registrado neste tipo de ação', $filtrada);
    }

    public function testCreateTeamMemberWithRoleAndHashedPassword(): void
    {
        $equipe = $this->page('/admin/equipe', $this->cookie);

        $resposta = $this->request('POST', '/admin/equipe', [
            'name' => 'Maria Operadora',
            'email' => 'maria@obsyrium.test',
            'role' => 'operador',
            'password' => 'SenhaForte1!',
            'password_confirmation' => 'SenhaForte1!',
            '_token' => $equipe['csrf'],
        ], [], $this->cookie);

        $this->assertSame(303, $resposta['status']);

        $linha = $this->pdo->query("SELECT role, password, is_active FROM admins WHERE email = 'maria@obsyrium.test'")->fetch();

        $this->assertIsArray($linha);
        $this->assertSame('operador', (string) $linha['role']);
        $this->assertTrue(password_verify('SenhaForte1!', (string) $linha['password']));
        $this->assertSame(1, (int) $linha['is_active']);

        $registro = (string) $this->pdo->query("SELECT description FROM admin_audit_logs WHERE action = 'equipe.criada' ORDER BY id DESC LIMIT 1")->fetchColumn();

        $this->assertStringContainsString('maria@obsyrium.test', $registro);
        $this->assertStringContainsString('Operador', $registro);
    }

    public function testTeamFormValidatesAndProtectsTheLastAdmin(): void
    {
        $equipe = $this->page('/admin/equipe', $this->cookie);

        $invalido = $this->request('POST', '/admin/equipe', [
            'name' => 'A',
            'email' => 'invalido',
            'role' => 'admin',
            'password' => '123',
            'password_confirmation' => '321',
            '_token' => $equipe['csrf'],
        ], [], $this->cookie);

        $this->assertSame(200, $invalido['status']);
        $this->assertStringContainsString('O nome precisa ter de 3 a 120 caracteres.', $invalido['body']);
        $this->assertStringContainsString('Informe um e-mail válido.', $invalido['body']);
        $this->assertStringContainsString('A senha precisa ter ao menos 8 caracteres.', $invalido['body']);
        $this->assertStringContainsString('As senhas não conferem.', $invalido['body']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM admins')->fetchColumn());

        $propria = $this->request(
            'POST',
            '/admin/equipe/' . $this->adminId . '/situacao',
            ['_token' => $equipe['csrf']],
            [],
            $this->cookie
        );

        $this->assertSame(303, $propria['status']);
        $this->assertStringContainsString(
            'Você não pode desativar a própria conta.',
            $this->flash($this->page('/admin/equipe', $this->cookie)['body'])
        );
        $this->assertSame(1, (int) $this->pdo->query('SELECT is_active FROM admins WHERE id = ' . $this->adminId)->fetchColumn());

        $papelProprio = $this->request(
            'POST',
            '/admin/equipe/' . $this->adminId . '/papel',
            ['role' => 'operador', '_token' => $equipe['csrf']],
            [],
            $this->cookie
        );

        $this->assertSame(303, $papelProprio['status']);
        $this->assertSame('admin', (string) $this->pdo->query('SELECT role FROM admins WHERE id = ' . $this->adminId)->fetchColumn());
    }

    public function testChangingAnotherMembersRoleIsAudited(): void
    {
        $this->pdo->prepare('INSERT INTO admins (name, email, password, role) VALUES (?, ?, ?, ?)')->execute([
            'Bruno Operador',
            'bruno@obsyrium.test',
            password_hash(Fixtures::PASSWORD, PASSWORD_ARGON2ID),
            'operador',
        ]);

        $id = (int) $this->pdo->lastInsertId();
        $equipe = $this->page('/admin/equipe', $this->cookie);

        $resposta = $this->request(
            'POST',
            '/admin/equipe/' . $id . '/papel',
            ['role' => 'admin', '_token' => $equipe['csrf']],
            [],
            $this->cookie
        );

        $this->assertSame(303, $resposta['status']);
        $this->assertSame('admin', (string) $this->pdo->query('SELECT role FROM admins WHERE id = ' . $id)->fetchColumn());

        $descricao = (string) $this->pdo->query("SELECT description FROM admin_audit_logs WHERE action = 'equipe.papel' ORDER BY id DESC LIMIT 1")->fetchColumn();

        $this->assertStringContainsString('Administrador', $descricao);
    }
}

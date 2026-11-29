<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Minha conta: troca de senha do administrador logado.
 *
 * A senha atual é exigida, a nova precisa passar na régua de `Password` e ser
 * diferente da antiga, e o sucesso troca o hash, gira a sessão e deixa linha na
 * auditoria.
 */
final class AdminPasswordHttpTest extends HttpTestCase
{
    private string $cookie = '';

    private int $adminId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminId = Fixtures::admin($this->pdo);
        $this->cookie = $this->loginAsAdmin();
    }

    public function testPageShowsTheAccountAndThePasswordForm(): void
    {
        $pagina = $this->page('/admin/conta', $this->cookie);

        $this->assertStringContainsString('Minha conta', $pagina['body']);
        $this->assertStringContainsString('admin@obsyrium.test', $pagina['body']);
        $this->assertStringContainsString('Administrador', $pagina['body']);
        $this->assertStringContainsString('Trocar senha', $pagina['body']);
    }

    public function testWrongCurrentPasswordIsRefused(): void
    {
        $painel = $this->page('/admin/conta', $this->cookie);

        $resposta = $this->request('POST', '/admin/conta/senha', [
            'current_password' => 'SenhaErrada1!',
            'password' => 'SenhaNova123!',
            'password_confirmation' => 'SenhaNova123!',
            '_token' => $painel['csrf'],
        ], [], $this->cookie);

        $this->assertSame(200, $resposta['status']);
        $this->assertStringContainsString('A senha atual não confere.', $resposta['body']);
        $this->assertTrue($this->senhaContinua(Fixtures::PASSWORD), 'Nada pode ter mudado.');
    }

    public function testNewPasswordTooShortOrMismatchedIsRefused(): void
    {
        $painel = $this->page('/admin/conta', $this->cookie);

        $curta = $this->request('POST', '/admin/conta/senha', [
            'current_password' => Fixtures::PASSWORD,
            'password' => 'curta',
            'password_confirmation' => 'curta',
            '_token' => $painel['csrf'],
        ], [], $this->cookie);

        $this->assertSame(200, $curta['status']);
        $this->assertStringContainsString('A senha precisa ter ao menos 8 caracteres.', $curta['body']);

        $diferente = $this->request('POST', '/admin/conta/senha', [
            'current_password' => Fixtures::PASSWORD,
            'password' => 'SenhaNova123!',
            'password_confirmation' => 'SenhaNova456!',
            '_token' => $painel['csrf'],
        ], [], $this->cookie);

        $this->assertSame(200, $diferente['status']);
        $this->assertStringContainsString('As senhas não conferem.', $diferente['body']);
        $this->assertTrue($this->senhaContinua(Fixtures::PASSWORD));
    }

    public function testSamePasswordIsRefused(): void
    {
        $painel = $this->page('/admin/conta', $this->cookie);

        $resposta = $this->request('POST', '/admin/conta/senha', [
            'current_password' => Fixtures::PASSWORD,
            'password' => Fixtures::PASSWORD,
            'password_confirmation' => Fixtures::PASSWORD,
            '_token' => $painel['csrf'],
        ], [], $this->cookie);

        $this->assertSame(200, $resposta['status']);
        $this->assertStringContainsString('A senha nova precisa ser diferente da atual.', $resposta['body']);
    }

    public function testChangingThePasswordRotatesTheSessionAndIsAudited(): void
    {
        $painel = $this->page('/admin/conta', $this->cookie);

        $resposta = $this->request('POST', '/admin/conta/senha', [
            'current_password' => Fixtures::PASSWORD,
            'password' => 'SenhaNova123!',
            'password_confirmation' => 'SenhaNova123!',
            '_token' => $painel['csrf'],
        ], [], $this->cookie);

        $this->assertSame(303, $resposta['status'], $resposta['body']);
        $this->assertSame('/admin/conta', $resposta['location']);
        $this->assertNotSame('', $resposta['cookie'], 'A troca de senha deve renovar a sessão.');

        $this->assertTrue($this->senhaContinua('SenhaNova123!'));
        $this->assertFalse($this->senhaContinua(Fixtures::PASSWORD));

        $this->assertSame('Senha alterada.', $this->flash($this->page('/admin/conta', $resposta['cookie'])['body']));

        $registro = $this->pdo->query(
            'SELECT action, target_type, target_id FROM admin_audit_logs ORDER BY id DESC LIMIT 1'
        )->fetch();

        $this->assertIsArray($registro);
        $this->assertSame('conta.senha', (string) $registro['action']);
        $this->assertSame('admin', (string) $registro['target_type']);
        $this->assertSame($this->adminId, (int) $registro['target_id']);
    }

    public function testOperatorCanChangeTheirOwnPassword(): void
    {
        Fixtures::admin($this->pdo, 'operador@obsyrium.test', true, 'Operadora');
        $this->pdo->exec("UPDATE admins SET role = 'operador' WHERE email = 'operador@obsyrium.test'");

        $cookie = $this->loginAsAdmin('operador@obsyrium.test');
        $painel = $this->page('/admin/conta', $cookie);

        $resposta = $this->request('POST', '/admin/conta/senha', [
            'current_password' => Fixtures::PASSWORD,
            'password' => 'SenhaNova123!',
            'password_confirmation' => 'SenhaNova123!',
            '_token' => $painel['csrf'],
        ], [], $cookie);

        $this->assertSame(303, $resposta['status'], $resposta['body']);

        $hash = (string) $this->pdo->query(
            "SELECT password FROM admins WHERE email = 'operador@obsyrium.test'"
        )->fetchColumn();

        $this->assertTrue(password_verify('SenhaNova123!', $hash));
    }

    public function testRepeatedWrongPasswordsBlockTheFormEvenForTheRightPassword(): void
    {
        $painel = $this->page('/admin/conta', $this->cookie);

        for ($tentativa = 1; $tentativa <= 5; $tentativa++) {
            $this->request('POST', '/admin/conta/senha', [
                'current_password' => 'SenhaErrada' . $tentativa . '!',
                'password' => 'SenhaNova123!',
                'password_confirmation' => 'SenhaNova123!',
                '_token' => $painel['csrf'],
            ], [], $this->cookie);
        }

        $resposta = $this->request('POST', '/admin/conta/senha', [
            'current_password' => Fixtures::PASSWORD,
            'password' => 'SenhaNova123!',
            'password_confirmation' => 'SenhaNova123!',
            '_token' => $painel['csrf'],
        ], [], $this->cookie);

        $this->assertSame(200, $resposta['status']);
        $this->assertStringContainsString('Muitas tentativas de senha atual.', $resposta['body']);
        $this->assertTrue($this->senhaContinua(Fixtures::PASSWORD), 'Bloqueado não troca a senha.');
    }

    public function testPostWithoutCsrfIsRefused(): void
    {
        $resposta = $this->request('POST', '/admin/conta/senha', [
            'current_password' => Fixtures::PASSWORD,
            'password' => 'SenhaNova123!',
            'password_confirmation' => 'SenhaNova123!',
        ], [], $this->cookie);

        $this->assertSame(403, $resposta['status']);
        $this->assertTrue($this->senhaContinua(Fixtures::PASSWORD));
    }

    public function testPageRequiresAdminSession(): void
    {
        $resposta = $this->request('GET', '/admin/conta');

        $this->assertSame(303, $resposta['status']);
        $this->assertSame('/admin/login', $resposta['location']);
    }

    private function senhaContinua(string $senha): bool
    {
        $hash = (string) $this->pdo->query('SELECT password FROM admins WHERE id = ' . $this->adminId)->fetchColumn();

        return password_verify($senha, $hash);
    }
}

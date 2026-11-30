<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Painel de cupons: lista com uso, cadastro, ativação e permissão.
 *
 * O cupom não é removido pelo painel — desativar tira do checkout e preserva o
 * histórico dos pedidos que já usaram o código.
 */
final class AdminCouponsHttpTest extends HttpTestCase
{
    private string $cookie = '';

    protected function setUp(): void
    {
        parent::setUp();

        Fixtures::admin($this->pdo);
        $this->cookie = $this->loginAsAdmin();
    }

    public function testPageListsCouponsAndShowsTheForm(): void
    {
        $pagina = $this->page('/admin/cupons', $this->cookie);

        $this->assertStringContainsString('Cupons', $pagina['body']);
        $this->assertStringContainsString('Novo cupom', $pagina['body']);
        $this->assertStringContainsString('Nenhum cupom cadastrado', $pagina['body']);
    }

    public function testCreateStoresTheCouponAndAuditsIt(): void
    {
        $pagina = $this->page('/admin/cupons', $this->cookie);

        $criado = $this->request('POST', '/admin/cupons', [
            'code' => 'liquida10',
            'kind' => 'percent',
            'value' => '10',
            'min_subtotal' => '50',
            'max_uses' => '100',
            '_token' => $pagina['csrf'],
        ], [], $this->cookie);

        $this->assertSame(303, $criado['status'], $criado['body']);
        $this->assertSame('/admin/cupons', $criado['location']);

        $cupom = $this->pdo->query('SELECT * FROM coupons')->fetch();

        $this->assertIsArray($cupom);
        $this->assertSame('LIQUIDA10', (string) $cupom['code']);
        $this->assertSame('percent', (string) $cupom['kind']);
        $this->assertSame(10, (int) $cupom['value']);
        $this->assertSame(5000, (int) $cupom['min_subtotal_cents']);
        $this->assertSame(100, (int) $cupom['max_uses']);

        $lista = $this->page('/admin/cupons', $this->cookie);

        $this->assertSame('Cupom criado.', $this->flash($lista['body']));
        $this->assertStringContainsString('LIQUIDA10', $lista['body']);

        $registro = $this->pdo->query('SELECT action, target_type FROM admin_audit_logs')->fetch();

        $this->assertIsArray($registro);
        $this->assertSame('cupom.criado', (string) $registro['action']);
        $this->assertSame('cupom', (string) $registro['target_type']);
    }

    public function testInvalidCouponShowsTheErrorsAndStoresNothing(): void
    {
        $pagina = $this->page('/admin/cupons', $this->cookie);

        $resposta = $this->request('POST', '/admin/cupons', [
            'code' => 'ok',
            'kind' => 'percent',
            'value' => '150',
            '_token' => $pagina['csrf'],
        ], [], $this->cookie);

        $this->assertSame(200, $resposta['status']);
        $this->assertStringContainsString('O código precisa ter entre 3 e 40 caracteres.', $resposta['body']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM coupons')->fetchColumn());
        $this->assertStringContainsString('value="ok"', $resposta['body'], 'O formulário guarda o que foi digitado.');
    }

    public function testToggleChangesTheStatusAndAuditsIt(): void
    {
        $id = $this->cupom('TESTE10');
        $pagina = $this->page('/admin/cupons', $this->cookie);

        $desativado = $this->request('POST', '/admin/cupons/' . $id . '/situacao', [
            '_token' => $pagina['csrf'],
        ], [], $this->cookie);

        $this->assertSame(303, $desativado['status']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT is_active FROM coupons WHERE id = ' . $id)->fetchColumn());

        $pagina = $this->page('/admin/cupons', $desativado['cookie']);

        $this->assertSame('Cupom TESTE10 desativado.', $this->flash($pagina['body']));

        $este = $this->request('POST', '/admin/cupons/' . $id . '/situacao', [
            '_token' => $pagina['csrf'],
        ], [], $desativado['cookie']);

        $this->assertSame(303, $este['status']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT is_active FROM coupons WHERE id = ' . $id)->fetchColumn());

        $auditoria = $this->pdo->query("SELECT COUNT(*) FROM admin_audit_logs WHERE action = 'cupom.situacao'")->fetchColumn();

        $this->assertSame(2, (int) $auditoria);
    }

    public function testUnknownCouponToggleIsNotFound(): void
    {
        $pagina = $this->page('/admin/cupons', $this->cookie);

        $resposta = $this->request('POST', '/admin/cupons/999/situacao', [
            '_token' => $pagina['csrf'],
        ], [], $this->cookie);

        $this->assertSame(404, $resposta['status']);
    }

    public function testPostsRequireCsrf(): void
    {
        $id = $this->cupom('TESTE10');

        $criar = $this->request('POST', '/admin/cupons', [
            'code' => 'SEMTOKEN',
            'kind' => 'percent',
            'value' => '10',
        ], [], $this->cookie);

        $situacao = $this->request('POST', '/admin/cupons/' . $id . '/situacao', [], [], $this->cookie);

        $this->assertSame(403, $criar['status']);
        $this->assertSame(403, $situacao['status']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM coupons')->fetchColumn());
    }

    public function testOperatorCannotSeeOrChangeCoupons(): void
    {
        Fixtures::admin($this->pdo, 'operador@obsyrium.test', true, 'Operadora');
        $this->pdo->exec("UPDATE admins SET role = 'operador' WHERE email = 'operador@obsyrium.test'");

        $cookie = $this->loginAsAdmin('operador@obsyrium.test');

        $pagina = $this->request('GET', '/admin/cupons', [], [], $cookie);
        $criar = $this->request('POST', '/admin/cupons', [
            'code' => 'OPERADOR10',
            'kind' => 'percent',
            'value' => '10',
            '_token' => str_repeat('a', 64),
        ], [], $cookie);

        $this->assertSame(403, $pagina['status']);
        $this->assertSame(403, $criar['status']);
    }

    private function cupom(string $codigo): int
    {
        $this->pdo->prepare(
            "INSERT INTO coupons (code, kind, value) VALUES (:code, 'percent', 10)"
        )->execute([':code' => $codigo]);

        return (int) $this->pdo->lastInsertId();
    }
}

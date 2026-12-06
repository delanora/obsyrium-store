<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\PaymentSettingsService;
use App\Support\AdminRole;
use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Tela de pagamentos do painel: capacidade exclusiva do administrador, CSRF,
 * mensagens, auditoria com valores anterior e novo e recusa sem escrita.
 */
final class AdminPaymentSettingsHttpTest extends HttpTestCase
{
    private string $adminCookie = '';

    protected function setUp(): void
    {
        parent::setUp();

        Fixtures::admin($this->pdo);
        $this->adminCookie = $this->loginAsAdmin();
    }

    /**
     * @param array<string, string> $extra
     *
     * @return array<string, string>
     */
    private function formulario(array $extra = []): array
    {
        return $extra + [
            'pix_enabled' => '1',
            'pix_discount' => '5',
            'card_enabled' => '1',
            'max_installments' => '3',
            'min_installment' => '30,00',
            'stack_pix_coupon' => '1',
        ];
    }

    private function operadorCookie(): string
    {
        $this->pdo->prepare(
            'INSERT INTO admins (name, email, password, role) VALUES (:name, :email, :password, :role)'
        )->execute([
            ':name' => 'Operadora Teste',
            ':email' => 'operador@obsyrium.test',
            ':password' => password_hash(Fixtures::PASSWORD, PASSWORD_ARGON2ID),
            ':role' => AdminRole::OPERATOR,
        ]);

        return $this->loginAsAdmin('operador@obsyrium.test');
    }

    public function testThePageShowsTheFieldsTheProviderAndTheIntegrationWarning(): void
    {
        $pagina = $this->page('/admin/pagamentos', $this->adminCookie);

        $this->assertStringContainsString('Condições de pagamento', $pagina['body']);
        $this->assertStringContainsString('name="pix_enabled"', $pagina['body']);
        $this->assertStringContainsString('name="pix_discount"', $pagina['body']);
        $this->assertStringContainsString('name="card_enabled"', $pagina['body']);
        $this->assertStringContainsString('name="max_installments"', $pagina['body']);
        $this->assertStringContainsString('name="min_installment"', $pagina['body']);
        $this->assertStringContainsString('name="stack_pix_coupon"', $pagina['body']);

        $this->assertStringContainsString('Mercado Pago', $pagina['body']);
        $this->assertStringContainsString('BRL', $pagina['body']);
        $this->assertStringContainsString('30 minutos', $pagina['body']);
        $this->assertStringContainsString('O gateway ainda não está integrado', $pagina['body']);
        $this->assertStringContainsString('Nenhuma cobrança real é feita nesta etapa', $pagina['body']);

        // Padrões de instalação nova preenchem o formulário.
        $this->assertStringContainsString('value="5"', $pagina['body']);
        $this->assertStringContainsString('value="30,00"', $pagina['body']);
    }

    public function testTheMenuShowsPaymentsForTheAdministratorOnly(): void
    {
        $admin = $this->page('/admin', $this->adminCookie)['body'];
        $this->assertStringContainsString('href="/admin/pagamentos"', $admin);

        $operadorCookie = $this->operadorCookie();
        $operador = $this->page('/admin', $operadorCookie)['body'];

        $this->assertStringNotContainsString('href="/admin/pagamentos"', $operador);
    }

    public function testOperatorAndGuestCannotOpenOrSave(): void
    {
        $operadorCookie = $this->operadorCookie();

        $this->assertSame(403, $this->request('GET', '/admin/pagamentos', [], [], $operadorCookie)['status']);
        $this->assertSame(403, $this->request('POST', '/admin/pagamentos', $this->formulario(), [], $operadorCookie)['status']);

        $visitante = $this->request('GET', '/admin/pagamentos');

        $this->assertSame(303, $visitante['status']);
        $this->assertSame('/admin/login', $visitante['location']);

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn());
    }

    public function testSavePersistsAndAuditsPreviousAndNewValues(): void
    {
        $pagina = $this->page('/admin/pagamentos', $this->adminCookie);

        $resposta = $this->request('POST', '/admin/pagamentos', $this->formulario([
            'pix_discount' => '10',
            'max_installments' => '6',
            '_token' => $pagina['csrf'],
        ]), [], $this->adminCookie);

        $this->assertSame(303, $resposta['status']);
        $this->assertSame('/admin/pagamentos', $resposta['location']);

        $config = (new PaymentSettingsService($this->pdo))->settings();
        $this->assertSame(10, $config['pix_discount']);
        $this->assertSame(6, $config['max_installments']);

        $registro = $this->pdo->query(
            "SELECT admin_email, action, target_type, description, created_at FROM admin_audit_logs WHERE action = 'pagamentos.config'"
        )->fetch();

        $this->assertIsArray($registro, 'A alteração precisa entrar na auditoria.');
        $this->assertSame('admin@obsyrium.test', (string) $registro['admin_email']);
        $this->assertSame('pagamentos', (string) $registro['target_type']);
        $this->assertStringContainsString('Percentual do Pix: 5% → 10%', (string) $registro['description']);
        $this->assertStringContainsString('Máximo de parcelas: 3x → 6x', (string) $registro['description']);
        $this->assertNotSame('', (string) $registro['created_at'], 'A auditoria guarda a data.');

        $confirmacao = $this->request('GET', '/admin/pagamentos', [], [], $this->adminCookie);
        $this->assertStringContainsString('Condições de pagamento salvas.', $this->flash($confirmacao['body']));
    }

    public function testEveryChangedFieldIsAuditedWithoutTruncation(): void
    {
        $pagina = $this->page('/admin/pagamentos', $this->adminCookie);

        $resposta = $this->request('POST', '/admin/pagamentos', $this->formulario([
            'pix_enabled' => '0',
            'pix_discount' => '99',
            'max_installments' => '12',
            'min_installment' => '999.999,99',
            'stack_pix_coupon' => '0',
            '_token' => $pagina['csrf'],
        ]), [], $this->adminCookie);

        $this->assertSame(303, $resposta['status']);

        $registros = $this->pdo->query(
            "SELECT description FROM admin_audit_logs WHERE action = 'pagamentos.config' ORDER BY id"
        )->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertGreaterThanOrEqual(2, count($registros), 'Cinco mudanças não cabem numa linha só.');

        $texto = implode(' ', array_map('strval', $registros));

        foreach ([
            'Desconto no Pix: ligado → desligado',
            'Percentual do Pix: 5% → 99%',
            'Máximo de parcelas: 3x → 12x',
            'Parcela mínima: R$ 30,00 → R$ 999.999,99',
            'Acumular Pix com cupom: ligado → desligado',
        ] as $mudanca) {
            $this->assertStringContainsString($mudanca, $texto);
        }

        foreach ($registros as $registro) {
            $this->assertLessThanOrEqual(255, mb_strlen((string) $registro), 'Nada pode ser cortado pela coluna.');
        }
    }

    public function testInvalidValuesAreRejectedWithoutWritingOrAuditing(): void
    {
        $pagina = $this->page('/admin/pagamentos', $this->adminCookie);

        $resposta = $this->request('POST', '/admin/pagamentos', $this->formulario([
            'pix_discount' => '150',
            'max_installments' => '0',
            'min_installment' => '0,00',
            '_token' => $pagina['csrf'],
        ]), [], $this->adminCookie);

        $this->assertSame(200, $resposta['status']);
        $this->assertStringContainsString('Confira as condições de pagamento', $resposta['body']);
        $this->assertStringContainsString('o desconto máximo é 100%', $resposta['body']);
        $this->assertStringContainsString('escolha de 1 a 12', $resposta['body']);

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM admin_audit_logs WHERE action = 'pagamentos.config'")->fetchColumn());
    }

    public function testPostWithoutCsrfIsRefused(): void
    {
        $resposta = $this->request('POST', '/admin/pagamentos', $this->formulario(['pix_discount' => '10']), [], $this->adminCookie);

        $this->assertSame(403, $resposta['status']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn());
    }
}

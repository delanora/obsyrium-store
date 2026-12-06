<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database\Connection;
use App\Repositories\AuditLogRepository;
use App\Services\AuditService;
use App\Services\PaymentSettingsService;
use App\Support\AdminRole;
use App\Support\Auth;
use App\Support\Csrf;
use App\Support\Session;

/**
 * Condições comerciais de pagamento no painel.
 *
 * Controlador próprio porque a tela não é do `AdminController`: ela só edita as
 * chaves de `settings` que a vitrine anuncia. A guarda é a mesma de lá — sessão
 * de administrador, capacidade `pagamentos.gerir` e CSRF em toda escrita —, e
 * a auditoria guarda quem alterou, quando e os valores anterior e novo.
 *
 * Nada aqui é cobrança: o gateway ainda não está integrado, e o aviso na tela
 * diz isso ao administrador.
 */
final class PaymentSettingsController
{
    public function index(): void
    {
        $this->render($this->admin('pagamentos.gerir'));
    }

    public function save(): void
    {
        $admin = $this->admin('pagamentos.gerir');

        if (!Csrf::guard()) {
            return;
        }

        $servico = new PaymentSettingsService(Connection::get());
        $resultado = $servico->save($_POST);

        if ($resultado['errors'] !== []) {
            $this->render($admin, $resultado['errors'], $resultado['values']);

            return;
        }

        (new AuditService(new AuditLogRepository(Connection::get())))->record(
            'pagamentos.config',
            $servico->describeChanges($resultado['previous'], $resultado['values']),
            'pagamentos',
            null
        );

        Session::flash('success', 'Condições de pagamento salvas.');

        $this->redirect('/admin/pagamentos');
    }

    /**
     * Sessão de administrador e capacidade exigida, conferidas antes de
     * qualquer leitura.
     *
     * @return array<string, mixed>
     */
    private function admin(string $permission): array
    {
        $admin = Auth::admin();

        if ($admin === null) {
            Session::flash('error', 'Entre com uma conta de administração.');
            $this->redirect('/admin/login');
        }

        if (!AdminRole::allows((string) $admin['role'], $permission)) {
            $this->forbidden();
        }

        return $admin;
    }

    private function forbidden(): never
    {
        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');

        $adminAtual = Auth::admin();

        require dirname(__DIR__, 2) . '/resources/views/errors/403.php';
        exit;
    }

    /**
     * @param array<string, mixed> $admin
     * @param list<string> $erros
     * @param array<string, bool|int> $valores
     */
    private function render(array $admin, array $erros = [], array $valores = []): void
    {
        http_response_code(200);
        header('Content-Type: text/html; charset=UTF-8');

        $basePath = dirname(__DIR__, 2);
        $servico = new PaymentSettingsService(Connection::get());

        $adminAtual = $admin;
        $adminAba = 'pagamentos';
        $adminErros = $erros;
        $adminValores = $valores;
        $adminPagamento = $servico->settings();
        $adminPagamentoFixo = PaymentSettingsService::FIXED;
        $adminPagamentoLimites = [
            'desconto' => PaymentSettingsService::MAX_DISCOUNT_PERCENT,
            'parcelas' => PaymentSettingsService::MAX_INSTALLMENTS,
            'dinheiro' => PaymentSettingsService::MAX_MONEY_CENTS,
        ];

        $title = 'Pagamentos — Administração Obsyrium';
        $content = $basePath . '/resources/views/admin/pagamentos.php';

        require $basePath . '/resources/views/layouts/admin.php';
    }

    private function redirect(string $path): never
    {
        header('Location: ' . $path, true, 303);
        exit;
    }
}

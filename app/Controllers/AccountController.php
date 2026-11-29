<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database\Connection;
use App\Repositories\AddressRepository;
use App\Repositories\CartRepository;
use App\Repositories\LoginAttemptRepository;
use App\Repositories\UserRepository;
use App\Services\AccountService;
use App\Services\CartService;
use App\Services\LoginThrottle;
use App\Services\MailService;
use App\Services\OrderService;
use App\Services\PrivacyService;
use App\Support\AfterResponse;
use App\Support\Auth;
use App\Support\Csrf;
use App\Support\Session;
use Throwable;

/**
 * Área do cliente: perfil, endereços e compras.
 *
 * Todas as rotas exigem sessão de cliente. A navegação lateral fica em
 * `partials/account-nav.php` e cada aba é uma rota própria, o que mantém o
 * menu marcado, o título certo e o botão voltar do navegador funcionando.
 */
final class AccountController
{
    private const TITLES = [
        'dados' => 'Meus dados — Obsyrium Store',
        'enderecos' => 'Endereços — Obsyrium Store',
        'compras' => 'Compras — Obsyrium Store',
    ];

    public function show(): void
    {
        $usuario = $this->usuario();

        $this->paginaDados($usuario);
    }

    public function saveProfile(): void
    {
        $usuario = $this->usuario();

        if (!$this->csrfOk()) {
            return;
        }

        $erros = $this->service()->saveProfile($usuario['id'], $_POST);

        if ($erros === []) {
            Session::flash('success', 'Seus dados foram atualizados.');
            $this->redirect('/conta');
        }

        $this->paginaDados($usuario, $erros, $_POST);
    }

    /**
     * O e-mail é o login do cliente: a troca pede a senha atual, que o
     * serviço confere contra o hash guardado.
     */
    public function saveEmail(): void
    {
        $usuario = $this->usuario();

        if (!$this->csrfOk()) {
            return;
        }

        $erros = $this->service()->changeEmail((int) $usuario['id'], $_POST);

        if ($erros === []) {
            Session::flash('success', 'E-mail atualizado. Use o novo endereço para entrar da próxima vez.');
            $this->redirect('/conta');
        }

        $this->paginaDados($usuario, $erros, ['email' => (string) ($_POST['email'] ?? '')]);
    }

    /**
     * Depois de trocar a senha, a sessão ganha um identificador novo e um
     * token CSRF novo — mesma troca feita no login.
     */
    public function savePassword(): void
    {
        $usuario = $this->usuario();

        if (!$this->csrfOk()) {
            return;
        }

        $erros = $this->service()->changePassword((int) $usuario['id'], $_POST);

        if ($erros === []) {
            Session::login((int) $usuario['id']);
            Session::flash('success', 'Senha alterada. Use a nova senha no próximo acesso.');
            $this->redirect('/conta');
        }

        $this->paginaDados($usuario, $erros);
    }

    /**
     * Entrega os dados do cliente em JSON, como download: conta, endereços e
     * histórico de compras. Sai por POST com CSRF para que um link aberto em
     * outra aba não consiga puxar o arquivo.
     */
    public function exportData(): void
    {
        $usuario = $this->usuario();

        if (!$this->csrfOk()) {
            return;
        }

        $dados = $this->privacy()->export((int) $usuario['id']);

        if ($dados === null) {
            Session::flash('error', 'Não encontramos sua conta para exportar os dados.');
            $this->redirect('/conta');
        }

        http_response_code(200);
        header('Content-Type: application/json; charset=UTF-8');
        header('Content-Disposition: attachment; filename="obsyrium-meus-dados-' . date('Y-m-d') . '.json"');
        header('Cache-Control: no-store');

        echo json_encode($dados, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /**
     * Encerra a conta com anonimização: nome, CPF, telefone, e-mail e senha
     * somem, os endereços são apagados e o endereço copiado nos pedidos vira
     * texto genérico. Os pedidos continuam existindo (registro comercial) e
     * também seguem no painel, ligados a "Cliente removido".
     */
    public function deleteAccount(): void
    {
        $usuario = $this->usuario();

        if (!$this->csrfOk()) {
            return;
        }

        $erros = $this->privacy()->delete((int) $usuario['id'], $_POST);

        if ($erros === []) {
            Session::logout();
            Session::flash('success', 'Sua conta foi excluída e os dados pessoais foram anonimizados.');
            $this->redirect('/');
        }

        $this->paginaDados($usuario, $erros);
    }

    public function addresses(): void
    {
        $this->paginaEnderecos();
    }

    /**
     * @param array<string, string> $params
     */
    public function editAddress(array $params): void
    {
        $usuario = $this->usuario();
        $endereco = $this->service()->address((int) ($params['id'] ?? 0), $usuario['id']);

        if ($endereco === null) {
            Session::flash('error', 'Endereço não encontrado.');
            $this->redirect('/conta/enderecos');
        }

        $this->paginaEnderecos([], [], $endereco);
    }

    public function saveAddress(): void
    {
        $usuario = $this->usuario();

        if (!$this->csrfOk()) {
            return;
        }

        $servico = $this->service();
        $id = (int) ($_POST['address_id'] ?? 0);
        $edicao = $id > 0 ? $servico->address($id, $usuario['id']) : null;

        if ($id > 0 && $edicao === null) {
            Session::flash('error', 'Endereço não encontrado.');
            $this->redirect('/conta/enderecos');
        }

        $erros = $servico->saveAddress($usuario['id'], $_POST);

        if ($erros === []) {
            Session::flash('success', $id > 0 ? 'Endereço atualizado.' : 'Endereço cadastrado.');

            // Quem está com peças no carrinho e acabou de cadastrar um endereço
            // novo estava comprando: volta ao checkout com o carrinho intacto,
            // em vez de parar na lista de endereços.
            if ($id === 0 && CartService::forCurrentUser(Connection::get())->itemsForDisplay() !== []) {
                $this->redirect('/checkout');
            }

            $this->redirect('/conta/enderecos');
        }

        $this->paginaEnderecos($erros, $_POST, $edicao);
    }

    public function removeAddress(): void
    {
        $usuario = $this->usuario();

        if (!$this->csrfOk()) {
            return;
        }

        $removido = $this->service()->removeAddress((int) ($_POST['address_id'] ?? 0), $usuario['id']);

        Session::flash(
            $removido ? 'success' : 'error',
            $removido ? 'Endereço removido.' : 'Endereço não encontrado.'
        );

        $this->redirect('/conta/enderecos');
    }

    public function defaultAddress(): void
    {
        $usuario = $this->usuario();

        if (!$this->csrfOk()) {
            return;
        }

        $definido = $this->service()->makeDefault((int) ($_POST['address_id'] ?? 0), $usuario['id']);

        Session::flash(
            $definido ? 'success' : 'error',
            $definido ? 'Endereço principal atualizado.' : 'Endereço não encontrado.'
        );

        $this->redirect('/conta/enderecos');
    }

    public function orders(): void
    {
        $usuario = $this->usuario();

        $this->render('orders', self::TITLES['compras'], [
            'aba' => 'compras',
            'pedidos' => (new OrderService(Connection::get()))->ordersForUser((int) $usuario['id']),
        ]);
    }

    /**
     * Detalhe de um pedido. É a única tela que oferece o cancelamento, e ele
     * fica recolhido no fim, depois do resumo: o cliente precisa abrir o
     * pedido e procurar para desfazer a compra.
     *
     * @param array<string, string> $params
     */
    public function order(array $params): void
    {
        $usuario = $this->usuario();
        $numero = (string) ($params['number'] ?? '');

        $pedido = (new OrderService(Connection::get()))->orderForUser((int) $usuario['id'], $numero);

        if ($pedido === null) {
            $this->naoEncontrado();
        }

        $this->render('order', sprintf('Pedido %s — Obsyrium Store', $numero), [
            'aba' => 'compras',
            'pedido' => $pedido,
        ]);
    }

    /**
     * Cancelamento pelo cliente: só vale enquanto o pedido aguarda pagamento.
     * A regra mora no OrderService, que devolve as peças ao estoque junto e
     * grava o motivo contado no histórico do pedido.
     */
    public function cancelOrder(): void
    {
        $usuario = $this->usuario();

        if (!$this->csrfOk()) {
            return;
        }

        $numero = trim((string) ($_POST['number'] ?? ''));
        $motivo = trim((string) ($_POST['reason'] ?? ''));
        $erro = (new OrderService(Connection::get()))->cancelForUser((int) $usuario['id'], $numero, $motivo);

        Session::flash(
            $erro === null ? 'success' : 'error',
            $erro ?? 'Pedido cancelado. As peças voltaram ao estoque e o motivo ficou no histórico.'
        );

        if ($erro === null) {
            $this->notifyCancellation($numero);
        }

        // De volta ao próprio pedido: o cliente vê a situação nova e o motivo
        // registrado ali mesmo. Sem número válido, a lista é o destino seguro.
        $this->redirect($erro === null && $numero !== ''
            ? '/conta/compras/' . rawurlencode($numero)
            : '/conta/compras');
    }

    /**
     * Aviso de cancelamento feito pelo próprio cliente. Roda depois da
     * resposta, já com o pedido cancelado no banco: o e-mail repete o motivo
     * que o serviço gravou no histórico. Falha de SMTP só entra no log.
     */
    private function notifyCancellation(string $numero): void
    {
        AfterResponse::run(function () use ($numero): void {
            try {
                // O cancelamento já foi autorizado por `cancelForUser`, que
                // confere o dono do pedido; aqui só se lê o retrato completo,
                // com cliente e histórico, para montar a mensagem.
                $pedido = (new OrderService(Connection::get()))->adminOrder($numero);

                if ($pedido === null || !isset($pedido['customer']['email'])) {
                    return;
                }

                (new MailService())->sendOrderCancelled(
                    (string) $pedido['customer']['email'],
                    (string) $pedido['customer']['name'],
                    $pedido,
                    OrderService::cancelReasonFromHistory($pedido)
                );
            } catch (Throwable $erro) {
                error_log(sprintf(
                    '[mail] pedido %s sem aviso de cancelamento: %s',
                    $numero,
                    $erro->getMessage()
                ));
            }
        });
    }

    /**
     * @param array<string, mixed> $usuario
     * @param array<string, string> $erros
     * @param array<string, mixed> $antigo
     */
    private function paginaDados(array $usuario, array $erros = [], array $antigo = []): void
    {
        $servico = $this->service();

        // CPF e telefone não vêm decifrados na leitura do middleware: a tela
        // que os mostra pede a ficha completa.
        $ficha = $servico->profile((int) $usuario['id']) ?? $usuario;

        $this->render('profile', self::TITLES['dados'], [
            'usuario' => $usuario,
            'aba' => 'dados',
            'cpf' => $servico->cpfLabel((string) ($ficha['cpf'] ?? '')),
            'telefone' => $servico->phoneLabel((string) ($ficha['phone'] ?? '')),
            'errors' => $erros,
            'old' => $antigo,
        ]);
    }

    /**
     * @param array<string, string> $erros
     * @param array<string, mixed> $antigo
     * @param array<string, mixed>|null $edicao
     */
    private function paginaEnderecos(array $erros = [], array $antigo = [], ?array $edicao = null): void
    {
        $usuario = $this->usuario();
        $servico = $this->service();

        $this->render('addresses', self::TITLES['enderecos'], [
            'aba' => 'enderecos',
            'enderecos' => $servico->addressesFor($usuario['id']),
            'ufs' => $servico->ufs(),
            'edicao' => $edicao,
            'errors' => $erros,
            'old' => $antigo,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function usuario(): array
    {
        $usuario = Auth::user();

        if ($usuario === null) {
            Session::flash('error', 'Entre na sua conta para abrir o perfil.');
            $this->redirect('/login');
        }

        return $usuario;
    }

    private function service(): AccountService
    {
        $pdo = Connection::get();

        return new AccountService(new UserRepository($pdo), new AddressRepository($pdo));
    }

    private function privacy(): PrivacyService
    {
        $pdo = Connection::get();

        return new PrivacyService(
            $pdo,
            new UserRepository($pdo),
            new AddressRepository($pdo),
            new CartRepository($pdo),
            new LoginThrottle(new LoginAttemptRepository($pdo)),
            new OrderService($pdo)
        );
    }

    private function csrfOk(): bool
    {
        if (Csrf::validate($_POST[Csrf::FIELD] ?? null)) {
            return true;
        }

        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');

        require dirname(__DIR__, 2) . '/resources/views/errors/403.php';

        return false;
    }

    /**
     * @param array<string, mixed> $contexto
     */
    private function render(string $view, string $title, array $contexto): void
    {
        http_response_code(200);
        header('Content-Type: text/html; charset=UTF-8');

        $basePath = dirname(__DIR__, 2);
        $errors = $contexto['errors'] ?? [];
        $old = $contexto['old'] ?? [];
        $contaUsuario = $contexto['usuario'] ?? null;
        $contaAba = $contexto['aba'];
        $contaCpf = $contexto['cpf'] ?? '';
        $contaTelefone = $contexto['telefone'] ?? '';
        $contaEnderecos = $contexto['enderecos'] ?? [];
        $contaUfs = $contexto['ufs'] ?? [];
        $contaEdicao = $contexto['edicao'] ?? null;
        $contaPedidos = $contexto['pedidos'] ?? [];
        $contaPedido = $contexto['pedido'] ?? null;
        $content = $basePath . '/resources/views/account/' . $view . '.php';

        $metaRobots = 'noindex, follow';

        require $basePath . '/resources/views/layouts/site.php';
    }

    private function naoEncontrado(): never
    {
        http_response_code(404);
        header('Content-Type: text/html; charset=UTF-8');

        require dirname(__DIR__, 2) . '/resources/views/errors/404.php';

        exit;
    }

    private function redirect(string $path): never
    {
        header('Location: ' . $path, true, 303);
        exit;
    }
}

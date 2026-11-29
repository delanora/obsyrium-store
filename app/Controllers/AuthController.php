<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database\Connection;
use App\Repositories\LoginAttemptRepository;
use App\Repositories\RegistrationAttemptRepository;
use App\Services\LoginThrottle;
use App\Services\RegistrationThrottle;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\CartService;
use App\Services\GoogleAuthService;
use App\Services\GoogleSignupService;
use App\Services\MailService;
use App\Support\Csrf;
use App\Support\Request;
use App\Support\Session;

/**
 * Cadastro, login e saída do cliente. Toda escrita exige token CSRF e o
 * redirecionamento pós-POST usa 303 para o navegador não repetir o envio.
 */
final class AuthController
{
    private const TITLE_REGISTER = 'Criar conta — Obsyrium Store';
    private const TITLE_LOGIN = 'Entrar — Obsyrium Store';
    private const TITLE_GATE = 'Para prosseguir com a compra — Obsyrium Store';
    private const TITLE_GOOGLE = 'Concluir cadastro — Obsyrium Store';
    private const GOOGLE_EXPIRED = 'O cadastro com Google expirou. Entre com o Google de novo.';

    public function showRegister(): void
    {
        $this->render('register', self::TITLE_REGISTER);
    }

    public function register(): void
    {
        if (!$this->csrfOk()) {
            return;
        }

        $compra = $this->compraPedida();
        $erros = $this->service()->register($_POST, Request::ip());

        if ($erros === []) {
            [$mesclados, $aviso] = $this->mesclarCarrinho();
            Session::flash('success', 'Conta criada. Você já está conectado.' . $aviso);
            $this->redirect($this->destinoDepoisDeEntrar($compra, $mesclados));
        }

        $this->render(
            $compra ? 'checkout-gate' : 'register',
            $compra ? self::TITLE_GATE : self::TITLE_REGISTER,
            $erros,
            $_POST
        );
    }

    /**
     * Conclusão do cadastro de quem voltou do Google: o e-mail já está
     * confirmado e não aparece como campo editável.
     */
    public function showGoogleSignup(): void
    {
        $pendente = (new GoogleSignupService())->pending();

        if ($pendente === null) {
            Session::flash('error', self::GOOGLE_EXPIRED);
            $this->redirect('/login');
        }

        $this->render(
            'google-register',
            self::TITLE_GOOGLE,
            [],
            ['name' => $pendente['name']],
            ['googleSignupEmail' => $pendente['email']]
        );
    }

    /**
     * Cria a conta com CPF, telefone e termos, mantendo o carrinho de visitante
     * e levando direto ao checkout: quem veio do Google estava comprando.
     */
    public function registerWithGoogle(): void
    {
        if (!$this->csrfOk()) {
            return;
        }

        $pendente = (new GoogleSignupService())->pending();

        if ($pendente === null) {
            Session::flash('error', self::GOOGLE_EXPIRED);
            $this->redirect('/login');
        }

        $erros = $this->service()->registerFromGoogle($_POST, $pendente['email'], Request::ip());

        if ($erros === []) {
            (new GoogleSignupService())->forget();
            $aviso = $this->mesclarCarrinho()[1];
            Session::flash('success', 'Conta criada. Você já está conectado.' . $aviso);

            // Quem veio do Google estava comprando: o checkout é o próximo passo.
            $this->redirect('/checkout');
        }

        $this->render(
            'google-register',
            self::TITLE_GOOGLE,
            $erros,
            $_POST,
            ['googleSignupEmail' => $pendente['email']]
        );
    }

    public function showLogin(): void
    {
        $compra = $this->compraPedida();

        if ($this->service()->currentUser() !== null) {
            $this->redirect($compra ? '/checkout' : '/');
        }

        $this->render(
            $compra ? 'checkout-gate' : 'login',
            $compra ? self::TITLE_GATE : self::TITLE_LOGIN
        );
    }

    public function login(): void
    {
        if (!$this->csrfOk()) {
            return;
        }

        $compra = $this->compraPedida();
        $erro = $this->service()->login($_POST, Request::ip());

        if ($erro === null) {
            [$mesclados, $aviso] = $this->mesclarCarrinho();
            Session::flash('success', 'Bem-vindo de volta.' . $aviso);
            $this->redirect($this->destinoDepoisDeEntrar($compra, $mesclados));
        }

        $this->render(
            $compra ? 'checkout-gate' : 'login',
            $compra ? self::TITLE_GATE : self::TITLE_LOGIN,
            ['credentials' => $erro],
            ['email' => (string) ($_POST['email'] ?? '')]
        );
    }

    public function logout(): void
    {
        if (!$this->csrfOk()) {
            return;
        }

        $this->service()->logout();
        Session::flash('success', 'Você saiu da conta.');
        $this->redirect('/');
    }

    /**
     * A tela de dois cards (login + cadastro) é a porta do checkout: o visitante
     * chega nela por `?compra=1`, vindo de "Finalizar compra".
     */
    private function compraPedida(): bool
    {
        return isset($_GET['compra']) && (string) $_GET['compra'] !== '';
    }

    /**
     * Junta o carrinho do visitante ao do cliente que acabou de entrar.
     *
     * @return array{0: int, 1: string} itens mesclados e a frase que acompanha
     *                                  a mensagem de boas-vindas
     */
    private function mesclarCarrinho(): array
    {
        $itens = CartService::forCurrentUser(Connection::get())->mergeGuestCart();

        return [$itens, $itens > 0 ? ' Os itens do seu carrinho continuam aqui.' : ''];
    }

    /**
     * Quem entrou carregando peças do carrinho de visitante estava a caminho do
     * checkout: volta para lá em vez da home. `?compra=1` continua valendo para
     * o caso em que o carrinho já foi aberto antes do login.
     */
    private function destinoDepoisDeEntrar(bool $compra, int $mesclados): string
    {
        return $compra || $mesclados > 0 ? '/checkout' : '/';
    }

    private function service(): AuthService
    {
        $pdo = Connection::get();

        return new AuthService(
            new UserRepository($pdo),
            new LoginThrottle(new LoginAttemptRepository($pdo)),
            new MailService(),
            new RegistrationThrottle(new RegistrationAttemptRepository($pdo))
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
     * @param array<string, string> $erros
     * @param array<string, mixed> $antigo
     * @param array<string, string> $extras variáveis próprias da view (o e-mail
     *                                      confirmado pelo Google, por exemplo)
     */
    private function render(
        string $view,
        string $title,
        array $erros = [],
        array $antigo = [],
        array $extras = []
    ): void {
        http_response_code(200);
        header('Content-Type: text/html; charset=UTF-8');

        $basePath = dirname(__DIR__, 2);
        $errors = $erros;
        $old = $antigo;
        $googleSignupEmail = $extras['googleSignupEmail'] ?? '';
        $content = $basePath . '/resources/views/auth/' . $view . '.php';

        $metaRobots = 'noindex, follow';

        // O bloco social só vira link quando o OAuth está configurado na loja.
        $googleLoginEnabled = GoogleAuthService::configured();

        require $basePath . '/resources/views/layouts/site.php';
    }

    private function redirect(string $path): never
    {
        header('Location: ' . $path, true, 303);
        exit;
    }
}

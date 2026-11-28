<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database\Connection;
use App\Repositories\PasswordResetRepository;
use App\Repositories\UserRepository;
use App\Services\MailService;
use App\Services\PasswordResetService;
use App\Support\Csrf;
use App\Support\Session;

/**
 * Recuperação de senha: pedir o link e definir a senha nova.
 *
 * As duas telas são públicas e seguem o desenho de login. O POST exige CSRF e
 * responde 303; a mensagem do pedido é a mesma exista ou não a conta, e o
 * serviço só envia e-mail para quem tem cadastro ativo.
 */
final class PasswordResetController
{
    private const TITLE_REQUEST = 'Recuperar senha — Obsyrium Store';
    private const TITLE_RESET = 'Nova senha — Obsyrium Store';

    public function showRequest(): void
    {
        $this->render('forgot-password', self::TITLE_REQUEST);
    }

    public function request(): void
    {
        if (!$this->csrfOk()) {
            return;
        }

        $email = trim((string) ($_POST['email'] ?? ''));

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->render(
                'forgot-password',
                self::TITLE_REQUEST,
                ['email' => 'Informe um e-mail válido.'],
                ['email' => $email]
            );

            return;
        }

        $this->service()->request($email);

        Session::flash(
            'success',
            'Se este e-mail estiver cadastrado, o link para criar uma senha nova chega em alguns minutos. Confira também a caixa de spam.'
        );

        $this->redirect('/esqueci-a-senha');
    }

    /**
     * @param array<string, string> $params
     */
    public function showReset(array $params): void
    {
        $token = (string) ($params['token'] ?? '');

        if (!$this->service()->tokenIsValid($token)) {
            Session::flash('error', 'Link inválido ou expirado. Peça um novo abaixo.');
            $this->redirect('/esqueci-a-senha');
        }

        $this->render('reset-password', self::TITLE_RESET, [], ['token' => $token]);
    }

    public function reset(): void
    {
        if (!$this->csrfOk()) {
            return;
        }

        $token = trim((string) ($_POST['token'] ?? ''));
        $erros = $this->service()->reset($token, $_POST);

        if (isset($erros['token'])) {
            Session::flash('error', $erros['token']);
            $this->redirect('/esqueci-a-senha');
        }

        if ($erros !== []) {
            $this->render('reset-password', self::TITLE_RESET, $erros, ['token' => $token]);

            return;
        }

        Session::flash('success', 'Senha atualizada. Entre com a senha nova.');
        $this->redirect('/login');
    }

    private function service(): PasswordResetService
    {
        $pdo = Connection::get();

        return new PasswordResetService(
            new UserRepository($pdo),
            new PasswordResetRepository($pdo),
            new MailService()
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
     */
    private function render(string $view, string $title, array $erros = [], array $antigo = []): void
    {
        http_response_code(200);
        header('Content-Type: text/html; charset=UTF-8');

        $basePath = dirname(__DIR__, 2);
        $errors = $erros;
        $old = $antigo;
        $content = $basePath . '/resources/views/auth/' . $view . '.php';

        $metaRobots = 'noindex, follow';

        require $basePath . '/resources/views/layouts/site.php';
    }

    private function redirect(string $path): never
    {
        header('Location: ' . $path, true, 303);
        exit;
    }
}

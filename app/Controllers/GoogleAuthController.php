<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database\Connection;
use App\Repositories\UserRepository;
use App\Services\CartService;
use App\Services\GoogleAuthService;
use App\Services\GoogleLoginService;
use App\Services\GoogleSignupService;
use App\Support\Session;

/**
 * Entrada com Google.
 *
 * `redirect` gera o `state`, guarda na sessão e manda o visitante para o Google.
 * `callback` confere o `state` (uso único, comparação em tempo constante),
 * troca o código pelo perfil e decide o que fazer com o e-mail. O botão do
 * Google só aparece quando há credenciais configuradas; sem elas, as duas
 * rotas respondem com aviso em vez de quebrar.
 */
final class GoogleAuthController
{
    private const STATE_KEY = 'google_oauth_state';

    private const NEXT_KEY = 'google_oauth_next';

    public function start(): void
    {
        if (!GoogleAuthService::configured()) {
            Session::flash('error', GoogleAuthService::NOT_CONFIGURED);
            $this->redirect('/login');
        }

        $estado = bin2hex(random_bytes(32));

        Session::put(self::STATE_KEY, $estado);
        Session::put(self::NEXT_KEY, isset($_GET['compra']) ? '/checkout' : '/');

        header('Location: ' . (new GoogleAuthService())->authorizationUrl($estado), true, 303);
        exit;
    }

    public function callback(): void
    {
        if (!GoogleAuthService::configured()) {
            Session::flash('error', GoogleAuthService::NOT_CONFIGURED);
            $this->redirect('/login');
        }

        // O state é de uso único: sai da sessão antes de qualquer decisão.
        $esperado = (string) (Session::get(self::STATE_KEY) ?? '');
        Session::forget(self::STATE_KEY);

        $proximo = (string) (Session::get(self::NEXT_KEY) ?? '/');
        Session::forget(self::NEXT_KEY);

        if (isset($_GET['error'])) {
            Session::flash('error', 'Login com Google cancelado.');
            $this->redirect('/login');
        }

        $recebido = (string) ($_GET['state'] ?? '');

        if ($esperado === '' || $recebido === '' || !hash_equals($esperado, $recebido)) {
            Session::flash('error', 'A sessão do login com Google expirou. Tente de novo.');
            $this->redirect('/login');
        }

        $codigo = (string) ($_GET['code'] ?? '');

        if ($codigo === '') {
            Session::flash('error', 'Não foi possível concluir o login com Google. Tente de novo.');
            $this->redirect('/login');
        }

        $perfil = (new GoogleAuthService())->profileFromCode($codigo);

        if (!$perfil['ok']) {
            Session::flash('error', (string) ($perfil['error'] ?? 'Não foi possível concluir o login com Google.'));
            $this->redirect('/login');
        }

        $resultado = (new GoogleLoginService(new UserRepository(Connection::get())))
            ->resolve((string) $perfil['email']);

        if ($resultado['status'] === GoogleLoginService::UNKNOWN) {
            // E-mail verificado sem conta: o Google já provou a posse do
            // endereço, então falta só o que ele não fornece (CPF, telefone e
            // o aceite dos termos). O e-mail fica na sessão, não na tela.
            (new GoogleSignupService())->begin(
                (string) $perfil['email'],
                (string) ($perfil['name'] ?? '')
            );

            $this->redirect('/cadastro/google');
        }

        if ($resultado['status'] === GoogleLoginService::INACTIVE) {
            Session::flash('error', 'Esta conta está desativada. Fale com o atendimento.');
            $this->redirect('/login');
        }

        Session::login((int) $resultado['user']['id']);

        // O carrinho de visitante precisa entrar na conta antes de seguir: sem
        // isso o checkout abriria vazio e o cliente perderia o que escolheu.
        $mesclados = CartService::forCurrentUser(Connection::get())->mergeGuestCart();

        Session::flash('success', 'Bem-vindo de volta.' . ($mesclados > 0 ? ' Os itens do seu carrinho continuam aqui.' : ''));

        $this->redirect($proximo === '/checkout' || $mesclados > 0 ? '/checkout' : '/');
    }

    private function redirect(string $path): never
    {
        header('Location: ' . $path, true, 303);
        exit;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Csrf;
use App\Support\Session;
use Tests\Support\TestCase;

/**
 * Sessão do cliente e do painel: cookie endurecido, regeneração do
 * identificador, troca do token CSRF e independência entre os dois lados.
 */
final class SessionTest extends TestCase
{
    public function testStartUsesHardenedCookieParameters(): void
    {
        $parametros = session_get_cookie_params();

        $this->assertSame('obsyrium_session', session_name());
        $this->assertSame('/', $parametros['path']);
        $this->assertTrue($parametros['httponly']);
        $this->assertSame('Lax', $parametros['samesite']);
        $this->assertFalse($parametros['secure'], 'Sem HTTPS o cookie não pode exigir Secure.');
    }

    public function testLoginRegeneratesTheIdAndRotatesTheCsrfToken(): void
    {
        $idAnterior = session_id();
        $tokenAnterior = Csrf::token();

        Session::login(7);

        $this->assertNotSame('', session_id());
        $this->assertNotSame($idAnterior, session_id());
        $this->assertSame(7, Session::userId());
        $this->assertNotSame($tokenAnterior, Csrf::token());
    }

    public function testCustomerAndAdminSessionsAreIndependent(): void
    {
        Session::login(7);
        Session::loginAdmin(9);

        $this->assertSame(7, Session::userId());
        $this->assertSame(9, Session::adminId());

        Session::forgetUser();

        $this->assertNull(Session::userId());
        $this->assertSame(9, Session::adminId(), 'Sair da conta não pode fechar o painel.');

        Session::adminLogout();

        $this->assertNull(Session::adminId());
    }

    public function testLogoutEmptiesAndDestroysTheSession(): void
    {
        Session::login(7);

        Session::logout();

        $this->assertFalse(Session::isStarted());
        $this->assertSame([], $_SESSION);
        $this->assertNull(Session::userId());
    }

    public function testFlashIsReadOnce(): void
    {
        Session::flash('success', 'Feito.');

        $this->assertSame(
            ['type' => 'success', 'message' => 'Feito.'],
            Session::takeFlash()
        );
        $this->assertNull(Session::takeFlash());
    }

    public function testMalformedFlashIsIgnored(): void
    {
        Session::put('_flash', 'texto solto');

        $this->assertNull(Session::takeFlash());
    }

    public function testValuesCanBeStoredReadAndForgotten(): void
    {
        $this->assertSame('padrao', Session::get('nao_existe', 'padrao'));

        Session::put('chave', ['a' => 1]);

        $this->assertSame(['a' => 1], Session::get('chave'));

        Session::forget('chave');

        $this->assertNull(Session::get('chave'));
    }
}

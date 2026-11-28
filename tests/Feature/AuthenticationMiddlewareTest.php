<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Middleware\AuthenticationMiddleware;
use App\Support\Auth;
use App\Support\Session;
use Tests\Support\Fixtures;
use Tests\Support\TestCase;

/**
 * Middleware que relê a conta a cada requisição: cliente ativo, cliente
 * desativado, cliente excluído e administrador desativado.
 */
final class AuthenticationMiddlewareTest extends TestCase
{
    public function testActiveCustomerIsResolved(): void
    {
        $id = Fixtures::user($this->pdo);

        Session::login($id);

        (new AuthenticationMiddleware($this->pdo))->handle();

        $this->assertSame($id, Auth::userId());
        $this->assertSame('cliente@obsyrium.test', (string) Auth::user()['email']);
    }

    public function testInactiveCustomerIsForgotten(): void
    {
        $id = Fixtures::user($this->pdo, active: false);

        Session::login($id);

        (new AuthenticationMiddleware($this->pdo))->handle();

        $this->assertNull(Auth::user());
        $this->assertNull(Session::userId());
    }

    public function testDeletedCustomerIsForgotten(): void
    {
        $id = Fixtures::user($this->pdo);

        $this->pdo
            ->prepare('UPDATE users SET deleted_at = NOW() WHERE id = :id')
            ->execute([':id' => $id]);

        Session::login($id);

        (new AuthenticationMiddleware($this->pdo))->handle();

        $this->assertNull(Auth::user());
        $this->assertNull(Session::userId());
    }

    public function testActiveAdminIsResolved(): void
    {
        $id = Fixtures::admin($this->pdo);

        Session::loginAdmin($id);

        (new AuthenticationMiddleware($this->pdo))->handle();

        $this->assertSame($id, Auth::adminId());
        $this->assertSame('admin@obsyrium.test', (string) Auth::admin()['email']);
    }

    public function testInactiveAdminIsLoggedOut(): void
    {
        $id = Fixtures::admin($this->pdo, active: false);

        Session::loginAdmin($id);

        (new AuthenticationMiddleware($this->pdo))->handle();

        $this->assertNull(Auth::admin());
        $this->assertNull(Session::adminId());
    }

    public function testStaleIdentityIsClearedBeforeResolving(): void
    {
        Auth::setUser(['id' => 99]);
        Auth::setAdmin(['id' => 98]);

        (new AuthenticationMiddleware($this->pdo))->handle();

        $this->assertNull(Auth::user());
        $this->assertNull(Auth::admin());
    }
}

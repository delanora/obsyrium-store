<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Repositories\AdminRepository;
use App\Repositories\LoginAttemptRepository;
use App\Repositories\UserRepository;
use App\Services\AdminAuthService;
use App\Services\AuthService;
use App\Services\LoginThrottle;
use App\Support\Session;
use Tests\Support\Fixtures;
use Tests\Support\TestCase;

final class AuthTest extends TestCase
{
    private const IP = '203.0.113.10';

    public function testRegisterCreatesAccountAndLogsIn(): void
    {
        $erros = $this->auth()->register($this->registration());

        $this->assertSame([], $erros);

        $usuario = $this->pdo->query('SELECT * FROM users LIMIT 1')->fetch();

        $this->assertSame('cliente@obsyrium.test', $usuario['email']);
        $this->assertTrue(password_verify(Fixtures::PASSWORD, (string) $usuario['password']));
        $this->assertNotNull($usuario['terms_accepted_at']);
        $this->assertSame((int) $usuario['id'], Session::userId());
    }

    public function testRegisterRejectsInvalidFields(): void
    {
        $erros = $this->auth()->register($this->registration([
            'cpf' => '111.111.111-11',
            'password' => 'curta',
            'password_confirmation' => 'outra',
            'terms' => '',
        ]));

        $this->assertArrayHasKey('cpf', $erros);
        $this->assertArrayHasKey('password', $erros);
        $this->assertArrayHasKey('password_confirmation', $erros);
        $this->assertArrayHasKey('terms', $erros);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
    }

    public function testLoginGivesTheSameMessageForUnknownEmailAndWrongPassword(): void
    {
        Fixtures::user($this->pdo);

        $desconhecido = $this->auth()->login(
            ['email' => 'naoexiste@obsyrium.test', 'password' => Fixtures::PASSWORD],
            self::IP
        );

        $senhaErrada = $this->auth()->login(
            ['email' => 'cliente@obsyrium.test', 'password' => 'SenhaErrada1!'],
            self::IP
        );

        $this->assertSame('E-mail ou senha inválidos.', $desconhecido);
        $this->assertSame($desconhecido, $senhaErrada);
        $this->assertNull(Session::userId());
    }

    public function testLoginBlocksAfterFiveFailures(): void
    {
        Fixtures::user($this->pdo);

        for ($tentativa = 1; $tentativa <= 5; $tentativa++) {
            $this->auth()->login(
                ['email' => 'cliente@obsyrium.test', 'password' => 'SenhaErrada1!'],
                self::IP
            );
        }

        $mensagem = $this->auth()->login(
            ['email' => 'cliente@obsyrium.test', 'password' => Fixtures::PASSWORD],
            self::IP
        );

        $this->assertNotNull($mensagem);
        $this->assertStringContainsString('Muitas tentativas de login', $mensagem);
        $this->assertNull(Session::userId());
    }

    public function testInactiveAccountCannotLogin(): void
    {
        Fixtures::user($this->pdo, active: false);

        $mensagem = $this->auth()->login(
            ['email' => 'cliente@obsyrium.test', 'password' => Fixtures::PASSWORD],
            self::IP
        );

        $this->assertSame('Conta indisponível. Fale com o atendimento.', $mensagem);
        $this->assertNull(Session::userId());
    }

    public function testAdminLoginKeepsSessionsSeparate(): void
    {
        $adminId = Fixtures::admin($this->pdo);
        $usuarioId = Fixtures::user($this->pdo);

        $this->assertNull($this->auth()->login(
            ['email' => 'cliente@obsyrium.test', 'password' => Fixtures::PASSWORD],
            self::IP
        ));

        $mensagem = $this->adminAuth()->login(
            ['email' => 'admin@obsyrium.test', 'password' => Fixtures::PASSWORD],
            self::IP
        );

        $this->assertNull($mensagem);
        $this->assertSame($adminId, Session::adminId());
        $this->assertSame($usuarioId, Session::userId());
    }

    public function testInactiveAdminCannotLogin(): void
    {
        Fixtures::admin($this->pdo, active: false);

        $mensagem = $this->adminAuth()->login(
            ['email' => 'admin@obsyrium.test', 'password' => Fixtures::PASSWORD],
            self::IP
        );

        $this->assertSame('Esta conta de administração está desativada.', $mensagem);
        $this->assertNull(Session::adminId());
    }

    private function auth(): AuthService
    {
        return new AuthService(
            new UserRepository($this->pdo),
            new LoginThrottle(new LoginAttemptRepository($this->pdo))
        );
    }

    private function adminAuth(): AdminAuthService
    {
        return new AdminAuthService(
            new AdminRepository($this->pdo),
            new LoginThrottle(new LoginAttemptRepository($this->pdo))
        );
    }

    /**
     * @param array<string, string> $sobrescritas
     *
     * @return array<string, string>
     */
    private function registration(array $sobrescritas = []): array
    {
        return array_merge([
            'name' => 'Cliente Teste',
            'cpf' => '529.982.247-25',
            'phone' => '(11) 99999-8888',
            'email' => 'CLIENTE@Obsyrium.test',
            'password' => Fixtures::PASSWORD,
            'password_confirmation' => Fixtures::PASSWORD,
            'terms' => '1',
        ], $sobrescritas);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Repositories\AdminRepository;
use App\Repositories\LoginAttemptRepository;
use App\Repositories\RegistrationAttemptRepository;
use App\Repositories\UserRepository;
use App\Services\AdminAuthService;
use App\Services\AuthService;
use App\Services\LoginThrottle;
use App\Services\RegistrationThrottle;
use App\Support\Password;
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

    public function testRegisterDoesNotRevealWhetherEmailOrCpfAlreadyExist(): void
    {
        $this->assertSame([], $this->auth()->register($this->registration()));

        Session::logout();

        $emailRepetido = $this->auth()->register($this->registration(['cpf' => '111.444.777-35']));
        $cpfRepetido = $this->auth()->register($this->registration(['email' => 'outro@obsyrium.test']));

        $this->assertSame($emailRepetido, $cpfRepetido, 'A resposta precisa ser a mesma para e-mail e CPF repetidos.');
        $this->assertSame([
            'email' => 'Não foi possível criar a conta com estes dados. Se você já tem conta, entre ou recupere a senha.',
        ], $emailRepetido);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
    }

    public function testRegistrationIsRateLimitedPerIp(): void
    {
        $ip = '198.51.100.7';
        $throttle = new RegistrationThrottle(new RegistrationAttemptRepository($this->pdo));

        for ($tentativa = 1; $tentativa <= 10; $tentativa++) {
            $throttle->record($ip);
        }

        $erros = $this->auth($throttle)->register($this->registration(), $ip);

        $this->assertArrayHasKey('email', $erros);
        $this->assertStringContainsString('Muitos cadastros', $erros['email']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
    }

    public function testRegistrationOnlySpendsQuotaWhenTheFormIsValid(): void
    {
        $ip = '198.51.100.8';
        $throttle = new RegistrationThrottle(new RegistrationAttemptRepository($this->pdo));
        $auth = $this->auth($throttle);

        $auth->register($this->registration(['cpf' => '111.111.111-11']), $ip);

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_attempts')->fetchColumn());

        $this->assertSame([], $auth->register($this->registration(), $ip));

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_attempts')->fetchColumn());
    }

    public function testDummyHashNeverMatchesARealPassword(): void
    {
        $this->assertStringStartsWith('$argon2id$', Password::DUMMY_HASH);
        $this->assertFalse(password_verify(Fixtures::PASSWORD, Password::DUMMY_HASH));
        $this->assertFalse(password_verify('outra-senha-qualquer', Password::DUMMY_HASH));
    }

    private function auth(?RegistrationThrottle $registrations = null): AuthService
    {
        return new AuthService(
            new UserRepository($this->pdo),
            new LoginThrottle(new LoginAttemptRepository($this->pdo)),
            null,
            $registrations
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

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Repositories\PasswordResetRepository;
use App\Repositories\UserRepository;
use App\Services\MailService;
use App\Services\PasswordResetService;
use Tests\Support\Fixtures;
use Tests\Support\TestCase;

final class PasswordResetTest extends TestCase
{
    private const SENHA_NOVA = 'NovaSenha123';

    /** @var resource|null */
    private $smtp = null;

    private int $porta = 0;

    private string $caixa = '';

    protected function tearDown(): void
    {
        if (is_resource($this->smtp)) {
            proc_terminate($this->smtp);
            proc_close($this->smtp);
            $this->smtp = null;
        }

        if ($this->caixa !== '') {
            @unlink($this->caixa);
            $this->caixa = '';
        }

        parent::tearDown();
    }

    public function testUnknownEmailSendsNothingAndStaysSilent(): void
    {
        $this->servico(false)->request('naoexiste@obsyrium.test');

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM password_resets')->fetchColumn());
        $this->assertSame('', $this->caixa, 'Nenhum SMTP deveria ter sido aberto.');
    }

    public function testInactiveAccountSendsNothing(): void
    {
        Fixtures::user($this->pdo, 'inativo@obsyrium.test', false);

        $this->servico(false)->request('inativo@obsyrium.test');

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM password_resets')->fetchColumn());
        $this->assertSame('', $this->caixa, 'Nenhum SMTP deveria ter sido aberto.');
    }

    public function testRequestEmailsASingleUseTokenThatChangesThePasswordOnce(): void
    {
        $id = Fixtures::user($this->pdo);

        $this->servico()->request('cliente@obsyrium.test');

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM password_resets')->fetchColumn());

        $token = $this->tokenDoEmail();
        $servico = $this->servico();

        $this->assertTrue($servico->tokenIsValid($token));

        $erros = $servico->reset($token, [
            'password' => self::SENHA_NOVA,
            'password_confirmation' => self::SENHA_NOVA,
        ]);

        $this->assertSame([], $erros);

        $hash = (string) $this->pdo->query('SELECT password FROM users WHERE id = ' . $id)->fetchColumn();

        $this->assertTrue(password_verify(self::SENHA_NOVA, $hash));
        $this->assertFalse(password_verify(Fixtures::PASSWORD, $hash));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM password_resets')->fetchColumn());
        $this->assertFalse($servico->tokenIsValid($token));

        $reuso = $servico->reset($token, [
            'password' => 'OutraSenha123',
            'password_confirmation' => 'OutraSenha123',
        ]);

        $this->assertArrayHasKey('token', $reuso);
        $this->assertFalse(password_verify('OutraSenha123', (string) $this->pdo->query('SELECT password FROM users WHERE id = ' . $id)->fetchColumn()));
    }

    public function testSecondRequestWithinAMinuteKeepsTheSameToken(): void
    {
        Fixtures::user($this->pdo);

        $servico = $this->servico();

        $servico->request('cliente@obsyrium.test');

        $primeiroHash = (string) $this->pdo->query('SELECT token_hash FROM password_resets')->fetchColumn();

        $servico->request('cliente@obsyrium.test');

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM password_resets')->fetchColumn());
        $this->assertSame($primeiroHash, (string) $this->pdo->query('SELECT token_hash FROM password_resets')->fetchColumn());
        $this->assertSame(1, substr_count((string) file_get_contents($this->caixa), '=== fim da mensagem ==='));

        $this->pdo->exec('UPDATE password_resets SET created_at = DATE_SUB(NOW(), INTERVAL 2 MINUTE)');

        $servico->request('cliente@obsyrium.test');

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM password_resets')->fetchColumn());
        $this->assertNotSame($primeiroHash, (string) $this->pdo->query('SELECT token_hash FROM password_resets')->fetchColumn());
        $this->assertSame(2, substr_count((string) file_get_contents($this->caixa), '=== fim da mensagem ==='));
    }

    public function testExpiredTokenIsRejectedAndKeepsThePassword(): void
    {
        $id = Fixtures::user($this->pdo);
        $token = bin2hex(random_bytes(32));

        $this->resets()->create($id, hash('sha256', $token), 60);
        $this->pdo->exec('UPDATE password_resets SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE)');

        $servico = $this->servico();

        $this->assertFalse($servico->tokenIsValid($token));

        $erros = $servico->reset($token, [
            'password' => self::SENHA_NOVA,
            'password_confirmation' => self::SENHA_NOVA,
        ]);

        $this->assertArrayHasKey('token', $erros);

        $hash = (string) $this->pdo->query('SELECT password FROM users WHERE id = ' . $id)->fetchColumn();

        $this->assertTrue(password_verify(Fixtures::PASSWORD, $hash));
        $this->assertFalse(password_verify(self::SENHA_NOVA, $hash));
    }

    public function testDeactivatedAccountCannotUseAnIssuedToken(): void
    {
        $id = Fixtures::user($this->pdo);

        $this->servico()->request('cliente@obsyrium.test');

        $token = $this->tokenDoEmail();

        $this->pdo->exec('UPDATE users SET is_active = 0 WHERE id = ' . $id);

        $servico = $this->servico();

        $this->assertFalse($servico->tokenIsValid($token));

        $erros = $servico->reset($token, [
            'password' => self::SENHA_NOVA,
            'password_confirmation' => self::SENHA_NOVA,
        ]);

        $this->assertArrayHasKey('token', $erros);

        $hash = (string) $this->pdo->query('SELECT password FROM users WHERE id = ' . $id)->fetchColumn();

        $this->assertTrue(password_verify(Fixtures::PASSWORD, $hash));
        $this->assertFalse(password_verify(self::SENHA_NOVA, $hash));
    }

    public function testInvalidTokenAndWeakPasswordsAreRejected(): void
    {
        $servico = $this->servico();

        $this->assertSame('token', array_key_first($servico->reset('curto', [])));

        $id = Fixtures::user($this->pdo);
        $token = bin2hex(random_bytes(32));

        $this->resets()->create($id, hash('sha256', $token), 60);

        $fraca = $servico->reset($token, [
            'password' => '123',
            'password_confirmation' => '123',
        ]);

        $this->assertArrayHasKey('password', $fraca);
        $this->assertTrue($servico->tokenIsValid($token), 'Senha recusada não pode queimar o link.');

        $diferente = $servico->reset($token, [
            'password' => self::SENHA_NOVA,
            'password_confirmation' => 'OutraSenha123',
        ]);

        $this->assertArrayHasKey('password_confirmation', $diferente);
        $this->assertTrue($servico->tokenIsValid($token));
    }

    private function servico(bool $enviarEmail = true): PasswordResetService
    {
        return new PasswordResetService(
            new UserRepository($this->pdo),
            $this->resets(),
            new MailService($enviarEmail ? $this->configuracaoSmtp() : []),
            60,
            'https://loja.obsyrium.test'
        );
    }

    private function resets(): PasswordResetRepository
    {
        return new PasswordResetRepository($this->pdo);
    }

    /**
     * Sobe o SMTP local só quando o teste realmente envia e-mail.
     *
     * @return array<string, mixed>
     */
    private function configuracaoSmtp(): array
    {
        if ($this->smtp === null) {
            $this->porta = $this->portaLivre();
            $this->caixa = (string) tempnam(sys_get_temp_dir(), 'obsyrium-smtp-');

            $processo = proc_open(
                [PHP_BINARY, __DIR__ . '/../Support/smtp-server.php', (string) $this->porta, $this->caixa],
                [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['file', '/dev/null', 'w'],
                    2 => ['file', '/dev/null', 'w'],
                ],
                $tubos
            );

            $this->assertIsResource($processo, 'Não foi possível subir o SMTP de teste.');
            $this->smtp = $processo;

            $limite = microtime(true) + 10;
            $pronto = false;

            while (microtime(true) < $limite) {
                $socket = @fsockopen('127.0.0.1', $this->porta, $erro, $mensagem, 0.2);

                if (is_resource($socket)) {
                    fclose($socket);
                    $pronto = true;
                    break;
                }

                usleep(50000);
            }

            $this->assertTrue($pronto, 'O SMTP de teste não abriu a porta.');
        }

        return [
            'host' => '127.0.0.1',
            'port' => $this->porta,
            'encryption' => 'none',
            'username' => 'teste@obsyrium.test',
            'password' => 'segredo',
            'from_address' => 'no-reply@obsyrium.test',
            'from_name' => 'Obsyrium Store',
        ];
    }

    private function tokenDoEmail(): string
    {
        $this->assertFileExists($this->caixa, 'O e-mail de redefinição não chegou.');

        $bruto = (string) file_get_contents($this->caixa);

        foreach (preg_split('/\r?\n\r?\n/', $bruto) ?: [] as $bloco) {
            $limpo = preg_replace('/^--.*$/m', '', $bloco) ?? '';
            $limpo = preg_replace('/\s+/', '', $limpo) ?? '';

            if ($limpo === '' || preg_match('#^[A-Za-z0-9+/=]+$#', $limpo) !== 1) {
                continue;
            }

            $texto = base64_decode($limpo, true);

            if ($texto !== false && preg_match('#/redefinir-senha/([a-f0-9]{64})#', $texto, $achado) === 1) {
                return $achado[1];
            }
        }

        $this->fail('Token não encontrado no e-mail de redefinição.');
    }

    private function portaLivre(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $erro, $mensagem);

        $this->assertIsResource($socket, 'Não foi possível reservar uma porta para o SMTP.');

        $nome = stream_socket_get_name($socket, false);
        fclose($socket);

        $this->assertNotFalse($nome);

        return (int) substr((string) strrchr((string) $nome, ':'), 1);
    }
}

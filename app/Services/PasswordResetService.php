<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\PasswordResetRepository;
use App\Repositories\UserRepository;
use App\Support\Password;
use Config\Env;
use RuntimeException;

/**
 * Recuperação de senha por e-mail.
 *
 * O pedido nunca diz se o e-mail existe: o serviço só faz alguma coisa quando
 * encontra uma conta ativa e a tela responde a mesma frase nos dois casos.
 * Cada pedido cria um token novo (32 bytes aleatórios, guardados como SHA-256),
 * apaga os anteriores do mesmo cliente e vale uma vez só, por 60 minutos por
 * padrão (`PASSWORD_RESET_TTL_MINUTES`).
 */
final class PasswordResetService
{
    private const TOKEN_BYTES = 32;

    /**
     * Um pedido a cada 60 segundos por conta: evita encher a caixa de entrada e
     * o limite de envio do Gmail sem avisar o visitante (a resposta é a mesma).
     */
    private const MIN_INTERVAL_SECONDS = 60;

    private int $ttlMinutes;

    private string $appUrl;

    public function __construct(
        private readonly UserRepository $users,
        private readonly PasswordResetRepository $resets,
        private readonly MailService $mail,
        ?int $ttlMinutes = null,
        ?string $appUrl = null
    ) {
        $this->ttlMinutes = max(5, $ttlMinutes ?? Env::int('PASSWORD_RESET_TTL_MINUTES', 60));
        $this->appUrl = rtrim($appUrl ?? (string) Env::get('APP_URL', ''), '/');
    }

    /**
     * Gera o token e manda o link. Silencioso de propósito: quem chama mostra
     * sempre a mesma mensagem, com ou sem conta, com ou sem falha de SMTP.
     */
    public function request(string $email): void
    {
        $email = mb_strtolower(trim($email));

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }

        $usuario = $this->users->findByEmail($email);

        if ($usuario === null || !$usuario['is_active'] || $usuario['deleted_at'] !== null) {
            return;
        }

        $id = (int) $usuario['id'];
        $desdeUltimo = $this->resets->secondsSinceLast($id);

        if ($desdeUltimo !== null && $desdeUltimo < self::MIN_INTERVAL_SECONDS) {
            return;
        }

        $token = bin2hex(random_bytes(self::TOKEN_BYTES));

        $this->resets->deleteForUser($id);
        $this->resets->create($id, self::hash($token), $this->ttlMinutes);

        try {
            $this->mail->sendPasswordReset(
                (string) $usuario['email'],
                (string) $usuario['name'],
                $this->link($token),
                $this->ttlMinutes
            );
        } catch (RuntimeException) {
            // O motivo já foi para o log. Sem e-mail entregue, o token não
            // serve para nada: apaga para não deixar link pendurado.
            $this->resets->deleteForUser($id);
        }
    }

    public function tokenIsValid(string $token): bool
    {
        return self::looksLikeToken($token) && $this->resets->findValid(self::hash($token)) !== null;
    }

    /**
     * @param array<string, mixed> $entrada
     *
     * @return array<string, string> erros por campo; vazio quando trocou a senha
     */
    public function reset(string $token, array $entrada): array
    {
        if (!self::looksLikeToken($token)) {
            return ['token' => 'Link inválido ou expirado. Peça um novo.'];
        }

        $registro = $this->resets->findValid(self::hash($token));

        if ($registro === null) {
            return ['token' => 'Link inválido ou expirado. Peça um novo.'];
        }

        $senha = (string) ($entrada['password'] ?? '');
        $confirmacao = (string) ($entrada['password_confirmation'] ?? '');
        $erros = Password::errors($senha, $confirmacao);

        if ($erros !== []) {
            return $erros;
        }

        $userId = (int) $registro['user_id'];

        $this->users->updatePasswordHash($userId, password_hash($senha, PASSWORD_ARGON2ID));
        $this->resets->markUsed((int) $registro['id']);
        $this->resets->deleteForUser($userId);

        return [];
    }

    public function ttlMinutes(): int
    {
        return $this->ttlMinutes;
    }

    private function link(string $token): string
    {
        return $this->appUrl . '/redefinir-senha/' . $token;
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function looksLikeToken(string $token): bool
    {
        return preg_match('/^[a-f0-9]{64}$/', $token) === 1;
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\UserRepository;
use App\Support\AfterResponse;
use App\Support\Auth;
use App\Support\Cpf;
use App\Support\Crypto;
use App\Support\Password;
use App\Support\Session;
use PDOException;
use Throwable;

/**
 * Cadastro, login e sessão do cliente. Valida os dados, cifra CPF e telefone
 * por meio do repositório e nunca devolve mensagem que revele se um e-mail ou
 * um CPF existe.
 */
final class AuthService
{
    private const MAX_NAME = 120;

    /**
     * Resposta única do cadastro quando o e-mail ou o CPF já pertencem a uma
     * conta. Dizer qual dos dois repetiu confirmaria a existência do cadastro
     * para quem só tem o endereço — e o formulário de cadastro viraria uma
     * consulta de clientes. Quem já tem conta é encaminhado para entrar ou
     * recuperar a senha.
     */
    private const NEUTRAL_CONFLICT = 'Não foi possível criar a conta com estes dados. Se você já tem conta, entre ou recupere a senha.';

    public function __construct(
        private readonly UserRepository $users,
        private readonly LoginThrottle $throttle,
        private readonly ?MailService $mail = null,
        private readonly ?RegistrationThrottle $registrations = null
    ) {
    }

    /**
     * @param array<string, mixed> $entrada
     * @return array<string, string> erros por campo; vazio quando cadastrou
     */
    public function register(array $entrada, string $ip = ''): array
    {
        return $this->createAccount($entrada, $ip, null, (string) ($entrada['password'] ?? ''), true);
    }

    /**
     * Cadastro de quem voltou do Google sem conta.
     *
     * O e-mail veio verificado do provedor e não pode ser trocado na tela: o
     * que falta é CPF, telefone e o aceite dos termos, dados que o Google não
     * fornece. A senha nasce aleatória e ninguém a conhece — a entrada é pelo
     * Google; quem quiser também entrar por e-mail cria a senha pela
     * recuperação de senha.
     *
     * @param array<string, mixed> $entrada
     * @return array<string, string> erros por campo; vazio quando cadastrou
     */
    public function registerFromGoogle(array $entrada, string $email, string $ip = ''): array
    {
        return $this->createAccount($entrada, $ip, $email, null, false);
    }

    /**
     * Regras comuns aos dois cadastros. `$googleEmail` fixa o endereço quando a
     * posse já foi provada pelo Google; `$password` nulo gera uma senha
     * aleatória; `$sendWelcome` evita o e-mail de boas-vindas, que fala de
     * senha, para quem entrou pelo social.
     *
     * @param array<string, mixed> $entrada
     * @return array<string, string>
     */
    private function createAccount(
        array $entrada,
        string $ip,
        ?string $googleEmail,
        ?string $password,
        bool $sendWelcome
    ): array {
        $espera = $this->registrations?->blockedFor($ip);

        if ($espera !== null) {
            return ['email' => RegistrationThrottle::describe($espera)];
        }

        $nome = trim((string) ($entrada['name'] ?? ''));
        $cpf = Cpf::digits((string) ($entrada['cpf'] ?? ''));
        $telefone = Crypto::normalizePhone((string) ($entrada['phone'] ?? ''));
        $email = mb_strtolower(trim($googleEmail ?? (string) ($entrada['email'] ?? '')));

        $erros = $password !== null
            ? Password::errors($password, (string) ($entrada['password_confirmation'] ?? ''))
            : [];

        if (mb_strlen($nome) < 3) {
            $erros['name'] = 'Informe seu nome completo.';
        } elseif (mb_strlen($nome) > self::MAX_NAME) {
            $erros['name'] = 'O nome pode ter no máximo 120 caracteres.';
        }

        if (!Cpf::isValid($cpf)) {
            $erros['cpf'] = 'CPF inválido. Confira os 11 dígitos.';
        }

        if (strlen($telefone) < 10 || strlen($telefone) > 11) {
            $erros['phone'] = 'Informe o telefone com DDD.';
        }

        if (mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $erros['email'] = 'Informe um e-mail válido.';
        }

        if (($entrada['terms'] ?? '') === '') {
            $erros['terms'] = 'É preciso aceitar os termos para criar a conta.';
        }

        if ($erros !== []) {
            return $erros;
        }

        // Daqui para baixo a tentativa é válida: entra na cota do IP.
        $this->registrations?->record($ip);

        if ($this->users->emailExists($email) || $this->users->cpfExists($cpf)) {
            return ['email' => self::NEUTRAL_CONFLICT];
        }

        try {
            $id = $this->users->create([
                'name' => $nome,
                'cpf' => $cpf,
                'phone' => $telefone,
                'email' => $email,
                'password' => password_hash($password ?? bin2hex(random_bytes(32)), PASSWORD_ARGON2ID),
            ], $googleEmail !== null);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                return ['email' => self::NEUTRAL_CONFLICT];
            }

            throw $e;
        }

        Session::login($id);

        // A conta já está criada: o aviso de boas-vindas sai depois da
        // resposta, e uma falha de SMTP não atrasa nem desfaz o cadastro.
        if ($sendWelcome && $this->mail !== null && $this->mail->isConfigured()) {
            $mail = $this->mail;

            AfterResponse::run(static function () use ($mail, $email, $nome): void {
                try {
                    $mail->sendAccountCreated($email, $nome);
                } catch (Throwable) {
                    // Já registrado pelo MailService.
                }
            });
        }

        return [];
    }

    /**
     * @param array<string, mixed> $entrada
     * @return string|null mensagem de erro, ou null quando entrou
     */
    public function login(array $entrada, string $ip): ?string
    {
        $email = mb_strtolower(trim((string) ($entrada['email'] ?? '')));
        $senha = (string) ($entrada['password'] ?? '');

        if ($email === '' || $senha === '') {
            return 'Informe e-mail e senha.';
        }

        $bloqueio = $this->throttle->blockedFor($email, $ip);

        if ($bloqueio !== null) {
            return LoginThrottle::describe($bloqueio);
        }

        $usuario = $this->users->findByEmail($email);

        if ($usuario === null) {
            // Mesmo custo de um Argon2id, para o tempo não denunciar que o
            // e-mail não existe.
            Password::burnVerification($senha);
            $this->throttle->recordFailure($email, $ip);

            return 'E-mail ou senha inválidos.';
        }

        if (!password_verify($senha, $usuario['password'])) {
            $this->throttle->recordFailure($email, $ip);

            return 'E-mail ou senha inválidos.';
        }

        if (!$usuario['is_active'] || $usuario['deleted_at'] !== null) {
            return 'Conta indisponível. Fale com o atendimento.';
        }

        if (password_needs_rehash($usuario['password'], PASSWORD_ARGON2ID)) {
            $this->users->updatePasswordHash($usuario['id'], password_hash($senha, PASSWORD_ARGON2ID));
        }

        $this->throttle->clear($email);
        $this->users->touchLastLogin($usuario['id']);
        Session::login($usuario['id']);

        return null;
    }

    public function logout(): void
    {
        Session::logout();
    }

    /**
     * Já vem conferido pelo AuthenticationMiddleware: conta existente, ativa e
     * não excluída, lida do banco nesta requisição. CPF e telefone não vêm
     * decifrados: só a tela que precisa deles os pede ao repositório.
     *
     * @return array<string, mixed>|null
     */
    public function currentUser(): ?array
    {
        return Auth::user();
    }
}

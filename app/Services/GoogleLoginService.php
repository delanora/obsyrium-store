<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\UserRepository;

/**
 * O que fazer com o e-mail que o Google confirmou.
 *
 * E-mail com conta ativa entra direto. E-mail sem conta não vira cliente pela
 * metade: o Google não fornece CPF nem telefone, então o callback leva para a
 * tela que completa esses dados e o aceite dos termos (`GoogleSignupService`).
 * O e-mail é a ponte — quem já é cliente não precisa repetir o cadastro.
 *
 * Conta anonimizada (LGPD) responde como inexistente: o e-mail já não é dela.
 */
final class GoogleLoginService
{
    public const OK = 'ok';
    public const UNKNOWN = 'unknown';
    public const INACTIVE = 'inactive';

    public function __construct(private readonly UserRepository $users)
    {
    }

    /**
     * @return array{status: string, user?: array<string, mixed>}
     */
    public function resolve(string $email): array
    {
        $usuario = $this->users->findByEmail(mb_strtolower(trim($email)));

        if ($usuario === null || ($usuario['deleted_at'] ?? null) !== null) {
            return ['status' => self::UNKNOWN];
        }

        if (!(bool) ($usuario['is_active'] ?? false)) {
            return ['status' => self::INACTIVE];
        }

        return ['status' => self::OK, 'user' => $usuario];
    }
}

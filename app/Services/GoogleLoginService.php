<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\UserRepository;

/**
 * O que fazer com o e-mail que o Google confirmou.
 *
 * Só entra quem já tem conta na loja: o cadastro exige CPF e telefone, que o
 * Google não fornece, então criar conta pelo login social abriria cliente pela
 * metade. O e-mail é a ponte — a conta precisa existir e estar ativa.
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

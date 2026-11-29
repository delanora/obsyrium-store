<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\RegistrationAttemptRepository;

/**
 * Limite de cadastros por origem.
 *
 * Dez cadastros válidos por IP em uma hora. Conta só as tentativas que passaram
 * da validação dos campos — quem errou o CPF e corrigiu não gasta cota. A
 * mensagem é a mesma para qualquer origem, para não informar nada sobre a
 * conta consultada.
 */
final class RegistrationThrottle
{
    private const WINDOW_MINUTES = 60;
    private const MAX_PER_IP = 10;
    private const KEEP_MINUTES = 24 * 60;

    public function __construct(private readonly RegistrationAttemptRepository $attempts)
    {
    }

    /**
     * @return int|null segundos restantes de bloqueio, ou null quando liberado
     */
    public function blockedFor(string $ip): ?int
    {
        if ($ip === '') {
            return null;
        }

        $porIp = $this->attempts->countForIp($ip, self::WINDOW_MINUTES);

        if ($porIp['total'] < self::MAX_PER_IP) {
            return null;
        }

        $idade = $porIp['idade'];

        if ($idade === null) {
            return self::WINDOW_MINUTES * 60;
        }

        return max(1, self::WINDOW_MINUTES * 60 - $idade);
    }

    public function record(string $ip): void
    {
        if ($ip === '') {
            return;
        }

        $this->attempts->record($ip);
        $this->attempts->purgeBefore(self::KEEP_MINUTES);
    }

    public static function describe(int $segundos): string
    {
        $minutos = max(1, (int) ceil($segundos / 60));

        return sprintf(
            'Muitos cadastros a partir deste endereço. Tente novamente em %d minuto%s.',
            $minutos,
            $minutos === 1 ? '' : 's'
        );
    }
}

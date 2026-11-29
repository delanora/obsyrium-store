<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\CouponAttemptRepository;

/**
 * Limite de erros de cupom no checkout.
 *
 * O código do cupom é curto e o checkout responde a cada tentativa com um
 * motivo diferente. Sem limite, dá para varrer códigos até achar um válido e,
 * de quebra, descobrir mínimo de compra e se o cupom é de primeira compra. Oito
 * erros por conta + IP em quinze minutos travam o formulário — e um cupom certo
 * depois do limite também é recusado, senão o atacante continuaria sabendo qual
 * acertou. Um acerto limpa o contador.
 */
final class CouponThrottle
{
    private const WINDOW_MINUTES = 15;
    private const MAX_FAILURES = 8;
    private const KEEP_MINUTES = 24 * 60;

    public function __construct(private readonly CouponAttemptRepository $attempts)
    {
    }

    /**
     * @return string|null aviso de bloqueio, ou null quando ainda pode tentar
     */
    public function blockedFor(?int $userId, string $ip): ?string
    {
        $falhas = $this->attempts->failuresFor($userId, $ip, self::WINDOW_MINUTES);

        if ($falhas['total'] < self::MAX_FAILURES) {
            return null;
        }

        $idade = $falhas['idade'] ?? 0;
        $restam = max(1, self::WINDOW_MINUTES * 60 - $idade);
        $minutos = max(1, (int) ceil($restam / 60));

        return sprintf(
            'Muitas tentativas de cupom. Tente de novo em %d minuto%s.',
            $minutos,
            $minutos === 1 ? '' : 's'
        );
    }

    public function record(?int $userId, string $ip): void
    {
        $this->attempts->record($userId, $ip);
        $this->attempts->purgeBefore(self::KEEP_MINUTES);
    }

    public function clear(?int $userId): void
    {
        $this->attempts->clearFor($userId);
    }
}

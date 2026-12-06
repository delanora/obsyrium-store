<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\PaymentSettingsService;
use PDO;

/**
 * Condições comerciais que a vitrine anuncia: desconto no Pix e parcelamento
 * sem juros, já resolvidos a partir de `PaymentSettingsService`.
 *
 * O objeto é imutável e carrega a leitura feita uma vez por requisição
 * (`forRequest`): todos os cards, a página do produto e o painel compartilham
 * a mesma configuração, sem uma consulta por produto. A conta continua em
 * `Price`, que não conhece banco nem regra comercial.
 *
 * Regras da loja:
 * - Pix desligado, ou desconto zero, não aparece em lugar nenhum.
 * - Cartão desligado esconde o parcelamento.
 * - O número de parcelas é o menor entre o máximo configurado e o que a
 *   parcela mínima permite; com uma parcela só, o parcelamento não é anunciado.
 *   Pagar à vista continua valendo: a parcela mínima limita o anúncio, não a
 *   compra.
 */
final class CommercialTerms
{
    private static ?self $request = null;

    /**
     * Versão das configurações que gerou o retrato guardado. Quando
     * `PaymentSettingsService` invalida a leitura (ao salvar, por exemplo), o
     * número muda e o retrato é descartado junto — uma única fonte de verdade
     * para as duas memórias.
     */
    private static int $requestRevision = -1;

    public function __construct(
        public readonly bool $pixEnabled,
        public readonly int $pixDiscountPercent,
        public readonly bool $cardEnabled,
        public readonly int $maxInstallments,
        public readonly int $minInstallmentCents,
        public readonly bool $stackPixWithCoupon,
        public readonly string $provider = 'mercadopago',
        public readonly string $providerLabel = 'Mercado Pago',
        public readonly string $currency = 'BRL',
        public readonly int $pixExpiresMinutes = 30,
    ) {
    }

    /**
     * @param array<string, bool|int|string> $settings
     */
    public static function fromSettings(array $settings): self
    {
        $fixos = PaymentSettingsService::FIXED;

        return new self(
            (bool) ($settings['pix_enabled'] ?? false),
            max(0, min(PaymentSettingsService::MAX_DISCOUNT_PERCENT, (int) ($settings['pix_discount'] ?? 0))),
            (bool) ($settings['card_enabled'] ?? false),
            max(1, min(PaymentSettingsService::MAX_INSTALLMENTS, (int) ($settings['max_installments'] ?? 1))),
            max(0, (int) ($settings['min_installment'] ?? 0)),
            (bool) ($settings['stack_pix_coupon'] ?? false),
            (string) $fixos['provider'],
            (string) $fixos['provider_label'],
            (string) $fixos['currency'],
            (int) $fixos['pix_expires_minutes'],
        );
    }

    /**
     * Configuração da requisição, lida do banco na primeira chamada. O retrato
     * só é reaproveitado enquanto a versão das configurações for a mesma; um
     * salvamento no meio da requisição o renova na chamada seguinte.
     */
    public static function forRequest(PDO $pdo): self
    {
        $revisao = PaymentSettingsService::revision();

        if (self::$request !== null && self::$requestRevision === $revisao) {
            return self::$request;
        }

        self::$request = self::fromSettings(PaymentSettingsService::current($pdo));
        self::$requestRevision = PaymentSettingsService::revision();

        return self::$request;
    }

    public static function forget(): void
    {
        self::$request = null;
        self::$requestRevision = -1;
        PaymentSettingsService::forget();
    }

    /**
     * Preço no Pix em centavos, ou null quando a modalidade não é anunciada.
     */
    public function pixCents(int $cents): ?int
    {
        if (!$this->pixEnabled || $this->pixDiscountPercent <= 0) {
            return null;
        }

        return Price::discounted($cents, $this->pixDiscountPercent);
    }

    public function pix(int $cents): ?string
    {
        $valor = $this->pixCents($cents);

        return $valor === null ? null : Price::format($valor);
    }

    /**
     * "-5%", ou null quando não há desconto a anunciar.
     */
    public function pixLabel(): ?string
    {
        return $this->pixCents(100) === null ? null : '-' . $this->pixDiscountPercent . '%';
    }

    /**
     * Parcelas sem juros que valem para este preço, ou null quando não há o que
     * anunciar (cartão desligado ou uma parcela só).
     */
    public function installmentsFor(int $cents): ?int
    {
        if (!$this->cardEnabled || $this->minInstallmentCents <= 0) {
            return null;
        }

        $quantidade = min($this->maxInstallments, intdiv(max(0, $cents), $this->minInstallmentCents));

        return $quantidade >= 2 ? $quantidade : null;
    }

    public function installments(int $cents): ?string
    {
        $quantidade = $this->installmentsFor($cents);

        return $quantidade === null ? null : Price::installment($cents, $quantidade);
    }

    /**
     * O máximo anunciado, para textos da vitrine: "3x".
     */
    public function installmentLabel(): ?string
    {
        return $this->cardEnabled && $this->maxInstallments >= 2 ? $this->maxInstallments . 'x' : null;
    }
}

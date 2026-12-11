<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * Sanitização dos metadados financeiros.
 *
 * Tudo que vem de fora e vai para `payment_attempts`, `payment_transactions`
 * ou `payment_inconsistencies` passa por aqui. `result` só aceita os campos da
 * lista permitida — payload bruto, PAN, CVV, token, credencial ou qualquer
 * chave desconhecida ficam de fora antes de chegar ao banco. Textos livres são
 * normalizados, cortados no tamanho da coluna e têm sequências de 13 a 19
 * dígitos mascaradas, que é o formato de um número de cartão.
 *
 * Tipo inesperado (array onde se espera texto, objeto no `result`) vira
 * `InvalidArgumentException`; o serviço traduz em mensagem e nada é gravado.
 */
final class PaymentMetadata
{
    /** Maior valor aceito por uma coluna INT UNSIGNED. */
    public const MAX_AMOUNT_CENTS = 4_294_967_295;

    public const MAX_EXTERNAL_ID = 120;

    private const TEXT_MAX = 255;

    /**
     * Campos aceitos no resultado da tentativa. Fora desta lista nada é
     * guardado, mesmo que o provedor devolva o payload inteiro.
     */
    private const RESULT_FIELDS = [
        'status',
        'status_detail',
        'status_code',
        'code',
        'reason',
        'message',
        'detail',
        'authorization_code',
        'brand',
        'last4',
        'installments',
        'amount_cents',
        'currency',
        'paid_at',
        'external_id',
        'provider_status',
    ];

    /**
     * Pedaços de nome que nunca entram, nem em campo permitido: dado de
     * cartão, token, segredo ou credencial.
     */
    private const SENSITIVE_HINTS = [
        'card',
        'cvv',
        'cvc',
        'pan',
        'token',
        'secret',
        'password',
        'senha',
        'credential',
        'credencial',
        'api_key',
        'apikey',
        'payload',
        'raw',
        'expiry',
        'expiration',
        'emv',
        'pin',
        'track',
        'cryptogram',
        'nonce',
        'holder',
        'birth',
    ];

    /**
     * Identificador externo exato, sem mascaramento: é por ele que o evento
     * do provedor é reencontrado. Formato restrito evita gravar texto livre.
     *
     * @throws InvalidArgumentException
     */
    public static function externalId(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException('Identificador externo inválido.');
        }

        $texto = trim($value);

        if ($texto === '') {
            return null;
        }

        if (
            mb_strlen($texto) > self::MAX_EXTERNAL_ID
            || preg_match('/^[A-Za-z0-9._:@-]+$/', $texto) !== 1
        ) {
            throw new InvalidArgumentException('Identificador externo inválido.');
        }

        return $texto;
    }

    /**
     * Inteiro em centavos, sem ponto flutuante. Texto só entra quando é
     * composto apenas por dígitos.
     *
     * @throws InvalidArgumentException
     */
    public static function amount(mixed $value, bool $allowZero = false, bool $allowNull = false): ?int
    {
        if ($value === null) {
            if ($allowNull) {
                return null;
            }

            throw new InvalidArgumentException('Valor inválido.');
        }

        $numero = null;

        if (is_int($value)) {
            $numero = $value;
        } elseif (is_string($value) && preg_match('/^-?\d{1,10}$/', trim($value)) === 1) {
            $numero = (int) trim($value);
        }

        if (
            $numero === null
            || $numero < ($allowZero ? 0 : 1)
            || $numero > self::MAX_AMOUNT_CENTS
        ) {
            throw new InvalidArgumentException('Valor inválido.');
        }

        return $numero;
    }

    /**
     * Moeda de três letras. Vazio devolve `null`; formato errado é recusado.
     *
     * @throws InvalidArgumentException
     */
    public static function currency(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException('Moeda inválida.');
        }

        $texto = strtoupper(trim($value));

        if ($texto === '') {
            return null;
        }

        if (preg_match('/^[A-Z]{3}$/', $texto) !== 1) {
            throw new InvalidArgumentException('Moeda inválida.');
        }

        return $texto;
    }

    /**
     * Texto livre de nota, mensagem ou autor, já sem controles, com o PAN
     * mascarado e cortado no limite da coluna.
     *
     * @throws InvalidArgumentException
     */
    public static function text(mixed $value, int $max = self::TEXT_MAX): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException('Texto inválido.');
        }

        $texto = self::mask(self::clean($value));

        return $texto === '' ? null : mb_substr($texto, 0, max(0, $max));
    }

    /**
     * Resultado da tentativa filtrado pela lista permitida.
     *
     * @throws InvalidArgumentException
     *
     * @return array<string, bool|float|int|string|null>|null
     */
    public static function result(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        if (!is_array($value)) {
            throw new InvalidArgumentException('Resultado inválido.');
        }

        $limpo = [];

        foreach ($value as $chave => $item) {
            if (!is_string($chave)) {
                throw new InvalidArgumentException('Resultado inválido.');
            }

            $campo = strtolower((string) preg_replace('/[^A-Za-z0-9_]/', '_', $chave));

            if (self::sensitive($campo) || !in_array($campo, self::RESULT_FIELDS, true)) {
                continue;
            }

            if ($item === null || is_bool($item) || is_int($item) || is_float($item)) {
                $limpo[$campo] = $item;

                continue;
            }

            if (is_string($item)) {
                $limpo[$campo] = self::mask(self::clean($item));

                continue;
            }

            throw new InvalidArgumentException('Resultado inválido.');
        }

        return $limpo;
    }

    /**
     * Detalhes da inconsistência: só valores simples, sem chave sensível e
     * sem estourar o tamanho da coluna. Nunca lança: é registro de
     * conciliação e perder o evento seria pior do que cortar um detalhe.
     *
     * @return array<string, bool|float|int|string|null>|null
     */
    public static function details(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $limpo = [];

        foreach ($value as $chave => $item) {
            if (!is_string($chave) && !is_int($chave)) {
                continue;
            }

            $campo = is_string($chave)
                ? strtolower((string) preg_replace('/[^A-Za-z0-9_]/', '_', $chave))
                : (string) $chave;

            if (self::sensitive($campo)) {
                continue;
            }

            if ($item === null || is_bool($item) || is_int($item) || is_float($item)) {
                $limpo[$campo] = $item;

                continue;
            }

            if (is_string($item)) {
                $limpo[$campo] = mb_substr(self::mask(self::clean($item)), 0, 120);
            }
        }

        return $limpo === [] ? null : $limpo;
    }

    public static function sensitive(string $campo): bool
    {
        foreach (self::SENSITIVE_HINTS as $pista) {
            if (str_contains($campo, $pista)) {
                return true;
            }
        }

        return false;
    }

    private static function clean(string $texto): string
    {
        $limpo = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $texto) ?? '';
        $limpo = preg_replace('/\s+/u', ' ', $limpo) ?? '';

        return trim($limpo);
    }

    private static function mask(string $texto): string
    {
        $mascarado = preg_replace('/(?<!\d)(?:\d[ -]?){12,18}\d(?!\d)/', '[número mascarado]', $texto);

        return $mascarado ?? $texto;
    }
}

<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * Sanitização dos metadados financeiros.
 *
 * Cada campo tem a sua própria regra: código conhecido, valor em centavos,
 * moeda, parcelas, quatro últimos dígitos, marca, data ou identificador. Uma
 * lista de nomes sozinha não bastava — um número de cartão enviado em `last4`
 * ou em `status` continua sendo um número de cartão. Por isso o valor é
 * conferido depois do nome, e o que não cabe na regra fica de fora.
 *
 * Código do provedor só entra se estiver na lista explícita de códigos
 * conhecidos (`KNOWN_CODES`). O que está fora dela vira o código genérico
 * `unknown`: o valor recebido não é guardado nem reproduzido em
 * `error_message`, no `result` ou no histórico. Assim um token ou uma
 * mensagem colada em `error_code` ou `status_detail` não vira texto gravado.
 *
 * Mensagens vindas do provedor não entram: `reason`, `message` e `detail` só
 * aceitam código conhecido. O texto apresentado ao operador é gerado aqui, a
 * partir do código (`messageFromCode`). Motivo administrativo continua em
 * campo separado (`adminNote`), com controles removidos, credenciais
 * apagadas e PAN mascarado — mensagem externa nunca é usada como nota
 * administrativa.
 *
 * Tipo inesperado (array onde se espera texto, objeto no `result`) vira
 * `InvalidArgumentException`; valor fora da regra é descartado. Nada de PAN,
 * CVV, token, credencial ou payload bruto chega ao banco.
 *
 * Identificador externo (`externalId`) também é campo específico: é o
 * adaptador do provedor, na etapa do gateway, que traduz o payload bruto para
 * `external_id`, `amount_cents`, `currency` e código conhecido. O payload
 * bruto nunca é repassado para cá.
 */
final class PaymentMetadata
{
    /** Maior valor aceito por uma coluna INT UNSIGNED. */
    public const MAX_AMOUNT_CENTS = 4_294_967_295;

    public const MAX_EXTERNAL_ID = 120;

    /** Código genérico para código fora da lista de códigos conhecidos. */
    public const UNKNOWN_CODE = 'unknown';

    private const TEXT_MAX = 255;

    private const CODE_MAX = 60;

    /**
     * Campo aceito no resultado da tentativa e a regra que o valor precisa
     * cumprir. Fora desta lista nada é guardado, mesmo que o provedor devolva
     * o payload inteiro.
     */
    private const RESULT_FIELDS = [
        'status' => 'code',
        'status_detail' => 'code',
        'status_code' => 'code',
        'code' => 'code',
        'provider_status' => 'code',
        'reason' => 'code',
        'message' => 'code',
        'detail' => 'code',
        'authorization_code' => 'identifier',
        'external_id' => 'identifier',
        'brand' => 'brand',
        'last4' => 'last4',
        'installments' => 'installments',
        'amount_cents' => 'amount',
        'currency' => 'currency',
        'paid_at' => 'datetime',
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
     * Códigos que o adaptador pode gravar. Lista fechada: qualquer outro
     * valor vira `UNKNOWN_CODE`, sem guardar o texto recebido.
     */
    private const KNOWN_CODES = [
        'approved',
        'accredited',
        'pending',
        'processing',
        'in_process',
        'antifraud',
        'declined',
        'rejected',
        'insufficient_funds',
        'invalid_card',
        'expired_card',
        'card_declined',
        'cc_rejected_insufficient_amount',
        'timeout',
        'processing_error',
        'cancelled',
        'canceled',
        'unknown',
    ];

    /** Mensagens internas geradas a partir de código conhecido. */
    private const MESSAGES = [
        'approved' => 'Pagamento aprovado.',
        'accredited' => 'Pagamento aprovado.',
        'pending' => 'Pagamento pendente no provedor.',
        'processing' => 'Pagamento em processamento no provedor.',
        'in_process' => 'Pagamento em análise no provedor.',
        'antifraud' => 'Pagamento em análise antifraude.',
        'declined' => 'Pagamento recusado pelo provedor.',
        'rejected' => 'Pagamento recusado pelo provedor.',
        'card_declined' => 'Pagamento recusado pelo provedor.',
        'cc_rejected_insufficient_amount' => 'Saldo insuficiente no meio de pagamento.',
        'insufficient_funds' => 'Saldo insuficiente no meio de pagamento.',
        'invalid_card' => 'Dados do cartão recusados pelo provedor.',
        'expired_card' => 'Cartão vencido.',
        'timeout' => 'O provedor não respondeu a tempo.',
        'processing_error' => 'Falha ao processar o pagamento.',
        'cancelled' => 'Pagamento cancelado.',
        'canceled' => 'Pagamento cancelado.',
        'unknown' => 'O provedor devolveu um código não reconhecido.',
    ];

    /**
     * Identificador externo exato, sem mascaramento: é por ele que o evento
     * do provedor é reencontrado. Formato restrito evita gravar texto livre
     * e sequência longa de dígitos, que é formato de cartão.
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
            || self::looksLikePan($texto)
        ) {
            throw new InvalidArgumentException('Identificador externo inválido.');
        }

        return $texto;
    }

    /**
     * Código curto do provedor: sem espaços, sem texto livre e sem sequência
     * com formato de cartão. Depois do formato, o valor precisa estar na lista
     * de códigos conhecidos; o resto vira `UNKNOWN_CODE`.
     *
     * @throws InvalidArgumentException
     */
    public static function code(mixed $value, int $max = self::CODE_MAX): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException('Código inválido.');
        }

        $texto = trim($value);

        if ($texto === '') {
            return null;
        }

        if (
            mb_strlen($texto) > $max
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:@-]*$/', $texto) !== 1
            || self::looksLikePan($texto)
        ) {
            throw new InvalidArgumentException('Código inválido.');
        }

        return self::normalizeCode($texto);
    }

    /**
     * Código conhecido, em minúsculas. Código fora da lista devolve o genérico
     * — o texto recebido é descartado, não gravado.
     */
    public static function normalizeCode(string $value): string
    {
        $chave = strtolower(trim($value));

        return in_array($chave, self::KNOWN_CODES, true) ? $chave : self::UNKNOWN_CODE;
    }

    /**
     * Motivo administrativo: texto livre, mas sem controles, sem credenciais
     * e com PAN mascarado. Fica separado dos metadados externos.
     *
     * @throws InvalidArgumentException
     */
    public static function adminNote(mixed $value, int $max = self::TEXT_MAX): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException('Texto inválido.');
        }

        $texto = self::mask(self::scrub(self::clean($value)));

        return $texto === '' ? null : mb_substr($texto, 0, max(0, $max));
    }

    /**
     * Compatibilidade: nota de histórico é sempre administrativa.
     *
     * @throws InvalidArgumentException
     */
    public static function text(mixed $value, int $max = self::TEXT_MAX): ?string
    {
        return self::adminNote($value, $max);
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
     * Resultado da tentativa: cada campo permitido passa pela sua regra.
     * Código fora da lista vira `UNKNOWN_CODE`; valor fora da regra é
     * descartado; tipo inesperado é recusado.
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
            $regra = self::RESULT_FIELDS[$campo] ?? null;

            if ($regra === null || self::sensitive($campo) || $item === null) {
                continue;
            }

            $limpo[$campo] = self::resultValue($regra, $item);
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
                $limpo[$campo] = mb_substr(self::mask(self::scrub(self::clean($item))), 0, 120);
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

    /**
     * Texto interno para exibir ao operador, gerado a partir do código. Nada
     * do que o provedor escreveu é reaproveitado.
     */
    public static function messageFromCode(?string $code): ?string
    {
        $chave = strtolower(trim((string) $code));

        if ($chave === '') {
            return null;
        }

        return self::MESSAGES[$chave] ?? self::MESSAGES[self::UNKNOWN_CODE];
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function resultValue(string $regra, mixed $item): int|string|null
    {
        switch ($regra) {
            case 'code':
                if (!is_string($item)) {
                    throw new InvalidArgumentException('Resultado inválido.');
                }

                return self::codeOrNull($item, 40);

            case 'identifier':
                if (!is_string($item)) {
                    throw new InvalidArgumentException('Resultado inválido.');
                }

                return self::identifierOrNull($item);

            case 'brand':
                if (!is_string($item)) {
                    throw new InvalidArgumentException('Resultado inválido.');
                }

                $marca = trim($item);

                return preg_match('/^[A-Za-z][A-Za-z ._-]{1,19}$/', $marca) === 1 ? $marca : null;

            case 'last4':
                if (is_int($item)) {
                    return $item >= 0 && $item <= 9999
                        ? str_pad((string) $item, 4, '0', STR_PAD_LEFT)
                        : null;
                }

                if (!is_string($item)) {
                    throw new InvalidArgumentException('Resultado inválido.');
                }

                $final = trim($item);

                return preg_match('/^\d{4}$/', $final) === 1 ? $final : null;

            case 'installments':
                if (is_int($item)) {
                    return $item >= 1 && $item <= 36 ? $item : null;
                }

                if (!is_string($item)) {
                    throw new InvalidArgumentException('Resultado inválido.');
                }

                $parcelas = trim($item);

                return preg_match('/^\d{1,2}$/', $parcelas) === 1 && (int) $parcelas >= 1 && (int) $parcelas <= 36
                    ? (int) $parcelas
                    : null;

            case 'amount':
                if (!is_int($item) && !is_string($item)) {
                    throw new InvalidArgumentException('Resultado inválido.');
                }

                return self::amountOrNull($item);

            case 'currency':
                if (!is_string($item)) {
                    throw new InvalidArgumentException('Resultado inválido.');
                }

                return self::currencyOrNull($item);

            case 'datetime':
                if (!is_string($item)) {
                    throw new InvalidArgumentException('Resultado inválido.');
                }

                return self::datetimeOrNull($item);
        }

        return null;
    }

    private static function codeOrNull(string $value, int $max): ?string
    {
        try {
            return self::code($value, $max);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private static function identifierOrNull(string $value): ?string
    {
        try {
            return self::externalId($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private static function amountOrNull(int|string $value): ?int
    {
        try {
            return self::amount($value, true);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private static function currencyOrNull(string $value): ?string
    {
        try {
            return self::currency($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private static function datetimeOrNull(string $value): ?string
    {
        $texto = trim($value);

        if (preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}:\d{2})?$/', $texto) !== 1) {
            return null;
        }

        $instante = strtotime(str_replace('T', ' ', $texto) . ' UTC');

        return $instante === false ? null : gmdate('Y-m-d H:i:s', $instante);
    }

    private static function clean(string $texto): string
    {
        $limpo = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $texto) ?? '';
        $limpo = preg_replace('/\s+/u', ' ', $limpo) ?? '';

        return trim($limpo);
    }

    /**
     * Remove pares credencial/valor escritos à mão no motivo administrativo.
     */
    private static function scrub(string $texto): string
    {
        $limpo = preg_replace(
            '/\b(?:cvv|cvc|pan|token|secret|senha|password|credencial|credential|api[_ -]?key)\b\s*[:=]?\s*\S+/iu',
            '[dado removido]',
            $texto
        );

        return $limpo ?? $texto;
    }

    private static function mask(string $texto): string
    {
        $mascarado = preg_replace('/(?<!\d)(?:\d[ -]?){12,18}\d(?!\d)/', '[número mascarado]', $texto);

        return $mascarado ?? $texto;
    }

    /**
     * Sequência que é só dígitos (com separadores opcionais) e tem tamanho de
     * cartão. Não entra em campo nenhum, nem como código ou identificador.
     */
    private static function looksLikePan(string $texto): bool
    {
        return preg_match('/^\s*(?:\d[ -]?){12,18}\d\s*$/', $texto) === 1;
    }
}

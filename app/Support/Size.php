<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Tamanhos da loja: os que o cadastro oferece e a ordem em que as listas os
 * mostram.
 *
 * O cadastro oferece PP a GG. A ordem de exibição vai além disso porque uma
 * peça antiga ou importada pode ter XG ou XGG: fora da lista do FIELD elas
 * caem no começo da ordenação. As consultas de vitrine, painel, estoque e
 * dashboard montam o trecho SQL daqui, para as quatro telas ordenarem igual.
 */
final class Size
{
    /**
     * Tamanhos que o cadastro oferece, na ordem do seletor.
     */
    public const OFFERED = ['PP', 'P', 'M', 'G', 'GG'];

    /**
     * Ordem de exibição nas listas, do menor para o maior.
     */
    public const ORDER = ['PP', 'P', 'M', 'G', 'GG', 'XG', 'XGG'];

    /**
     * Trecho SQL do ORDER BY: `FIELD(<coluna>, 'PP', ...)`. A coluna é sempre
     * fixa no código — nada daqui vem da requisição.
     */
    public static function orderSql(string $column): string
    {
        $tamanhos = array_map(
            static fn (string $tamanho): string => "'" . $tamanho . "'",
            self::ORDER
        );

        return 'FIELD(' . $column . ', ' . implode(', ', $tamanhos) . ')';
    }
}

<?php

declare(strict_types=1);

/*
 * A página /entrega nasceu com uma nota avisando que o frete ainda seria
 * combinado pelo atendimento. O cálculo de frete já está no ar, então a nota
 * saiu. O texto original continua no seed da migration 2026_11_18_000021 (não
 * se reescreve migration aplicada); esta limpa o valor publicado e o de
 * qualquer instalação nova, que roda as duas em ordem.
 *
 * O LIKE restringe a remoção à frase antiga: uma nota escrita depois no painel
 * não é apagada por engano.
 */
return static function (PDO $pdo): void {
    $pdo->prepare(
        "UPDATE pages
            SET note = NULL
          WHERE slug = 'entrega'
            AND note LIKE 'Enquanto o cálculo de frete não está no checkout%'"
    )->execute();
};

<?php

declare(strict_types=1);

/*
 * O bloco "Frete e prazo" da página /entrega ainda dizia que o cálculo entraria
 * no checkout no futuro e que valor e prazo seriam combinados pelo atendimento.
 * O frete já é calculado pelo CEP no fechamento do pedido, então o texto passou
 * a descrever o que o cliente vê: as opções para o endereço antes de confirmar
 * e o valor/prazo congelados no pedido.
 *
 * O LIKE restringe a troca ao texto antigo: uma edição feita depois no painel
 * não é sobrescrita. O seed original (migration 2026_11_18_000021) fica como
 * está; instalações novas rodam esta logo em seguida e recebem o texto novo.
 */
return static function (PDO $pdo): void {
    $novo = 'O valor do frete e o prazo são calculados no fechamento do pedido a partir do CEP do endereço escolhido. As opções de envio disponíveis para esse endereço aparecem antes de confirmar a compra, e o pedido guarda o valor e o prazo do momento em que foi feito: mudanças no frete depois não alteram o que já foi vendido.';

    $consulta = $pdo->prepare(
        "UPDATE page_blocks b
           INNER JOIN pages p ON p.id = b.page_id
            SET b.body = :novo
          WHERE p.slug = 'entrega'
            AND b.heading = 'Frete e prazo'
            AND b.body LIKE 'O valor do frete e o prazo dependem do CEP%'"
    );

    $consulta->execute([':novo' => $novo]);
};

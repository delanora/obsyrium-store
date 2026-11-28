<?php

declare(strict_types=1);

namespace App\Repositories;

use InvalidArgumentException;
use PDO;

/**
 * Histórico de movimentação de estoque.
 *
 * Cada chamada grava uma linha com a variação, o tipo, a diferença de saldo e
 * o saldo que ficou depois. Sempre roda dentro da transação que mudou o
 * estoque: se a gravação falhar, a mudança de saldo também cai.
 */
final class StockMovementRepository
{
    public const SALE = 'venda';

    public const CANCELLATION = 'cancelamento';

    public const ADJUSTMENT = 'ajuste';

    public const TYPES = [self::SALE, self::CANCELLATION, self::ADJUSTMENT];

    public const ACTORS = ['loja', 'cliente', 'sistema'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param int    $quantityDelta diferença aplicada ao saldo (negativa na venda)
     * @param int    $balanceAfter  saldo já gravado em stock
     * @param string $reason        texto curto do motivo, exibido no histórico
     * @param string $actor         quem provocou a mudança: loja, cliente ou sistema
     * @param string $actorName     nome do administrador, quando houver
     */
    public function record(
        int $variantId,
        string $type,
        int $quantityDelta,
        int $balanceAfter,
        ?int $orderId = null,
        string $reason = '',
        string $actor = 'loja',
        string $actorName = ''
    ): void {
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException(sprintf('Tipo de movimento inválido: %s.', $type));
        }

        if (!in_array($actor, self::ACTORS, true)) {
            throw new InvalidArgumentException(sprintf('Responsável inválido: %s.', $actor));
        }

        if ($variantId <= 0 || $quantityDelta === 0) {
            return;
        }

        $motivo = mb_substr(trim($reason), 0, 200);
        $nome = mb_substr(trim($actorName), 0, 80);

        $consulta = $this->pdo->prepare(
            'INSERT INTO stock_movements
                (variant_id, order_id, type, quantity_delta, balance_after, reason, actor, actor_name)
             VALUES
                (:variant, :order, :type, :delta, :balance, :reason, :actor, :actor_name)'
        );

        $consulta->bindValue(':variant', $variantId, PDO::PARAM_INT);
        $consulta->bindValue(':order', $orderId, $orderId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $consulta->bindValue(':type', $type);
        $consulta->bindValue(':delta', $quantityDelta, PDO::PARAM_INT);
        $consulta->bindValue(':balance', $balanceAfter, PDO::PARAM_INT);
        $consulta->bindValue(':reason', $motivo !== '' ? $motivo : null, $motivo !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $consulta->bindValue(':actor', $actor);
        $consulta->bindValue(':actor_name', $nome !== '' ? $nome : null, $nome !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $consulta->execute();
    }
}

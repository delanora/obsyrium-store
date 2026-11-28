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

    public const PER_PAGE = 20;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Histórico do mais novo para o mais antigo, com o produto e o pedido de
     * cada movimento.
     *
     * @return array{
     *     itens: list<array<string, mixed>>,
     *     total: int,
     *     pagina: int,
     *     paginas: int,
     *     inicio: int,
     *     fim: int
     * }
     */
    public function page(int $pagina = 1): array
    {
        $total = (int) $this->pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn();
        $paginas = max(1, (int) ceil($total / self::PER_PAGE));
        $pagina = max(1, min($pagina, $paginas));
        $offset = ($pagina - 1) * self::PER_PAGE;

        $consulta = $this->pdo->prepare(
            'SELECT m.id,
                    m.type,
                    m.quantity_delta,
                    m.balance_after,
                    m.reason,
                    m.actor,
                    m.actor_name,
                    m.created_at,
                    o.number AS order_number,
                    v.size,
                    v.sku,
                    p.name AS product
               FROM stock_movements m
               INNER JOIN product_variants v ON v.id = m.variant_id
               INNER JOIN products p ON p.id = v.product_id
               LEFT JOIN orders o ON o.id = m.order_id
              ORDER BY m.created_at DESC, m.id DESC
              LIMIT :limite OFFSET :offset'
        );

        $consulta->bindValue(':limite', self::PER_PAGE, PDO::PARAM_INT);
        $consulta->bindValue(':offset', $offset, PDO::PARAM_INT);
        $consulta->execute();

        $itens = [];

        foreach ($consulta->fetchAll() as $linha) {
            $itens[] = [
                'id' => (int) $linha['id'],
                'product' => (string) $linha['product'],
                'size' => (string) $linha['size'],
                'sku' => (string) $linha['sku'],
                'type' => (string) $linha['type'],
                'delta' => (int) $linha['quantity_delta'],
                'balance' => (int) $linha['balance_after'],
                'reason' => (string) ($linha['reason'] ?? ''),
                'actor' => (string) $linha['actor'],
                'actor_name' => (string) ($linha['actor_name'] ?? ''),
                'order_number' => $linha['order_number'] !== null ? (string) $linha['order_number'] : '',
                'date' => (string) $linha['created_at'],
            ];
        }

        return [
            'itens' => $itens,
            'total' => $total,
            'pagina' => $pagina,
            'paginas' => $paginas,
            'inicio' => $total === 0 ? 0 : $offset + 1,
            'fim' => min($offset + self::PER_PAGE, $total),
        ];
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

<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Price;
use PDO;

/**
 * Indicadores do painel.
 *
 * Só contam como venda os pedidos pagos, enviados e entregues: nem faturamento,
 * nem peças, nem quantidade de pedidos incluem o que ainda aguarda pagamento ou
 * foi cancelado. Os meses vêm do próprio banco; os meses sem venda entram com
 * zero para o gráfico não ter buraco.
 */
final class DashboardService
{
    /**
     * Situações que contam como venda: o dinheiro já entrou (pago) ou a peça já
     * saiu (enviado, entregue). Fora delas ficam `aguardando_pagamento` e
     * `cancelado`.
     */
    private const VENDIDOS = "('pago', 'enviado', 'entregue')";

    private const MESES_CURTOS = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array{
     *     meses: list<array{rotulo: string, pedidos: int, faturamento: int, faturamento_label: string}>,
     *     pedidos: int,
     *     pecas: int,
     *     faturamento: int,
     *     faturamento_label: string,
     *     clientes: int,
     *     estoque: array{
     *         limite: int,
     *         baixo: array{contagem: int, itens: list<array{produto: string, tamanho: string, disponivel: int}>},
     *         esgotados: array{contagem: int, itens: list<array{produto: string, tamanho: string, disponivel: int}>}
     *     }
     * }
     */
    public function summary(int $quantidadeMeses = 6): array
    {
        $inicio = (new \DateTimeImmutable('first day of this month'))
            ->modify(sprintf('-%d months', $quantidadeMeses - 1));

        $consulta = $this->pdo->prepare(
            "SELECT DATE_FORMAT(created_at, '%Y-%m') AS mes,
                    COUNT(*) AS pedidos,
                    COALESCE(SUM(total_cents), 0) AS faturamento
               FROM orders
              WHERE status IN " . self::VENDIDOS . "
                AND created_at >= :inicio
              GROUP BY mes"
        );

        $consulta->bindValue(':inicio', $inicio->format('Y-m-d 00:00:00'));
        $consulta->execute();

        $porMes = [];

        foreach ($consulta->fetchAll() as $linha) {
            $porMes[(string) $linha['mes']] = [
                'pedidos' => (int) $linha['pedidos'],
                'faturamento' => (int) $linha['faturamento'],
            ];
        }

        $meses = [];

        for ($i = 0; $i < $quantidadeMeses; $i++) {
            $data = $inicio->modify(sprintf('+%d months', $i));
            $chave = $data->format('Y-m');
            $venda = $porMes[$chave] ?? ['pedidos' => 0, 'faturamento' => 0];

            $meses[] = [
                'rotulo' => self::MESES_CURTOS[(int) $data->format('n') - 1],
                'pedidos' => $venda['pedidos'],
                'faturamento' => $venda['faturamento'],
                'faturamento_label' => Price::format($venda['faturamento']),
            ];
        }

        $totais = $this->pdo->query(
            "SELECT COUNT(*) AS pedidos,
                    COALESCE(SUM(pieces), 0) AS pecas,
                    COALESCE(SUM(total_cents), 0) AS faturamento
               FROM orders
              WHERE status IN " . self::VENDIDOS . ""
        )->fetch();

        $clientes = (int) $this->pdo->query(
            'SELECT COUNT(*) FROM users WHERE deleted_at IS NULL AND is_active = 1'
        )->fetchColumn();

        return [
            'meses' => $meses,
            'pedidos' => (int) $totais['pedidos'],
            'pecas' => (int) $totais['pecas'],
            'faturamento' => (int) $totais['faturamento'],
            'faturamento_label' => Price::format((int) $totais['faturamento']),
            'clientes' => $clientes,
            'estoque' => $this->stockAlerts(),
        ];
    }

    /**
     * Avisos de estoque da tela inicial: tamanhos com saldo baixo e tamanhos sem
     * saldo, com a contagem completa e os primeiros da lista.
     *
     * Usa a mesma régua da central de estoque: só produto ativo (`is_active =
     * 1`) e o disponível (`quantity - reserved`), porque peça reservada já está
     * vendida. O corte de "baixo" vem de `StockService::LOW_STOCK`, para o
     * painel e o estoque nunca discordarem.
     *
     * @return array{
     *     limite: int,
     *     baixo: array{contagem: int, itens: list<array{produto: string, tamanho: string, disponivel: int}>},
     *     esgotados: array{contagem: int, itens: list<array{produto: string, tamanho: string, disponivel: int}>}
     * }
     */
    private function stockAlerts(int $limit = 5): array
    {
        $disponivel = '(COALESCE(s.quantity, 0) - COALESCE(s.reserved, 0))';
        $base = 'FROM product_variants v
                 INNER JOIN products p ON p.id = v.product_id
                 LEFT JOIN stock s ON s.variant_id = v.id
                 WHERE p.is_active = 1';

        $contagem = $this->pdo->query(
            'SELECT COALESCE(SUM(' . $disponivel . ' > 0 AND ' . $disponivel . ' <= ' . StockService::LOW_STOCK . '), 0) AS baixo,
                    COALESCE(SUM(' . $disponivel . ' <= 0), 0) AS esgotados
               ' . $base
        )->fetch();

        return [
            'limite' => StockService::LOW_STOCK,
            'baixo' => [
                'contagem' => (int) ($contagem['baixo'] ?? 0),
                'itens' => $this->stockAlertItems(
                    $base,
                    $disponivel,
                    $disponivel . ' > 0 AND ' . $disponivel . ' <= ' . StockService::LOW_STOCK,
                    'ASC',
                    $limit
                ),
            ],
            'esgotados' => [
                'contagem' => (int) ($contagem['esgotados'] ?? 0),
                'itens' => $this->stockAlertItems($base, $disponivel, $disponivel . ' <= 0', 'DESC', $limit),
            ],
        ];
    }

    /**
     * Lista curta de variações para um dos avisos: nome do produto, tamanho e
     * quanto sobrou. Baixo sobe do mais apertado; esgotado desce do que zerou
     * por último.
     *
     * @return list<array{produto: string, tamanho: string, disponivel: int}>
     */
    private function stockAlertItems(string $base, string $disponivel, string $condicao, string $ordem, int $limit): array
    {
        $consulta = $this->pdo->prepare(
            'SELECT p.name, v.size, ' . $disponivel . ' AS disponivel
               ' . $base . '
                AND ' . $condicao . '
              ORDER BY ' . $disponivel . ' ' . $ordem . ',
                       p.name ASC,
                       FIELD(v.size, \'PP\', \'P\', \'M\', \'G\', \'GG\', \'XG\', \'XGG\'),
                       v.size ASC
              LIMIT :limite'
        );

        $consulta->bindValue(':limite', max(1, $limit), PDO::PARAM_INT);
        $consulta->execute();

        $itens = [];

        foreach ($consulta->fetchAll() as $linha) {
            $itens[] = [
                'produto' => (string) $linha['name'],
                'tamanho' => (string) $linha['size'],
                'disponivel' => max(0, (int) $linha['disponivel']),
            ];
        }

        return $itens;
    }
}

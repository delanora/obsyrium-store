<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

/**
 * Escrita e leitura do registro de auditoria do painel.
 *
 * A tabela é só de acréscimo: nada aqui edita ou apaga uma linha já gravada.
 */
final class AuditLogRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array{admin_id: int, admin_email: string, action: string, target_type: ?string, target_id: ?int, description: string, ip: string} $dados
     */
    public function record(array $dados): void
    {
        $consulta = $this->pdo->prepare(
            'INSERT INTO admin_audit_logs (admin_id, admin_email, action, target_type, target_id, description, ip)
             VALUES (:admin_id, :admin_email, :action, :target_type, :target_id, :description, :ip)'
        );

        $consulta->bindValue(':admin_id', $dados['admin_id'], PDO::PARAM_INT);
        $consulta->bindValue(':admin_email', $dados['admin_email']);
        $consulta->bindValue(':action', $dados['action']);
        $consulta->bindValue(':target_type', $dados['target_type']);
        $consulta->bindValue(':target_id', $dados['target_id'], $dados['target_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $consulta->bindValue(':description', $dados['description']);
        $consulta->bindValue(':ip', $dados['ip']);
        $consulta->execute();
    }

    /**
     * @return array{itens: list<array<string, mixed>>, total: int, pagina: int, paginas: int, inicio: int, fim: int, acao: string}
     */
    public function paginate(int $pagina, string $acao = '', int $porPagina = 30): array
    {
        $condicao = $acao !== '' ? 'WHERE action = :acao' : '';
        $parametros = $acao !== '' ? [':acao' => $acao] : [];

        $contagem = $this->pdo->prepare('SELECT COUNT(*) FROM admin_audit_logs ' . $condicao);
        $contagem->execute($parametros);
        $total = (int) $contagem->fetchColumn();
        $paginas = max(1, (int) ceil($total / $porPagina));
        $pagina = min(max(1, $pagina), $paginas);

        $consulta = $this->pdo->prepare(
            'SELECT id, admin_id, admin_email, action, target_type, target_id, description, ip, created_at
               FROM admin_audit_logs
               ' . $condicao . '
              ORDER BY id DESC
              LIMIT :limite OFFSET :deslocamento'
        );

        foreach ($parametros as $chave => $valor) {
            $consulta->bindValue($chave, $valor);
        }

        $consulta->bindValue(':limite', $porPagina, PDO::PARAM_INT);
        $consulta->bindValue(':deslocamento', ($pagina - 1) * $porPagina, PDO::PARAM_INT);
        $consulta->execute();

        $itens = array_map(
            static fn (array $linha): array => [
                'id' => (int) $linha['id'],
                'admin_id' => $linha['admin_id'] === null ? null : (int) $linha['admin_id'],
                'admin_email' => (string) $linha['admin_email'],
                'action' => (string) $linha['action'],
                'target_type' => $linha['target_type'] === null ? null : (string) $linha['target_type'],
                'target_id' => $linha['target_id'] === null ? null : (int) $linha['target_id'],
                'description' => (string) $linha['description'],
                'ip' => $linha['ip'] === null ? '' : (string) $linha['ip'],
                'created_at' => (string) $linha['created_at'],
            ],
            $consulta->fetchAll()
        );

        return [
            'itens' => $itens,
            'total' => $total,
            'pagina' => $pagina,
            'paginas' => $paginas,
            'inicio' => $total === 0 ? 0 : ($pagina - 1) * $porPagina + 1,
            'fim' => min($pagina * $porPagina, $total),
            'acao' => $acao,
        ];
    }

    /**
     * @return list<string>
     */
    public function actions(): array
    {
        return array_map(
            static fn (mixed $acao): string => (string) $acao,
            $this->pdo->query('SELECT DISTINCT action FROM admin_audit_logs ORDER BY action')->fetchAll(PDO::FETCH_COLUMN)
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\AuditLogRepository;
use App\Support\Auth;

/**
 * Registro de auditoria do painel.
 *
 * A ação é sempre chamada depois de a mudança dar certo: auditar uma tentativa
 * recusada encheria o histórico de linhas que não aconteceram. O autor vem do
 * administrador reconhecido nesta requisição, nunca do formulário.
 */
final class AuditService
{
    /**
     * @var array<string, string>
     */
    public const LABELS = [
        'pedido.situacao' => 'Situação do pedido',
        'pedido.rastreio' => 'Rastreio do pedido',
        'estoque.ajuste' => 'Estoque ajustado',
        'produto.criado' => 'Produto criado',
        'produto.editado' => 'Produto editado',
        'categoria.criada' => 'Categoria criada',
        'categoria.editada' => 'Categoria editada',
        'categoria.apagada' => 'Categoria apagada',
        'conteudo.pagina' => 'Página salva',
        'conteudo.bloco' => 'Bloco de página',
        'conteudo.medidas' => 'Guia de medidas',
        'conteudo.contato' => 'Contato',
        'conteudo.hero' => 'Topo da home',
        'frete.config' => 'Frete salvo',
        'pagamentos.config' => 'Condições de pagamento',
        'loja.dados' => 'Dados da loja',
        'frete.conexao' => 'Conexão do Melhor Envio',
        'mensagens.situacao' => 'Mensagem movida',
        'mensagens.apagada' => 'Mensagem apagada',
        'cliente.situacao' => 'Situação do cliente',
        'equipe.criada' => 'Membro criado',
        'equipe.papel' => 'Papel alterado',
        'equipe.situacao' => 'Acesso alterado',
        'conta.senha' => 'Senha do painel',
        'cupom.criado' => 'Cupom criado',
        'cupom.situacao' => 'Cupom ativado ou desativado',
        'avaliacao.aprovada' => 'Avaliação aprovada',
        'avaliacao.recusada' => 'Avaliação recusada',
    ];

    public function __construct(private readonly AuditLogRepository $logs)
    {
    }

    /**
     * A coluna `description` guarda 255 caracteres e o excedente é cortado
     * aqui. Quem registra um conjunto de mudanças maior precisa dividi-lo em
     * mais de um registro — `PaymentSettingsService::changeRecords()` já faz
     * isso — para que nenhuma alteração se perca no corte.
     */
    public function record(string $action, string $description, ?string $targetType = null, ?int $targetId = null): void
    {
        $admin = Auth::admin();

        if ($admin === null) {
            return;
        }

        $this->logs->record([
            'admin_id' => (int) $admin['id'],
            'admin_email' => (string) $admin['email'],
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'description' => mb_substr($description, 0, 255),
            'ip' => mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
        ]);
    }

    /**
     * @return array{itens: list<array<string, mixed>>, total: int, pagina: int, paginas: int, inicio: int, fim: int, acao: string}
     */
    public function page(int $pagina, string $action = ''): array
    {
        return $this->logs->paginate($pagina, array_key_exists($action, self::LABELS) ? $action : '');
    }

    /**
     * @return list<array{chave: string, rotulo: string}>
     */
    public function actions(): array
    {
        $usadas = $this->logs->actions();
        $lista = [];

        foreach (self::LABELS as $chave => $rotulo) {
            if (in_array($chave, $usadas, true)) {
                $lista[] = ['chave' => $chave, 'rotulo' => $rotulo];
            }
        }

        return $lista;
    }

    public function label(string $action): string
    {
        return self::LABELS[$action] ?? $action;
    }
}

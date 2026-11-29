<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\ShippingService;
use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Auditoria das telas que ainda não tinham teste HTTP: tabela de frete, canais
 * de contato e as ações sobre uma mensagem do formulário.
 *
 * Cada teste confere a mudança gravada e a linha correspondente em
 * `admin_audit_logs` — ação, alvo e descrição.
 */
final class AdminAuditHttpTest extends HttpTestCase
{
    private string $cookie = '';

    protected function setUp(): void
    {
        parent::setUp();

        Fixtures::admin($this->pdo);
        $this->cookie = $this->loginAsAdmin();
    }

    public function testSavingTheShippingTableIsAudited(): void
    {
        $painel = $this->page('/admin/frete', $this->cookie);

        $campos = [
            '_token' => $painel['csrf'],
            'free_from' => '',
            'default_weight' => '300',
            'pickup' => '1',
            'pickup_text' => 'Retirada no ateliê, de segunda a sexta.',
            'mode' => ShippingService::MODE_TABLE,
        ];

        foreach (ShippingService::STATES as $uf) {
            $campos['price'][$uf] = '19,90';
            $campos['min'][$uf] = '3';
            $campos['max'][$uf] = '7';
        }

        $resposta = $this->request('POST', '/admin/frete', $campos, [], $this->cookie);

        $this->assertSame(303, $resposta['status'], $resposta['body']);
        $this->assertSame('/admin/frete', $resposta['location']);
        $this->assertSame('Frete salvo.', $this->flash($this->page('/admin/frete', $this->cookie)['body']));

        $registro = $this->ultimaAuditoria();

        $this->assertSame('frete.config', $registro['action']);
        $this->assertSame('frete', $registro['target_type']);
        $this->assertNull($registro['target_id']);
        $this->assertStringContainsString('frete', mb_strtolower((string) $registro['description']));
    }

    public function testSavingTheContactChannelsIsAudited(): void
    {
        $painel = $this->page('/admin/contato', $this->cookie);

        $resposta = $this->request('POST', '/admin/contato', [
            'whatsapp' => '(11) 99999-8888',
            'instagram' => '@obsyrium',
            '_token' => $painel['csrf'],
        ], [], $this->cookie);

        $this->assertSame(303, $resposta['status'], $resposta['body']);
        $this->assertSame('/admin/contato', $resposta['location']);
        $this->assertSame(
            'Canais de contato atualizados.',
            $this->flash($this->page('/admin/contato', $this->cookie)['body'])
        );

        $configurado = $this->pdo->query("SELECT value FROM settings WHERE name = 'contact_whatsapp'")->fetchColumn();

        $this->assertSame('11999998888', (string) $configurado);

        $registro = $this->ultimaAuditoria();

        $this->assertSame('conteudo.contato', $registro['action']);
        $this->assertSame('contato', $registro['target_type']);
        $this->assertNull($registro['target_id']);
    }

    public function testTrashingAndDeletingAMessageAreAudited(): void
    {
        $this->pdo->prepare(
            'INSERT INTO contact_messages (name, email, phone, source, message)
             VALUES (:nome, :email, :telefone, :origem, :mensagem)'
        )->execute([
            ':nome' => 'Cliente Teste',
            ':email' => 'cliente@obsyrium.test',
            ':telefone' => '11999998888',
            ':origem' => 'contato',
            ':mensagem' => 'Queria saber se a camiseta tem em tamanho G.',
        ]);

        $mensagem = (int) $this->pdo->lastInsertId();
        $painel = $this->page('/admin/mensagens', $this->cookie);

        $lixeira = $this->request('POST', '/admin/mensagens/lixeira', [
            'mensagem' => (string) $mensagem,
            'voltar' => '/admin/mensagens',
            '_token' => $painel['csrf'],
        ], [], $this->cookie);

        $this->assertSame(303, $lixeira['status'], $lixeira['body']);
        $this->assertNotNull(
            $this->pdo->query('SELECT deleted_at FROM contact_messages WHERE id = ' . $mensagem)->fetchColumn()
        );

        $movida = $this->ultimaAuditoria();

        $this->assertSame('mensagens.situacao', $movida['action']);
        $this->assertSame('mensagem', $movida['target_type']);
        $this->assertSame($mensagem, (int) $movida['target_id']);
        $this->assertStringContainsString('lixeira', (string) $movida['description']);

        $apagar = $this->request('POST', '/admin/mensagens/apagar', [
            'mensagem' => (string) $mensagem,
            'voltar' => '/admin/mensagens',
            '_token' => $painel['csrf'],
        ], [], $this->cookie);

        $this->assertSame(303, $apagar['status'], $apagar['body']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM contact_messages')->fetchColumn());

        $apagada = $this->ultimaAuditoria();

        $this->assertSame('mensagens.apagada', $apagada['action']);
        $this->assertSame('mensagem', $apagada['target_type']);
        $this->assertSame($mensagem, (int) $apagada['target_id']);
    }

    /**
     * @return array{action: string, target_type: string|null, target_id: int|null, description: string}
     */
    private function ultimaAuditoria(): array
    {
        $linha = $this->pdo->query(
            'SELECT action, target_type, target_id, description FROM admin_audit_logs ORDER BY id DESC LIMIT 1'
        )->fetch();

        $this->assertIsArray($linha, 'Nenhuma linha de auditoria foi gravada.');

        /** @var array{action: string, target_type: string|null, target_id: int|null, description: string} $linha */
        return $linha;
    }
}

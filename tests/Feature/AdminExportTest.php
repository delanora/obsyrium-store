<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\OrderService;
use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * CSV de pedidos do painel: BOM, ponto e vírgula, escape de fórmula e os mesmos
 * filtros da lista (situação, busca e período).
 */
final class AdminExportTest extends HttpTestCase
{
    private string $adminCookie = '';

    private string $numero = '';

    private int $total = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Fixtures::admin($this->pdo);
        $this->adminCookie = $this->loginAsAdmin();

        $usuario = Fixtures::user($this->pdo, 'cliente@obsyrium.test', true, '52998224725', '=SOMA(A1)');
        $endereco = Fixtures::address($this->pdo, $usuario);
        $produto = Fixtures::product($this->pdo, 10);

        Fixtures::cartItem($this->pdo, $usuario, $produto['variant_id'], 2);

        $pedido = (new OrderService($this->pdo))->place($usuario, $endereco);

        $this->numero = (string) $pedido['number'];
        $this->total = (int) $this->pdo->query('SELECT total_cents FROM orders ORDER BY id LIMIT 1')->fetchColumn();
    }

    public function testExportComesWithBomSemicolonHeaderAndEscapedFormula(): void
    {
        $csv = $this->request('GET', '/admin/pedidos/exportar', [], [], $this->adminCookie);

        $this->assertSame(200, $csv['status']);
        $this->assertStringContainsString('text/csv', $csv['contentType']);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv['body'], 'Sem o BOM o Excel abre os acentos errados.');

        $linhas = explode("\n", trim(substr($csv['body'], 3)));

        $this->assertCount(2, $linhas, 'Cabeçalho e uma linha de pedido.');
        $this->assertSame(
            'Pedido;Data;Situação;Cliente;E-mail;Peças;Subtotal;Frete;Total;Entrega;Rastreio;Cidade;UF',
            $linhas[0]
        );

        $this->assertStringContainsString($this->numero, $csv['body']);
        $this->assertStringContainsString("'=SOMA(A1)", $csv['body'], 'Fórmula vinda do nome precisa virar texto.');
        $this->assertStringContainsString('cliente@obsyrium.test', $csv['body']);
        $this->assertStringContainsString('Aguardando pagamento', $csv['body']);
        $this->assertStringContainsString(number_format($this->total / 100, 2, ',', ''), $csv['body']);
        $this->assertStringContainsString('São Paulo', $csv['body']);
        $this->assertStringContainsString('SP', $csv['body']);
    }

    public function testExportFollowsTheStatusAndSearchFilters(): void
    {
        $semLinhas = $this->request('GET', '/admin/pedidos/exportar?status=cancelado', [], [], $this->adminCookie);

        $this->assertStringNotContainsString($this->numero, $semLinhas['body']);

        $this->assertNull((new OrderService($this->pdo))->changeStatus($this->numero, 'pago'));

        $pagos = $this->request('GET', '/admin/pedidos/exportar?status=pago', [], [], $this->adminCookie);

        $this->assertStringContainsString($this->numero, $pagos['body']);

        $porEmail = $this->request(
            'GET',
            '/admin/pedidos/exportar?q=' . urlencode('cliente@obsyrium.test'),
            [],
            [],
            $this->adminCookie
        );

        $this->assertStringContainsString($this->numero, $porEmail['body']);

        $porNumero = $this->request(
            'GET',
            '/admin/pedidos/exportar?q=' . urlencode($this->numero),
            [],
            [],
            $this->adminCookie
        );

        $this->assertStringContainsString($this->numero, $porNumero['body']);

        $semResultado = $this->request('GET', '/admin/pedidos/exportar?q=nao-existe', [], [], $this->adminCookie);

        $this->assertStringNotContainsString($this->numero, $semResultado['body']);
        $this->assertCount(1, explode("\n", trim(substr($semResultado['body'], 3))), 'Sem pedido, só o cabeçalho.');
    }

    public function testExportUsesAValidDateRangeAndIgnoresAnInvalidOne(): void
    {
        $this->pdo->exec("UPDATE orders SET created_at = '2026-03-10 12:00:00'");

        $fora = $this->request('GET', '/admin/pedidos/exportar?de=2026-03-11', [], [], $this->adminCookie);

        $this->assertStringNotContainsString($this->numero, $fora['body']);

        $dentro = $this->request(
            'GET',
            '/admin/pedidos/exportar?de=2026-03-01&ate=2026-03-31',
            [],
            [],
            $this->adminCookie
        );

        $this->assertStringContainsString($this->numero, $dentro['body']);

        $invalida = $this->request('GET', '/admin/pedidos/exportar?de=2026-02-30', [], [], $this->adminCookie);

        $this->assertStringContainsString($this->numero, $invalida['body'], 'Data que não existe vira filtro vazio.');
    }
}

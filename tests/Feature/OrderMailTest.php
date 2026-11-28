<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\MailService;
use Config\Env;
use RuntimeException;
use Tests\Support\SmtpHarness;
use Tests\Support\TestCase;

/**
 * Avisos transacionais: o MailService de verdade falando com o SMTP local.
 *
 * O que importa aqui é o texto que o cliente recebe — número, itens, totais,
 * rastreio e motivo do cancelamento — e o comportamento quando o SMTP não está
 * configurado ou recusa a conexão.
 */
final class OrderMailTest extends TestCase
{
    use SmtpHarness;

    protected function setUp(): void
    {
        parent::setUp();

        $this->startSmtp();
    }

    protected function tearDown(): void
    {
        $this->stopSmtp();

        if ($this->mailbox !== '') {
            @unlink($this->mailbox);
            $this->mailbox = '';
        }

        parent::tearDown();
    }

    public function testOrderPlacedEmailBringsTheSummaryAndTheAccountLink(): void
    {
        $this->mail()->sendOrderPlaced('cliente@obsyrium.test', 'Cliente Teste', $this->order());

        $mensagem = $this->lastMessage();

        $this->assertStringContainsString('Pedido OBS-000123 recebido', $mensagem['subject']);
        $this->assertStringContainsString('2x Camiseta Teste (Tamanho M)', $mensagem['body']);
        $this->assertStringContainsString('Subtotal: R$ 198,00', $mensagem['body']);
        $this->assertStringContainsString('Entrega: R$ 24,90', $mensagem['body']);
        $this->assertStringContainsString('Total: R$ 222,90', $mensagem['body']);
        $this->assertStringContainsString('PAC — até 8 dias úteis', $mensagem['body']);
        $this->assertStringContainsString($this->site() . '/conta/compras', $mensagem['body']);
        $this->assertStringContainsString('aguardando pagamento', $mensagem['body']);
    }

    public function testPaidEmailSaysTheOrderIsBeingSeparated(): void
    {
        $this->mail()->sendOrderPaid('cliente@obsyrium.test', 'Cliente Teste', $this->order());

        $mensagem = $this->lastMessage();

        $this->assertStringContainsString('Pagamento aprovado', $mensagem['subject']);
        $this->assertStringContainsString('OBS-000123', $mensagem['subject']);
        $this->assertStringContainsString('Já estamos separando as suas peças.', $mensagem['body']);
        $this->assertStringContainsString($this->site() . '/conta/compras', $mensagem['body']);
    }

    public function testShippedEmailCarriesTheTrackingCode(): void
    {
        $this->mail()->sendOrderShipped('cliente@obsyrium.test', 'Cliente Teste', $this->order());

        $mensagem = $this->lastMessage();

        $this->assertStringContainsString('Pedido OBS-000123 enviado', $mensagem['subject']);
        $this->assertStringContainsString('Código de rastreio: AB123456789BR', $mensagem['body']);
        $this->assertStringContainsString('saiu da loja e está a caminho', $mensagem['body']);
    }

    public function testShippedEmailWithoutTrackingPointsToTheAccount(): void
    {
        $pedido = $this->order();
        $pedido['tracking_code'] = '';

        $this->mail()->sendOrderShipped('cliente@obsyrium.test', 'Cliente Teste', $pedido);

        $mensagem = $this->lastMessage();

        $this->assertStringNotContainsString('Código de rastreio:', $mensagem['body']);
        $this->assertStringContainsString('assim que a transportadora o informar', $mensagem['body']);
    }

    public function testCancelledEmailExplainsTheStoreCancellation(): void
    {
        $this->mail()->sendOrderCancelled(
            'cliente@obsyrium.test',
            'Cliente Teste',
            $this->order(),
            'Cliente pediu pelo atendimento',
            true
        );

        $mensagem = $this->lastMessage();

        $this->assertStringContainsString('Pedido OBS-000123 cancelado', $mensagem['subject']);
        $this->assertStringContainsString('foi cancelado pela loja', $mensagem['body']);
        $this->assertStringContainsString('Motivo registrado: Cliente pediu pelo atendimento', $mensagem['body']);
        $this->assertStringContainsString('As peças voltaram ao estoque.', $mensagem['body']);
        $this->assertStringContainsString('acertarmos a devolução', $mensagem['body']);
    }

    public function testCancelledByTheCustomerSaysNoChargeWillHappen(): void
    {
        $this->mail()->sendOrderCancelled(
            'cliente@obsyrium.test',
            'Cliente Teste',
            $this->order(),
            'Desisti da compra'
        );

        $mensagem = $this->lastMessage();

        $this->assertStringContainsString('Motivo registrado: Desisti da compra', $mensagem['body']);
        $this->assertStringContainsString('Nenhuma cobrança será feita por este pedido.', $mensagem['body']);
        $this->assertStringNotContainsString('cancelado pela loja', $mensagem['body']);
    }

    public function testDeliveredEmailClosesTheCycle(): void
    {
        $this->mail()->sendOrderDelivered('cliente@obsyrium.test', 'Cliente Teste', $this->order());

        $mensagem = $this->lastMessage();

        $this->assertStringContainsString('Pedido OBS-000123 entregue', $mensagem['subject']);
        $this->assertStringContainsString('O pedido OBS-000123 foi entregue.', $mensagem['body']);
        $this->assertStringContainsString('Responda este e-mail', $mensagem['body']);
    }

    public function testAccountCreatedEmailPointsToTheAccount(): void
    {
        $this->mail()->sendAccountCreated('cliente@obsyrium.test', 'Cliente Teste');

        $mensagem = $this->lastMessage();

        $this->assertStringContainsString('Bem-vindo à Obsyrium Store', $mensagem['subject']);
        $this->assertStringContainsString('cliente@obsyrium.test', $mensagem['body']);
        $this->assertStringContainsString($this->site() . '/conta', $mensagem['body']);
        $this->assertStringContainsString($this->site() . '/catalogo', $mensagem['body']);
    }

    public function testUnconfiguredSmtpFailsWithAGenericMessage(): void
    {
        $servico = new MailService([
            'host' => '',
            'port' => 587,
            'username' => '',
            'password' => '',
            'encryption' => 'tls',
            'from_address' => '',
            'from_name' => '',
        ]);

        $this->assertFalse($servico->isConfigured());

        try {
            $servico->send('cliente@obsyrium.test', 'Cliente Teste', 'Assunto', '<p>Oi</p>');
            $this->fail('Deveria recusar o envio sem configuração.');
        } catch (RuntimeException $erro) {
            $this->assertSame('SMTP não configurado.', $erro->getMessage());
        }
    }

    public function testServerRefusalBecomesAGenericMessage(): void
    {
        $config = $this->smtpConfig();
        $config['port'] = $this->freePort();

        $servico = new MailService($config);

        $this->assertTrue($servico->isConfigured());

        try {
            $servico->send('cliente@obsyrium.test', 'Cliente Teste', 'Assunto', '<p>Oi</p>');
            $this->fail('Deveria falhar ao conectar no SMTP.');
        } catch (RuntimeException $erro) {
            $this->assertSame('Não foi possível enviar o e-mail.', $erro->getMessage());
            $this->assertStringNotContainsString('127.0.0.1', $erro->getMessage());
        }
    }

    private function mail(): MailService
    {
        return new MailService($this->smtpConfig());
    }

    private function site(): string
    {
        return rtrim((string) Env::get('APP_URL', ''), '/');
    }

    /**
     * @return array<string, mixed>
     */
    private function order(): array
    {
        return [
            'number' => 'OBS-000123',
            'items' => [
                [
                    'name' => 'Camiseta Teste',
                    'size' => 'M',
                    'quantity' => 2,
                    'line_total' => 'R$ 198,00',
                ],
            ],
            'subtotal' => 'R$ 198,00',
            'shipping' => 'R$ 24,90',
            'total' => 'R$ 222,90',
            'shipping_label' => 'PAC — até 8 dias úteis',
            'tracking_code' => 'AB123456789BR',
        ];
    }
}

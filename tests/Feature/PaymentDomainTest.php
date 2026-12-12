<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\OrderService;
use App\Services\PaymentRefundService;
use App\Services\PaymentService;
use App\Services\PaymentSettingsService;
use App\Support\CommercialTerms;
use App\Support\PaymentSnapshot;
use App\Support\PaymentState;
use PDO;
use PDOException;
use Tests\Support\FailingPdo;
use Tests\Support\Fixtures;
use Tests\Support\TestCase;

final class PaymentDomainTest extends TestCase
{
    private PaymentService $cobrancas;

    private PaymentRefundService $reembolsos;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cobrancas = new PaymentService($this->pdo);
        $this->reembolsos = new PaymentRefundService($this->pdo);
    }

    public function testCobrancaDeCartaoGuardaRetratoTentativaEHistorico(): void
    {
        [$orderId, $numero] = $this->pedido();

        $resultado = $this->abrir($numero, 'card', 2);
        $cobranca = $resultado['charge'];

        $this->assertArrayNotHasKey('error', $resultado);
        $this->assertSame('pendente', $cobranca['status']);
        $this->assertSame(19800, (int) $cobranca['amount_cents']);
        $this->assertSame('BRL', $cobranca['currency']);
        $this->assertSame(2, (int) $cobranca['installments']);
        $this->assertNull($cobranca['expires_at']);
        $this->assertNull($cobranca['paid_at']);
        $this->assertSame('mercadopago', $cobranca['provider']);

        $retrato = json_decode((string) $cobranca['commercial_snapshot'], true);

        $this->assertSame(1, $retrato['version']);
        $this->assertSame(19800, $retrato['subtotal_cents']);
        $this->assertSame(0, $retrato['coupon_discount_cents']);
        $this->assertSame(0, $retrato['modality_discount_cents']);
        $this->assertSame(0, $retrato['shipping_cents']);
        $this->assertSame(19800, $retrato['total_cents']);
        $this->assertSame('card', $retrato['method']);
        $this->assertSame(2, $retrato['installments']);
        $this->assertSame('mercadopago', $retrato['terms']['provider']);
        $this->assertSame(3, $retrato['terms']['max_installments']);

        $tentativa = $this->pdo->query('SELECT * FROM payment_attempts')->fetch();
        $this->assertSame('pendente', $tentativa['status']);
        $this->assertSame(19800, (int) $tentativa['amount_cents']);

        $transacoes = $this->pdo->query('SELECT type, origin, amount_cents FROM payment_transactions ORDER BY id')->fetchAll();
        $this->assertCount(1, $transacoes);
        $this->assertSame('cobranca.criada', $transacoes[0]['type']);
        $this->assertSame('sistema', $transacoes[0]['origin']);

        $this->assertSame('aguardando_pagamento', $this->statusDoPedido($orderId));
    }

    public function testRetratoDoPixDescontaSoProdutosDepoisDoCupom(): void
    {
        $pedido = [
            'subtotal_cents' => 10000,
            'discount_cents' => 1000,
            'shipping_cents' => 2000,
            'total_cents' => 11000,
            'coupon_code' => 'CUPOM10',
        ];

        $comAcumulo = PaymentSnapshot::build($pedido, new CommercialTerms(true, 5, true, 3, 3000, true), 'pix', 1);

        $this->assertSame(1000, $comAcumulo['coupon_discount_cents']);
        $this->assertSame(450, $comAcumulo['modality_discount_cents']);
        $this->assertSame(2000, $comAcumulo['shipping_cents']);
        $this->assertSame(10550, $comAcumulo['total_cents']);
        $this->assertSame(5, $comAcumulo['pix_discount_percent']);

        $semAcumulo = PaymentSnapshot::build($pedido, new CommercialTerms(true, 5, true, 3, 3000, false), 'pix', 1);

        $this->assertSame(1000, $semAcumulo['coupon_discount_cents']);
        $this->assertSame(0, $semAcumulo['modality_discount_cents']);
        $this->assertSame(11000, $semAcumulo['total_cents']);
    }

    public function testPixComDescontoDivergenteDoTotalDoPedidoERecusado(): void
    {
        [, $numero] = $this->pedido();

        $resultado = $this->abrir($numero, 'pix');

        $this->assertSame(PaymentService::VALUE_DIVERGES, $resultado['error']);
        $this->assertSame(0, $this->contar('payments'));
        $this->assertSame(0, $this->contar('payment_attempts'));
    }

    public function testPixSemDescontoConfereComOPedidoECriaVencimento(): void
    {
        $this->definirConfiguracao('payment_pix_discount_percent', '0');
        [, $numero] = $this->pedido();

        $resultado = $this->abrir($numero, 'pix');
        $cobranca = $resultado['charge'];

        $this->assertArrayNotHasKey('error', $resultado);
        $this->assertSame(19800, (int) $cobranca['amount_cents']);
        $this->assertNotNull($cobranca['expires_at']);
        $this->assertSame(1, (int) $cobranca['installments']);

        $retrato = json_decode((string) $cobranca['commercial_snapshot'], true);
        $this->assertSame(0, $retrato['modality_discount_cents']);
        $this->assertSame(0, $retrato['pix_discount_percent']);
    }

    public function testRepetirAChamadaIdempotenteNaoCriaOutraCobranca(): void
    {
        [, $numero] = $this->pedido();
        $chave = $this->chave('repeticao');

        $primeira = $this->abrir($numero, 'card', 1, $chave);
        $segunda = $this->abrir($numero, 'card', 1, $chave);

        $this->assertTrue($segunda['replayed']);
        $this->assertSame((int) $primeira['charge']['id'], (int) $segunda['charge']['id']);
        $this->assertSame(1, $this->contar('payments'));
        $this->assertSame(1, $this->contar('payment_attempts'));
        $this->assertSame(1, $this->contar('payment_transactions'));

        $outra = $this->abrir($numero, 'card', 3, $chave);

        $this->assertSame(PaymentService::IDEMPOTENCY_REUSED, $outra['error']);
        $this->assertSame(1, $this->contar('payments'));
        $this->assertSame(1, $this->contar('payment_transactions'));
    }

    public function testRecusaDeTentativaNaoCancelaPedidoEPermiteNovaTentativa(): void
    {
        [$orderId, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero, 'card')['charge'];
        $tentativaId = (int) $this->pdo->query('SELECT id FROM payment_attempts LIMIT 1')->fetchColumn();

        $recusa = $this->cobrancas->declineAttempt($tentativaId, [
            'note' => 'Cartão recusado pelo emissor',
            'error_code' => 'card_declined',
            'origin' => 'gateway',
        ]);

        $this->assertArrayNotHasKey('error', $recusa);
        $this->assertSame('pendente', $recusa['charge']['status']);
        $this->assertSame('aguardando_pagamento', $this->statusDoPedido($orderId));

        $tentativa = $this->pdo->query('SELECT * FROM payment_attempts WHERE id = ' . $tentativaId)->fetch();
        $this->assertSame('recusada', $tentativa['status']);
        $this->assertSame('card_declined', $tentativa['error_code']);

        $historico = $this->pdo->query("SELECT type FROM payment_transactions WHERE type = 'tentativa.recusada'")->fetchAll();
        $this->assertCount(1, $historico);

        $nova = $this->cobrancas->beginAttempt((int) $cobranca['id'], $this->chave('retentativa'));

        $this->assertArrayNotHasKey('error', $nova);
        $this->assertSame('pendente', $nova['attempt']['status']);
        $this->assertSame(2, $this->contar('payment_attempts'));
    }

    public function testResultadoIncertoBloqueiaNovaTentativaENovaCobranca(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero, 'card')['charge'];
        $tentativaId = (int) $this->pdo->query('SELECT id FROM payment_attempts LIMIT 1')->fetchColumn();

        $incerteza = $this->cobrancas->markUncertain($tentativaId, ['note' => 'Sem resposta do provedor']);

        $this->assertSame('incerto', $incerteza['charge']['status']);
        $this->assertSame('incerta', $incerteza['attempt']['status']);

        $novaTentativa = $this->cobrancas->beginAttempt((int) $cobranca['id'], $this->chave('depois-incerto'));
        $this->assertSame(PaymentService::UNCERTAIN, $novaTentativa['error']);

        $outraCobranca = $this->abrir($numero, 'card', 1, $this->chave('outra-cobranca'));
        $this->assertSame(PaymentService::UNCERTAIN, $outraCobranca['error']);
        $this->assertSame(1, $this->contar('payments'));

        $aprovacao = $this->cobrancas->approve((int) $cobranca['id'], [
            'external_id' => 'MP-INCERTO-1',
            'amount_cents' => 19800,
            'currency' => 'BRL',
        ]);

        $this->assertArrayNotHasKey('error', $aprovacao);
        $this->assertSame('aprovado', $aprovacao['charge']['status']);
        $this->assertSame('aprovada', $this->pdo->query('SELECT status FROM payment_attempts WHERE id = ' . $tentativaId)->fetchColumn());
    }

    public function testAprovacaoComValorOuMoedaDivergenteNaoAlteraACobranca(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero, 'card')['charge'];

        $valor = $this->cobrancas->approve((int) $cobranca['id'], [
            'external_id' => 'MP-DIVERGENTE-1',
            'amount_cents' => 19000,
            'currency' => 'BRL',
        ]);

        $this->assertSame(PaymentService::AMOUNT_DIVERGES, $valor['error']);
        $this->assertSame('pendente', $this->cobrancas->charge((int) $cobranca['id'])['status']);

        $moeda = $this->cobrancas->approve((int) $cobranca['id'], [
            'external_id' => 'MP-DIVERGENTE-2',
            'amount_cents' => 19800,
            'currency' => 'USD',
        ]);

        $this->assertSame(PaymentService::CURRENCY_DIVERGES, $moeda['error']);

        $tipos = $this->pdo->query('SELECT kind FROM payment_inconsistencies ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['valor_divergente', 'moeda_divergente'], array_map('strval', $tipos));

        $this->assertSame(1, $this->contar('payment_transactions'));
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE type = 'cobranca.aprovada'")->fetchColumn());
    }

    public function testCobrancaDuplicadaAprovadaViraInconsistenciaEChaveUnica(): void
    {
        [$orderId, $numero] = $this->pedido();
        $primeira = $this->abrir($numero, 'card')['charge'];

        $this->assertArrayNotHasKey('error', $this->cobrancas->approve((int) $primeira['id'], [
            'external_id' => 'MP-APROVADA-1',
            'amount_cents' => 19800,
            'currency' => 'BRL',
        ]));

        $segunda = $this->abrir($numero, 'card', 1, $this->chave('duplicada'));
        $this->assertSame(PaymentService::APPROVED_EXISTS, $segunda['error']);

        $segundaId = $this->inserirCobrancaPendente($orderId);

        $duplicada = $this->cobrancas->approve($segundaId, [
            'external_id' => 'MP-APROVADA-2',
            'amount_cents' => 19800,
            'currency' => 'BRL',
        ]);

        $this->assertSame(PaymentService::DUPLICATE_CHARGE, $duplicada['error']);
        $this->assertSame('pendente', $this->cobrancas->charge($segundaId)['status']);
        $this->assertSame(
            'cobranca_duplicada',
            (string) $this->pdo->query("SELECT kind FROM payment_inconsistencies WHERE kind = 'cobranca_duplicada'")->fetchColumn()
        );

        $this->expectException(PDOException::class);
        $this->pdo->exec("UPDATE payments SET status = 'aprovado', approved_order_id = {$orderId} WHERE id = {$segundaId}");
    }

    public function testAprovacaoDepoisDeCancelamentoNaoConfirmaOPedido(): void
    {
        [$orderId, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero, 'card')['charge'];

        $this->assertArrayNotHasKey('error', $this->cobrancas->cancel((int) $cobranca['id'], ['note' => 'Cancelada antes da resposta']));

        $aprovacao = $this->cobrancas->approve((int) $cobranca['id'], [
            'external_id' => 'MP-TARDIA-1',
            'amount_cents' => 19800,
            'currency' => 'BRL',
        ]);

        $this->assertSame(PaymentService::CHARGE_CLOSED, $aprovacao['error']);
        $this->assertTrue($aprovacao['inconsistency']);
        $this->assertSame('cancelado', $this->cobrancas->charge((int) $cobranca['id'])['status']);
        $this->assertSame('aguardando_pagamento', $this->statusDoPedido($orderId));
        $this->assertSame(
            'aprovacao_apos_cancelado',
            (string) $this->pdo->query("SELECT kind FROM payment_inconsistencies")->fetchColumn()
        );
    }

    public function testAprovacaoNaoBaIxaEstoqueNemAlteraPedido(): void
    {
        [$orderId, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero, 'card')['charge'];
        $estoqueAntes = (int) $this->pdo->query('SELECT quantity FROM stock WHERE variant_id = 1')->fetchColumn();

        $aprovacao = $this->cobrancas->approve((int) $cobranca['id'], [
            'external_id' => 'MP-OK-1',
            'amount_cents' => 19800,
            'currency' => 'BRL',
        ]);

        $this->assertArrayNotHasKey('error', $aprovacao);
        $this->assertSame('aprovado', $aprovacao['charge']['status']);
        $this->assertNotNull($aprovacao['charge']['paid_at']);
        $this->assertSame($orderId, (int) $aprovacao['charge']['approved_order_id']);
        $this->assertSame('aguardando_pagamento', $this->statusDoPedido($orderId));
        $this->assertSame($estoqueAntes, (int) $this->pdo->query('SELECT quantity FROM stock WHERE variant_id = 1')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM coupon_redemptions')->fetchColumn());
    }

    public function testAprovacaoRepetidaNaoGeraNovoEvento(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero, 'card')['charge'];

        $this->cobrancas->approve((int) $cobranca['id'], ['external_id' => 'MP-REPETIDA-1', 'amount_cents' => 19800, 'currency' => 'BRL']);
        $repetida = $this->cobrancas->approve((int) $cobranca['id'], ['external_id' => 'MP-REPETIDA-1', 'amount_cents' => 19800, 'currency' => 'BRL']);

        $this->assertTrue($repetida['replayed']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE type = 'cobranca.aprovada'")->fetchColumn());
        $this->assertSame(2, $this->contar('payment_transactions'));
    }

    public function testReembolsoParcialEParcialAteOTotal(): void
    {
        [$orderId, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero, 'card')['charge'];
        $this->cobrancas->approve((int) $cobranca['id'], ['external_id' => 'MP-REEMBOLSO-1', 'amount_cents' => 19800, 'currency' => 'BRL']);

        $primeiro = $this->reembolsos->request((int) $cobranca['id'], [
            'amount_cents' => 10000,
            'reason' => 'Peça com defeito',
            'idempotency_key' => $this->chave('reembolso-1'),
        ]);

        $this->assertSame('pendente', $primeiro['refund']['status']);

        $segundo = $this->reembolsos->request((int) $cobranca['id'], [
            'amount_cents' => 9800,
            'reason' => 'Frete devolvido',
            'idempotency_key' => $this->chave('reembolso-2'),
        ]);

        $this->assertSame('pendente', $segundo['refund']['status']);

        $excedente = $this->reembolsos->request((int) $cobranca['id'], [
            'amount_cents' => 1,
            'reason' => 'Tentativa acima do total',
            'idempotency_key' => $this->chave('reembolso-3'),
        ]);

        $this->assertSame(PaymentRefundService::EXCEEDS_APPROVED, $excedente['error']);
        $this->assertSame(2, $this->contar('payment_refunds'));

        $confirmado = $this->reembolsos->confirm((int) $primeiro['refund']['id'], [
            'external_id' => 'MP-REFUND-1',
            'amount_cents' => 10000,
            'currency' => 'BRL',
        ]);

        $this->assertSame('confirmado', $confirmado['refund']['status']);
        $this->assertSame('aprovado', $confirmado['charge']['status']);

        $total = $this->reembolsos->confirm((int) $segundo['refund']['id'], [
            'external_id' => 'MP-REFUND-2',
            'amount_cents' => 9800,
            'currency' => 'BRL',
        ]);

        $this->assertSame('confirmado', $total['refund']['status']);
        $this->assertSame('reembolsado', $total['charge']['status']);
        $this->assertSame($orderId, (int) $total['charge']['approved_order_id']);
        $this->assertSame('aguardando_pagamento', $this->statusDoPedido($orderId));

        $tipos = array_map('strval', $this->pdo->query('SELECT type FROM payment_transactions ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertContains('reembolso.solicitado', $tipos);
        $this->assertContains('reembolso.confirmado', $tipos);
        $this->assertSame('cobranca.reembolsada', end($tipos));
    }

    public function testReembolsoAcimaDoAprovadoERecusadoSemRegistro(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero, 'card')['charge'];
        $this->cobrancas->approve((int) $cobranca['id'], ['external_id' => 'MP-REFUND-LIMITE', 'amount_cents' => 19800, 'currency' => 'BRL']);

        $resultado = $this->reembolsos->request((int) $cobranca['id'], [
            'amount_cents' => 19801,
            'reason' => 'Valor acima do aprovado',
            'idempotency_key' => $this->chave('acima'),
        ]);

        $this->assertSame(PaymentRefundService::EXCEEDS_APPROVED, $resultado['error']);
        $this->assertSame(0, $this->contar('payment_refunds'));
    }

    public function testReembolsoExigeCobrancaAprovada(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero, 'card')['charge'];

        $resultado = $this->reembolsos->request((int) $cobranca['id'], [
            'amount_cents' => 100,
            'reason' => 'Cobrança ainda pendente',
            'idempotency_key' => $this->chave('pendente'),
        ]);

        $this->assertSame(PaymentRefundService::NOT_APPROVED, $resultado['error']);
        $this->assertSame(0, $this->contar('payment_refunds'));
    }

    public function testReembolsoIdempotenteNaoDuplicaNemAceitaOutroValor(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero, 'card')['charge'];
        $this->cobrancas->approve((int) $cobranca['id'], ['external_id' => 'MP-REFUND-IDEM', 'amount_cents' => 19800, 'currency' => 'BRL']);
        $chave = $this->chave('idem-reembolso');

        $primeiro = $this->reembolsos->request((int) $cobranca['id'], [
            'amount_cents' => 5000,
            'reason' => 'Reembolso idempotente',
            'idempotency_key' => $chave,
        ]);
        $repetido = $this->reembolsos->request((int) $cobranca['id'], [
            'amount_cents' => 5000,
            'reason' => 'Reembolso idempotente',
            'idempotency_key' => $chave,
        ]);

        $this->assertTrue($repetido['replayed']);
        $this->assertSame((int) $primeiro['refund']['id'], (int) $repetido['refund']['id']);
        $this->assertSame(1, $this->contar('payment_refunds'));

        $outro = $this->reembolsos->request((int) $cobranca['id'], [
            'amount_cents' => 6000,
            'reason' => 'Reembolso idempotente',
            'idempotency_key' => $chave,
        ]);

        $this->assertSame(PaymentRefundService::IDEMPOTENCY_REUSED, $outro['error']);
        $this->assertSame(1, $this->contar('payment_refunds'));
    }

    public function testHistoricoDeCobrancaDesfazComACobrancaQuandoFalha(): void
    {
        [, $numero] = $this->pedido();
        $falha = new PaymentService(FailingPdo::forTestDatabase('INSERT INTO payment_transactions'));

        try {
            $falha->open([
                'order_number' => $numero,
                'method' => 'card',
                'installments' => 1,
                'idempotency_key' => $this->chave('falha'),
            ]);
            $this->fail('A gravação deveria ter falhado.');
        } catch (PDOException $erro) {
            $this->assertStringContainsString('Gravação recusada', $erro->getMessage());
        }

        $this->assertSame(0, $this->contar('payments'));
        $this->assertSame(0, $this->contar('payment_attempts'));
        $this->assertSame(0, $this->contar('payment_transactions'));
    }

    public function testReembolsoDesfazQuandoOHistoricoFalha(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero, 'card')['charge'];
        $this->cobrancas->approve((int) $cobranca['id'], ['external_id' => 'MP-FALHA-REFUND', 'amount_cents' => 19800, 'currency' => 'BRL']);
        $transacoesAntes = $this->contar('payment_transactions');

        $falha = new PaymentRefundService(FailingPdo::forTestDatabase('INSERT INTO payment_transactions'));

        try {
            $falha->request((int) $cobranca['id'], [
                'amount_cents' => 1000,
                'reason' => 'Falha forçada no histórico',
                'idempotency_key' => $this->chave('falha-refund'),
            ]);
            $this->fail('A gravação deveria ter falhado.');
        } catch (PDOException $erro) {
            $this->assertStringContainsString('Gravação recusada', $erro->getMessage());
        }

        $this->assertSame(0, $this->contar('payment_refunds'));
        $this->assertSame($transacoesAntes, $this->contar('payment_transactions'));
    }

    public function testTransicoesInvalidasSaoRecusadas(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero, 'card')['charge'];

        $this->assertFalse(PaymentState::chargeCan('recusado', 'aprovado'));
        $this->assertFalse(PaymentState::chargeCan('reembolsado', 'aprovado'));
        $this->assertFalse(PaymentState::attemptCan('aprovada', 'recusada'));
        $this->assertFalse(PaymentState::refundCan('confirmado', 'recusado'));

        $this->assertArrayNotHasKey('error', $this->cobrancas->refuse((int) $cobranca['id'], ['note' => 'Recusada']));

        $aprovacao = $this->cobrancas->approve((int) $cobranca['id'], [
            'external_id' => 'MP-INVALIDA',
            'amount_cents' => 19800,
            'currency' => 'BRL',
        ]);

        $this->assertSame(PaymentService::CHARGE_CLOSED, $aprovacao['error']);
        $this->assertSame(PaymentService::CHARGE_CLOSED, $this->cobrancas->beginAttempt((int) $cobranca['id'], $this->chave('fechada'))['error']);

        $outra = $this->abrir($numero, 'card', 1, $this->chave('depois-recusa'))['charge'];
        $this->assertSame('pendente', $outra['status']);
    }

    public function testExpiracaoFechaCobrancaSemTocarNoPedido(): void
    {
        [$orderId, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero, 'card')['charge'];

        $resultado = $this->cobrancas->expire((int) $cobranca['id'], ['note' => 'Prazo vencido']);

        $this->assertSame('expirado', $resultado['charge']['status']);
        $this->assertSame('expirada', $this->pdo->query('SELECT status FROM payment_attempts LIMIT 1')->fetchColumn());
        $this->assertSame('aguardando_pagamento', $this->statusDoPedido($orderId));
        $this->assertSame(PaymentService::CHARGE_CLOSED, $this->cobrancas->beginAttempt((int) $cobranca['id'], $this->chave('expirada'))['error']);
    }

    public function testPagamentoExternoDivergenteViraInconsistenciaSemApagarNada(): void
    {
        [$orderId, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero, 'card')['charge'];
        $this->cobrancas->approve((int) $cobranca['id'], ['external_id' => 'MP-EXTERNO-1', 'amount_cents' => 19800, 'currency' => 'BRL']);

        $semCobranca = $this->cobrancas->registerExternalPayment([
            'provider' => 'mercadopago',
            'external_id' => 'MP-ORFAO-1',
            'amount_cents' => 5000,
            'currency' => 'BRL',
            'order_number' => $numero,
        ]);

        $this->assertNotNull($semCobranca['inconsistency']);

        $repetido = $this->cobrancas->registerExternalPayment([
            'provider' => 'mercadopago',
            'external_id' => 'MP-ORFAO-1',
            'amount_cents' => 5000,
            'currency' => 'BRL',
            'order_number' => $numero,
        ]);

        $this->assertSame('existente', $repetido['inconsistency']);

        $excedente = $this->cobrancas->registerExternalPayment([
            'provider' => 'mercadopago',
            'external_id' => 'MP-EXTERNO-1',
            'amount_cents' => 25000,
            'currency' => 'BRL',
        ]);

        $this->assertNotNull($excedente['inconsistency']);

        $moeda = $this->cobrancas->registerExternalPayment([
            'provider' => 'mercadopago',
            'external_id' => 'MP-EXTERNO-1',
            'amount_cents' => 19800,
            'currency' => 'USD',
        ]);

        $this->assertNotNull($moeda['inconsistency']);

        $tipos = array_map(
            'strval',
            $this->pdo->query('SELECT kind FROM payment_inconsistencies ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)
        );

        $this->assertSame(
            ['pagamento_externo_sem_cobranca', 'valor_excedente', 'moeda_divergente'],
            $tipos
        );
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM payment_inconsistencies WHERE kind = \'pagamento_externo_sem_cobranca\'')->fetchColumn());
        $this->assertSame('aprovado', $this->cobrancas->charge((int) $cobranca['id'])['status']);
        $this->assertSame('aguardando_pagamento', $this->statusDoPedido($orderId));
    }

    public function testRetratoNaoMudaQuandoAConfiguracaoDaLojaMuda(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero, 'card')['charge'];
        $antes = (string) $cobranca['commercial_snapshot'];

        $this->definirConfiguracao('payment_pix_discount_percent', '40');

        $depois = (string) $this->cobrancas->charge((int) $cobranca['id'])['commercial_snapshot'];

        $this->assertSame($antes, $depois);
        $retrato = json_decode($depois, true);
        $this->assertSame(5, $retrato['terms']['pix_discount_percent']);
        $this->assertSame(19800, $retrato['total_cents']);
    }

    public function testParcelasAcimaDoLimiteOuDaParcelaMinimaSaoRecusadas(): void
    {
        [, $numero] = $this->pedido();

        $quatro = $this->abrir($numero, 'card', 4, $this->chave('quatro'));
        $this->assertSame(PaymentService::INVALID_INSTALLMENTS, $quatro['error']);

        $doze = $this->abrir($numero, 'card', 12, $this->chave('doze'));
        $this->assertSame(PaymentService::INVALID_INSTALLMENTS, $doze['error']);

        $this->definirConfiguracao('payment_max_installments', '12');

        $porParcelaMinima = $this->abrir($numero, 'card', 12, $this->chave('doze-minimo'));
        $this->assertSame(PaymentService::INVALID_INSTALLMENTS, $porParcelaMinima['error']);

        $seis = $this->abrir($numero, 'card', 6, $this->chave('seis'));
        $this->assertArrayNotHasKey('error', $seis);

        // Uma cobrança aberta bloqueia outra no mesmo pedido; o segundo
        // cenário usa um pedido novo.
        [, $outroNumero] = $this->pedido();
        $tres = $this->abrir($outroNumero, 'card', 3, $this->chave('tres'));
        $this->assertArrayNotHasKey('error', $tres);
    }

    public function testCobrancaComMetodoDesligadoOuChaveInvalidaERecusada(): void
    {
        [, $numero] = $this->pedido();

        $this->definirConfiguracao('payment_card_enabled', '0');
        $cartao = $this->abrir($numero, 'card', 1, $this->chave('cartao-off'));
        $this->assertArrayHasKey('error', $cartao);

        $chave = $this->cobrancas->open([
            'order_number' => $numero,
            'method' => 'card',
            'installments' => 1,
            'idempotency_key' => 'curta',
        ]);
        $this->assertSame(PaymentService::INVALID_KEY, $chave['error']);

        $metodo = $this->cobrancas->open([
            'order_number' => $numero,
            'method' => 'boleto',
            'installments' => 1,
            'idempotency_key' => $this->chave('boleto'),
        ]);
        $this->assertSame(PaymentService::INVALID_METHOD, $metodo['error']);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function pedido(int $quantity = 2): array
    {
        $sufixo = bin2hex(random_bytes(4));
        $usuario = Fixtures::user(
            $this->pdo,
            'cliente-' . $sufixo . '@obsyrium.test',
            true,
            $this->cpf(),
            'Cliente ' . $sufixo
        );
        $endereco = Fixtures::address($this->pdo, $usuario);
        $variantId = Fixtures::product($this->pdo, 10, 9900, true, $sufixo)['variant_id'];

        Fixtures::cartItem($this->pdo, $usuario, $variantId, $quantity);

        $pedido = (new OrderService($this->pdo))->place($usuario, $endereco);

        $this->assertArrayNotHasKey('error', $pedido);

        return [(int) $pedido['id'], (string) $pedido['number']];
    }

    /**
     * @return array<string, mixed>
     */
    private function abrir(string $numero, string $method = 'card', int $installments = 1, ?string $key = null): array
    {
        return $this->cobrancas->open([
            'order_number' => $numero,
            'method' => $method,
            'installments' => $installments,
            'idempotency_key' => $key ?? $this->chave(),
        ]);
    }

    private function chave(string $sufixo = 'a'): string
    {
        return 'teste-' . $sufixo . '-' . bin2hex(random_bytes(6));
    }

    private function cpf(): string
    {
        $numeros = [];

        for ($i = 0; $i < 9; $i++) {
            $numeros[] = random_int(0, 9);
        }

        for ($digito = 0; $digito < 2; $digito++) {
            $soma = 0;
            $peso = count($numeros) + 1;

            foreach ($numeros as $numero) {
                $soma += $numero * $peso;
                $peso--;
            }

            $resto = $soma % 11;
            $numeros[] = $resto < 2 ? 0 : 11 - $resto;
        }

        return implode('', $numeros);
    }

    private function contar(string $tabela): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $tabela)->fetchColumn();
    }

    private function statusDoPedido(int $orderId): string
    {
        $consulta = $this->pdo->prepare('SELECT status FROM orders WHERE id = :id');
        $consulta->execute([':id' => $orderId]);

        return (string) $consulta->fetchColumn();
    }

    private function definirConfiguracao(string $chave, string $valor): void
    {
        $this->pdo->prepare(
            'INSERT INTO settings (name, value) VALUES (:nome, :valor)
             ON DUPLICATE KEY UPDATE value = VALUES(value)'
        )->execute([':nome' => $chave, ':valor' => $valor]);

        PaymentSettingsService::forget();
        CommercialTerms::forget();
    }

    private function inserirCobrancaPendente(int $orderId): int
    {
        $this->pdo->prepare(
            "INSERT INTO payments (order_id, provider, method, status, amount_cents, currency, installments)
             VALUES (:pedido, 'mercadopago', 'card', 'pendente', 19800, 'BRL', 1)"
        )->execute([':pedido' => $orderId]);

        return (int) $this->pdo->lastInsertId();
    }
}
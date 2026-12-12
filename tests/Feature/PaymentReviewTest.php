<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\OrderService;
use App\Services\PaymentRefundService;
use App\Services\PaymentService;
use App\Services\PaymentSettingsService;
use App\Support\CommercialTerms;
use App\Support\PaymentMetadata;
use PDO;
use Tests\Support\Fixtures;
use Tests\Support\TestCase;

/**
 * Correções da revisão do Bloco B: uma cobrança por vez, aprovação validada,
 * reembolso sem liberar o pedido, metadados sanitizados e transições
 * idempotentes.
 */
final class PaymentReviewTest extends TestCase
{
    private PaymentService $cobrancas;

    private PaymentRefundService $reembolsos;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cobrancas = new PaymentService($this->pdo);
        $this->reembolsos = new PaymentRefundService($this->pdo);
    }

    public function testCobrancaPendenteBloqueiaOutraCobranca(): void
    {
        [, $numero] = $this->pedido();

        $this->assertArrayNotHasKey('error', $this->abrir($numero));

        $outra = $this->abrir($numero, 'card', 1, $this->chave('outra'));

        $this->assertSame(PaymentService::CHARGE_EXISTS, $outra['error']);
        $this->assertSame(1, $this->contar('payments'));
        $this->assertSame(1, $this->contar('payment_attempts'));
    }

    public function testPedidoCanceladoNaoAceitaCobranca(): void
    {
        [, $numero] = $this->pedido();

        $this->assertNull((new OrderService($this->pdo))->changeStatus($numero, 'cancelado', 'Cancelado no teste'));

        $resultado = $this->abrir($numero);

        $this->assertSame(PaymentService::ORDER_NOT_PAYABLE, $resultado['error']);
        $this->assertSame(0, $this->contar('payments'));
    }

    public function testPedidoPagoNaoAceitaCobranca(): void
    {
        [, $numero] = $this->pedido();

        $this->assertNull((new OrderService($this->pdo))->changeStatus($numero, 'pago', 'Pago no teste'));

        $resultado = $this->abrir($numero);

        $this->assertSame(PaymentService::ORDER_NOT_PAYABLE, $resultado['error']);
        $this->assertSame(0, $this->contar('payments'));
    }

    public function testReembolsoIntegralNaoLiberaOutraCobranca(): void
    {
        [$orderId, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero)['charge'];

        $this->aprovar((int) $cobranca['id']);

        $reembolso = $this->reembolsos->request((int) $cobranca['id'], [
            'amount_cents' => 19800,
            'reason' => 'Devolução integral',
            'idempotency_key' => $this->chave('integral'),
        ]);

        $confirmado = $this->reembolsos->confirm((int) $reembolso['refund']['id'], [
            'external_id' => 'MP-INTEGRAL-1',
            'amount_cents' => 19800,
            'currency' => 'BRL',
        ]);

        $this->assertSame('reembolsado', $confirmado['charge']['status']);
        $this->assertSame($orderId, (int) $confirmado['charge']['approved_order_id']);

        $outra = $this->abrir($numero, 'card', 1, $this->chave('depois-reembolso'));

        $this->assertSame(PaymentService::APPROVED_EXISTS, $outra['error']);
        $this->assertSame(1, $this->contar('payments'));
    }

    public function testAprovacaoExigeValorMoedaEIdentificador(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero)['charge'];
        $id = (int) $cobranca['id'];

        $this->assertSame(
            PaymentService::INVALID_AMOUNT,
            $this->cobrancas->approve($id, ['external_id' => 'MP-SEM-VALOR', 'currency' => 'BRL'])['error']
        );
        $this->assertSame(
            PaymentService::INVALID_AMOUNT,
            $this->cobrancas->approve($id, ['external_id' => 'MP-NEGATIVO', 'amount_cents' => -1, 'currency' => 'BRL'])['error']
        );
        $this->assertSame(
            PaymentService::INVALID_AMOUNT,
            $this->cobrancas->approve($id, ['external_id' => 'MP-TEXTO', 'amount_cents' => 'abc', 'currency' => 'BRL'])['error']
        );
        $this->assertSame(
            PaymentService::INVALID_CURRENCY,
            $this->cobrancas->approve($id, ['external_id' => 'MP-SEM-MOEDA', 'amount_cents' => 19800])['error']
        );
        $this->assertSame(
            PaymentService::INVALID_CURRENCY,
            $this->cobrancas->approve($id, ['external_id' => 'MP-MOEDA', 'amount_cents' => 19800, 'currency' => 'REAL'])['error']
        );
        $this->assertSame(
            PaymentService::INVALID_EXTERNAL_ID,
            $this->cobrancas->approve($id, ['external_id' => ' ', 'amount_cents' => 19800, 'currency' => 'BRL'])['error']
        );

        $this->assertSame('pendente', $this->cobrancas->charge($id)['status']);
        $this->assertSame(0, $this->contar('payment_inconsistencies'));
        $this->assertSame(1, $this->contar('payment_transactions'));
    }

    public function testReplayDivergenteRegistraInconsistenciaSemSobrescreverIdentificador(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero)['charge'];
        $id = (int) $cobranca['id'];

        $this->aprovar($id, 'MP-REPLAY-1');

        $valor = $this->cobrancas->approve($id, [
            'external_id' => 'MP-REPLAY-1',
            'amount_cents' => 19000,
            'currency' => 'BRL',
        ]);

        $this->assertSame(PaymentService::AMOUNT_DIVERGES, $valor['error']);

        $moeda = $this->cobrancas->approve($id, [
            'external_id' => 'MP-REPLAY-1',
            'amount_cents' => 19800,
            'currency' => 'USD',
        ]);

        $this->assertSame(PaymentService::CURRENCY_DIVERGES, $moeda['error']);

        $outro = $this->cobrancas->approve($id, [
            'external_id' => 'MP-REPLAY-2',
            'amount_cents' => 19800,
            'currency' => 'BRL',
        ]);

        $this->assertSame(PaymentService::EXTERNAL_ID_CONFLICT, $outro['error']);

        $atual = $this->cobrancas->charge($id);

        $this->assertSame('MP-REPLAY-1', $atual['external_id']);
        $this->assertSame('aprovado', $atual['status']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE type = 'cobranca.aprovada'")->fetchColumn());

        $tipos = array_map(
            'strval',
            $this->pdo->query('SELECT kind FROM payment_inconsistencies ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)
        );

        $this->assertSame(['valor_divergente', 'moeda_divergente', 'identificador_divergente'], $tipos);
    }

    public function testIdentificadorDeOutraCobrancaERecusado(): void
    {
        [, $primeiroNumero] = $this->pedido();
        [, $segundoNumero] = $this->pedido();

        $primeira = $this->abrir($primeiroNumero)['charge'];
        $segunda = $this->abrir($segundoNumero)['charge'];

        $this->aprovar((int) $primeira['id'], 'MP-MESMO-EXTERNO');

        $resultado = $this->cobrancas->approve((int) $segunda['id'], [
            'external_id' => 'MP-MESMO-EXTERNO',
            'amount_cents' => 19800,
            'currency' => 'BRL',
        ]);

        $this->assertSame(PaymentService::EXTERNAL_ID_IN_USE, $resultado['error']);
        $this->assertSame('pendente', $this->cobrancas->charge((int) $segunda['id'])['status']);
        $this->assertSame(
            'identificador_em_outra_cobranca',
            (string) $this->pdo->query("SELECT kind FROM payment_inconsistencies WHERE kind = 'identificador_em_outra_cobranca'")->fetchColumn()
        );
    }

    public function testTentativaEmCobrancaVencidaERecusada(): void
    {
        $this->definirConfiguracao('payment_pix_discount_percent', '0');
        [, $numero] = $this->pedido();

        $cobranca = $this->abrir($numero, 'pix')['charge'];

        $this->pdo->prepare('UPDATE payments SET expires_at = :vencido WHERE id = :id')->execute([
            ':vencido' => gmdate('Y-m-d H:i:s', time() - 60),
            ':id' => (int) $cobranca['id'],
        ]);

        $resultado = $this->cobrancas->beginAttempt((int) $cobranca['id'], $this->chave('vencida'));

        $this->assertSame(PaymentService::CHARGE_EXPIRED, $resultado['error']);
        $this->assertSame(1, $this->contar('payment_attempts'));
    }

    public function testTentativaEmPedidoCanceladoERecusada(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero)['charge'];

        $this->assertNull((new OrderService($this->pdo))->changeStatus($numero, 'cancelado', 'Cancelado no teste'));

        $resultado = $this->cobrancas->beginAttempt((int) $cobranca['id'], $this->chave('pedido-cancelado'));

        $this->assertSame(PaymentService::ORDER_NOT_PAYABLE, $resultado['error']);
        $this->assertSame(1, $this->contar('payment_attempts'));
    }

    public function testCobrancaIncertaNaoCancelaNemExpiraLocalmente(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero)['charge'];
        $tentativaId = (int) $this->pdo->query('SELECT id FROM payment_attempts LIMIT 1')->fetchColumn();

        $this->cobrancas->markUncertain($tentativaId, ['note' => 'Sem resposta']);

        $this->assertSame(
            PaymentService::INVALID_TRANSITION,
            $this->cobrancas->cancel((int) $cobranca['id'])['error']
        );
        $this->assertSame(
            PaymentService::INVALID_TRANSITION,
            $this->cobrancas->expire((int) $cobranca['id'])['error']
        );
        $this->assertSame('incerto', $this->cobrancas->charge((int) $cobranca['id'])['status']);
        $this->assertSame(
            PaymentService::UNCERTAIN,
            $this->abrir($numero, 'card', 1, $this->chave('incerta'))['error']
        );
    }

    public function testProcessamentoExplicitoEIdempotente(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero)['charge'];

        $primeira = $this->cobrancas->startProcessing((int) $cobranca['id'], ['note' => 'Enviada ao provedor']);

        $this->assertSame('processando', $primeira['charge']['status']);
        $this->assertSame('processando', $primeira['attempt']['status']);
        $this->assertFalse($primeira['replayed']);

        $repetida = $this->cobrancas->startProcessing((int) $cobranca['id']);

        $this->assertTrue($repetida['replayed']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE type = 'cobranca.processando'")->fetchColumn());
        $this->assertSame(
            PaymentService::ATTEMPT_OPEN,
            $this->cobrancas->beginAttempt((int) $cobranca['id'], $this->chave('durante-processo'))['error']
        );
    }

    public function testMetadadosSensiveisSaoSanitizadosPorCampo(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero)['charge'];
        $primeiraTentativa = (int) $this->pdo->query('SELECT id FROM payment_attempts LIMIT 1')->fetchColumn();

        $this->cobrancas->declineAttempt($primeiraTentativa, ['note' => 'Primeira recusa']);

        $segunda = $this->cobrancas->beginAttempt((int) $cobranca['id'], $this->chave('sanitizada'), [
            'result' => [
                'status' => 'rejected',
                'status_detail' => 'cc_rejected_insufficient_amount',
                'message' => 'Cartão 4111 1111 1111 1111 recusado',
                'last4' => '4111111111111111',
                'authorization_code' => '4111111111111111',
                'amount_cents' => '4111111111111111',
                'cvv' => '123',
                'token' => 'tok_abc',
                'pan' => '4111111111111111',
                'raw_payload' => ['card' => '4111111111111111'],
                'installments' => '12',
                'currency' => 'BRL',
                'brand' => 'visa',
                'paid_at' => '2026-12-11T10:00:00',
            ],
        ]);

        $this->assertArrayNotHasKey('error', $segunda);

        $linha = $this->pdo->query('SELECT result FROM payment_attempts WHERE id = ' . (int) $segunda['attempt']['id'])->fetch();
        $resultado = json_decode((string) $linha['result'], true);

        $this->assertSame('rejected', $resultado['status']);
        $this->assertSame('cc_rejected_insufficient_amount', $resultado['status_detail']);
        $this->assertSame(12, $resultado['installments']);
        $this->assertSame('BRL', $resultado['currency']);
        $this->assertSame('visa', $resultado['brand']);
        $this->assertSame('2026-12-11 10:00:00', $resultado['paid_at']);

        foreach (['message', 'last4', 'authorization_code', 'amount_cents', 'cvv', 'token', 'pan', 'raw_payload'] as $campo) {
            $this->assertArrayNotHasKey($campo, $resultado, 'Campo não pode ser gravado: ' . $campo);
        }

        $this->assertStringNotContainsString('4111', (string) $linha['result']);

        $this->cobrancas->declineAttempt((int) $segunda['attempt']['id'], [
            'error_code' => 'declined',
            'note' => 'Falha no cartão 4111 1111 1111 1111',
        ]);

        $recusada = $this->pdo->query('SELECT error_code, error_message FROM payment_attempts WHERE id = ' . (int) $segunda['attempt']['id'])->fetch();
        $this->assertSame('declined', $recusada['error_code']);
        $this->assertSame('Pagamento recusado pelo provedor.', $recusada['error_message']);

        $nota = $this->pdo->query("SELECT note FROM payment_transactions WHERE type = 'tentativa.recusada' ORDER BY id DESC LIMIT 1")->fetchColumn();
        $this->assertSame('Falha no cartão [número mascarado]', $nota);

        $this->assertSame(
            PaymentService::INVALID_METADATA,
            $this->cobrancas->beginAttempt((int) $cobranca['id'], $this->chave('tipo-errado'), ['result' => 'texto'])['error']
        );
        $this->assertSame(
            PaymentService::INVALID_METADATA,
            $this->cobrancas->declineAttempt($primeiraTentativa, ['note' => ['array']])['error']
        );
    }

    public function testValoresForaDoLimiteNaoQuebramInconsistencia(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero)['charge'];

        $externoLongo = $this->cobrancas->registerExternalPayment([
            'provider' => 'mercadopago',
            'external_id' => str_repeat('A', 130),
            'amount_cents' => 100,
            'currency' => 'BRL',
        ]);

        $negativo = $this->cobrancas->registerExternalPayment([
            'provider' => 'mercadopago',
            'external_id' => 'MP-NEGATIVO',
            'amount_cents' => -1,
            'currency' => 'BRL',
        ]);

        $acimaDoSchema = $this->cobrancas->registerExternalPayment([
            'provider' => 'mercadopago',
            'external_id' => 'MP-ACIMA',
            'amount_cents' => 4_294_967_296,
            'currency' => 'BRL',
        ]);

        $this->assertArrayHasKey('error', $externoLongo);
        $this->assertArrayHasKey('error', $negativo);
        $this->assertArrayHasKey('error', $acimaDoSchema);

        $aprovacao = $this->cobrancas->approve((int) $cobranca['id'], [
            'external_id' => 'MP-VALOR-ACIMA',
            'amount_cents' => 4_294_967_296,
            'currency' => 'BRL',
        ]);

        $this->assertSame(PaymentService::INVALID_AMOUNT, $aprovacao['error']);
        $this->assertSame(0, $this->contar('payment_inconsistencies'));
        $this->assertSame('pendente', $this->cobrancas->charge((int) $cobranca['id'])['status']);
    }

    public function testRegistroLegadoPreservadoBloqueiaNovaCobranca(): void
    {
        [$orderId, $numero] = $this->pedido();

        $this->pdo->prepare(
            "INSERT INTO payments (order_id, provider, method, status, amount_cents, external_id)
             VALUES (:pedido, 'mercadopago', 'pix', 'pendente', 19800, 'LEGADO-PENDENTE')"
        )->execute([':pedido' => $orderId]);

        $legadoId = (int) $this->pdo->lastInsertId();

        $this->assertSame(
            PaymentService::CHARGE_EXISTS,
            $this->abrir($numero, 'card', 1, $this->chave('legado'))['error']
        );

        $this->pdo->exec("UPDATE payments SET status = 'aprovado' WHERE id = {$legadoId}");

        $this->assertSame(
            PaymentService::APPROVED_EXISTS,
            $this->abrir($numero, 'card', 1, $this->chave('legado-aprovado'))['error']
        );

        $legado = $this->pdo->query('SELECT * FROM payments WHERE id = ' . $legadoId)->fetch();

        $this->assertSame('aprovado', $legado['status']);
        $this->assertSame('LEGADO-PENDENTE', $legado['external_id']);
        $this->assertNull($legado['approved_order_id']);
        $this->assertSame(0, $this->contar('payment_transactions'));
    }

    public function testFechamentoRepetidoEInofensivo(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero)['charge'];

        $primeira = $this->cobrancas->refuse((int) $cobranca['id'], ['note' => 'Recusada pelo provedor']);
        $segunda = $this->cobrancas->refuse((int) $cobranca['id'], ['note' => 'Recusada pelo provedor']);

        $this->assertFalse($primeira['replayed']);
        $this->assertTrue($segunda['replayed']);
        $this->assertSame('recusado', $segunda['charge']['status']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE type = 'cobranca.recusada'")->fetchColumn());
    }

    public function testConfirmacaoDeReembolsoRepetidaEIdempotente(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero)['charge'];
        $this->aprovar((int) $cobranca['id']);

        $reembolso = $this->reembolsos->request((int) $cobranca['id'], [
            'amount_cents' => 5000,
            'reason' => 'Reembolso repetido',
            'idempotency_key' => $this->chave('repetido'),
        ]);

        $primeira = $this->confirmar((int) $reembolso['refund']['id'], 5000, 'BRL', 'MP-REPETIDO-1');
        $segunda = $this->confirmar((int) $reembolso['refund']['id'], 5000, 'BRL', 'MP-REPETIDO-1');

        $this->assertFalse($primeira['replayed']);
        $this->assertTrue($segunda['replayed']);
        $this->assertSame('aprovado', $segunda['charge']['status']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE type = 'reembolso.confirmado'")->fetchColumn());

        $outro = $this->confirmar((int) $reembolso['refund']['id'], 5000, 'BRL', 'MP-REPETIDO-2');

        $this->assertSame(PaymentRefundService::EXTERNAL_ID_CONFLICT, $outro['error']);
        $this->assertSame(
            'reembolso_identificador_divergente',
            (string) $this->pdo->query("SELECT kind FROM payment_inconsistencies WHERE kind = 'reembolso_identificador_divergente'")->fetchColumn()
        );
    }

    public function testConfirmacaoDeReembolsoComMoedaDivergenteERecusada(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero)['charge'];
        $this->aprovar((int) $cobranca['id']);

        $reembolso = $this->reembolsos->request((int) $cobranca['id'], [
            'amount_cents' => 1000,
            'reason' => 'Moeda divergente',
            'idempotency_key' => $this->chave('moeda-reembolso'),
        ]);

        $resultado = $this->confirmar((int) $reembolso['refund']['id'], 1000, 'USD', 'MP-MOEDA-REFUND');

        $this->assertSame(PaymentRefundService::CURRENCY_DIVERGES, $resultado['error']);
        $this->assertSame('pendente', $this->reembolsos->forCharge((int) $cobranca['id'])[0]['status']);
        $this->assertSame('aprovado', $this->cobrancas->charge((int) $cobranca['id'])['status']);
        $this->assertSame(
            'reembolso_moeda_divergente',
            (string) $this->pdo->query("SELECT kind FROM payment_inconsistencies WHERE kind = 'reembolso_moeda_divergente'")->fetchColumn()
        );
    }

    public function testConfirmacaoDeReembolsoExigeValorEMoedaDoProvedor(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero)['charge'];
        $this->aprovar((int) $cobranca['id']);

        $reembolso = $this->reembolsos->request((int) $cobranca['id'], [
            'amount_cents' => 5000,
            'reason' => 'Confirmação sem valor',
            'idempotency_key' => $this->chave('sem-valor'),
        ]);
        $id = (int) $reembolso['refund']['id'];

        $semValor = $this->reembolsos->confirm($id, ['external_id' => 'MP-SEM-VALOR']);
        $this->assertSame(PaymentRefundService::INVALID_CONFIRMED_AMOUNT, $semValor['error']);

        $semMoeda = $this->reembolsos->confirm($id, [
            'external_id' => 'MP-SEM-MOEDA',
            'amount_cents' => 5000,
        ]);
        $this->assertSame(PaymentRefundService::INVALID_CONFIRMED_CURRENCY, $semMoeda['error']);

        $tipoErrado = $this->reembolsos->confirm($id, [
            'external_id' => 'MP-TIPO-ERRADO',
            'amount_cents' => ['5000'],
            'currency' => 'BRL',
        ]);
        $this->assertSame(PaymentRefundService::INVALID_CONFIRMED_AMOUNT, $tipoErrado['error']);

        $divergente = $this->confirmar($id, 4000, 'BRL', 'MP-VALOR-DIVERGENTE');
        $this->assertSame(PaymentRefundService::AMOUNT_DIVERGES, $divergente['error']);

        $this->assertSame('pendente', $this->reembolsos->forCharge((int) $cobranca['id'])[0]['status']);
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE type = 'reembolso.confirmado'")->fetchColumn());

        $linha = $this->pdo->query("SELECT external_id, amount_cents, currency, details FROM payment_inconsistencies WHERE kind = 'reembolso_valor_divergente'")->fetch();
        $this->assertSame('MP-VALOR-DIVERGENTE', $linha['external_id']);
        $this->assertSame(5000, (int) json_decode((string) $linha['details'], true)['expected_cents']);
        $this->assertSame(4000, (int) json_decode((string) $linha['details'], true)['received_cents']);
    }

    public function testReplayDivergenteDeConfirmacaoDeduplicaInconsistencia(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero)['charge'];
        $this->aprovar((int) $cobranca['id']);

        $reembolso = $this->reembolsos->request((int) $cobranca['id'], [
            'amount_cents' => 5000,
            'reason' => 'Replay divergente',
            'idempotency_key' => $this->chave('replay-divergente'),
        ]);
        $id = (int) $reembolso['refund']['id'];

        $this->assertSame('confirmado', $this->confirmar($id, 5000, 'BRL', 'MP-REPLAY-REFUND')['refund']['status']);

        $divergente = $this->confirmar($id, 4000, 'BRL', 'MP-REPLAY-REFUND');
        $repetido = $this->confirmar($id, 4000, 'BRL', 'MP-REPLAY-REFUND');

        $this->assertSame(PaymentRefundService::AMOUNT_DIVERGES, $divergente['error']);
        $this->assertSame(PaymentRefundService::AMOUNT_DIVERGES, $repetido['error']);
        $this->assertSame('confirmado', $this->reembolsos->forCharge((int) $cobranca['id'])[0]['status']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM payment_inconsistencies WHERE kind = 'reembolso_valor_divergente'")->fetchColumn());
    }

    public function testProcessamentoRecusaCobrancaVencidaPedidoCanceladoESemTentativa(): void
    {
        $this->definirConfiguracao('payment_pix_discount_percent', '0');
        [, $numeroVencido] = $this->pedido();
        $vencida = $this->abrir($numeroVencido, 'pix')['charge'];

        $this->pdo->prepare('UPDATE payments SET expires_at = :vencido WHERE id = :id')->execute([
            ':vencido' => gmdate('Y-m-d H:i:s', time() - 60),
            ':id' => (int) $vencida['id'],
        ]);

        $this->assertSame(
            PaymentService::CHARGE_EXPIRED,
            $this->cobrancas->startProcessing((int) $vencida['id'])['error']
        );
        $this->assertSame('pendente', $this->cobrancas->charge((int) $vencida['id'])['status']);

        [, $numeroCancelado] = $this->pedido();
        $cancelada = $this->abrir($numeroCancelado)['charge'];

        $this->assertNull((new OrderService($this->pdo))->changeStatus($numeroCancelado, 'cancelado', 'Cancelado no teste'));
        $this->assertSame(
            PaymentService::ORDER_NOT_PAYABLE,
            $this->cobrancas->startProcessing((int) $cancelada['id'])['error']
        );

        [$orderId] = $this->pedido();
        $this->pdo->prepare(
            "INSERT INTO payments (order_id, provider, method, status, amount_cents, currency, installments)
             VALUES (:pedido, 'mercadopago', 'card', 'pendente', 19800, 'BRL', 1)"
        )->execute([':pedido' => $orderId]);
        $semTentativa = (int) $this->pdo->lastInsertId();

        $this->assertSame(
            PaymentService::ATTEMPT_NOT_FOUND,
            $this->cobrancas->startProcessing($semTentativa)['error']
        );
        $this->assertSame(
            0,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM payment_transactions
                  WHERE type IN ('cobranca.processando', 'tentativa.processando')"
            )->fetchColumn()
        );
    }

    public function testProcessamentoAposTentativaRecusada(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero)['charge'];
        $id = (int) $cobranca['id'];
        $primeira = (int) $this->pdo->query('SELECT id FROM payment_attempts LIMIT 1')->fetchColumn();

        $this->cobrancas->declineAttempt($primeira, ['error_code' => 'declined']);

        $nova = $this->cobrancas->beginAttempt($id, $this->chave('depois-recusa'));
        $this->assertArrayNotHasKey('error', $nova);

        $processando = $this->cobrancas->startProcessing($id);

        $this->assertSame('processando', $processando['charge']['status']);
        $this->assertSame((int) $nova['attempt']['id'], (int) $processando['attempt']['id']);
        $this->assertSame('processando', $processando['attempt']['status']);
        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE type = 'cobranca.processando'")->fetchColumn()
        );
        $this->assertSame(
            PaymentService::ATTEMPT_OPEN,
            $this->cobrancas->beginAttempt($id, $this->chave('durante'))['error']
        );
    }

    public function testTentativaPendenteNovaEPromovidaEmCobrancaProcessando(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero)['charge'];
        $id = (int) $cobranca['id'];

        $this->assertSame('processando', $this->cobrancas->startProcessing($id)['charge']['status']);

        $this->pdo->prepare(
            "INSERT INTO payment_attempts
                (payment_id, provider, method, status, amount_cents, installments, idempotency_key)
             VALUES (:cobranca, 'mercadopago', 'card', 'pendente', 19800, 1, :chave)"
        )->execute([':cobranca' => $id, ':chave' => $this->chave('nova-pendente')]);

        $novaId = (int) $this->pdo->lastInsertId();
        $promovida = $this->cobrancas->startProcessing($id);

        $this->assertFalse($promovida['replayed']);
        $this->assertSame($novaId, (int) $promovida['attempt']['id']);
        $this->assertSame('processando', $promovida['attempt']['status']);
        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE type = 'tentativa.processando'")->fetchColumn()
        );

        $repetida = $this->cobrancas->startProcessing($id);

        $this->assertTrue($repetida['replayed']);
        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE type = 'tentativa.processando'")->fetchColumn()
        );
    }

    public function testReplayDeAprovacaoAposReembolsoIntegralNaoGeraInconsistencia(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero)['charge'];
        $id = (int) $cobranca['id'];

        $this->aprovar($id, 'MP-REPLAY-REFUND');

        $reembolso = $this->reembolsos->request($id, [
            'amount_cents' => 19800,
            'reason' => 'Devolução integral',
            'idempotency_key' => $this->chave('replay-apos-reembolso'),
        ]);

        $this->assertSame(
            'reembolsado',
            $this->confirmar((int) $reembolso['refund']['id'], 19800, 'BRL', 'MP-REFUND-TOTAL')['charge']['status']
        );

        $replay = $this->aprovar($id, 'MP-REPLAY-REFUND');

        $this->assertTrue($replay['replayed']);
        $this->assertSame('reembolsado', $replay['charge']['status']);
        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE type = 'cobranca.aprovada'")->fetchColumn()
        );
        $this->assertSame(0, $this->contar('payment_inconsistencies'));

        $divergente = $this->cobrancas->approve($id, [
            'external_id' => 'MP-REPLAY-REFUND',
            'amount_cents' => 19700,
            'currency' => 'BRL',
        ]);

        $this->assertSame(PaymentService::AMOUNT_DIVERGES, $divergente['error']);
        $this->assertSame(1, $this->contar('payment_inconsistencies'));
    }

    public function testProcessamentoValidaAsMesmasInvariantesEmCobrancaProcessando(): void
    {
        [$cancelada, $numero] = $this->processandoComTentativaPendente();
        $this->assertNull((new OrderService($this->pdo))->changeStatus($numero, 'cancelado', 'Cancelado no teste'));
        $this->assertSame(PaymentService::ORDER_NOT_PAYABLE, $this->cobrancas->startProcessing($cancelada)['error']);

        [$vencida] = $this->processandoComTentativaPendente();
        $this->pdo->prepare('UPDATE payments SET expires_at = :vencido WHERE id = :id')->execute([
            ':vencido' => gmdate('Y-m-d H:i:s', time() - 60),
            ':id' => $vencida,
        ]);
        $this->assertSame(PaymentService::CHARGE_EXPIRED, $this->cobrancas->startProcessing($vencida)['error']);

        [$comAprovada, , $pedidoAprovada] = $this->processandoComTentativaPendente();
        $this->cobrancaConcorrente($pedidoAprovada, 'aprovado');
        $this->assertSame(PaymentService::APPROVED_EXISTS, $this->cobrancas->startProcessing($comAprovada)['error']);

        [$comIncerta, , $pedidoIncerta] = $this->processandoComTentativaPendente();
        $this->cobrancaConcorrente($pedidoIncerta, 'incerto');
        $this->assertSame(PaymentService::UNCERTAIN, $this->cobrancas->startProcessing($comIncerta)['error']);

        [$incerta] = $this->processandoComTentativaPendente();
        $this->pdo->prepare("UPDATE payment_attempts SET status = 'incerta' WHERE payment_id = :id AND status = 'pendente'")
            ->execute([':id' => $incerta]);
        $this->assertSame(PaymentService::UNCERTAIN, $this->cobrancas->startProcessing($incerta)['error']);

        [$semTentativa] = $this->processandoComTentativaPendente();
        $this->pdo->prepare('UPDATE payment_attempts SET status = \'expirada\' WHERE payment_id = :id')
            ->execute([':id' => $semTentativa]);
        $this->assertSame(PaymentService::ATTEMPT_NOT_FOUND, $this->cobrancas->startProcessing($semTentativa)['error']);

        [$encerrada] = $this->processandoComTentativaPendente();
        $this->pdo->prepare("UPDATE payments SET status = 'aprovado' WHERE id = :id")->execute([':id' => $encerrada]);
        $this->assertSame(PaymentService::INVALID_TRANSITION, $this->cobrancas->startProcessing($encerrada)['error']);

        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE type = 'tentativa.processando'")->fetchColumn()
        );
    }

    public function testCodigoDesconhecidoViraGenericoSemReproduzirConteudo(): void
    {
        [, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero)['charge'];
        $id = (int) $cobranca['id'];
        $primeira = (int) $this->pdo->query('SELECT id FROM payment_attempts LIMIT 1')->fetchColumn();
        $token = 'tk_live_9f8a7b6c5d4e3f2a1b';

        $this->cobrancas->declineAttempt($primeira, ['error_code' => $token, 'note' => 'Recusa registrada']);

        $recusada = $this->pdo->query(
            'SELECT error_code, error_message FROM payment_attempts WHERE id = ' . $primeira
        )->fetch();

        $this->assertSame(PaymentMetadata::UNKNOWN_CODE, $recusada['error_code']);
        $this->assertSame(
            PaymentMetadata::messageFromCode(PaymentMetadata::UNKNOWN_CODE),
            $recusada['error_message']
        );
        $this->assertStringNotContainsString('tk_live', (string) $recusada['error_message']);

        $segunda = $this->cobrancas->beginAttempt($id, $this->chave('token'), [
            'result' => [
                'status' => 'rejected',
                'status_detail' => $token,
            ],
        ]);

        $this->assertArrayNotHasKey('error', $segunda);

        $linha = $this->pdo->query(
            'SELECT result FROM payment_attempts WHERE id = ' . (int) $segunda['attempt']['id']
        )->fetch();
        $resultado = json_decode((string) $linha['result'], true);

        $this->assertSame('rejected', $resultado['status']);
        $this->assertSame(PaymentMetadata::UNKNOWN_CODE, $resultado['status_detail']);
        $this->assertStringNotContainsString('tk_live', (string) $linha['result']);

        $this->cobrancas->declineAttempt((int) $segunda['attempt']['id'], [
            'error_code' => $token,
            'note' => 'Recusa com token',
        ]);

        $desconhecido = $this->pdo->query(
            'SELECT error_code, error_message FROM payment_attempts WHERE id = ' . (int) $segunda['attempt']['id']
        )->fetch();

        $this->assertSame(PaymentMetadata::UNKNOWN_CODE, $desconhecido['error_code']);
        $this->assertStringNotContainsString('tk_live', (string) $desconhecido['error_message']);
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE note LIKE '%tk_live%'")->fetchColumn()
        );
    }

    /**
     * Cobrança em processamento com tentativa pendente mais nova, para que a
     * validação não caia no replay.
     *
     * @return array{0: int, 1: string, 2: int}
     */
    private function processandoComTentativaPendente(): array
    {
        [$orderId, $numero] = $this->pedido();
        $cobranca = $this->abrir($numero)['charge'];
        $id = (int) $cobranca['id'];

        $this->assertSame('processando', $this->cobrancas->startProcessing($id)['charge']['status']);

        $this->pdo->prepare(
            "INSERT INTO payment_attempts
                (payment_id, provider, method, status, amount_cents, installments, idempotency_key)
             VALUES (:cobranca, 'mercadopago', 'card', 'pendente', 19800, 1, :chave)"
        )->execute([':cobranca' => $id, ':chave' => $this->chave('pendente-nova')]);

        return [$id, $numero, $orderId];
    }

    private function cobrancaConcorrente(int $orderId, string $status): void
    {
        $this->pdo->prepare(
            "INSERT INTO payments (order_id, provider, method, status, amount_cents, currency, installments)
             VALUES (:pedido, 'mercadopago', 'card', :status, 19800, 'BRL', 1)"
        )->execute([':pedido' => $orderId, ':status' => $status]);
    }

    /**
     * @return array<string, mixed>
     */
    private function confirmar(int $refundId, int $amountCents, string $currency, string $externo): array
    {
        return $this->reembolsos->confirm($refundId, [
            'external_id' => $externo,
            'amount_cents' => $amountCents,
            'currency' => $currency,
        ]);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function pedido(): array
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

        Fixtures::cartItem($this->pdo, $usuario, $variantId, 2);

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

    private function aprovar(int $chargeId, string $externo = 'MP-REVISAO-1'): array
    {
        return $this->cobrancas->approve($chargeId, [
            'external_id' => $externo,
            'amount_cents' => 19800,
            'currency' => 'BRL',
        ]);
    }

    private function chave(string $sufixo = 'a'): string
    {
        return 'revisao-' . $sufixo . '-' . bin2hex(random_bytes(6));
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

    private function definirConfiguracao(string $chave, string $valor): void
    {
        $this->pdo->prepare(
            'INSERT INTO settings (name, value) VALUES (:nome, :valor)
             ON DUPLICATE KEY UPDATE value = VALUES(value)'
        )->execute([':nome' => $chave, ':valor' => $valor]);

        PaymentSettingsService::forget();
        CommercialTerms::forget();
    }
}

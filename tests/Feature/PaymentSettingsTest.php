<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Repositories\AuditLogRepository;
use App\Services\AuditService;
use App\Services\PaymentSettingsService;
use App\Support\Auth;
use RuntimeException;
use Tests\Support\Fixtures;
use Tests\Support\RejectingPdo;
use Tests\Support\SecondConnection;
use Tests\Support\TestCase;

/**
 * Condições comerciais de pagamento: padrões de instalação nova, persistência
 * tipada, validação integral antes de gravar, gravação atômica com auditoria e
 * serialização entre alterações concorrentes.
 */
final class PaymentSettingsTest extends TestCase
{
    /** @var list<string> */
    private array $auditoria = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Cada teste é uma requisição nova: o administrador reconhecido pela
        // auditoria não pode vazar de um teste para o outro.
        Auth::reset();
        $this->auditoria = [];
    }

    protected function tearDown(): void
    {
        Auth::reset();

        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function formulario(array $extra = []): array
    {
        return $extra + [
            'pix_enabled' => '1',
            'pix_discount' => '5',
            'card_enabled' => '1',
            'max_installments' => '3',
            'min_installment' => '30,00',
            'stack_pix_coupon' => '1',
        ];
    }

    /**
     * Salva guardando as linhas de auditoria em memória. A auditoria do
     * formulário roda dentro da transação, como no painel.
     *
     * @param array<string, mixed> $dados
     * @param (callable(array<string, bool|int>, array<string, bool|int>): void)|null $auditor
     *
     * @return array{errors: list<string>, values: array<string, bool|int>, previous: array<string, bool|int>}
     */
    private function salvar(PaymentSettingsService $servico, array $dados, ?callable $auditor = null): array
    {
        $this->auditoria = [];

        return $servico->save($dados, $auditor ?? function (array $anterior, array $novo) use ($servico): void {
            foreach ($servico->changeRecords($anterior, $novo) as $registro) {
                $this->auditoria[] = $registro;
            }
        });
    }

    private function autenticarAdmin(): void
    {
        $adminId = Fixtures::admin($this->pdo);

        Auth::setAdmin([
            'id' => $adminId,
            'email' => 'admin@obsyrium.test',
            'role' => 'admin',
        ]);
    }

    public function testDefaultsApplyWithoutAnyPersistedConfiguration(): void
    {
        $servico = new PaymentSettingsService($this->pdo);

        $this->assertSame(PaymentSettingsService::DEFAULTS, $servico->settings());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn());

        $this->assertSame('mercadopago', PaymentSettingsService::FIXED['provider']);
        $this->assertSame('Mercado Pago', PaymentSettingsService::FIXED['provider_label']);
        $this->assertSame('BRL', PaymentSettingsService::FIXED['currency']);
        $this->assertSame(30, PaymentSettingsService::FIXED['pix_expires_minutes']);
        $this->assertFalse(PaymentSettingsService::FIXED['boleto']);
    }

    public function testSavePersistsTypedValuesAndRereadsThem(): void
    {
        $servico = new PaymentSettingsService($this->pdo);

        $resultado = $this->salvar($servico, [
            'pix_enabled' => '1',
            'pix_discount' => '10',
            'card_enabled' => '1',
            'max_installments' => '6',
            'min_installment' => '49,90',
            'stack_pix_coupon' => '0',
        ]);

        $this->assertSame([], $resultado['errors']);
        $this->assertSame(
            [
                'pix_enabled' => true,
                'pix_discount' => 10,
                'card_enabled' => true,
                'max_installments' => 6,
                'min_installment' => 4990,
                'stack_pix_coupon' => false,
            ],
            $servico->settings()
        );

        $gravado = $this->pdo->query(
            "SELECT name, value FROM settings WHERE name LIKE 'payment\\_%' ORDER BY name"
        )->fetchAll();

        $this->assertCount(6, $gravado, 'Uma chave por configuração, sem tabela nova.');
        $this->assertSame('payment_min_installment_cents', (string) $gravado[2]['name']);
        $this->assertSame('4990', (string) $gravado[2]['value']);
        $this->assertSame('payment_stack_pix_coupon', (string) $gravado[5]['name']);
        $this->assertSame('0', (string) $gravado[5]['value']);
    }

    public function testInvalidPayloadIsRejectedBeforeAnyWrite(): void
    {
        $servico = new PaymentSettingsService($this->pdo);

        $resultado = $this->salvar($servico, [
            'pix_enabled' => '1',
            'pix_discount' => '101',
            'card_enabled' => '1',
            'max_installments' => '13',
            'min_installment' => '-10,00',
            'stack_pix_coupon' => 'talvez',
        ]);

        $this->assertCount(4, $resultado['errors']);
        $this->assertStringContainsString('100%', implode(' ', $resultado['errors']));
        $this->assertStringContainsString('de 1 a 12', implode(' ', $resultado['errors']));
        $this->assertStringContainsString('Parcela mínima', implode(' ', $resultado['errors']));
        $this->assertStringContainsString('Acumular Pix com cupom', implode(' ', $resultado['errors']));

        $this->assertSame(PaymentSettingsService::DEFAULTS, $servico->settings(), 'Nada pode ser gravado.');
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn());
        $this->assertSame([], $this->auditoria, 'Recusa não gera auditoria.');
    }

    public function testBooleansAreStrictlyValidated(): void
    {
        $servico = new PaymentSettingsService($this->pdo);

        $resultado = $this->salvar($servico, $this->formulario([
            'pix_enabled' => 'sim',
            'card_enabled' => '1.0',
        ]));

        $this->assertNotEmpty($resultado['errors']);
        $this->assertStringContainsString('Desconto no Pix: envie 1 para ligar ou 0 para desligar.', implode(' ', $resultado['errors']));
        $this->assertStringContainsString('Cartão de crédito: envie 1 para ligar ou 0 para desligar.', implode(' ', $resultado['errors']));

        // Campo ausente também não vira "desligado" por omissão.
        $semCampo = $this->formulario();
        unset($semCampo['stack_pix_coupon']);

        $this->assertNotEmpty($this->salvar($servico, $semCampo)['errors']);
    }

    public function testUnexpectedArraysAreRejected(): void
    {
        $servico = new PaymentSettingsService($this->pdo);

        $resultado = $this->salvar($servico, $this->formulario([
            'pix_discount' => ['5'],
            'min_installment' => ['30,00'],
        ]));

        $this->assertCount(2, $resultado['errors']);
        $this->assertSame(PaymentSettingsService::DEFAULTS, $servico->settings());
    }

    public function testExcessiveOrInvalidMonetaryInputIsRejected(): void
    {
        $servico = new PaymentSettingsService($this->pdo);

        // Acima do teto, longe demais para a conversão em centavos, ou apenas
        // um texto que não é dinheiro: tudo é recusado antes de gravar.
        foreach (['1000001,00', '100000000000000000000,00', '9999999999999,99', '1e6', '30,001'] as $valor) {
            $resultado = $this->salvar($servico, $this->formulario(['min_installment' => $valor]));

            $this->assertNotEmpty($resultado['errors'], $valor . ' não é parcela mínima válida.');
        }

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn());

        $resultado = $this->salvar($servico, $this->formulario(['min_installment' => '1000000,00']));

        $this->assertSame([], $resultado['errors'], 'O teto de R$ 1.000.000,00 continua aceito.');
        $this->assertSame(PaymentSettingsService::MAX_MONEY_CENTS, $resultado['values']['min_installment']);
    }

    public function testAtLeastOneModalityMustStayEnabled(): void
    {
        $servico = new PaymentSettingsService($this->pdo);

        $resultado = $this->salvar($servico, $this->formulario([
            'pix_enabled' => '0',
            'card_enabled' => '0',
        ]));

        $this->assertSame(['Deixe pelo menos uma modalidade ligada: Pix ou cartão de crédito.'], $resultado['errors']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn());
    }

    public function testCorruptedStoredValuesFallBackToDefaults(): void
    {
        $this->pdo->prepare("INSERT INTO settings (name, value) VALUES ('payment_max_installments', 'abc')")->execute();
        $this->pdo->prepare("INSERT INTO settings (name, value) VALUES ('payment_pix_enabled', '2')")->execute();
        $this->pdo->prepare("INSERT INTO settings (name, value) VALUES ('payment_min_installment_cents', '0')")->execute();

        PaymentSettingsService::forget();

        $config = (new PaymentSettingsService($this->pdo))->settings();

        $this->assertSame(3, $config['max_installments']);
        $this->assertTrue($config['pix_enabled']);
        $this->assertSame(3000, $config['min_installment']);
    }

    public function testFailedWriteRollsBackAndKeepsThePreviousConfiguration(): void
    {
        $rejeitando = RejectingPdo::forTestDatabase();
        $servico = new PaymentSettingsService($rejeitando);

        $resultado = $this->salvar($servico, $this->formulario(['pix_discount' => '12']));

        $this->assertSame([PaymentSettingsService::SAVE_ERROR], $resultado['errors']);

        PaymentSettingsService::forget();

        $this->assertSame(
            PaymentSettingsService::DEFAULTS,
            (new PaymentSettingsService($this->pdo))->settings(),
            'A gravação recusada não pode deixar nenhuma chave pela metade.'
        );
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn());
    }

    public function testAuditFailureRollsBackConfigurationAndAuditTogether(): void
    {
        $this->autenticarAdmin();

        $servico = new PaymentSettingsService($this->pdo);
        $this->salvar($servico, $this->formulario(['pix_discount' => '7']));

        $registrou = false;

        $resultado = $this->salvar($servico, $this->formulario(['pix_discount' => '17']), function (array $anterior, array $novo) use ($servico, &$registrou): void {
            $logs = new AuditService(new AuditLogRepository($this->pdo));

            foreach ($servico->changeRecords($anterior, $novo) as $registro) {
                $logs->record('pagamentos.config', $registro, 'pagamentos', null);
                $registrou = true;
            }

            throw new RuntimeException('Auditoria indisponível.');
        });

        $this->assertSame([PaymentSettingsService::AUDIT_ERROR], $resultado['errors']);
        $this->assertTrue($registrou, 'A auditoria chegou a ser gravada antes da falha.');

        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM admin_audit_logs WHERE action = 'pagamentos.config'")->fetchColumn(),
            'O rollback tem de desfazer também a linha de auditoria.'
        );

        PaymentSettingsService::forget();

        $this->assertSame(
            7,
            (new PaymentSettingsService($this->pdo))->settings()['pix_discount'],
            'A configuração anterior continua intacta.'
        );
    }

    public function testAuditFailureOnTheFirstSaveLeavesNothingPersisted(): void
    {
        $this->autenticarAdmin();

        $servico = new PaymentSettingsService($this->pdo);

        $resultado = $this->salvar($servico, $this->formulario(['pix_discount' => '17']), static function (): void {
            throw new RuntimeException('Auditoria indisponível.');
        });

        $this->assertSame([PaymentSettingsService::AUDIT_ERROR], $resultado['errors']);

        PaymentSettingsService::forget();

        $this->assertSame(PaymentSettingsService::DEFAULTS, (new PaymentSettingsService($this->pdo))->settings());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn(), 'Nem os padrões criados para o bloqueio podem ficar.');
    }

    public function testAuditFollowsTheRealSequenceOfChanges(): void
    {
        $servico = new PaymentSettingsService($this->pdo);

        $primeira = $this->salvar($servico, $this->formulario(['pix_discount' => '7']));

        $this->assertSame(5, $primeira['previous']['pix_discount']);
        $this->assertSame(7, $primeira['values']['pix_discount']);
        $this->assertSame(['Pagamentos: Percentual do Pix: 5% → 7%'], $this->auditoria);

        $segunda = $this->salvar($servico, $this->formulario(['pix_discount' => '9']));

        $this->assertSame(7, $segunda['previous']['pix_discount'], 'O anterior é a gravação imediatamente anterior.');
        $this->assertSame(9, $segunda['values']['pix_discount']);
        $this->assertSame(['Pagamentos: Percentual do Pix: 7% → 9%'], $this->auditoria);
    }

    public function testEveryChangeIsAuditedWhenAllFieldsChangeAtOnce(): void
    {
        $servico = new PaymentSettingsService($this->pdo);

        $resultado = $this->salvar($servico, $this->formulario([
            'pix_enabled' => '0',
            'pix_discount' => '100',
            'max_installments' => '12',
            'min_installment' => '1000000,00',
            'stack_pix_coupon' => '0',
        ]));

        $this->assertSame([], $resultado['errors']);

        $texto = implode(' ', $this->auditoria);

        foreach ([
            'Desconto no Pix: ligado → desligado',
            'Percentual do Pix: 5% → 100%',
            'Máximo de parcelas: 3x → 12x',
            'Parcela mínima: R$ 30,00 → R$ 1.000.000,00',
            'Acumular Pix com cupom: ligado → desligado',
        ] as $mudanca) {
            $this->assertStringContainsString($mudanca, $texto, 'Nenhuma mudança pode ser omitida.');
        }

        $this->assertGreaterThanOrEqual(2, count($this->auditoria), 'Muitas mudanças são registros separados.');

        foreach ($this->auditoria as $registro) {
            $this->assertLessThanOrEqual(PaymentSettingsService::AUDIT_DESCRIPTION_MAX, mb_strlen($registro));
            $this->assertLessThanOrEqual(255, mb_strlen($registro), 'A coluna de auditoria guarda 255 caracteres.');
        }
    }

    public function testConcurrentFirstConfigurationIsSerializedBeforeWriting(): void
    {
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $concorrente = SecondConnection::open();
        $concorrente->beginTransaction();
        $concorrente->exec(
            'INSERT IGNORE INTO settings (name, value) VALUES'
            . " ('payment_pix_enabled', '1'), ('payment_pix_discount_percent', '5'),"
            . " ('payment_card_enabled', '1'), ('payment_max_installments', '3'),"
            . " ('payment_min_installment_cents', '3000'), ('payment_stack_pix_coupon', '1')"
        );

        try {
            $bloqueado = $this->salvar(new PaymentSettingsService($this->pdo), $this->formulario(['pix_discount' => '12']));

            $this->assertSame([PaymentSettingsService::SAVE_ERROR], $bloqueado['errors'], 'A segunda gravação espera o bloqueio da primeira.');
            $this->assertSame([], $this->auditoria);
            $this->assertSame(
                0,
                (int) $this->pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn(),
                'Nada da transação perdedora pode ficar gravado.'
            );

            $concorrente->commit();
        } finally {
            $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 50');
        }

        $resultado = $this->salvar(new PaymentSettingsService($this->pdo), $this->formulario(['pix_discount' => '12']));

        $this->assertSame([], $resultado['errors']);
        $this->assertSame(5, $resultado['previous']['pix_discount'], 'A primeira configuração concluída é o valor anterior.');
        $this->assertSame(12, $resultado['values']['pix_discount']);
    }

    public function testConcurrentSaveSeesTheCommittedValuesAsPrevious(): void
    {
        $servico = new PaymentSettingsService($this->pdo);
        $this->salvar($servico, $this->formulario(['pix_discount' => '7']));

        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $concorrente = SecondConnection::open();
        $concorrente->beginTransaction();
        $concorrente->query("SELECT name, value FROM settings WHERE name LIKE 'payment\\_%' FOR UPDATE")->fetchAll();

        try {
            $bloqueado = $this->salvar($servico, $this->formulario(['pix_discount' => '11']));

            $this->assertSame([PaymentSettingsService::SAVE_ERROR], $bloqueado['errors'], 'A leitura bloqueada serializa as duas gravações.');

            $concorrente->exec("UPDATE settings SET value = '9' WHERE name = 'payment_pix_discount_percent'");
            $concorrente->commit();
        } finally {
            $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 50');
        }

        $resultado = $this->salvar($servico, $this->formulario(['pix_discount' => '11']));

        $this->assertSame(9, $resultado['previous']['pix_discount'], 'O anterior é o valor deixado pela transação concorrente.');
        $this->assertSame(11, $resultado['values']['pix_discount']);
        $this->assertSame(['Pagamentos: Percentual do Pix: 9% → 11%'], $this->auditoria);
    }

    public function testAuditRecordsListPreviousAndNewValues(): void
    {
        $servico = new PaymentSettingsService($this->pdo);
        $anterior = $servico->settings();

        $resultado = $this->salvar($servico, $this->formulario([
            'pix_discount' => '10',
            'max_installments' => '6',
            'min_installment' => '50,00',
            'stack_pix_coupon' => '0',
        ]));

        $descricao = implode(' ', $servico->changeRecords($anterior, $resultado['values']));

        $this->assertStringContainsString('Percentual do Pix: 5% → 10%', $descricao);
        $this->assertStringContainsString('Máximo de parcelas: 3x → 6x', $descricao);
        $this->assertStringContainsString('Parcela mínima: R$ 30,00 → R$ 50,00', $descricao);
        $this->assertStringContainsString('Acumular Pix com cupom: ligado → desligado', $descricao);
        $this->assertStringNotContainsString('Desconto no Pix', $descricao, 'Campo igual não entra na auditoria.');
    }
}

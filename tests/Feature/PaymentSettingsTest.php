<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\PaymentSettingsService;
use Tests\Support\RejectingPdo;
use Tests\Support\TestCase;

/**
 * Condições comerciais de pagamento: padrões de instalação nova, persistência
 * tipada, validação integral antes de gravar e gravação atômica.
 */
final class PaymentSettingsTest extends TestCase
{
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

        $resultado = $servico->save([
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

        $resultado = $servico->save([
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
    }

    public function testBooleansAreStrictlyValidated(): void
    {
        $servico = new PaymentSettingsService($this->pdo);

        $resultado = $servico->save($this->formulario([
            'pix_enabled' => 'sim',
            'card_enabled' => '1.0',
        ]));

        $this->assertNotEmpty($resultado['errors']);
        $this->assertStringContainsString('Desconto no Pix: envie 1 para ligar ou 0 para desligar.', implode(' ', $resultado['errors']));
        $this->assertStringContainsString('Cartão de crédito: envie 1 para ligar ou 0 para desligar.', implode(' ', $resultado['errors']));

        // Campo ausente também não vira "desligado" por omissão.
        $semCampo = $this->formulario();
        unset($semCampo['stack_pix_coupon']);

        $this->assertNotEmpty($servico->save($semCampo)['errors']);
    }

    public function testUnexpectedArraysAreRejected(): void
    {
        $servico = new PaymentSettingsService($this->pdo);

        $resultado = $servico->save($this->formulario([
            'pix_discount' => ['5'],
            'min_installment' => ['30,00'],
        ]));

        $this->assertCount(2, $resultado['errors']);
        $this->assertSame(PaymentSettingsService::DEFAULTS, $servico->settings());
    }

    public function testAtLeastOneModalityMustStayEnabled(): void
    {
        $servico = new PaymentSettingsService($this->pdo);

        $resultado = $servico->save($this->formulario([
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

        $resultado = $servico->save($this->formulario(['pix_discount' => '12']));

        $this->assertSame(
            ['Não foi possível salvar as condições de pagamento. Tente de novo em instantes.'],
            $resultado['errors']
        );

        PaymentSettingsService::forget();

        $this->assertSame(
            PaymentSettingsService::DEFAULTS,
            (new PaymentSettingsService($this->pdo))->settings(),
            'A gravação recusada não pode deixar nenhuma chave pela metade.'
        );
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn());
    }

    public function testDescriptionListsPreviousAndNewValues(): void
    {
        $servico = new PaymentSettingsService($this->pdo);
        $anterior = $servico->settings();

        $resultado = $servico->save($this->formulario([
            'pix_discount' => '10',
            'max_installments' => '6',
            'min_installment' => '50,00',
            'stack_pix_coupon' => '0',
        ]));

        $descricao = $servico->describeChanges($anterior, $resultado['values']);

        $this->assertStringContainsString('Percentual do Pix: 5% → 10%', $descricao);
        $this->assertStringContainsString('Máximo de parcelas: 3x → 6x', $descricao);
        $this->assertStringContainsString('Parcela mínima: R$ 30,00 → R$ 50,00', $descricao);
        $this->assertStringContainsString('Acumular Pix com cupom: ligado → desligado', $descricao);
        $this->assertStringNotContainsString('Desconto no Pix', $descricao, 'Campo igual não entra na auditoria.');
    }
}

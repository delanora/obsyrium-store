<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CouponService;
use App\Services\OrderService;
use App\Support\Price;
use Tests\Support\Fixtures;
use Tests\Support\TestCase;

/**
 * Regras do cupom: porcentagem, valor fixo, mínimo, janela, limite de usos,
 * primeira compra e o cadastro do painel.
 *
 * O desconto é sempre sobre o subtotal das peças, nunca sobre o frete, e o
 * pedido guarda a cópia do código e do valor do desconto.
 */
final class CouponRulesTest extends TestCase
{
    public function testPercentAndFixedDiscountsAreCalculatedOverTheSubtotal(): void
    {
        $servico = $this->service();

        $servico->create(['code' => 'DEZ', 'kind' => 'percent', 'value' => '10']);
        $servico->create(['code' => 'VINTE', 'kind' => 'fixed', 'value' => '20,00']);

        $percentual = $servico->evaluate('DEZ', 1, 9900);
        $fixo = $servico->evaluate('VINTE', 1, 9900);

        $this->assertSame(990, $percentual['discount_cents']);
        $this->assertSame(2000, $fixo['discount_cents']);
        $this->assertSame(1500, $servico->evaluate('VINTE', 1, 1500)['discount_cents'], 'Fixo não passa do subtotal.');
    }

    public function testCodeIsCaseInsensitive(): void
    {
        $servico = $this->service();

        $servico->create(['code' => 'dez-off', 'kind' => 'percent', 'value' => '10']);

        $this->assertNotNull($servico->findByCode('DEZ-OFF'));
        $this->assertSame(990, $servico->evaluate(' dez-off ', 1, 9900)['discount_cents']);
    }

    public function testMinimumSubtotalIsEnforced(): void
    {
        $servico = $this->service();

        $servico->create([
            'code' => 'ACIMA200',
            'kind' => 'fixed',
            'value' => '20',
            'min_subtotal' => '200',
        ]);

        $recusado = $servico->evaluate('ACIMA200', 1, 19999);

        $this->assertSame('Este cupom vale em compras a partir de R$ 200,00.', $recusado['error']);
        $this->assertSame(2000, $servico->evaluate('ACIMA200', 1, 20000)['discount_cents']);
    }

    public function testWindowAndStatusAreEnforced(): void
    {
        $servico = $this->service();

        $servico->create([
            'code' => 'FUTURO',
            'kind' => 'percent',
            'value' => '10',
            'starts_at' => date('Y-m-d', strtotime('+2 days')),
        ]);

        $servico->create([
            'code' => 'PASSADO',
            'kind' => 'percent',
            'value' => '10',
            'ends_at' => date('Y-m-d', strtotime('-2 days')),
        ]);

        $servico->create(['code' => 'DESLIGADO', 'kind' => 'percent', 'value' => '10']);
        $desligado = $servico->findByCode('DESLIGADO');
        $servico->setActive((int) $desligado['id'], false);

        $this->assertSame('Este cupom ainda não está valendo.', $servico->evaluate('FUTURO', 1, 9900)['error']);
        $this->assertSame('Este cupom expirou.', $servico->evaluate('PASSADO', 1, 9900)['error']);
        $this->assertSame('Este cupom não está mais ativo.', $servico->evaluate('DESLIGADO', 1, 9900)['error']);
    }

    public function testUnknownCodeAndEmptyCodeHaveTheirOwnMessages(): void
    {
        $servico = $this->service();

        $this->assertSame('Informe o código do cupom.', $servico->evaluate('  ', 1, 9900)['error']);
        $this->assertSame('Cupom não encontrado. Confira o código.', $servico->evaluate('NADA', 1, 9900)['error']);
    }

    public function testMaxUsesIsCountedFromRealRedemptions(): void
    {
        $servico = $this->service();
        $servico->create(['code' => 'UMAVEZ', 'kind' => 'percent', 'value' => '10', 'max_uses' => '1']);

        [$usuario, $endereco] = $this->scenario();

        $pedido = (new OrderService($this->pdo))->place($usuario, $endereco, '', 'UMAVEZ');

        $this->assertArrayHasKey('number', $pedido, (string) ($pedido['error'] ?? ''));
        $this->assertSame(1, $servico->uses((int) $servico->findByCode('UMAVEZ')['id']));

        $segundo = $this->scenario('outro@obsyrium.test', '11144477735');

        $recusado = (new OrderService($this->pdo))->place($segundo[0], $segundo[1], '', 'UMAVEZ');

        $this->assertSame('Este cupom já foi usado o número máximo de vezes.', $recusado['error']);
    }

    public function testFirstOrderOnlyRefusesSomeoneWithAPastOrder(): void
    {
        $servico = $this->service();
        $servico->create(['code' => 'PRIMEIRA', 'kind' => 'percent', 'value' => '15', 'first_order_only' => '1']);

        [$usuario, $endereco] = $this->scenario();

        $this->assertSame(1485, $servico->evaluate('PRIMEIRA', $usuario, 9900)['discount_cents']);

        (new OrderService($this->pdo))->place($usuario, $endereco, '');

        $this->assertSame(
            'Este cupom é só para a primeira compra.',
            $servico->evaluate('PRIMEIRA', $usuario, 9900)['error']
        );
    }

    public function testCreateRejectsInvalidCoupons(): void
    {
        $servico = $this->service();

        $this->assertSame(
            ['O código precisa ter entre 3 e 40 caracteres.'],
            $servico->create(['code' => 'AB', 'kind' => 'percent', 'value' => '10'])['errors']
        );

        $this->assertSame(
            ['O código aceita só letras, números e hífen.'],
            $servico->create(['code' => 'DEZ POR CENTO', 'kind' => 'percent', 'value' => '10'])['errors']
        );

        $this->assertSame(
            ['A porcentagem precisa ficar entre 1% e 90%.'],
            $servico->create(['code' => 'MUITO', 'kind' => 'percent', 'value' => '95'])['errors']
        );

        $this->assertSame(
            ['O desconto fixo precisa ser de pelo menos R$ 1,00.'],
            $servico->create(['code' => 'CENTAVO', 'kind' => 'fixed', 'value' => '0,50'])['errors']
        );

        $this->assertSame(
            ['A data de fim precisa ser depois da de início.'],
            $servico->create([
                'code' => 'DATAS',
                'kind' => 'percent',
                'value' => '10',
                'starts_at' => '2026-05-10',
                'ends_at' => '2026-05-01',
            ])['errors']
        );

        $servico->create(['code' => 'REPETIDO', 'kind' => 'percent', 'value' => '10']);

        $this->assertSame(
            ['Já existe um cupom com este código.'],
            $servico->create(['code' => 'repetido', 'kind' => 'percent', 'value' => '20'])['errors']
        );
    }

    public function testCreatedCouponComesBackHydrated(): void
    {
        $servico = $this->service();
        $resultado = $servico->create([
            'code' => 'aniversario',
            'kind' => 'fixed',
            'value' => '25',
            'min_subtotal' => '100',
            'max_uses' => '50',
        ]);

        $cupom = $servico->findById($resultado['id']);

        $this->assertIsArray($cupom);
        $this->assertSame('ANIVERSARIO', $cupom['code']);
        $this->assertSame('R$ 25,00', $cupom['value_label']);
        $this->assertSame('R$ 100,00', $cupom['min_subtotal']);
        $this->assertSame(50, $cupom['max_uses']);
        $this->assertTrue($cupom['is_active']);
        $this->assertFalse($cupom['first_order_only']);
    }

    public function testPercentRoundingAndFixedCeilingFollowTheBusinessRule(): void
    {
        $servico = $this->service();

        $servico->create(['code' => 'QUINZE', 'kind' => 'percent', 'value' => '15']);
        $servico->create(['code' => 'GRANDE', 'kind' => 'fixed', 'value' => '500']);

        // intdiv: 15% de R$ 99,99 é R$ 14,9985, truncado em R$ 14,99.
        $this->assertSame(1499, $servico->evaluate('QUINZE', 1, 9999)['discount_cents']);

        // O fixo para no subtotal e o desconto nunca abate o frete.
        $this->assertSame(1500, $servico->evaluate('GRANDE', 1, 1500)['discount_cents']);
        $this->assertSame(700, Price::total(1500, 1500, 700));
        $this->assertSame(8899, Price::total(9999, 1499, 399));
    }

    private function service(): CouponService
    {
        return new CouponService($this->pdo);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function scenario(string $email = 'cliente@obsyrium.test', string $cpf = '52998224725'): array
    {
        $usuario = Fixtures::user($this->pdo, $email, true, $cpf);
        $endereco = Fixtures::address($this->pdo, $usuario);
        $variantId = Fixtures::product($this->pdo, 20, 9900, true, (string) $usuario)['variant_id'];

        Fixtures::cartItem($this->pdo, $usuario, $variantId, 1);

        return [$usuario, $endereco];
    }
}

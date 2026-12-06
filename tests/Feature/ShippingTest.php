<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\ShippingService;
use RuntimeException;
use Tests\Support\TestCase;

final class ShippingTest extends TestCase
{
    private ShippingService $frete;

    protected function setUp(): void
    {
        parent::setUp();

        $this->frete = new ShippingService($this->pdo);
    }

    public function testStateTableGivesPriceAndDeadline(): void
    {
        $this->taxa('SP', 2500, 3, 7);

        $opcoes = $this->frete->optionsFor('SP', 10000);

        $this->assertCount(1, $opcoes);

        $entrega = $opcoes[0];

        $this->assertSame('entrega', $entrega['key']);
        $this->assertSame('Entrega · SP', $entrega['label']);
        $this->assertSame(2500, $entrega['price_cents']);
        $this->assertSame('R$ 25,00', $entrega['price_label']);
        $this->assertSame('3 a 7 dias úteis', $entrega['days']);
    }

    public function testStateWithoutRateIsFreeWithDeadlineToAgree(): void
    {
        $opcoes = $this->frete->optionsFor('AC', 5000);

        $this->assertCount(1, $opcoes);
        $this->assertSame(0, $opcoes[0]['price_cents']);
        $this->assertSame('Grátis', $opcoes[0]['price_label']);
        $this->assertSame('Prazo a combinar', $opcoes[0]['days']);
    }

    public function testFreeShippingStartsAtConfiguredAmount(): void
    {
        $this->taxa('SP', 2500, 2, 4);
        $this->configuracao('shipping_free_from_cents', '15000');

        $abaixo = $this->frete->optionsFor('SP', 14999);

        $this->assertSame(2500, $abaixo[0]['price_cents']);

        $atingiu = $this->frete->optionsFor('SP', 15000);

        $this->assertSame(0, $atingiu[0]['price_cents']);
        $this->assertSame('Grátis', $atingiu[0]['price_label']);
        $this->assertSame('Frete grátis a partir de R$ 150,00.', $atingiu[0]['note']);
    }

    public function testCepUsesTheStateAndFallsBackToTheInformedOne(): void
    {
        $this->taxa('SP', 1800, 1, 3);
        $this->taxa('RJ', 2600, 2, 6);

        $porCep = $this->frete->optionsForCep('01001-000', 10000);

        $this->assertSame('Entrega · SP', $porCep[0]['label']);
        $this->assertSame(1800, $porCep[0]['price_cents']);

        $porEstado = $this->frete->optionsForCep('00000000', 10000, [], 'RJ');

        $this->assertSame('Entrega · RJ', $porEstado[0]['label']);
        $this->assertSame(2600, $porEstado[0]['price_cents']);

        $this->assertSame([], $this->frete->optionsForCep('00000000', 10000, [], 'XX'));
    }

    public function testPickupComesAsASecondOptionWhenEnabled(): void
    {
        $this->taxa('SP', 2000, 3, 5);
        $this->configuracao('shipping_pickup_enabled', '1');
        $this->configuracao('shipping_pickup_text', 'Retirada na loja, combinada pelo WhatsApp.');

        $opcoes = $this->frete->optionsFor('SP', 10000);

        $this->assertCount(2, $opcoes);
        $this->assertSame('retirada', $opcoes[1]['key']);
        $this->assertSame('Retirada na loja', $opcoes[1]['label']);
        $this->assertSame(0, $opcoes[1]['price_cents']);
        $this->assertSame('Combinada com a loja', $opcoes[1]['days']);
        $this->assertSame('Retirada na loja, combinada pelo WhatsApp.', $opcoes[1]['note']);
    }

    public function testMelhorEnvioWithoutConnectionFallsBackToTheStateTable(): void
    {
        $this->taxa('SP', 1900, 2, 5);
        $this->configuracao('shipping_mode', 'melhorenvio');
        $this->configuracao('shipping_origin_postal_code', '88343722');

        $opcoes = $this->frete->optionsForCep('01001000', 12000);

        $this->assertCount(1, $opcoes);
        $this->assertSame('entrega', $opcoes[0]['key']);
        $this->assertSame(1900, $opcoes[0]['price_cents']);
    }

    public function testOptionForCepOnlyReturnsAnExistingKey(): void
    {
        $this->taxa('SP', 2200, 1, 2);

        $entrega = $this->frete->optionForCep('01001000', 'entrega', 10000);

        $this->assertNotNull($entrega);
        $this->assertSame(2200, $entrega['price_cents']);
        $this->assertNull($this->frete->optionForCep('01001000', 'retirada', 10000));
        $this->assertNull($this->frete->optionForCep('01001000', 'inexistente', 10000));
    }

    public function testWeightUsesItemsOrTheMinimumPackage(): void
    {
        $this->assertSame(500, $this->frete->weightForItems([
            ['weight_grams' => 250, 'quantity' => 2],
        ]));

        $this->assertSame(300, $this->frete->weightForItems([]));
        $this->assertSame(300, $this->frete->weightForItems([
            ['weight_grams' => 0, 'quantity' => 3],
        ]));
    }

    public function testQuoteForCheckoutKeepsTheChosenOptionAndTheExpiry(): void
    {
        $this->taxa('SP', 2500, 3, 7);

        $cotacao = $this->frete->quoteForCheckout('01001000', 10000, [], 'SP');

        $this->assertCount(1, $cotacao['options']);
        $this->assertSame('entrega', $cotacao['option']['key']);
        $this->assertSame(2500, $cotacao['option']['price_cents']);
        $this->assertGreaterThan(time() + 21000, $cotacao['expires_at']);

        $this->assertNull(
            $this->frete->quoteForCheckout('01001000', 10000, [], 'SP', 'retirada')['option'],
            'Modalidade inexistente não pode virar outra opção.'
        );
    }

    public function testQuoteSignatureFollowsTheShippingConfiguration(): void
    {
        $this->taxa('SP', 2500, 3, 7);

        $assinatura = $this->frete->quoteSignature('01001000', 'SP');

        $this->assertSame($assinatura, $this->frete->quoteSignature('01001-000'));

        $this->taxa('SP', 3100, 3, 7);

        $maisCara = $this->frete->quoteSignature('01001000', 'SP');

        $this->assertNotSame($assinatura, $maisCara);

        $this->configuracao('shipping_free_from_cents', '15000');

        $this->assertNotSame($maisCara, $this->frete->quoteSignature('01001000', 'SP'));
    }

    public function testRevalidatedOptionUsesOnlyTheLocalTableAndSettings(): void
    {
        $this->taxa('SP', 2500, 3, 7);
        $this->configuracao('shipping_pickup_enabled', '1');

        $cotacao = $this->frete->quoteForCheckout('01001000', 10000, [], 'SP');

        $this->taxa('SP', 3100, 2, 4);

        $entrega = $this->frete->revalidatedOption('01001000', 'SP', 10000, $cotacao['option']);

        $this->assertNotNull($entrega);
        $this->assertSame(3100, $entrega['price_cents'], 'A tabela de agora é a que vale no fechamento.');

        $retirada = $this->frete->revalidatedOption('01001000', 'SP', 10000, ['key' => 'retirada']);

        $this->assertNotNull($retirada);
        $this->assertSame(0, $retirada['price_cents']);

        $this->configuracao('shipping_pickup_enabled', '0');

        $this->assertNull($this->frete->revalidatedOption('01001000', 'SP', 10000, ['key' => 'retirada']));
        $this->assertNull($this->frete->revalidatedOption('01001000', 'SP', 10000, ['key' => '']));
    }

    public function testQuoteRefusesToRunInsideATransaction(): void
    {
        $this->taxa('SP', 2500, 3, 7);
        $this->pdo->beginTransaction();

        try {
            $this->frete->optionsForCep('01001000', 10000);
            $this->fail('Cotar com transação aberta deveria falhar.');
        } catch (RuntimeException $erro) {
            $this->assertStringContainsString('dentro de uma transação', $erro->getMessage());
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testQuoteOptionsAndSignatureShareTheSameConfigurationSnapshot(): void
    {
        $this->taxa('SP', 2500, 3, 7);

        $contexto = $this->frete->quoteContext('01001000', 'SP');

        // A loja reajustou a tabela no meio da preparação da cotação.
        $this->taxa('SP', 3900, 2, 4);

        $opcoes = $this->frete->optionsFromContext($contexto, '01001000', 10000);

        $this->assertSame(2500, $opcoes[0]['price_cents'], 'As opções saem do retrato lido no começo.');
        $this->assertNotSame(
            ShippingService::quoteSignatureFor($contexto),
            $this->frete->quoteSignature('01001000', 'SP'),
            'A cotação antiga não pode ser aceita com a configuração nova.'
        );

        $agora = $this->frete->quoteContext('01001000', 'SP');
        $revalidada = $this->frete->revalidatedOptionFrom($agora, 10000, $opcoes[0]);

        $this->assertNotNull($revalidada);
        $this->assertSame(3900, $revalidada['price_cents'], 'O fechamento usa a tabela de agora.');
    }

    public function testQuoteSignatureFollowsTheOAuthAuthorization(): void
    {
        $this->taxa('SP', 2500, 3, 7);

        $antes = $this->frete->quoteSignature('01001000', 'SP');

        $this->configuracao('shipping_melhorenvio_authorization', 'autorizacao-nova');

        $this->assertNotSame($antes, $this->frete->quoteSignature('01001000', 'SP'));
    }

    private function taxa(string $estado, int $preco, int $minimo, int $maximo): void
    {
        $consulta = $this->pdo->prepare(
            'INSERT INTO shipping_rates (state, price_cents, min_days, max_days)
             VALUES (:estado, :preco, :minimo, :maximo)
             ON DUPLICATE KEY UPDATE price_cents = :preco2, min_days = :minimo2, max_days = :maximo2'
        );

        $consulta->execute([
            ':estado' => $estado,
            ':preco' => $preco,
            ':minimo' => $minimo,
            ':maximo' => $maximo,
            ':preco2' => $preco,
            ':minimo2' => $minimo,
            ':maximo2' => $maximo,
        ]);
    }

    private function configuracao(string $nome, string $valor): void
    {
        $consulta = $this->pdo->prepare(
            'INSERT INTO settings (name, value) VALUES (:nome, :valor)
             ON DUPLICATE KEY UPDATE value = :novo'
        );

        $consulta->execute([':nome' => $nome, ':valor' => $valor, ':novo' => $valor]);
    }
}

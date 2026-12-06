<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\MelhorEnvioService;
use App\Support\Crypto;
use Tests\Support\TestCase;
use Tests\Support\WaitsForPort;

/**
 * OAuth e cotação do Melhor Envio contra uma API local que imita a oficial.
 *
 * Nenhuma chamada sai da máquina: `tests/Support/melhor-envio-server.php`
 * responde à troca do código, à renovação do token, à verificação das
 * credenciais e ao cálculo do frete. O serviço recebe o endereço dessa API no
 * construtor, que em produção fica nulo e aponta para o Melhor Envio de verdade.
 */
final class MelhorEnvioServiceTest extends TestCase
{
    use WaitsForPort;

    private const REDIRECT = 'https://loja.obsyrium.test/admin/frete/melhor-envio/callback';

    /** @var resource|null */
    private $apiProcess = null;

    private string $apiBase = '';

    private string $apiLog = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->startApi();
    }

    protected function tearDown(): void
    {
        $this->stopApi();

        if ($this->apiLog !== '' && is_file($this->apiLog)) {
            @unlink($this->apiLog);
        }

        $this->apiLog = '';

        parent::tearDown();
    }

    public function testAuthorizeUrlRefusesWithoutApplicationCredentials(): void
    {
        $servico = new MelhorEnvioService($this->pdo);

        $this->assertNull($servico->authorizeUrl([], self::REDIRECT, 'estado'));
        $this->assertStringContainsString('Preencha o Client ID e o Client Secret', $servico->lastError());
    }

    public function testAuthorizeUrlCarriesScopeStateAndRedirect(): void
    {
        $url = (new MelhorEnvioService($this->pdo))
            ->authorizeUrl($this->config(), self::REDIRECT, 'estado-123');

        $this->assertNotNull($url);

        $partes = parse_url($url);

        $this->assertIsArray($partes);
        $this->assertSame('melhorenvio.com.br', $partes['host'] ?? '');
        $this->assertSame('/oauth/authorize', $partes['path'] ?? '');

        parse_str((string) ($partes['query'] ?? ''), $consulta);

        $this->assertSame('123', $consulta['client_id']);
        $this->assertSame(self::REDIRECT, $consulta['redirect_uri']);
        $this->assertSame('code', $consulta['response_type']);
        $this->assertSame('shipping-calculate', $consulta['scope']);
        $this->assertSame('estado-123', $consulta['state']);
    }

    public function testSandboxUsesTheSandboxHost(): void
    {
        $url = (new MelhorEnvioService($this->pdo))
            ->authorizeUrl($this->config(['melhorenvio_sandbox' => true]), self::REDIRECT, 'estado');

        $this->assertNotNull($url);
        $this->assertSame('sandbox.melhorenvio.com.br', parse_url($url, PHP_URL_HOST));
    }

    public function testExchangeCodeStoresEncryptedTokens(): void
    {
        $servico = $this->local();

        $this->assertTrue($servico->exchangeCode($this->config(), 'codigo-bom', self::REDIRECT));
        $this->assertSame('', $servico->lastError());
        $this->assertTrue($servico->hasToken());
        $this->assertGreaterThan(time(), $servico->expiresAt());
        $this->assertSame('acesso-1', $servico->token($this->config()));

        $bruto = (string) $this->pdo
            ->query("SELECT value FROM settings WHERE name = 'shipping_melhorenvio_access_token'")
            ->fetchColumn();

        $this->assertNotSame('acesso-1', $bruto, 'O token precisa ficar cifrado no banco.');
    }

    public function testExchangeCodeReportsRefusedCredentials(): void
    {
        $servico = $this->local();

        $this->assertFalse($servico->exchangeCode($this->config(), 'credencial-recusada', self::REDIRECT));
        $this->assertStringContainsString('recusou as credenciais', $servico->lastError());
        $this->assertFalse($servico->hasToken());
    }

    public function testExchangeCodeExplainsThatTheCodeIsSingleUse(): void
    {
        $servico = $this->local();

        $this->assertFalse($servico->exchangeCode($this->config(), 'codigo-velho', self::REDIRECT));
        $this->assertStringContainsString('uma vez só', $servico->lastError());
    }

    public function testVerifyCredentialsAcceptsValidApplication(): void
    {
        $this->assertNull($this->local()->verifyCredentials($this->config()));
    }

    public function testVerifyCredentialsReportsRefusedApplication(): void
    {
        $erro = $this->local()->verifyCredentials($this->config(['melhorenvio_client_secret' => 'segredo-errado']));

        $this->assertNotNull($erro);
        $this->assertStringContainsString('recusou as credenciais', $erro);
    }

    public function testVerifyCredentialsRequiresBothFields(): void
    {
        $erro = $this->local()->verifyCredentials($this->config(['melhorenvio_client_id' => '']));

        $this->assertSame('Preencha o Client ID e o Client Secret antes de testar.', $erro);
    }

    public function testTokenWithoutConnectionExplainsWhatToDo(): void
    {
        $servico = $this->local();

        $this->assertNull($servico->token($this->config()));
        $this->assertStringContainsString('Conecte a conta do Melhor Envio', $servico->lastError());
    }

    public function testExpiredTokenIsRenewedWithTheRefreshToken(): void
    {
        $this->tokens('', 'renovacao-boa', 0);

        $servico = $this->local();

        $this->assertSame('acesso-renovado', $servico->token($this->config()));
        $this->assertTrue($servico->hasToken());
        $this->assertGreaterThan(time(), $servico->expiresAt());
    }

    public function testRefusedRefreshTokenAsksToConnectAgain(): void
    {
        $this->tokens('', 'renovacao-ruim', 0);

        $servico = $this->local();

        $this->assertNull($servico->token($this->config()));
        $this->assertStringContainsString('A conexão com o Melhor Envio expirou', $servico->lastError());
    }

    public function testQuoteParsesCarriersAndSkipsInvalidRows(): void
    {
        $this->tokens('acesso-1', 'renovacao-1', time() + 3600);

        $cotacoes = $this->local()->quote(
            $this->config(),
            '01001000',
            [MelhorEnvioService::productLine([
                'id' => 10,
                'weight_grams' => 300,
                'price_cents' => 9900,
                'quantity' => 1,
            ], 300)],
            9900
        );

        $this->assertCount(2, $cotacoes);

        $this->assertSame('me-1', $cotacoes[0]['code']);
        $this->assertSame('PAC', $cotacoes[0]['name']);
        $this->assertSame('Correios', $cotacoes[0]['company']);
        $this->assertSame(2590, $cotacoes[0]['price_cents']);
        $this->assertSame(5, $cotacoes[0]['days']);

        $this->assertSame('me-2', $cotacoes[1]['code']);
        $this->assertSame('SEDEX', $cotacoes[1]['name']);
        $this->assertSame(4000, $cotacoes[1]['price_cents']);
        $this->assertSame(2, $cotacoes[1]['days']);
    }

    public function testQuoteIsServedFromTheCacheAfterTheApiGoesAway(): void
    {
        $this->tokens('acesso-1', 'renovacao-1', time() + 3600);

        $produto = MelhorEnvioService::productLine(['id' => 11, 'weight_grams' => 300], 300);

        $primeira = $this->local()->quote($this->config(), '01001000', [$produto], 9900);

        $this->stopApi();

        $segunda = $this->local()->quote($this->config(), '01001000', [$produto], 9900);

        $this->assertSame($primeira, $segunda);
        $this->assertCount(2, $segunda);
    }

    public function testCachedQuoteKeepsTheOriginalExpiry(): void
    {
        $this->tokens('acesso-1', 'renovacao-1', time() + 3600);

        $produto = MelhorEnvioService::productLine(['id' => 12, 'weight_grams' => 300], 300);

        $primeira = $this->local();
        $cotacoes = $primeira->quote($this->config(), '01001000', [$produto], 9900);

        $this->assertGreaterThan(time() + 21000, $primeira->quoteExpiresAt());

        $this->pdo->exec('UPDATE shipping_quotes SET expires_at = DATE_ADD(NOW(), INTERVAL 600 SECOND)');

        $segunda = $this->local();

        $this->assertSame($cotacoes, $segunda->quote($this->config(), '01001000', [$produto], 9900));
        $this->assertGreaterThan(time() + 300, $segunda->quoteExpiresAt());
        $this->assertLessThan(time() + 1000, $segunda->quoteExpiresAt(), 'O cache não pode esticar a validade da cotação.');
    }

    public function testCacheSeparatesSandboxFromProductionAndAccounts(): void
    {
        $this->tokens('acesso-1', 'renovacao-1', time() + 3600);

        $produto = MelhorEnvioService::productLine(['id' => 13, 'weight_grams' => 300], 300);

        $this->local()->quote($this->config(), '01001000', [$produto], 9900);
        $this->local()->quote($this->config(['melhorenvio_sandbox' => true]), '01001000', [$produto], 9900);
        $this->local()->quote($this->config(['melhorenvio_client_id' => '999']), '01001000', [$produto], 9900);

        $this->assertSame(3, (int) $this->pdo->query('SELECT COUNT(*) FROM shipping_quotes')->fetchColumn());
    }

    public function testQuoteRejectsInvalidOriginDestinationAndEmptyCart(): void
    {
        $servico = $this->local();
        $produto = MelhorEnvioService::productLine([], 300);

        $this->assertSame([], $servico->quote($this->config(['origin_postal_code' => '123']), '01001000', [$produto], 9900));
        $this->assertStringContainsString('CEP de origem', $servico->lastError());

        $this->assertSame([], $servico->quote($this->config(), '123', [$produto], 9900));
        $this->assertSame('CEP de destino inválido.', $servico->lastError());

        $this->assertSame([], $servico->quote($this->config(), '01001000', [], 9900));
        $this->assertSame('Nenhum produto para cotar.', $servico->lastError());
    }

    public function testQuoteWithoutConnectionFallsBackWithAClearMessage(): void
    {
        $servico = $this->local();

        $this->assertSame([], $servico->quote($this->config(), '01001000', [MelhorEnvioService::productLine([], 300)], 9900));
        $this->assertStringContainsString('Conecte a conta do Melhor Envio', $servico->lastError());
    }

    public function testDisconnectForgetsTheStoredTokens(): void
    {
        $this->tokens('acesso-1', 'renovacao-1', time() + 3600);

        $servico = $this->local();

        $this->assertTrue($servico->hasToken());

        $servico->disconnect();

        $this->assertFalse($servico->hasToken());
        $this->assertSame(0, $servico->expiresAt());
        $this->assertSame('', $servico->authorizationId(), 'Desconectar apaga a autorização em uso.');
    }

    public function testNewAuthorizationInvalidatesCachedQuotesEvenWithTheSameClientId(): void
    {
        $this->tokens('acesso-1', 'renovacao-1', time() + 3600);

        $produto = MelhorEnvioService::productLine(['id' => 14, 'weight_grams' => 300], 300);

        $this->local()->quote($this->config(), '01001000', [$produto], 9900);

        $antes = $this->local()->authorizationId();

        $this->assertNotSame('', $antes, 'A cotação precisa guardar a autorização em uso.');

        // A conta foi conectada de novo: mesmo Client ID, outra autorização.
        $this->assertTrue($this->local()->exchangeCode($this->config(), 'codigo-bom', self::REDIRECT));

        $this->assertNotSame($antes, $this->local()->authorizationId());

        $this->local()->quote($this->config(), '01001000', [$produto], 9900);

        $this->assertSame(
            2,
            (int) $this->pdo->query('SELECT COUNT(*) FROM shipping_quotes')->fetchColumn(),
            'A cotação feita antes da nova autorização não pode ser servida.'
        );
    }

    public function testTokenRefreshKeepsTheAuthorizationAndItsCachedQuotes(): void
    {
        $this->tokens('acesso-1', 'renovacao-boa', time() + 3600);

        $produto = MelhorEnvioService::productLine(['id' => 15, 'weight_grams' => 300], 300);

        $primeira = $this->local()->quote($this->config(), '01001000', [$produto], 9900);

        // O access token venceu: a renovação normal troca só os tokens.
        $this->tokens('', 'renovacao-boa', 0);

        $servico = $this->local();

        $this->assertSame('acesso-renovado', $servico->token($this->config()));
        $this->assertSame('autorizacao-1', $servico->authorizationId());

        $this->stopApi();

        $servida = $this->local()->quote($this->config(), '01001000', [$produto], 9900);

        $this->assertSame($primeira, $servida, 'A renovação do token não pode descartar o cache.');
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM shipping_quotes')->fetchColumn());
    }

    public function testProductLineFillsDefaultsAndClampsWeight(): void
    {
        $padrao = MelhorEnvioService::productLine([], 300);

        $this->assertSame('peca', $padrao['id']);
        $this->assertSame(20, $padrao['width']);
        $this->assertSame(10, $padrao['height']);
        $this->assertSame(15, $padrao['length']);
        $this->assertSame(0.3, $padrao['weight']);
        $this->assertSame(1, $padrao['quantity']);

        $leve = MelhorEnvioService::productLine(['weight_grams' => 50], 300);
        $this->assertSame(0.3, $leve['weight']);

        $pesado = MelhorEnvioService::productLine(['weight_grams' => 50000], 300);
        $this->assertSame(30.0, $pesado['weight']);

        $completo = MelhorEnvioService::productLine([
            'id' => 'camiseta',
            'weight_grams' => 1200,
            'price_cents' => 9990,
            'quantity' => 3,
            'width' => 30,
            'height' => 5,
            'length' => 40,
        ], 300);

        $this->assertSame('camiseta', $completo['id']);
        $this->assertSame(1.2, $completo['weight']);
        $this->assertSame(99.9, $completo['insurance_value']);
        $this->assertSame(3, $completo['quantity']);
        $this->assertSame(30, $completo['width']);
        $this->assertSame(5, $completo['height']);
        $this->assertSame(40, $completo['length']);
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function config(array $extra = []): array
    {
        return array_merge([
            'melhorenvio_client_id' => '123',
            'melhorenvio_client_secret' => 'segredo-bom',
            'melhorenvio_email' => 'loja@obsyrium.test',
            'melhorenvio_sandbox' => false,
            'origin_postal_code' => '01001000',
        ], $extra);
    }

    private function local(): MelhorEnvioService
    {
        return new MelhorEnvioService($this->pdo, $this->apiBase);
    }

    private function tokens(
        string $acesso,
        string $renovacao,
        int $expiraEm,
        string $autorizacao = 'autorizacao-1'
    ): void {
        $this->setting(
            'shipping_melhorenvio_access_token',
            $acesso === '' ? '' : Crypto::encrypt($acesso)
        );
        $this->setting(
            'shipping_melhorenvio_refresh_token',
            $renovacao === '' ? '' : Crypto::encrypt($renovacao)
        );
        $this->setting('shipping_melhorenvio_expires_at', (string) $expiraEm);
        $this->setting('shipping_melhorenvio_authorization', $autorizacao);
    }

    private function setting(string $nome, string $valor): void
    {
        $consulta = $this->pdo->prepare(
            'INSERT INTO settings (name, value) VALUES (:nome, :valor)
             ON DUPLICATE KEY UPDATE value = :valor2'
        );

        $consulta->execute([':nome' => $nome, ':valor' => $valor, ':valor2' => $valor]);
    }

    private function startApi(): void
    {
        $raiz = dirname(__DIR__, 2);
        $porta = $this->freePort();

        $this->apiBase = 'http://127.0.0.1:' . $porta;
        $this->apiLog = (string) tempnam(sys_get_temp_dir(), 'obsyrium-melhorenvio-');

        $processo = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $porta, $raiz . '/tests/Support/melhor-envio-server.php'],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $this->apiLog, 'a'],
                2 => ['file', $this->apiLog, 'a'],
            ],
            $tubos,
            $raiz
        );

        if (!is_resource($processo)) {
            $this->fail('Não foi possível subir a API falsa do Melhor Envio.');
        }

        $this->apiProcess = $processo;

        $this->waitForPort($porta, 'Melhor Envio');
    }

    private function stopApi(): void
    {
        if (!is_resource($this->apiProcess)) {
            return;
        }

        proc_terminate($this->apiProcess);
        proc_close($this->apiProcess);

        $this->apiProcess = null;
    }
}

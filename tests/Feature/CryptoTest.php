<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Crypto;
use RuntimeException;
use Tests\Support\TestCase;

/**
 * Cifragem dos dados sensíveis: o CPF e o telefone do cliente e o endereço do
 * pedido passam por aqui, então o ida e volta, a versão de chave e o índice
 * cego precisam de teste próprio.
 */
final class CryptoTest extends TestCase
{
    public function testRoundTripKeepsTheOriginalText(): void
    {
        $texto = 'Felipe Delanora — 529.982.247-25 — ação, coração';

        $cifrado = Crypto::encrypt($texto);

        $this->assertNotSame($texto, $cifrado);
        $this->assertStringStartsWith('v' . Crypto::currentVersion() . ':', $cifrado);
        $this->assertSame($texto, Crypto::decrypt($cifrado));
    }

    public function testEachEncryptionUsesANewNonce(): void
    {
        $primeiro = Crypto::encrypt('mesmo texto');
        $segundo = Crypto::encrypt('mesmo texto');

        $this->assertNotSame($primeiro, $segundo);
        $this->assertSame(Crypto::decrypt($primeiro), Crypto::decrypt($segundo));
    }

    public function testEmptyTextIsAValidPayload(): void
    {
        $this->assertSame('', Crypto::decrypt(Crypto::encrypt('')));
    }

    public function testTamperedPayloadIsRejected(): void
    {
        $cifrado = Crypto::encrypt('segredo do cliente');
        $raw = (string) base64_decode(substr($cifrado, strpos($cifrado, ':') + 1), true);

        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 0xFF);

        $adulterado = 'v' . Crypto::currentVersion() . ':' . base64_encode($raw);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Não foi possível decifrar o dado');

        Crypto::decrypt($adulterado);
    }

    public function testPayloadWithoutVersionIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Dado cifrado sem versão de chave.');

        Crypto::decrypt(base64_encode(random_bytes(40)));
    }

    public function testTruncatedPayloadIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Dado cifrado em formato inválido.');

        Crypto::decrypt('v1:' . base64_encode('curto'));
    }

    public function testUnknownKeyVersionIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Não há chave configurada para a versão v999.');

        Crypto::decrypt('v999:' . base64_encode(random_bytes(40)));
    }

    public function testContextLocksThePayloadToItsField(): void
    {
        $cifrado = Crypto::encrypt('529.982.247-25', 'users.cpf');

        $this->assertSame('529.982.247-25', Crypto::decrypt($cifrado, 'users.cpf'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Não foi possível decifrar o dado');

        Crypto::decrypt($cifrado, 'users.phone');
    }

    public function testPayloadWrittenWithoutContextStillOpensForAContextualRead(): void
    {
        $antigo = Crypto::encrypt('529.982.247-25');

        $this->assertSame('529.982.247-25', Crypto::decrypt($antigo, 'users.cpf'));
    }

    public function testBlindIndexIsDeterministicAndSeparatedByContext(): void
    {
        $primeiro = Crypto::blindIndex('52998224725', 'cpf');
        $segundo = Crypto::blindIndex('52998224725', 'cpf');

        $this->assertSame($primeiro, $segundo);
        $this->assertSame(64, strlen($primeiro));
        $this->assertNotSame($primeiro, Crypto::blindIndex('52998224725', 'telefone'));
        $this->assertNotSame($primeiro, Crypto::blindIndex('52998224726', 'cpf'));
    }

    public function testCpfIndexIgnoresPunctuation(): void
    {
        $this->assertSame(
            Crypto::cpfIndex('529.982.247-25'),
            Crypto::cpfIndex('52998224725')
        );
    }

    public function testDecodeKeyRejectsMalformedValues(): void
    {
        $this->assertNull(Crypto::decodeKey(''));
        $this->assertNull(Crypto::decodeKey('sem-prefixo'));
        $this->assertNull(Crypto::decodeKey('base64:abc'));
        $this->assertNull(Crypto::decodeKey('base64:' . base64_encode(random_bytes(31))));
        $this->assertNull(Crypto::decodeKey('base64:' . base64_encode(random_bytes(33))));
    }

    public function testGenerateKeyProducesAUsableKey(): void
    {
        $chave = Crypto::generateKey();

        $this->assertStringStartsWith('base64:', $chave);
        $this->assertSame(32, strlen((string) Crypto::decodeKey($chave)));
    }
}

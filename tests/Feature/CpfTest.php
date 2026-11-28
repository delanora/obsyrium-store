<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Cpf;
use Tests\Support\TestCase;

/**
 * CPF: a conferência acontece antes de cifrar, então o dígito verificador e a
 * normalização precisam recusar o que é inválido sem depender do banco.
 */
final class CpfTest extends TestCase
{
    public function testKnownValidCpfsPassWithOrWithoutPunctuation(): void
    {
        $this->assertTrue(Cpf::isValid('52998224725'));
        $this->assertTrue(Cpf::isValid('529.982.247-25'));
        $this->assertTrue(Cpf::isValid('111.444.777-35'));
        $this->assertTrue(Cpf::isValid(' 529 982 247 25 '));
    }

    public function testWrongCheckDigitIsRejected(): void
    {
        $this->assertFalse(Cpf::isValid('52998224724'));
        $this->assertFalse(Cpf::isValid('529.982.247-26'));
        $this->assertFalse(Cpf::isValid('11144477736'));
    }

    public function testRepeatedDigitsAndWrongLengthAreRejected(): void
    {
        $this->assertFalse(Cpf::isValid('11111111111'));
        $this->assertFalse(Cpf::isValid('00000000000'));
        $this->assertFalse(Cpf::isValid('5299822472'));
        $this->assertFalse(Cpf::isValid('529982247251'));
        $this->assertFalse(Cpf::isValid(''));
        $this->assertFalse(Cpf::isValid('abcdefghijk'));
    }

    public function testDigitsStripsEverythingElse(): void
    {
        $this->assertSame('52998224725', Cpf::digits('529.982.247-25'));
        $this->assertSame('', Cpf::digits('sem número'));
    }

    public function testFormatOnlyTouchesElevenDigitValues(): void
    {
        $this->assertSame('529.982.247-25', Cpf::format('52998224725'));
        $this->assertSame('529.982.247-25', Cpf::format('529.982.247-25'));
        $this->assertSame('123', Cpf::format('123'));
    }
}

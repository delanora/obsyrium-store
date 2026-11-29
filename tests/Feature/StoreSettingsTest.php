<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\StoreSettingsService;
use Tests\Support\TestCase;

/**
 * Dados da loja: validação de CEP, UF, documento e os campos obrigatórios, mais
 * o que a etiqueta imprime no bloco de remetente.
 */
final class StoreSettingsTest extends TestCase
{
    /**
     * @return array<string, string>
     */
    private function dados(): array
    {
        return [
            'legal_name' => 'Obsyrium Vestuário Ltda',
            'document' => '11.222.333/0001-81',
            'street' => 'Rua do Ateliê',
            'number' => '42',
            'complement' => 'Fundos',
            'district' => 'Vila Madalena',
            'city' => 'São Paulo',
            'state' => 'SP',
            'postal_code' => '05432-000',
            'phone' => '(11) 99999-8888',
        ];
    }

    public function testEmptyStoreIsIncomplete(): void
    {
        $servico = new StoreSettingsService($this->pdo);

        $this->assertFalse($servico->isComplete());
        $this->assertSame([], $servico->senderLines());
    }

    public function testSavePersistsAndMarksTheStoreComplete(): void
    {
        $servico = new StoreSettingsService($this->pdo);
        $resultado = $servico->save($this->dados());

        $this->assertSame([], $resultado['errors']);
        $this->assertTrue($servico->isComplete());

        $config = $servico->settings();

        $this->assertSame('Obsyrium Vestuário Ltda', $config['legal_name']);
        $this->assertSame('11222333000181', $config['document'], 'Documento é guardado só com dígitos.');
        $this->assertSame('05432000', $config['postal_code']);
        $this->assertSame('11999998888', $config['phone'], 'Telefone é guardado só com dígitos.');

        $linhas = $servico->senderLines();

        $this->assertContains('Obsyrium Vestuário Ltda', $linhas);
        $this->assertContains('CNPJ/CPF 11.222.333/0001-81', $linhas);
        $this->assertContains('Rua do Ateliê, 42 — Fundos', $linhas);
        $this->assertContains('Vila Madalena · São Paulo/SP', $linhas);
        $this->assertContains('CEP 05432-000', $linhas);
        $this->assertContains('Tel. 11999998888', $linhas);
    }

    public function testValidationRejectsInvalidCepStateAndDocument(): void
    {
        $servico = new StoreSettingsService($this->pdo);

        $resultado = $servico->save(array_merge($this->dados(), [
            'legal_name' => 'O',
            'document' => '11111111111111',
            'state' => 'XX',
            'postal_code' => '123',
        ]));

        $mensagens = implode(' | ', $resultado['errors']);

        $this->assertStringContainsString('Razão social', $mensagens);
        $this->assertStringContainsString('CPF/CNPJ', $mensagens);
        $this->assertStringContainsString('UF', $mensagens);
        $this->assertStringContainsString('CEP', $mensagens);
        $this->assertFalse($servico->isComplete(), 'Nada pode ter sido gravado.');
        $this->assertSame('', $servico->settings()['legal_name']);
    }

    public function testAcceptsCpfAsDocument(): void
    {
        $servico = new StoreSettingsService($this->pdo);

        $resultado = $servico->save(array_merge($this->dados(), ['document' => '529.982.247-25']));

        $this->assertSame([], $resultado['errors']);
        $this->assertContains('CNPJ/CPF 529.982.247-25', $servico->senderLines());
    }

    public function testBlankDocumentAndPhoneAreAllowed(): void
    {
        $servico = new StoreSettingsService($this->pdo);

        $resultado = $servico->save(array_merge($this->dados(), ['document' => '', 'phone' => '']));

        $this->assertSame([], $resultado['errors']);

        $linhas = $servico->senderLines();

        $this->assertNotContains('CNPJ/CPF ', $linhas);
        $this->assertTrue($servico->isComplete());
    }
}

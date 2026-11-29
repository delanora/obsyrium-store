<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Repositories\AddressRepository;
use App\Repositories\UserRepository;
use App\Services\AccountService;
use Tests\Support\Fixtures;
use Tests\Support\TestCase;

final class AccountTest extends TestCase
{
    private AccountService $conta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->conta = new AccountService(new UserRepository($this->pdo), new AddressRepository($this->pdo));
    }

    public function testProfileUpdatesNameAndNormalizesPhone(): void
    {
        $id = Fixtures::user($this->pdo);

        $erros = $this->conta->saveProfile($id, [
            'name' => 'Ana Souza',
            'phone' => '(11) 98888-7777',
        ]);

        $this->assertSame([], $erros);

        // O telefone só sai decifrado na leitura que pede a ficha completa.
        $usuario = (new UserRepository($this->pdo))->findSensitiveById($id);

        $this->assertSame('Ana Souza', $usuario['name']);
        $this->assertSame('11988887777', $usuario['phone']);

        $this->assertArrayNotHasKey('phone', (new UserRepository($this->pdo))->findById($id));

        $this->assertSame([], $this->conta->saveProfile($id, ['name' => 'Ana Souza', 'phone' => '']));
        $this->assertSame('', (new UserRepository($this->pdo))->findSensitiveById($id)['phone']);
    }

    public function testProfileRejectsShortNameAndInvalidPhone(): void
    {
        $id = Fixtures::user($this->pdo);

        $erros = $this->conta->saveProfile($id, ['name' => 'A', 'phone' => '123']);

        $this->assertArrayHasKey('name', $erros);
        $this->assertArrayHasKey('phone', $erros);
        $this->assertSame('Cliente Teste', (new UserRepository($this->pdo))->findById($id)['name']);

        $this->assertArrayHasKey('phone', $this->conta->saveProfile($id, [
            'name' => 'Cliente Teste',
            'phone' => '123456789012',
        ]));
    }

    public function testEmailChangeNeedsCurrentPasswordAndAUniqueAddress(): void
    {
        $id = Fixtures::user($this->pdo);
        Fixtures::user($this->pdo, 'outro@obsyrium.test', true, '11144477735', 'Outro Cliente');

        $semSenha = $this->conta->changeEmail($id, ['email' => 'novo@obsyrium.test']);
        $this->assertArrayHasKey('email_password', $semSenha);

        $senhaErrada = $this->conta->changeEmail($id, [
            'email' => 'novo@obsyrium.test',
            'email_password' => 'errada',
        ]);
        $this->assertArrayHasKey('email_password', $senhaErrada);

        $repetido = $this->conta->changeEmail($id, [
            'email' => 'outro@obsyrium.test',
            'email_password' => Fixtures::PASSWORD,
        ]);
        $this->assertSame('Este e-mail já está cadastrado.', $repetido['email']);

        $mesmo = $this->conta->changeEmail($id, [
            'email' => 'cliente@obsyrium.test',
            'email_password' => Fixtures::PASSWORD,
        ]);
        $this->assertSame('Este já é o seu e-mail de acesso.', $mesmo['email']);

        $ok = $this->conta->changeEmail($id, [
            'email' => '  NOVO@Obsyrium.Test ',
            'email_password' => Fixtures::PASSWORD,
        ]);

        $this->assertSame([], $ok);
        $this->assertSame('novo@obsyrium.test', (new UserRepository($this->pdo))->findById($id)['email']);
    }

    public function testPasswordChangeChecksCurrentOneAndTheDifference(): void
    {
        $id = Fixtures::user($this->pdo);

        $this->assertArrayHasKey('current_password', $this->conta->changePassword($id, [
            'current_password' => 'errada',
            'password' => 'NovaSenha123',
            'password_confirmation' => 'NovaSenha123',
        ]));

        $curta = $this->conta->changePassword($id, [
            'current_password' => Fixtures::PASSWORD,
            'password' => '123',
            'password_confirmation' => '123',
        ]);
        $this->assertArrayHasKey('password', $curta);

        $igual = $this->conta->changePassword($id, [
            'current_password' => Fixtures::PASSWORD,
            'password' => Fixtures::PASSWORD,
            'password_confirmation' => Fixtures::PASSWORD,
        ]);
        $this->assertArrayHasKey('password', $igual);

        $diferente = $this->conta->changePassword($id, [
            'current_password' => Fixtures::PASSWORD,
            'password' => 'NovaSenha123',
            'password_confirmation' => 'OutraSenha123',
        ]);
        $this->assertArrayHasKey('password_confirmation', $diferente);

        $this->assertSame([], $this->conta->changePassword($id, [
            'current_password' => Fixtures::PASSWORD,
            'password' => 'NovaSenha123',
            'password_confirmation' => 'NovaSenha123',
        ]));

        $hash = (string) $this->pdo->query('SELECT password FROM users WHERE id = ' . $id)->fetchColumn();

        $this->assertTrue(password_verify('NovaSenha123', $hash));
        $this->assertFalse(password_verify(Fixtures::PASSWORD, $hash));
    }

    public function testFirstAddressBecomesDefaultAndTheSecondDoesNot(): void
    {
        $id = Fixtures::user($this->pdo);

        $this->assertSame([], $this->conta->saveAddress($id, $this->endereco()));
        $this->assertSame([], $this->conta->saveAddress($id, $this->endereco('Trabalho', '200', false)));

        $enderecos = $this->conta->addressesFor($id);

        $this->assertCount(2, $enderecos);
        $this->assertTrue((bool) $enderecos[0]['is_default']);
        $this->assertSame('Casa', $enderecos[0]['label']);
        $this->assertFalse((bool) $enderecos[1]['is_default']);
    }

    public function testAddressValidationAndOwnership(): void
    {
        $dono = Fixtures::user($this->pdo);
        $outro = Fixtures::user($this->pdo, 'outro@obsyrium.test', true, '11144477735', 'Outro Cliente');
        $enderecoId = Fixtures::address($this->pdo, $dono);

        $this->assertArrayHasKey('postal_code', $this->conta->saveAddress($dono, $this->endereco('Casa', '1', true, ['postal_code' => '123'])));

        $tentativa = $this->conta->saveAddress($outro, $this->endereco('Invasão', '9', true, ['address_id' => (string) $enderecoId]));

        $this->assertSame('Endereço não encontrado.', $tentativa['address']);
        $this->assertSame('Casa', $this->conta->address($enderecoId, $dono)['label']);
        $this->assertNull($this->conta->address($enderecoId, $outro));
        $this->assertFalse($this->conta->removeAddress($enderecoId, $outro));
        $this->assertNull($this->conta->address($enderecoId, $outro));
    }

    public function testDefaultFlagMovesAndRemovingTheDefaultPromotesAnother(): void
    {
        $id = Fixtures::user($this->pdo);
        $casa = Fixtures::address($this->pdo, $id);
        $this->conta->saveAddress($id, $this->endereco('Trabalho', '200', false));
        $trabalho = (int) $this->conta->addressesFor($id)[1]['id'];

        $this->assertTrue($this->conta->makeDefault($trabalho, $id));

        $enderecos = $this->conta->addressesFor($id);

        $this->assertSame([$trabalho], array_map(
            static fn (array $endereco): int => (int) $endereco['id'],
            array_values(array_filter($enderecos, static fn (array $endereco): bool => (bool) $endereco['is_default']))
        ));

        $this->assertTrue($this->conta->removeAddress($trabalho, $id));

        $restantes = $this->conta->addressesFor($id);

        $this->assertCount(1, $restantes);
        $this->assertSame($casa, (int) $restantes[0]['id']);
        $this->assertTrue((bool) $restantes[0]['is_default']);
    }

    /**
     * @param array<string, string> $sobrescreve
     *
     * @return array<string, string>
     */
    private function endereco(string $label = 'Casa', string $numero = '100', bool $principal = true, array $sobrescreve = []): array
    {
        return $sobrescreve + [
            'label' => $label,
            'recipient' => 'Cliente Teste',
            'postal_code' => '01001000',
            'street' => 'Rua Teste',
            'number' => $numero,
            'complement' => '',
            'district' => 'Centro',
            'city' => 'São Paulo',
            'state' => 'SP',
            'is_default' => $principal ? '1' : '',
        ];
    }
}

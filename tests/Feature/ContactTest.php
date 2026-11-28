<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\ContactService;
use Tests\Support\TestCase;

final class ContactTest extends TestCase
{
    private ContactService $contato;

    protected function setUp(): void
    {
        parent::setUp();

        $this->contato = new ContactService($this->pdo);
    }

    public function testFormValidatesNamePhoneMessageAndOptionalEmail(): void
    {
        $resultado = $this->contato->send([
            'name' => 'A',
            'email' => 'invalido',
            'phone' => '123',
            'message' => 'curta',
        ], '192.0.2.10');

        $this->assertFalse($resultado['spam']);
        $this->assertFalse($resultado['throttled']);
        $this->assertGreaterThanOrEqual(3, count($resultado['errors']));
        $this->assertSame(0, $this->quantidade());

        $this->assertSame([], $this->contato->send($this->mensagem(['email' => '']), '192.0.2.10')['errors']);
        $this->assertSame(1, $this->quantidade());
        $this->assertSame('', (string) $this->pdo->query('SELECT email FROM contact_messages')->fetchColumn());
    }

    public function testHoneypotPretendsSuccessWithoutWritingOrCounting(): void
    {
        $resultado = $this->contato->send($this->mensagem(['website' => 'https://spam.example']), '192.0.2.11');

        $this->assertTrue($resultado['spam']);
        $this->assertSame([], $resultado['errors']);
        $this->assertSame(0, $this->quantidade());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM contact_attempts')->fetchColumn());
    }

    public function testSendStoresNormalizedPhoneAndSource(): void
    {
        $resultado = $this->contato->send($this->mensagem([
            'name' => '  Ana Souza ',
            'email' => 'ana@obsyrium.test',
            'phone' => '+55 (11) 99999-8888',
        ]), '192.0.2.12', ContactService::SOURCE_IDEA);

        $this->assertSame([], $resultado['errors']);
        $this->assertSame(['name' => '', 'email' => '', 'phone' => '', 'message' => ''], $resultado['values']);

        $linha = $this->pdo->query('SELECT * FROM contact_messages')->fetch();

        $this->assertSame('Ana Souza', $linha['name']);
        $this->assertSame('5511999998888', $linha['phone']);
        $this->assertSame(ContactService::SOURCE_IDEA, $linha['source']);
        $this->assertSame(1, $this->contato->counts()['ideias']);
        $this->assertSame(1, $this->contato->counts()['nao_lidas']);
    }

    public function testPanelFiltersMarkAndTrashLifecycle(): void
    {
        $this->contato->send($this->mensagem(), '192.0.2.13');
        $this->contato->send($this->mensagem(['name' => 'Ideia', 'message' => 'Uma estampa nova de inverno']), '192.0.2.14', ContactService::SOURCE_IDEA);

        $this->assertCount(2, $this->contato->messages());
        $this->assertCount(1, $this->contato->messages(ContactService::FILTER_CONTACT));
        $this->assertCount(1, $this->contato->messages(ContactService::FILTER_IDEA));
        $this->assertSame(2, $this->contato->counts()['nao_lidas']);

        $id = (int) $this->pdo->query("SELECT id FROM contact_messages WHERE source = 'contato'")->fetchColumn();

        $this->assertNull($this->contato->markRead($id, true));
        $this->assertSame(1, $this->contato->counts()['nao_lidas']);
        $this->assertCount(1, $this->contato->messages(ContactService::FILTER_UNREAD));
        $this->assertNull($this->contato->markRead($id, false));
        $this->assertSame(2, $this->contato->counts()['nao_lidas']);

        $this->assertSame('Mensagem não encontrada.', $this->contato->markRead(9999, true));
        $this->assertNull($this->contato->trash($id));
        $this->assertSame('Mensagem não encontrada na caixa de entrada.', $this->contato->trash($id));
        $this->assertCount(1, $this->contato->messages());
        $this->assertCount(1, $this->contato->messages(ContactService::FILTER_TRASH));
        $this->assertSame(1, $this->contato->counts()['lixeira']);

        $this->assertNull($this->contato->restore($id));
        $this->assertCount(2, $this->contato->messages());
        $this->assertCount(0, $this->contato->messages(ContactService::FILTER_TRASH));

        $this->assertNull($this->contato->trash($id));
        $this->assertNull($this->contato->destroy($id));
        $this->assertCount(0, $this->contato->messages(ContactService::FILTER_TRASH));
        $this->assertSame(1, $this->quantidade());

        $this->assertSame('Mensagem não encontrada na lixeira.', $this->contato->destroy($id));
        $this->assertSame('Mensagem não encontrada na caixa de entrada.', $this->contato->trash($id));
        $this->assertSame('Mensagem não encontrada na lixeira.', $this->contato->restore($id));
        $this->assertSame(0, $this->contato->counts()['lixeira']);
    }

    public function testRateLimitCountsFivePerIpInTheWindow(): void
    {
        for ($i = 1; $i <= ContactService::MAX_SENDS_PER_WINDOW; $i++) {
            $resultado = $this->contato->send($this->mensagem(['message' => 'Mensagem número ' . $i . ' do teste']), '192.0.2.15');

            $this->assertSame([], $resultado['errors']);
            $this->assertFalse($resultado['throttled']);
        }

        $sexta = $this->contato->send($this->mensagem(['message' => 'A sexta mensagem deve ser barrada']), '192.0.2.15');

        $this->assertTrue($sexta['throttled']);
        $this->assertStringContainsString('Muitas mensagens', $sexta['errors'][0]);
        $this->assertSame(5, $this->quantidade());

        $outroIp = $this->contato->send($this->mensagem(), '192.0.2.16');

        $this->assertFalse($outroIp['throttled']);
        $this->assertSame(6, $this->quantidade());
    }

    public function testSettingsNormalizeChannelsAndRejectInvalidOnes(): void
    {
        $invalidos = $this->contato->saveSettings([
            'whatsapp' => '123',
            'instagram' => 'nome com espaço',
        ]);

        $this->assertCount(2, $invalidos['errors']);

        $ok = $this->contato->saveSettings([
            'whatsapp' => '+55 (11) 99999-8888',
            'instagram' => 'https://instagram.com/obsyrium/',
        ]);

        $this->assertSame([], $ok['errors']);

        $canais = $this->contato->channels();

        $this->assertSame('https://wa.me/5511999998888', $canais['whatsapp']);
        $this->assertSame('(11) 99999-8888', $canais['whatsappLabel']);
        $this->assertSame('https://instagram.com/obsyrium', $canais['instagram']);
        $this->assertSame('@obsyrium', $canais['instagramLabel']);
    }

    /**
     * @param array<string, string> $sobrescreve
     *
     * @return array<string, string>
     */
    private function mensagem(array $sobrescreve = []): array
    {
        return $sobrescreve + [
            'name' => 'Cliente Teste',
            'email' => 'cliente@obsyrium.test',
            'phone' => '11999998888',
            'message' => 'Gostaria de saber o prazo de entrega para o interior.',
        ];
    }

    private function quantidade(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM contact_messages')->fetchColumn();
    }
}

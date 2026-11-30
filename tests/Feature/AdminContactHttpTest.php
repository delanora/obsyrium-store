<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\ContactService;
use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Contato no painel: os canais e a lista de mensagens recebidas. A data sai
 * formatada e a mensagem aparece inteira — a view já chamou um formatador que
 * não existia nela e derrubava a página quando havia mensagem.
 */
final class AdminContactHttpTest extends HttpTestCase
{
    public function testContactPageShowsMessageWithFormattedDate(): void
    {
        Fixtures::admin($this->pdo);

        $cookie = $this->loginAsAdmin();

        $this->pdo->prepare(
            'INSERT INTO contact_messages (name, email, phone, source, message, created_at)
             VALUES (:name, :email, :phone, :source, :message, :created)'
        )->execute([
            ':name' => 'Ana Souza',
            ':email' => 'ana@obsyrium.test',
            ':phone' => '',
            ':source' => ContactService::SOURCE_CONTACT,
            ':message' => 'Quero uma estampa de inverno',
            ':created' => '2026-11-20 14:35:00',
        ]);

        $pagina = $this->page('/admin/contato', $cookie);

        $this->assertStringContainsString('Quero uma estampa de inverno', $pagina['body']);
        $this->assertStringContainsString('20/11/2026 14:35', $pagina['body']);
        $this->assertStringContainsString('ana@obsyrium.test', $pagina['body']);
        $this->assertStringContainsString('Canais de atendimento', $pagina['body']);
    }
}

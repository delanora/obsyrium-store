<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Menu do painel: as seções ficam agrupadas por área, o item aberto é marcado e
 * o botão da gaveta aparece para o celular. Listas vazias explicam o próximo
 * passo em vez de mostrar só uma frase solta.
 */
final class AdminNavigationTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Fixtures::admin($this->pdo);
    }

    public function testMenuGroupsTheSectionsAndMarksTheCurrentOne(): void
    {
        $cookie = $this->loginAsAdmin();

        $pagina = $this->request('GET', '/admin', [], [], $cookie);

        $this->assertSame(200, $pagina['status']);

        foreach (['Visão geral', 'Vendas', 'Catálogo', 'Conteúdo', 'Operação', 'Conta'] as $grupo) {
            $this->assertStringContainsString('<p class="admin-nav__label">' . $grupo . '</p>', $pagina['body']);
        }

        $this->assertStringContainsString('admin-menu__toggle', $pagina['body']);
        $this->assertStringContainsString('href="/admin" aria-current="page"', $pagina['body']);
    }

    public function testEmptyOrderListExplainsTheNextStep(): void
    {
        $cookie = $this->loginAsAdmin();

        $pagina = $this->request('GET', '/admin/pedidos', [], [], $cookie);

        $this->assertSame(200, $pagina['status']);
        $this->assertStringContainsString('Nenhum pedido ainda', $pagina['body']);
        $this->assertStringContainsString('admin-empty__title', $pagina['body']);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AdminController;
use App\Support\AdminRole;
use ReflectionClass;
use ReflectionMethod;
use Tests\Support\Fixtures;
use Tests\Support\HttpTestCase;

/**
 * Papéis do painel: o operador enxerga o dia a dia e não entra em catálogo,
 * conteúdo, frete, equipe ou auditoria. O mapa de permissões tem de cobrir toda
 * ação pública do controller — sem isso, uma rota nova nasceria sem guarda.
 */
final class AdminPermissionTest extends HttpTestCase
{
    private string $adminCookie = '';

    private string $operadorCookie = '';

    protected function setUp(): void
    {
        parent::setUp();

        Fixtures::admin($this->pdo);
        $this->adminCookie = $this->loginAsAdmin();

        $this->pdo->prepare(
            'INSERT INTO admins (name, email, password, role) VALUES (:name, :email, :password, :role)'
        )->execute([
            ':name' => 'Operadora Teste',
            ':email' => 'operador@obsyrium.test',
            ':password' => password_hash(Fixtures::PASSWORD, PASSWORD_ARGON2ID),
            ':role' => AdminRole::OPERATOR,
        ]);

        $this->operadorCookie = $this->loginAsAdmin('operador@obsyrium.test');
    }

    public function testOperatorReachesTheDailyPages(): void
    {
        foreach (['/admin', '/admin/pedidos', '/admin/estoque', '/admin/clientes', '/admin/mensagens'] as $caminho) {
            $resposta = $this->request('GET', $caminho, [], [], $this->operadorCookie);

            $this->assertSame(200, $resposta['status'], 'Operador deveria abrir ' . $caminho);
        }
    }

    public function testOperatorIsBlockedFromCatalogContentShippingTeamAndAudit(): void
    {
        foreach ([
            '/admin/estoque/novo',
            '/admin/categorias',
            '/admin/paginas',
            '/admin/pagina-inicial',
            '/admin/guia-de-medidas',
            '/admin/frete',
            '/admin/equipe',
            '/admin/auditoria',
        ] as $caminho) {
            $resposta = $this->request('GET', $caminho, [], [], $this->operadorCookie);

            $this->assertSame(403, $resposta['status'], 'Operador não deveria abrir ' . $caminho);
        }
    }

    public function testOperatorCannotWriteToTheCatalogEvenWithACsrfToken(): void
    {
        $produto = Fixtures::product($this->pdo);

        $resposta = $this->request(
            'POST',
            '/admin/estoque/produto/' . $produto['product_id'],
            [
                'name' => 'Invadido',
                '_token' => $this->tokenFrom('/admin/estoque'),
            ],
            [],
            $this->operadorCookie
        );

        $this->assertSame(403, $resposta['status']);
        $this->assertSame(
            'Camiseta Teste 1',
            (string) $this->pdo->query('SELECT name FROM products WHERE id = ' . $produto['product_id'])->fetchColumn()
        );
    }

    public function testOperatorCanAdjustStock(): void
    {
        $produto = Fixtures::product($this->pdo);

        $resposta = $this->request(
            'POST',
            '/admin/estoque/saldo',
            [
                'variant_id' => (string) $produto['variant_id'],
                'atual' => '10',
                'quantity' => '4',
                'reason' => 'contagem',
                '_token' => $this->tokenFrom('/admin/estoque'),
            ],
            [],
            $this->operadorCookie
        );

        $this->assertSame(303, $resposta['status']);
        $this->assertSame(
            4,
            (int) $this->pdo->query('SELECT quantity FROM stock WHERE variant_id = ' . $produto['variant_id'])->fetchColumn()
        );
    }

    public function testTheNavigationOnlyShowsWhatTheRoleCanOpen(): void
    {
        $operador = $this->page('/admin', $this->operadorCookie)['body'];

        $this->assertStringContainsString('Clientes', $operador);
        $this->assertStringNotContainsString('Auditoria', $operador);
        $this->assertStringNotContainsString('Guia de medidas', $operador);
        $this->assertStringContainsString('Operador', $operador, 'O papel aparece na barra do topo.');

        $admin = $this->page('/admin', $this->adminCookie)['body'];

        $this->assertStringContainsString('Auditoria', $admin);
        $this->assertStringContainsString('Equipe', $admin);
    }

    public function testEveryAdminActionHasAPermission(): void
    {
        $publicos = (new ReflectionClass(AdminController::class))->getMethods(ReflectionMethod::IS_PUBLIC);
        $semPermissao = [];

        foreach ($publicos as $metodo) {
            if ($metodo->class !== AdminController::class) {
                continue;
            }

            $nome = $metodo->getName();

            // Login e saída não passam por admin(): são o próprio acesso.
            if (in_array($nome, ['showLogin', 'login', 'logout'], true)) {
                continue;
            }

            if (AdminRole::permissionFor($nome) === null) {
                $semPermissao[] = $nome;
            }
        }

        $this->assertSame([], $semPermissao, 'Ações sem permissão declarada em AdminRole: ' . implode(', ', $semPermissao));
    }

    /**
     * A permissão é conferida de forma explícita em cada ação. Este teste lê o
     * controller e exige a chamada `admin('<permissão do mapa>')` no começo de
     * cada método — é o que impede o mapa e o código de divergirem.
     */
    public function testEachActionChecksThePermissionDeclaredInTheMap(): void
    {
        $problemas = [];

        foreach ($this->metodosDoController() as [$visibilidade, $acao, $corpo]) {
            if ($visibilidade !== 'public' || in_array($acao, ['showLogin', 'login', 'logout'], true)) {
                continue;
            }

            $permissao = AdminRole::permissionFor($acao);

            if ($permissao === null) {
                $problemas[] = $acao . ': sem permissão no mapa';

                continue;
            }

            if (!str_contains($corpo, "\$this->admin('" . $permissao . "')")) {
                $problemas[] = $acao . ": não chama admin('" . $permissao . "')";
            }
        }

        $this->assertSame([], $problemas, implode('; ', $problemas));
    }

    /**
     * A conferência fica só na ação, que é quem sabe a capacidade exigida. Um
     * helper privado repetindo `admin()` esconde de quem lê a ação o que ela
     * exige e já causou ação sem checagem própria.
     */
    public function testPrivateHelpersDoNotRepeatThePermissionCheck(): void
    {
        $problemas = [];

        foreach ($this->metodosDoController() as [$visibilidade, $acao, $corpo]) {
            if ($visibilidade === 'private' && str_contains($corpo, '$this->admin(')) {
                $problemas[] = $acao;
            }
        }

        $this->assertSame([], $problemas, 'Helpers privados conferindo permissão: ' . implode(', ', $problemas));
    }

    /**
     * Divide o controller em métodos, cada um com a visibilidade, o nome e o
     * corpo — o corpo termina onde começa o método seguinte.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function metodosDoController(): array
    {
        $fonte = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Controllers/AdminController.php');
        $metodos = [];

        foreach (preg_split('/(?=\n    (?:public|private) function )/', $fonte) ?: [] as $trecho) {
            if (preg_match('/^\n    (public|private) function (\w+)\(/', $trecho, $achado) !== 1) {
                continue;
            }

            $metodos[] = [$achado[1], $achado[2], $trecho];
        }

        return $metodos;
    }

    private function tokenFrom(string $caminho): string
    {
        return $this->page($caminho, $this->operadorCookie)['csrf'];
    }
}

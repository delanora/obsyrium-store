<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Routing\Router;
use RuntimeException;
use Tests\Support\TestCase;

/**
 * Roteador: caminho fixo, parâmetros, barra final, consulta na URL e as
 * recusas (método errado, rota inexistente e handler inválido).
 */
final class RouterTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        parent::setUp();

        $this->router = new Router();
        RouterProbeController::$chamadas = [];
    }

    public function testDispatchesStaticRoute(): void
    {
        $this->router->get('/sobre', [RouterProbeController::class, 'estatico']);

        $this->assertTrue($this->router->dispatch('GET', '/sobre'));
        $this->assertSame(['estatico'], RouterProbeController::$chamadas);
    }

    public function testDispatchesRouteWithOneParameter(): void
    {
        $this->router->get('/produto/{slug}', [RouterProbeController::class, 'parametros']);

        $this->assertTrue($this->router->dispatch('GET', '/produto/camiseta-preta?cor=preta'));
        $this->assertSame([['slug' => 'camiseta-preta']], RouterProbeController::$chamadas);
    }

    public function testDispatchesRouteWithTwoParameters(): void
    {
        $this->router->get('/categoria/{categoria}/{sub}', [RouterProbeController::class, 'parametros']);

        $this->assertTrue($this->router->dispatch('GET', '/categoria/estampas/animais'));

        $this->assertSame(
            [['categoria' => 'estampas', 'sub' => 'animais']],
            RouterProbeController::$chamadas
        );
    }

    public function testAcceptsTrailingSlashAndLowerCaseMethod(): void
    {
        $this->router->get('/catalogo', [RouterProbeController::class, 'estatico']);

        $this->assertTrue($this->router->dispatch('get', '/catalogo/'));
        $this->assertSame(['estatico'], RouterProbeController::$chamadas);
    }

    public function testUnknownPathOrMethodIsNotDispatched(): void
    {
        $this->router->get('/sobre', [RouterProbeController::class, 'estatico']);

        $this->assertFalse($this->router->dispatch('GET', '/nao-existe'));
        $this->assertFalse($this->router->dispatch('POST', '/sobre'));
        $this->assertSame([], RouterProbeController::$chamadas);
    }

    public function testHeadIsDispatchedAsGet(): void
    {
        $this->router->get('/sobre', [RouterProbeController::class, 'estatico']);

        $this->assertTrue($this->router->dispatch('HEAD', '/sobre'));
        $this->assertSame(['estatico'], RouterProbeController::$chamadas);
    }

    public function testHeadDoesNotMatchAPostRoute(): void
    {
        $this->router->post('/ideia', [RouterProbeController::class, 'estatico']);

        $this->assertFalse($this->router->dispatch('HEAD', '/ideia'));
        $this->assertSame([], RouterProbeController::$chamadas);
    }

    public function testAllowedMethodsListsWhatThePathAccepts(): void
    {
        $this->router->get('/sobre', [RouterProbeController::class, 'estatico']);
        $this->router->post('/sobre', [RouterProbeController::class, 'estatico']);
        $this->router->post('/ideia', [RouterProbeController::class, 'estatico']);

        $this->assertSame(['GET', 'HEAD', 'POST'], $this->router->allowedMethods('/sobre?x=1'));
        $this->assertSame(['POST'], $this->router->allowedMethods('/ideia'));
        $this->assertSame([], $this->router->allowedMethods('/nao-existe'));
    }

    public function testFirstRegisteredRouteWins(): void
    {
        $this->router->get('/x/{a}', [RouterProbeController::class, 'parametros']);
        $this->router->get('/x/{b}', [RouterProbeController::class, 'parametros']);

        $this->router->dispatch('GET', '/x/1');

        $this->assertSame([['a' => '1']], RouterProbeController::$chamadas);
    }

    public function testParameterDoesNotCrossASlash(): void
    {
        $this->router->get('/a/{x}', [RouterProbeController::class, 'parametros']);

        $this->assertFalse($this->router->dispatch('GET', '/a/b/c'));
        $this->assertSame([], RouterProbeController::$chamadas);
    }

    public function testHandlerWithMissingClassOrMethodIsRejected(): void
    {
        $this->router->get('/quebrada', ['Tests\\Feature\\ControladorInexistente', 'index']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Rota com handler inválido');

        $this->router->dispatch('GET', '/quebrada');
    }

    public function testUnclosedParameterIsRejectedWhenRegistering(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Rota com parâmetro não fechado');

        $this->router->get('/a/{b', [RouterProbeController::class, 'parametros']);
    }
}

/**
 * Controlador de mentira do roteador: registra o que recebeu.
 */
final class RouterProbeController
{
    /** @var list<mixed> */
    public static array $chamadas = [];

    public function estatico(): void
    {
        self::$chamadas[] = 'estatico';
    }

    /**
     * @param array<string, string> $params
     */
    public function parametros(array $params): void
    {
        self::$chamadas[] = $params;
    }
}

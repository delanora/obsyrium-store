<?php

declare(strict_types=1);

namespace App\Routing;

use RuntimeException;

final class Router
{
    /**
     * @var array<string, list<array{regex: string, params: list<string>, handler: array{class-string, string}}>>
     */
    private array $routes = [];

    /**
     * @param array{class-string, string} $handler
     */
    public function get(string $path, array $handler): void
    {
        $this->add('GET', $path, $handler);
    }

    /**
     * @param array{class-string, string} $handler
     */
    public function post(string $path, array $handler): void
    {
        $this->add('POST', $path, $handler);
    }

    /**
     * Registra a rota. Segmentos entre chaves, como `/produto/{slug}`, viram
     * parâmetros capturados do caminho e chegam ao handler num array nomeado.
     *
     * @param array{class-string, string} $handler
     */
    public function add(string $method, string $path, array $handler): void
    {
        [$regex, $params] = $this->compile($this->normalize($path));

        $this->routes[strtoupper($method)][] = [
            'regex' => $regex,
            'params' => $params,
            'handler' => $handler,
        ];
    }

    /**
     * Despacha a requisição para o handler da primeira rota que casar.
     *
     * HEAD é o GET sem corpo: a rota de leitura atende os dois e quem descarta
     * o corpo é o front controller.
     *
     * @return bool true quando havia rota registrada para método e caminho.
     */
    public function dispatch(string $method, string $uri): bool
    {
        $path = $this->normalize((string) parse_url($uri, PHP_URL_PATH));
        $method = strtoupper($method);

        foreach ($this->routes[$method === 'HEAD' ? 'GET' : $method] ?? [] as $route) {
            if (preg_match($route['regex'], $path, $matches) !== 1) {
                continue;
            }

            $params = [];

            foreach ($route['params'] as $index => $name) {
                $params[$name] = $matches[$index + 1];
            }

            [$controllerClass, $action] = $route['handler'];

            if (!class_exists($controllerClass) || !method_exists($controllerClass, $action)) {
                throw new RuntimeException(
                    sprintf('Rota com handler inválido: %s::%s', $controllerClass, $action)
                );
            }

            $controller = new $controllerClass();

            if ($params === []) {
                $controller->{$action}();
            } else {
                $controller->{$action}($params);
            }

            return true;
        }

        return false;
    }

    /**
     * Métodos que atendem o caminho, para o cabeçalho `Allow` da resposta 405.
     *
     * HEAD acompanha o GET. Caminho sem rota nenhuma devolve lista vazia —
     * aí a resposta é 404, não 405.
     *
     * @return list<string>
     */
    public function allowedMethods(string $uri): array
    {
        $path = $this->normalize((string) parse_url($uri, PHP_URL_PATH));
        $metodos = [];

        foreach ($this->routes as $method => $routes) {
            foreach ($routes as $route) {
                if (preg_match($route['regex'], $path) === 1) {
                    $metodos[] = $method;

                    break;
                }
            }
        }

        sort($metodos);

        $posicao = array_search('GET', $metodos, true);

        if ($posicao !== false) {
            array_splice($metodos, $posicao + 1, 0, ['HEAD']);
        }

        return $metodos;
    }

    /**
     * Converte o caminho em regex ancorada e coleta os nomes dos parâmetros.
     *
     * @return array{string, list<string>}
     */
    private function compile(string $path): array
    {
        $regex = '';
        $params = [];
        $offset = 0;
        $length = strlen($path);

        while ($offset < $length) {
            $open = strpos($path, '{', $offset);

            if ($open === false) {
                $regex .= preg_quote(substr($path, $offset), '#');
                break;
            }

            $close = strpos($path, '}', $open);

            if ($close === false) {
                throw new RuntimeException(sprintf('Rota com parâmetro não fechado: %s', $path));
            }

            $regex .= preg_quote(substr($path, $offset, $open - $offset), '#');
            $regex .= '([^/]+)';
            $params[] = substr($path, $open + 1, $close - $open - 1);
            $offset = $close + 1;
        }

        return ['#^' . $regex . '$#u', $params];
    }

    private function normalize(string $path): string
    {
        return '/' . trim($path, '/');
    }
}

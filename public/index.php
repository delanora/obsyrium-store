<?php

declare(strict_types=1);

/*
 * Front controller da aplicação.
 *
 * Único arquivo PHP acessível diretamente pelo servidor web. Nenhum detalhe
 * interno (stack trace, caminho de arquivo, SQL, credencial) é enviado ao
 * usuário: os detalhes vão para storage/logs/app.log e o cliente recebe
 * apenas a página genérica de erro.
 */

use App\Middleware\AuthenticationMiddleware;
use App\Middleware\SecurityHeaders;
use App\Routing\Router;
use App\Support\Session;
use Config\Env;

$basePath = dirname(__DIR__);

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', $basePath . '/storage/logs/app.log');
error_reporting(E_ALL);

require $basePath . '/vendor/autoload.php';

Env::load($basePath . '/.env');

// Em produção os argumentos das funções ficam fora da exceção: um trace com
// senha ou token que estava em memória não pode chegar ao log. APP_ENV tem a
// palavra final: com APP_ENV=production, um APP_DEBUG esquecido no .env não
// liga o trace nem os detalhes na resposta.
$debug = Env::bool('APP_DEBUG', false) && Env::get('APP_ENV') !== 'production';
ini_set('zend.exception_ignore_args', $debug ? '0' : '1');

// Antes de qualquer rota, inclusive das páginas de erro.
(new SecurityHeaders())->send();

$renderError = static function (int $status) use ($basePath): void {
    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');

    $view = $basePath . '/resources/views/errors/' . $status . '.php';

    if (is_file($view)) {
        require $view;
    }
};

set_error_handler(static function (int $severity, string $message, string $file = '', int $line = 0): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }

    throw new ErrorException($message, 0, $severity, $file, $line);
});

set_exception_handler(static function (Throwable $exception) use ($renderError, $debug): void {
    $trace = $debug ? PHP_EOL . $exception->getTraceAsString() : '';

    error_log(sprintf(
        "[%s] %s: %s em %s:%d%s",
        date('c'),
        $exception::class,
        $exception->getMessage(),
        $exception->getFile(),
        $exception->getLine(),
        $trace
    ));

    $renderError(500);
});

register_shutdown_function(static function () use ($renderError): void {
    $error = error_get_last();

    if ($error === null) {
        return;
    }

    $fatal = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];

    if (!in_array($error['type'], $fatal, true)) {
        return;
    }

    error_log(sprintf(
        '[%s] Erro fatal: %s em %s:%d',
        date('c'),
        $error['message'],
        $error['file'],
        $error['line']
    ));

    if (!headers_sent()) {
        $renderError(500);
    }
});

// A sessão começa aqui: cabeçalho, CSRF e mensagens dependem dela.
Session::start();

// Reconhece cliente e administrador antes de qualquer rota: a conta precisa
// continuar existindo e ativa, e não basta o identificador guardado na sessão.
(new AuthenticationMiddleware())->handle();

$router = new Router();

(require $basePath . '/routes/web.php')($router);

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');

// HEAD é o GET sem corpo: o handler roda e os cabeçalhos saem iguais, mas a
// saída fica presa no buffer e só o tamanho dela vai no Content-Length.
$head = $method === 'HEAD';

if ($head) {
    ob_start();
}

$matched = $router->dispatch($method, $uri);

if (!$matched) {
    $allowed = $router->allowedMethods($uri);

    if ($allowed === []) {
        $renderError(404);
    } else {
        // O caminho existe para outro método: 405 dizendo quais o atendem.
        header('Allow: ' . implode(', ', $allowed));
        $renderError(405);
    }
}

if ($head) {
    $body = (string) ob_get_clean();

    header('Content-Length: ' . strlen($body));
}

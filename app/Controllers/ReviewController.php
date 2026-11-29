<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database\Connection;
use App\Repositories\ProductRepository;
use App\Services\ReviewService;
use App\Support\Auth;
use App\Support\Csrf;
use App\Support\Session;

/**
 * Envio de avaliação pela página do produto.
 *
 * Só cliente logado avalia, o POST exige CSRF e a avaliação nasce pendente:
 * quem escreveu vê o aviso de que ela aparece depois da aprovação, e a página
 * volta para o bloco de avaliações.
 */
final class ReviewController
{
    /**
     * @param array<string, string> $params
     */
    public function store(array $params): void
    {
        $slug = trim(rawurldecode((string) ($params['slug'] ?? '')));

        if (!Csrf::validate($_POST[Csrf::FIELD] ?? null)) {
            http_response_code(403);
            header('Content-Type: text/html; charset=UTF-8');

            require dirname(__DIR__, 2) . '/resources/views/errors/403.php';

            return;
        }

        $usuario = Auth::user();

        if ($usuario === null) {
            Session::flash('error', 'Entre na sua conta para avaliar esta peça.');
            $this->redirect('/login');
        }

        $produto = (new ProductRepository(Connection::get()))->findBySlug($slug);

        if ($produto === null) {
            http_response_code(404);
            header('Content-Type: text/html; charset=UTF-8');

            require dirname(__DIR__, 2) . '/resources/views/errors/404.php';

            return;
        }

        $resultado = (new ReviewService(Connection::get()))->submit(
            (int) ($usuario['id'] ?? 0),
            (int) $produto['id'],
            $_POST
        );

        $destino = '/produto/' . rawurlencode($slug) . '#avaliacoes';

        if ($resultado['errors'] !== []) {
            Session::flash('error', implode(' ', $resultado['errors']));
            $this->redirect($destino);
        }

        Session::flash('success', 'Avaliação enviada. Ela aparece na página depois da aprovação.');

        $this->redirect($destino);
    }

    private function redirect(string $path): never
    {
        header('Location: ' . $path, true, 303);
        exit;
    }
}

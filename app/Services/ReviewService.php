<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Avaliações de produto: envio pelo cliente, moderação e a média da página.
 *
 * A avaliação nasce pendente e só entra na vitrine depois de aprovada — o
 * comentário é público e passa por moderação antes. Cada cliente avalia a mesma
 * peça uma vez: a chave única no banco fecha a porta de inflar a média, e a
 * checagem antes do INSERT transforma a tentativa repetida em mensagem, não em
 * erro de banco.
 *
 * A nota é de 1 a 5 e o comentário fica entre 10 e 1000 caracteres: abaixo
 * disso não diz nada, acima disso deixa de ser comentário.
 */
final class ReviewService
{
    public const PENDING = 'pendente';
    public const APPROVED = 'aprovado';
    public const REJECTED = 'recusado';

    public const MIN_COMMENT = 10;
    public const MAX_COMMENT = 1000;

    /** Rótulo público de cada situação, usado no painel. */
    public const LABELS = [
        self::PENDING => 'Pendente',
        self::APPROVED => 'Aprovada',
        self::REJECTED => 'Recusada',
    ];

    private const COLUNAS = 'r.id, r.product_id, r.user_id, r.rating, r.comment, r.status,
                             r.moderated_at, r.created_at';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed> $dados
     *
     * @return array{errors: list<string>, id: int}
     */
    public function submit(int $userId, int $productId, array $dados): array
    {
        $nota = (int) ($dados['rating'] ?? 0);
        $comentario = trim((string) ($dados['comment'] ?? ''));
        $tamanho = mb_strlen($comentario);

        $erros = [];

        if ($userId <= 0) {
            $erros[] = 'Entre na sua conta para avaliar esta peça.';
        }

        if ($nota < 1 || $nota > 5) {
            $erros[] = 'Escolha uma nota de 1 a 5.';
        }

        if ($tamanho < self::MIN_COMMENT) {
            $erros[] = sprintf('Conte um pouco mais: o comentário precisa de ao menos %d caracteres.', self::MIN_COMMENT);
        } elseif ($tamanho > self::MAX_COMMENT) {
            $erros[] = sprintf('O comentário passa de %d caracteres. Resuma um pouco.', self::MAX_COMMENT);
        }

        if ($userId > 0 && !$this->hasPurchased($userId, $productId)) {
            $erros[] = 'Só quem já comprou esta peça pode avaliar.';
        }

        if ($userId > 0 && $this->hasReviewed($userId, $productId)) {
            $erros[] = 'Você já avaliou esta peça.';
        }

        if ($erros !== []) {
            return ['errors' => $erros, 'id' => 0];
        }

        $consulta = $this->pdo->prepare(
            "INSERT INTO product_reviews (product_id, user_id, rating, comment, status)
             VALUES (:product, :user, :rating, :comment, 'pendente')"
        );

        $consulta->bindValue(':product', $productId, PDO::PARAM_INT);
        $consulta->bindValue(':user', $userId, PDO::PARAM_INT);
        $consulta->bindValue(':rating', $nota, PDO::PARAM_INT);
        $consulta->bindValue(':comment', $comentario);
        $consulta->execute();

        return ['errors' => [], 'id' => (int) $this->pdo->lastInsertId()];
    }

    /**
     * Avaliar exige compra: um pedido do cliente com esta peça, ainda não
     * cancelado. É o que separa avaliação de opinião de quem nunca recebeu a
     * peça — e o que o roadmap pede para esta onda.
     */
    public function hasPurchased(int $userId, int $productId): bool
    {
        $consulta = $this->pdo->prepare(
            "SELECT 1
               FROM orders o
               INNER JOIN order_items oi ON oi.order_id = o.id
               INNER JOIN product_variants pv ON pv.id = oi.variant_id
              WHERE o.user_id = :user
                AND pv.product_id = :product
                AND o.status <> 'cancelado'
              LIMIT 1"
        );

        $consulta->bindValue(':user', $userId, PDO::PARAM_INT);
        $consulta->bindValue(':product', $productId, PDO::PARAM_INT);
        $consulta->execute();

        return $consulta->fetchColumn() !== false;
    }

    public function hasReviewed(int $userId, int $productId): bool
    {
        $consulta = $this->pdo->prepare(
            'SELECT 1 FROM product_reviews WHERE user_id = :user AND product_id = :product LIMIT 1'
        );

        $consulta->bindValue(':user', $userId, PDO::PARAM_INT);
        $consulta->bindValue(':product', $productId, PDO::PARAM_INT);
        $consulta->execute();

        return $consulta->fetchColumn() !== false;
    }

    /**
     * O que a página do produto mostra: só as aprovadas, com a média.
     *
     * @return array{reviews: list<array<string, mixed>>, count: int, average: float}
     */
    public function forProduct(int $productId): array
    {
        $consulta = $this->pdo->prepare(
            'SELECT ' . self::COLUNAS . ', u.name AS customer
               FROM product_reviews r
               INNER JOIN users u ON u.id = r.user_id
              WHERE r.product_id = :product AND r.status = :status
              ORDER BY r.created_at DESC'
        );

        $consulta->bindValue(':product', $productId, PDO::PARAM_INT);
        $consulta->bindValue(':status', self::APPROVED);
        $consulta->execute();

        $avaliacoes = [];
        $soma = 0;

        foreach ($consulta->fetchAll() as $linha) {
            $nota = (int) $linha['rating'];
            $soma += $nota;

            $avaliacoes[] = [
                'id' => (int) $linha['id'],
                'rating' => $nota,
                'author' => $this->firstName((string) $linha['customer']),
                'comment' => (string) $linha['comment'],
                'date' => date('d/m/Y', strtotime((string) $linha['created_at'])),
            ];
        }

        $total = count($avaliacoes);

        return [
            'reviews' => $avaliacoes,
            'count' => $total,
            'average' => $total > 0 ? round($soma / $total, 1) : 0.0,
        ];
    }

    /**
     * Lista do painel. `status` vazio lista todas.
     *
     * @return list<array<string, mixed>>
     */
    public function listForAdmin(string $status = self::PENDING): array
    {
        $sql = 'SELECT ' . self::COLUNAS . ', u.name AS customer, u.email AS customer_email,
                       p.name AS product_name, p.slug AS product_slug
                  FROM product_reviews r
                  INNER JOIN users u ON u.id = r.user_id
                  INNER JOIN products p ON p.id = r.product_id';

        $parametros = [];

        if (array_key_exists($status, self::LABELS)) {
            $sql .= ' WHERE r.status = :status';
            $parametros[':status'] = $status;
        }

        $sql .= ' ORDER BY r.created_at DESC';

        $consulta = $this->pdo->prepare($sql);

        foreach ($parametros as $nome => $valor) {
            $consulta->bindValue($nome, $valor);
        }

        $consulta->execute();

        return array_map(fn (array $linha): array => [
            'id' => (int) $linha['id'],
            'rating' => (int) $linha['rating'],
            'comment' => (string) $linha['comment'],
            'status' => (string) $linha['status'],
            'status_label' => self::LABELS[(string) $linha['status']] ?? (string) $linha['status'],
            'customer' => (string) $linha['customer'],
            'customer_email' => (string) $linha['customer_email'],
            'product_name' => (string) $linha['product_name'],
            'product_slug' => (string) $linha['product_slug'],
            'date' => date('d/m/Y H:i', strtotime((string) $linha['created_at'])),
        ], $consulta->fetchAll());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT ' . self::COLUNAS . ', u.email AS customer_email, p.name AS product_name
               FROM product_reviews r
               INNER JOIN users u ON u.id = r.user_id
               INNER JOIN products p ON p.id = r.product_id
              WHERE r.id = :id LIMIT 1'
        );

        $consulta->bindValue(':id', $id, PDO::PARAM_INT);
        $consulta->execute();

        $linha = $consulta->fetch();

        return $linha === false ? null : $linha;
    }

    public function moderate(int $id, string $status): void
    {
        if (!in_array($status, [self::APPROVED, self::REJECTED], true)) {
            return;
        }

        $consulta = $this->pdo->prepare(
            'UPDATE product_reviews SET status = :status, moderated_at = NOW() WHERE id = :id'
        );

        $consulta->bindValue(':status', $status);
        $consulta->bindValue(':id', $id, PDO::PARAM_INT);
        $consulta->execute();
    }

    /**
     * Quantas avaliações em cada situação, para as abas do painel.
     *
     * @return array<string, int> situação => total, mais `todas`
     */
    public function counts(): array
    {
        $contagem = array_fill_keys(array_keys(self::LABELS), 0);
        $contagem['todas'] = 0;

        $consulta = $this->pdo->query('SELECT status, COUNT(*) AS total FROM product_reviews GROUP BY status');

        foreach ($consulta->fetchAll() as $linha) {
            $status = (string) $linha['status'];
            $total = (int) $linha['total'];

            if (array_key_exists($status, $contagem)) {
                $contagem[$status] = $total;
            }

            $contagem['todas'] += $total;
        }

        return $contagem;
    }

    public function pendingCount(): int
    {
        return (int) $this->pdo->query(
            "SELECT COUNT(*) FROM product_reviews WHERE status = 'pendente'"
        )->fetchColumn();
    }

    /** Comentário público mostra o primeiro nome, não o nome completo. */
    private function firstName(string $name): string
    {
        $partes = preg_split('/\s+/', trim($name)) ?: [];

        return $partes === [] ? 'Cliente' : (string) $partes[0];
    }
}

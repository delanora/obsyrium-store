<?php

declare(strict_types=1);

/*
 * Avaliações de produto.
 *
 * Toda avaliação nasce pendente e só aparece na vitrine depois da aprovação no
 * painel — o comentário é público e passa por moderação antes. A chave única em
 * (product_id, user_id) permite uma avaliação por cliente por peça, para a nota
 * média não ser inflada por quem avalia várias vezes.
 */

return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS product_reviews (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            product_id INT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            rating TINYINT UNSIGNED NOT NULL,
            comment TEXT NOT NULL,
            status ENUM('pendente', 'aprovado', 'recusado') NOT NULL DEFAULT 'pendente',
            moderated_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY product_reviews_product_user_unique (product_id, user_id),
            KEY product_reviews_status (status, created_at),
            CONSTRAINT product_reviews_product_fk FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE,
            CONSTRAINT product_reviews_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};

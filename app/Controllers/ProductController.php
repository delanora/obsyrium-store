<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database\Connection;
use App\Repositories\ProductRepository;
use App\Services\ShippingService;
use App\Services\ReviewService;
use App\Services\SizeGuideService;
use App\Support\Auth;
use App\Support\Cep;
use App\Support\CommercialTerms;
use App\Support\Navegacao;
use App\Support\Price;
use App\Support\ProductCard;
use App\Support\Seo;

final class ProductController
{
    private const FALLBACK_IMAGE = '/assets/images/placeholder.svg';
    private const LOW_STOCK = 3;

    /**
     * Pacote padrão da consulta de frete na página do produto: 26 × 8 × 36 cm
     * e 1 kg. A peça ainda não está escolhida (tamanho) e o Melhor Envio só
     * cota com peso e medidas, então vale uma embalagem única.
     */
    private const PACKAGE_WIDTH_CM = 26;
    private const PACKAGE_HEIGHT_CM = 8;
    private const PACKAGE_LENGTH_CM = 36;
    private const PACKAGE_WEIGHT_GRAMS = 1000;

    /**
     * Página individual do produto: galeria, preço, tamanhos e estoque por
     * tamanho, tudo vindo do banco. Slug inexistente ou produto inativo cai
     * na página 404, sem revelar detalhe interno.
     *
     * @param array<string, string> $params
     */
    public function show(array $params): void
    {
        $basePath = dirname(__DIR__, 2);
        $slug = trim(rawurldecode($params['slug'] ?? ''));

        $repository = new ProductRepository(Connection::get());
        $termos = CommercialTerms::forRequest(Connection::get());
        $linha = $slug !== '' ? $repository->findBySlug($slug) : null;

        if ($linha === null) {
            http_response_code(404);
            header('Content-Type: text/html; charset=UTF-8');

            require $basePath . '/resources/views/errors/404.php';

            return;
        }

        http_response_code(200);
        header('Content-Type: text/html; charset=UTF-8');

        // Guarda de onde o cliente veio antes de abrir o produto: é para lá
        // que ele volta depois de adicionar ao carrinho.
        $voltarDoProduto = Navegacao::origemDe('/produto/' . $slug);
        Navegacao::registrar('/produto/' . $slug);

        $id = (int) $linha['id'];
        $nome = (string) $linha['name'];
        $cor = (string) $linha['color'];
        $preco = (int) $linha['price_cents'];
        $precoAntigo = $linha['compare_price_cents'] !== null ? (int) $linha['compare_price_cents'] : null;

        $imagens = array_map(
            static fn (array $imagem): array => [
                'src' => ((string) $imagem['path']) !== '' ? (string) $imagem['path'] : self::FALLBACK_IMAGE,
                'alt' => (string) $imagem['alt'],
            ],
            $repository->images($id)
        );

        if ($imagens === []) {
            $imagens[] = [
                'src' => self::FALLBACK_IMAGE,
                'alt' => sprintf('%s na cor %s', $nome, $cor),
            ];
        }

        $tamanhos = [];
        $estoqueTotal = 0;

        foreach ($repository->variantsWithStock($id) as $variacao) {
            $quantidade = (int) $variacao['quantity'];
            $estoqueTotal += $quantidade;

            $tamanhos[] = [
                'id' => (int) $variacao['id'],
                'size' => (string) $variacao['size'],
                'available' => $quantidade > 0,
            ];
        }

        // Sugestões para o fim da página: outras cores da mesma estampa e o
        // que está na mesma categoria, sem repetir o produto aberto.
        $sugestoes = $repository->related($id, (int) $linha['category_id'], $nome, $cor);

        $product = [
            'name' => $nome,
            'slug' => (string) $linha['slug'],
            'category' => (string) $linha['category_name'],
            'color' => $cor,
            'material' => (string) $linha['material'],
            'description' => trim((string) ($linha['description'] ?? '')),
            'images' => $imagens,
            'sizes' => $tamanhos,
            'price' => Price::format($preco),
            'oldPrice' => $precoAntigo !== null ? Price::format($precoAntigo) : null,
            'pix' => $termos->pix($preco),
            'pixLabel' => $termos->pixLabel(),
            'installments' => $termos->installments($preco),
            'discount' => $precoAntigo !== null ? Price::discountPercent($precoAntigo, $preco) : 0,
            'soldOut' => $estoqueTotal === 0,
            'stock' => $this->stock($estoqueTotal),
            'voltar' => $voltarDoProduto,
            'colorProducts' => array_map(
                static fn (array $item): array => ProductCard::fromRow($item, $termos),
                $sugestoes['colors']
            ),
            'related' => array_map(
                static fn (array $item): array => ProductCard::fromRow($item, $termos),
                $sugestoes['category']
            ),
        ];

        // Consulta de frete da própria página: o cliente digita o CEP e vê
        // preço e prazo de uma peça, na embalagem padrão. Sem CEP, o bloco fica
        // só com o convite para consultar.
        $freteCep = Cep::normalize((string) ($_GET['cep'] ?? ''));
        $freteOpcoes = [];
        $freteErro = '';

        if ($freteCep !== '') {
            if (!Cep::isValid($freteCep)) {
                $freteErro = 'Confira o CEP: são oito dígitos.';
            } else {
                $freteOpcoes = (new ShippingService(Connection::get()))->optionsForCep(
                    $freteCep,
                    $preco,
                    [[
                        'id' => (string) $id,
                        'slug' => (string) $linha['slug'],
                        'quantity' => 1,
                        'price_cents' => $preco,
                        'weight_grams' => self::PACKAGE_WEIGHT_GRAMS,
                        'width' => self::PACKAGE_WIDTH_CM,
                        'height' => self::PACKAGE_HEIGHT_CM,
                        'length' => self::PACKAGE_LENGTH_CM,
                    ]],
                    (string) ($linha['state'] ?? '')
                );

                if ($freteOpcoes === []) {
                    $freteErro = 'Não conseguimos calcular para esse CEP agora. Tente de novo em instantes.';
                }
            }
        }

        // Guia de medidas só entra na página quando a loja já mediu alguma peça.
        $guia = (new SizeGuideService(Connection::get()))->visible();

        // Avaliações aprovadas e o estado do formulário: só cliente logado que
        // ainda não avaliou esta peça vê os campos.
        $reviewServico = new ReviewService(Connection::get());
        $productReviews = $reviewServico->forProduct($id);
        $usuarioDaPagina = Auth::user();
        $productReviewLogged = $usuarioDaPagina !== null;
        $productReviewPurchased = $productReviewLogged
            && $reviewServico->hasPurchased((int) $usuarioDaPagina['id'], $id);
        $productReviewCanWrite = $productReviewPurchased
            && !$reviewServico->hasReviewed((int) $usuarioDaPagina['id'], $id);
        $productReviewSlug = (string) $product['slug'];

        $metaDescription = Seo::description(
            (string) $product['description'],
            sprintf('%s em %s, na cor %s, na Obsyrium Store.', $nome, (string) $product['material'], $cor)
        );
        $canonical = Seo::canonical('/produto/' . rawurlencode((string) $product['slug']));
        $structuredData = [Seo::product(
            $nome,
            $metaDescription,
            $canonical,
            array_map(static fn (array $imagem): string => (string) $imagem['src'], $imagens),
            $preco,
            $estoqueTotal > 0
        )];

        $productFrete = ['cep' => $freteCep, 'opcoes' => $freteOpcoes, 'erro' => $freteErro];

        $title = sprintf('%s — Obsyrium Store', $nome);
        $content = $basePath . '/resources/views/product/show.php';

        require $basePath . '/resources/views/layouts/site.php';
    }

    /**
     * Texto e estado do estoque para a etiqueta da página.
     *
     * @return array{label: string, state: string}
     */
    private function stock(int $quantity): array
    {
        if ($quantity === 0) {
            return ['label' => 'Esgotado', 'state' => 'out'];
        }

        if ($quantity <= self::LOW_STOCK) {
            return ['label' => sprintf('Últimas %d unidades', $quantity), 'state' => 'low'];
        }

        return ['label' => 'Em estoque', 'state' => 'in'];
    }
}

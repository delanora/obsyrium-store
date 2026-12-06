<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\AddressRepository;
use App\Repositories\StockMovementRepository;
use App\Support\Crypto;
use App\Support\Price;
use DateTimeImmutable;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Pedidos: fechamento da compra, histórico do cliente e operação no painel.
 *
 * O pedido é montado como um retrato: preço, nome, tamanho e SKU saem da
 * variação no momento da compra, e o endereço escolhido é copiado cifrado para
 * a própria linha do pedido. Nem a mudança de preço na loja nem a edição do
 * endereço no perfil reescrevem o que já foi vendido.
 *
 * Tudo acontece numa transação só: carrinho travado (FOR UPDATE), estoque
 * conferido e debitado, pedido e itens gravados e o carrinho esvaziado. Se
 * qualquer conferência falhar, nada fica pela metade. O cancelamento segue a
 * mesma regra e devolve as peças ao estoque.
 *
 * A cotação do frete fica de fora, antes do BEGIN: é ela que pode falar com o
 * Melhor Envio e renovar o OAuth, e nenhum registro fica travado esperando a
 * rede. O fechamento confere o retrato dessa cotação com dados locais e recusa
 * o pedido quando endereço, itens, preço, peso, configuração do frete ou prazo
 * deixaram de bater.
 */
final class OrderService
{
    /**
     * Situações do pedido, na ordem em que acontecem. O pagamento ainda não
     * existe, então todo pedido nasce em `aguardando_pagamento`.
     */
    public const STATUS_LABELS = [
        'aguardando_pagamento' => 'Aguardando pagamento',
        'pago' => 'Pago',
        'enviado' => 'Enviado',
        'entregue' => 'Entregue',
        'cancelado' => 'Cancelado',
    ];

    /**
     * Para onde cada situação pode ir. Não há volta: entregue e cancelado são
     * finais, e sair de `enviado` só para `entregue`.
     */
    public const NEXT_STATUSES = [
        'aguardando_pagamento' => ['pago', 'cancelado'],
        'pago' => ['enviado', 'cancelado'],
        'enviado' => ['entregue'],
        'entregue' => [],
        'cancelado' => [],
    ];

    /**
     * Prefixo do número que o cliente lê. O número sai do id: OBS-000042.
     */
    private const NUMBER_PREFIX = 'OBS-';

    private const HISTORY_LIMIT = 50;

    private const ADMIN_PER_PAGE = 25;

    /**
     * Motivo do cancelamento: uma frase cabe em 200 caracteres e três já dizem
     * alguma coisa ("errei o tamanho" tem 15). O painel mostra o texto
     * inteiro, sem cortar.
     */
    private const REASON_MIN = 3;

    /**
     * Contexto da cifra do endereço copiado para o pedido. O mesmo valor na
     * gravação e na leitura: o texto não abre em outro campo.
     */
    private const ADDRESS_CONTEXT = 'orders.address';

    private const REASON_LIMIT = 200;

    private const ORDER_COLUMNS = 'o.id,
                    o.number,
                    o.status,
                    o.pieces,
                    o.subtotal_cents,
                    o.shipping_cents,
                    o.coupon_code,
                    o.discount_cents,
                    o.total_cents,
                    o.created_at,
                    o.ship_label,
                    o.shipping_label,
                    o.tracking_code,
                    o.ship_recipient_encrypted,
                    o.ship_postal_code,
                    o.ship_street_encrypted,
                    o.ship_number_encrypted,
                    o.ship_complement_encrypted,
                    o.ship_district_encrypted,
                    o.ship_city_encrypted,
                    o.ship_state';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Cria o pedido a partir do carrinho, do endereço e da forma de entrega
     * escolhidos.
     *
     * A cotação do frete roda antes da transação: é ela que pode chamar o
     * Melhor Envio e renovar o OAuth, e nada fica travado enquanto a rede
     * responde. O retrato dessa cotação (usuário, endereço, itens, subtotal,
     * configuração do frete e expiração) volta em `$quote` e é conferido dentro
     * da transação, só com dados locais; qualquer divergência derruba o pedido
     * e pede que o cliente revise o checkout. Preço, total e frete nunca vêm do
     * navegador.
     *
     * @param array<string, mixed>|null $quote retrato guardado na sessão pelo checkout;
     *        null só nas chamadas internas, que cotam na hora
     * @param string|null $intent identificador opaco da renderização que gerou
     *        o retrato; um formulário de outra aba não fecha o pedido
     *
     * @return array{id: int, number: string}|array{error: string}
     */
    public function place(
        int $userId,
        int $addressId,
        string $shippingKey = '',
        string $couponCode = '',
        ?array $quote = null,
        ?string $intent = null
    ): array {
        if ($userId <= 0) {
            return ['error' => 'Entre na sua conta para finalizar a compra.'];
        }

        $enderecos = new AddressRepository($this->pdo);
        $endereco = $enderecos->findForUser($addressId, $userId);

        if ($endereco === null) {
            return ['error' => 'Escolha um endereço de entrega da sua conta.'];
        }

        $itens = $this->cartItems($userId);

        if ($itens === []) {
            return ['error' => 'Seu carrinho está vazio.'];
        }

        // Sem retrato guardado a chamada é interna (script, teste): cotamos
        // agora, ainda fora da transação. Retrato enviado mas incompleto não
        // vira cotação nova — é recusado como qualquer divergência.
        if ($quote === null) {
            // Chamada interna sem retrato: a cotação nasce agora, já com o
            // cupom que será conferido, para os valores apresentados baterem.
            $cotacao = $this->quoteForCheckout(
                $userId,
                $addressId,
                $endereco,
                $itens,
                $this->couponForQuote($userId, $couponCode, self::subtotalOf($itens))
            )['quote'];
        } else {
            $cotacao = self::quoteSnapshot($quote);

            if ($cotacao === null) {
                return ['error' => 'A cotação do frete não confere com este checkout. Confira o frete e finalize de novo.'];
            }
        }

        // O retrato carrega um id opaco da renderização que o originou: um
        // formulário de outra aba, ou de uma página já refeita, não fecha.
        if ($intent !== null && !hash_equals((string) $cotacao['token'], $intent)) {
            return ['error' => 'Este checkout está desatualizado. Confira o frete e o total e finalize de novo.'];
        }

        $opcao = self::pickOption($cotacao['options'], $shippingKey);

        if ($opcao === null) {
            return ['error' => 'A forma de entrega escolhida não vale para este endereço. Confira o frete e tente de novo.'];
        }

        $this->pdo->beginTransaction();

        try {
            // Mesma ordem de travamento de antes — itens por variante e, por
            // último, o cupom — com o endereço escolhido logo depois dos itens.
            $itens = $this->cartItems($userId, true);

            if ($itens === []) {
                $this->pdo->rollBack();

                return ['error' => 'Seu carrinho está vazio.'];
            }

            $enderecoAtual = $enderecos->findForUser($addressId, $userId, true);

            if ($enderecoAtual === null) {
                $this->pdo->rollBack();

                return ['error' => 'Escolha um endereço de entrega da sua conta.'];
            }

            $subtotal = self::subtotalOf($itens);

            if (!self::quoteMatches($cotacao, $userId, $addressId, $enderecoAtual, $itens, $subtotal)) {
                $this->pdo->rollBack();

                return ['error' => 'Os itens, os preços ou o endereço mudaram desde a cotação do frete. Confira o checkout e finalize de novo.'];
            }

            if ((int) $cotacao['expires_at'] <= time()) {
                $this->pdo->rollBack();

                return ['error' => 'A cotação do frete expirou. Confira o checkout e finalize de novo.'];
            }

            $frete = new ShippingService($this->pdo);

            // Configuração e taxa lidas uma vez: o mesmo retrato que confere a
            // assinatura remonta a modalidade, sem cotar de novo.
            $contexto = $frete->quoteContext(
                (string) $enderecoAtual['postal_code'],
                (string) $enderecoAtual['state']
            );

            if (!hash_equals((string) $cotacao['signature'], ShippingService::quoteSignatureFor($contexto))) {
                $this->pdo->rollBack();

                return ['error' => 'A configuração do frete mudou desde a cotação. Confira o checkout e finalize de novo.'];
            }

            // Modalidade conferida só com a tabela e as escolhas da loja: nada
            // de cotar de novo com registro travado.
            $opcao = $frete->revalidatedOptionFrom($contexto, $subtotal, $opcao);

            if ($opcao === null) {
                $this->pdo->rollBack();

                return ['error' => 'A forma de entrega escolhida não vale mais para este endereço. Confira o frete e tente de novo.'];
            }

            $erro = $this->checkStock($itens);

            if ($erro !== null) {
                $this->pdo->rollBack();

                return ['error' => $erro];
            }

            $pecas = 0;

            foreach ($itens as $item) {
                $pecas += (int) $item['quantity'];
            }

            // O cupom é conferido aqui dentro, com a linha travada: é o que
            // impede dois pedidos simultâneos passarem pelo último uso restante.
            $cupom = null;
            $desconto = 0;

            if (trim($couponCode) !== '') {
                $avaliacao = (new CouponService($this->pdo))
                    ->evaluate($couponCode, $userId, $subtotal, true);

                if (isset($avaliacao['error'])) {
                    $this->pdo->rollBack();

                    return ['error' => $avaliacao['error']];
                }

                $cupom = $avaliacao['coupon'];
                $desconto = $avaliacao['discount_cents'];
            }

            // O que o cliente viu tem de ser o que será gravado: cupom trocado
            // em outra aba, desconto ou total diferente derubam o pedido antes
            // de qualquer gravação — nada de cupom consumido ou estoque baixado.
            $erroValores = self::valuesChanged($cotacao, $subtotal, $desconto, $cupom, $opcao);

            if ($erroValores !== null) {
                $this->pdo->rollBack();

                return ['error' => $erroValores];
            }

            [$orderId, $numero] = $this->insertOrder($userId, $enderecoAtual, $subtotal, $pecas, $opcao, $desconto, $cupom);
            $this->insertItems($orderId, $itens);
            $this->debitStock($itens, $orderId, $numero);

            if ($cupom !== null) {
                (new CouponService($this->pdo))->redeem((int) $cupom['id'], $orderId, $userId);
            }

            $this->clearCart($userId);

            $this->pdo->commit();

            return ['id' => $orderId, 'number' => $numero];
        } catch (Throwable $erro) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $erro;
        }
    }

    /**
     * Cotação de um endereço para a tela do checkout, junto do retrato que o
     * fechamento confere. Pode chamar o Melhor Envio: rode fora de transação e
     * guarde o retrato na sessão.
     *
     * @param array<string, mixed>       $endereco
     * @param list<array<string, mixed>> $itens
     *
     * @return array{
     *     options: list<array{key: string, label: string, price_cents: int, price_label: string, days: string, note: string}>,
     *     quote: array<string, mixed>
     * }
     */
    public function quoteForCheckout(
        int $userId,
        int $addressId,
        array $endereco,
        array $itens,
        ?array $coupon = null,
        ?string $token = null
    ): array {
        $subtotal = self::subtotalOf($itens);
        $cotacao = (new ShippingService($this->pdo))->quoteForCheckout(
            (string) ($endereco['postal_code'] ?? ''),
            $subtotal,
            $itens,
            (string) ($endereco['state'] ?? '')
        );

        $codigo = $coupon === null ? '' : trim((string) ($coupon['code'] ?? ''));
        $desconto = $coupon === null ? 0 : Price::discount($subtotal, (int) ($coupon['discount_cents'] ?? 0));

        // Total de cada modalidade como o cliente vê na tela: o fechamento
        // confere exatamente estes números antes de gravar o pedido.
        $frete = [];

        foreach ($cotacao['options'] as $opcao) {
            $frete[(string) $opcao['key']] = [
                'price_cents' => (int) $opcao['price_cents'],
                'total_cents' => Price::total($subtotal, $desconto, (int) $opcao['price_cents']),
            ];
        }

        return [
            'options' => $cotacao['options'],
            'quote' => [
                'user_id' => $userId,
                'address_id' => $addressId,
                'address' => self::addressStamp($endereco),
                'items' => self::itemsStamp($itens),
                'subtotal_cents' => $subtotal,
                'postal_code' => (string) ($endereco['postal_code'] ?? ''),
                'state' => (string) ($endereco['state'] ?? ''),
                'signature' => $cotacao['signature'],
                'expires_at' => $cotacao['expires_at'],
                'options' => $cotacao['options'],
                'coupon_code' => $codigo,
                'discount_cents' => $desconto,
                'shipping' => $frete,
                'token' => $token !== null && $token !== '' ? $token : bin2hex(random_bytes(16)),
            ],
        ];
    }

    /**
     * Cupom que uma cotação interna deve considerar. A avaliação aqui é só
     * para os valores do retrato; quem decide no fechamento é o `evaluate()`
     * travado, dentro da transação.
     *
     * @return array{code: string, discount_cents: int}|null
     */
    private function couponForQuote(int $userId, string $couponCode, int $subtotal): ?array
    {
        if (trim($couponCode) === '') {
            return null;
        }

        $avaliacao = (new CouponService($this->pdo))->evaluate($couponCode, $userId, $subtotal);

        if (isset($avaliacao['error'])) {
            return null;
        }

        return [
            'code' => (string) $avaliacao['coupon']['code'],
            'discount_cents' => (int) $avaliacao['discount_cents'],
        ];
    }

    /**
     * Impressão do endereço que a cotação usou: qualquer edição no cadastro
     * (CEP, UF, rua, destinatário) invalida o frete mostrado.
     *
     * @param array<string, mixed> $endereco
     */
    public static function addressStamp(array $endereco): string
    {
        return hash('sha256', (string) json_encode([
            (int) ($endereco['id'] ?? 0),
            (string) ($endereco['postal_code'] ?? ''),
            (string) ($endereco['state'] ?? ''),
            (string) ($endereco['recipient'] ?? ''),
            (string) ($endereco['street'] ?? ''),
            (string) ($endereco['number'] ?? ''),
            (string) ($endereco['complement'] ?? ''),
            (string) ($endereco['district'] ?? ''),
            (string) ($endereco['city'] ?? ''),
        ]));
    }

    /**
     * Impressão dos itens que a cotação usou: variante, quantidade, preço
     * unitário e peso. Basta um deles mudar para o frete e o subtotal mostrados
     * deixarem de valer. A ordem é a da variante, para a tela e o fechamento
     * gerarem a mesma impressão.
     *
     * @param list<array<string, mixed>> $itens
     */
    public static function itemsStamp(array $itens): string
    {
        $retrato = [];

        foreach ($itens as $item) {
            $retrato[] = [
                (int) $item['variant_id'],
                (int) $item['quantity'],
                (int) $item['price_cents'],
                (int) ($item['weight_grams'] ?? 0),
            ];
        }

        usort($retrato, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return hash('sha256', (string) json_encode($retrato));
    }

    /**
     * Pedidos do cliente, do mais novo para o mais antigo, com os itens e o
     * endereço de entrega já decifrado e formatado para a aba Compras.
     *
     * @return list<array<string, mixed>>
     */
    public function ordersForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        $consulta = $this->pdo->prepare(
            'SELECT ' . self::ORDER_COLUMNS . '
               FROM orders o
              WHERE o.user_id = :user
              ORDER BY o.created_at DESC, o.id DESC
              LIMIT :limite'
        );

        $consulta->bindValue(':user', $userId, PDO::PARAM_INT);
        $consulta->bindValue(':limite', self::HISTORY_LIMIT, PDO::PARAM_INT);
        $consulta->execute();

        $linhas = $consulta->fetchAll();

        if ($linhas === []) {
            return [];
        }

        $itensPorPedido = $this->itemsForOrders($this->ids($linhas));

        return array_map(
            fn (array $linha): array => $this->hydrateOrder($linha, $itensPorPedido[(int) $linha['id']] ?? []),
            $linhas
        );
    }

    /**
     * Histórico completo, sem o corte de 50 da tela, para a exportação dos
     * dados do cliente (LGPD).
     *
     * @return list<array<string, mixed>>
     */
    public function exportForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        $consulta = $this->pdo->prepare(
            'SELECT ' . self::ORDER_COLUMNS . '
               FROM orders o
              WHERE o.user_id = :user
              ORDER BY o.created_at DESC, o.id DESC'
        );

        $consulta->bindValue(':user', $userId, PDO::PARAM_INT);
        $consulta->execute();

        $linhas = $consulta->fetchAll();

        if ($linhas === []) {
            return [];
        }

        $itensPorPedido = $this->itemsForOrders($this->ids($linhas));

        return array_map(
            fn (array $linha): array => $this->hydrateOrder($linha, $itensPorPedido[(int) $linha['id']] ?? []),
            $linhas
        );
    }

    /**
     * Pedidos que ainda dependem da conta para acontecer, agrupados por
     * situação: enquanto houver um deles, a exclusão do cadastro é recusada, e
     * o texto da recusa muda conforme o que o cliente consegue fazer sozinho.
     *
     * @return array<string, int>
     */
    public function openStatusesForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        $consulta = $this->pdo->prepare(
            "SELECT status, COUNT(*) AS total
               FROM orders
              WHERE user_id = :user
                AND status NOT IN ('entregue', 'cancelado')
              GROUP BY status"
        );

        $consulta->bindValue(':user', $userId, PDO::PARAM_INT);
        $consulta->execute();

        $porSituacao = [];

        foreach ($consulta->fetchAll() as $linha) {
            $porSituacao[(string) $linha['status']] = (int) $linha['total'];
        }

        return $porSituacao;
    }

    /**
     * Tira do pedido o endereço e o destinatário, mantendo o registro da venda
     * (itens, valores, situação e a UF da entrega). Roda na transação do
     * fechamento da conta.
     */
    public function anonymizeAddresses(int $userId): void
    {
        $consulta = $this->pdo->prepare(
            "UPDATE orders
                SET ship_label = 'Endereço removido',
                    ship_recipient_encrypted = :recipient,
                    ship_postal_code = '00000000',
                    ship_street_encrypted = :street,
                    ship_number_encrypted = :numero,
                    ship_complement_encrypted = NULL,
                    ship_district_encrypted = :district,
                    ship_city_encrypted = :city
              WHERE user_id = :user"
        );

        $consulta->bindValue(':recipient', Crypto::encrypt('Cliente removido', self::ADDRESS_CONTEXT . '.recipient'));
        $consulta->bindValue(':street', Crypto::encrypt('Endereço removido', self::ADDRESS_CONTEXT . '.street'));
        $consulta->bindValue(':numero', Crypto::encrypt('s/n', self::ADDRESS_CONTEXT . '.number'));
        $consulta->bindValue(':district', Crypto::encrypt('-', self::ADDRESS_CONTEXT . '.district'));
        $consulta->bindValue(':city', Crypto::encrypt('-', self::ADDRESS_CONTEXT . '.city'));
        $consulta->bindValue(':user', $userId, PDO::PARAM_INT);
        $consulta->execute();
    }

    /**
     * Um pedido do próprio cliente, para a tela de confirmação. Pedido de outra
     * pessoa responde null, igual a um número que não existe — a tela não conta
     * se o pedido é de outro cliente.
     *
     * @return array<string, mixed>|null
     */
    public function orderForUser(int $userId, string $number): ?array
    {
        if ($userId <= 0 || $number === '') {
            return null;
        }

        $consulta = $this->pdo->prepare(
            'SELECT ' . self::ORDER_COLUMNS . '
               FROM orders o
              WHERE o.user_id = :user
                AND o.number = :numero
              LIMIT 1'
        );

        $consulta->bindValue(':user', $userId, PDO::PARAM_INT);
        $consulta->bindValue(':numero', $number);
        $consulta->execute();

        $linha = $consulta->fetch();

        if ($linha === false) {
            return null;
        }

        $itens = $this->itemsForOrders([(int) $linha['id']]);

        return $this->hydrateOrder($linha, $itens[(int) $linha['id']] ?? []);
    }

    /**
     * Uma página da lista do painel, com busca por número, nome ou e-mail e
     * filtro por período, além da situação. Sem filtro nenhum, é o histórico
     * inteiro do mais novo para o mais antigo, 25 por página.
     *
     * Os filtros chegam crus da query string e são normalizados aqui: situação
     * fora da lista, busca vazia e data inválida simplesmente não entram no
     * WHERE. As datas são comparadas com o dia inteiro de `created_at`, então
     * "de 01/03 até 01/03" traz o dia 1º completo.
     *
     * @return array{
     *     itens: list<array<string, mixed>>,
     *     total: int,
     *     pagina: int,
     *     paginas: int,
     *     porPagina: int,
     *     inicio: int,
     *     fim: int,
     *     status: string,
     *     busca: string,
     *     de: string,
     *     ate: string
     * }
     */
    public function adminOrders(
        string $status = '',
        string $search = '',
        string $from = '',
        string $to = '',
        int $page = 1
    ): array {
        $filtros = $this->adminOrderFilters($status, $search, $from, $to);
        $origem = $filtros['origem'];
        $parametros = $filtros['parametros'];
        $pagina = max(1, $page);

        $contagem = $this->pdo->prepare('SELECT COUNT(*)' . $origem);
        $contagem->execute($parametros);
        $total = (int) $contagem->fetchColumn();

        $paginas = max(1, (int) ceil($total / self::ADMIN_PER_PAGE));
        $pagina = min($pagina, $paginas);
        $offset = ($pagina - 1) * self::ADMIN_PER_PAGE;

        $consulta = $this->pdo->prepare(
            'SELECT ' . self::ORDER_COLUMNS . ',
                    u.name AS customer_name,
                    u.email AS customer_email' . $origem . '
              ORDER BY o.created_at DESC, o.id DESC
              LIMIT :limite OFFSET :offset'
        );

        foreach ($parametros as $marcador => $valor) {
            $consulta->bindValue($marcador, $valor);
        }

        $consulta->bindValue(':limite', self::ADMIN_PER_PAGE, PDO::PARAM_INT);
        $consulta->bindValue(':offset', $offset, PDO::PARAM_INT);
        $consulta->execute();

        $linhas = $consulta->fetchAll();
        $itensPorPedido = $linhas === [] ? [] : $this->itemsForOrders($this->ids($linhas));

        return [
            'itens' => array_map(
                fn (array $linha): array => $this->hydrateOrder($linha, $itensPorPedido[(int) $linha['id']] ?? []),
                $linhas
            ),
            'total' => $total,
            'pagina' => $pagina,
            'paginas' => $paginas,
            'porPagina' => self::ADMIN_PER_PAGE,
            'inicio' => $total === 0 ? 0 : $offset + 1,
            'fim' => min($offset + self::ADMIN_PER_PAGE, $total),
            'status' => $filtros['status'],
            'busca' => $filtros['busca'],
            'de' => $filtros['de'],
            'ate' => $filtros['ate'],
        ];
    }

    /**
     * Todas as linhas que casam com os filtros da lista, sem paginar: é o que o
     * CSV do painel baixa. Mesmas regras de `adminOrders()`, só sem LIMIT.
     *
     * @return list<array<string, mixed>>
     */
    public function adminOrdersForExport(
        string $status = '',
        string $search = '',
        string $from = '',
        string $to = ''
    ): array {
        $filtros = $this->adminOrderFilters($status, $search, $from, $to);

        $consulta = $this->pdo->prepare(
            'SELECT ' . self::ORDER_COLUMNS . ',
                    u.name AS customer_name,
                    u.email AS customer_email' . $filtros['origem'] . '
              ORDER BY o.created_at DESC, o.id DESC'
        );
        $consulta->execute($filtros['parametros']);

        $linhas = $consulta->fetchAll();

        if ($linhas === []) {
            return [];
        }

        $itensPorPedido = $this->itemsForOrders($this->ids($linhas));

        return array_map(
            fn (array $linha): array => $this->hydrateOrder($linha, $itensPorPedido[(int) $linha['id']] ?? []),
            $linhas
        );
    }

    /**
     * Normaliza situação, busca e período e monta o WHERE usado pela listagem e
     * pelo CSV, para as duas nunca divergirem.
     *
     * @return array{
     *     origem: string,
     *     parametros: array<string, string>,
     *     status: string,
     *     busca: string,
     *     de: string,
     *     ate: string
     * }
     */
    private function adminOrderFilters(string $status, string $search, string $from, string $to): array
    {
        $filtro = isset(self::STATUS_LABELS[$status]) ? $status : '';
        $busca = mb_substr(trim($search), 0, 80);
        $de = self::dateFilter($from);
        $ate = self::dateFilter($to);

        $condicoes = [];
        $parametros = [];

        if ($filtro !== '') {
            $condicoes[] = 'o.status = :status';
            $parametros[':status'] = $filtro;
        }

        if ($busca !== '') {
            $termo = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $busca) . '%';
            $condicoes[] = '(o.number LIKE :buscaNumero OR u.name LIKE :buscaNome OR u.email LIKE :buscaEmail)';
            $parametros[':buscaNumero'] = $termo;
            $parametros[':buscaNome'] = $termo;
            $parametros[':buscaEmail'] = $termo;
        }

        if ($de !== '') {
            $condicoes[] = 'o.created_at >= :de';
            $parametros[':de'] = $de . ' 00:00:00';
        }

        if ($ate !== '') {
            $condicoes[] = 'o.created_at <= :ate';
            $parametros[':ate'] = $ate . ' 23:59:59';
        }

        $where = $condicoes === [] ? '' : ' WHERE ' . implode(' AND ', $condicoes);

        return [
            'origem' => ' FROM orders o INNER JOIN users u ON u.id = o.user_id' . $where,
            'parametros' => $parametros,
            'status' => $filtro,
            'busca' => $busca,
            'de' => $de,
            'ate' => $ate,
        ];
    }

    /**
     * Aceita só data no formato do `<input type="date">` que existe de verdade
     * (2026-02-30 não passa). Qualquer outra coisa vira filtro vazio.
     */
    private static function dateFilter(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        $data = DateTimeImmutable::createFromFormat('Y-m-d', $value);

        return $data !== false && $data->format('Y-m-d') === $value ? $value : '';
    }

    /**
     * Pedido único para a tela de detalhe do painel.
     *
     * @return array<string, mixed>|null
     */
    public function adminOrder(string $number): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT ' . self::ORDER_COLUMNS . ',
                    u.name AS customer_name,
                    u.email AS customer_email
               FROM orders o
               INNER JOIN users u ON u.id = o.user_id
              WHERE o.number = :number
              LIMIT 1'
        );

        $consulta->bindValue(':number', $number);
        $consulta->execute();

        $linha = $consulta->fetch();

        if ($linha === false) {
            return null;
        }

        $itens = $this->itemsForOrders([(int) $linha['id']]);

        $pedido = $this->hydrateOrder($linha, $itens[(int) $linha['id']] ?? []);
        $pedido['history'] = $this->historyForOrder((int) $linha['id']);

        return $pedido;
    }

    /**
     * Muda a situação do pedido. Cancelar devolve as peças ao estoque na mesma
     * transação, uma única vez: a situação é travada por FOR UPDATE antes de
     * qualquer gravação, então dois cliques no botão não somam estoque duas
     * vezes. Toda mudança vira uma linha do histórico; cancelar exige o motivo.
     *
     * @param string $actorName nome do administrador que está no painel
     *
     * @return string|null mensagem de erro, ou null quando mudou
     */
    public function changeStatus(string $number, string $status, string $reason = '', string $actorName = ''): ?string
    {
        if (!isset(self::STATUS_LABELS[$status])) {
            return 'Situação inválida.';
        }

        $motivo = $status === 'cancelado' ? self::cancelReason($reason) : self::note($reason);

        if ($status === 'cancelado' && $motivo === null) {
            return 'Conte o motivo do cancelamento (de 3 a 200 caracteres).';
        }

        $this->pdo->beginTransaction();

        try {
            $consulta = $this->pdo->prepare(
                'SELECT id, status FROM orders WHERE number = :number LIMIT 1 FOR UPDATE'
            );

            $consulta->bindValue(':number', $number);
            $consulta->execute();

            $pedido = $consulta->fetch();

            if ($pedido === false) {
                $this->pdo->rollBack();

                return 'Pedido não encontrado.';
            }

            $atual = (string) $pedido['status'];

            if ($atual === $status) {
                $this->pdo->rollBack();

                return sprintf('O pedido já está como %s.', mb_strtolower(self::statusLabel($status)));
            }

            if (!in_array($status, self::NEXT_STATUSES[$atual] ?? [], true)) {
                $this->pdo->rollBack();

                return sprintf(
                    'Não é possível passar de %s para %s.',
                    mb_strtolower(self::statusLabel($atual)),
                    mb_strtolower(self::statusLabel($status))
                );
            }

            $atualizar = $this->pdo->prepare('UPDATE orders SET status = :status WHERE id = :id');
            $atualizar->bindValue(':status', $status);
            $atualizar->bindValue(':id', (int) $pedido['id'], PDO::PARAM_INT);
            $atualizar->execute();

            if ($status === 'cancelado') {
                $this->returnStock(
                    (int) $pedido['id'],
                    'loja',
                    $actorName,
                    sprintf('Pedido cancelado: %s', (string) $motivo)
                );
            }

            $this->recordEvent((int) $pedido['id'], $atual, $status, 'loja', $actorName, $motivo);

            $this->pdo->commit();

            return null;
        } catch (Throwable $erro) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $erro;
        }
    }

    /**
     * Confere o formato do retrato vindo da sessão. Devolve null quando falta
     * algum campo — o fechamento trata isso como retrato inválido, nunca como
     * permissão para cotar de novo.
     *
     * @param array<string, mixed>|null $quote
     *
     * @return array<string, mixed>|null
     */
    private static function quoteSnapshot(?array $quote): ?array
    {
        if ($quote === null) {
            return null;
        }

        $campos = [
            'user_id', 'address_id', 'address', 'items', 'subtotal_cents', 'postal_code', 'state',
            'signature', 'expires_at', 'options', 'coupon_code', 'discount_cents', 'shipping', 'token',
        ];

        foreach ($campos as $campo) {
            if (!array_key_exists($campo, $quote)) {
                return null;
            }
        }

        if (!is_array($quote['options'])
            || !is_array($quote['shipping'])
            || !is_string($quote['token'])
            || $quote['token'] === ''
        ) {
            return null;
        }

        return $quote;
    }

    /**
     * O cupom, o desconto e o total apresentados batem com os recalculados no
     * fechamento? Devolve a mensagem de recusa, ou null quando tudo confere.
     *
     * @param array<string, mixed>      $cotacao
     * @param array<string, mixed>|null $cupom
     * @param array<string, mixed>      $opcao
     */
    private static function valuesChanged(
        array $cotacao,
        int $subtotal,
        int $desconto,
        ?array $cupom,
        array $opcao
    ): ?string {
        $codigo = $cupom === null ? '' : (string) $cupom['code'];

        if ((string) $cotacao['coupon_code'] !== $codigo) {
            return 'O cupom do pedido mudou desde o checkout. Confira o cupom e finalize de novo.';
        }

        if ((int) $cotacao['discount_cents'] !== $desconto) {
            return 'O desconto do pedido mudou desde o checkout. Confira o cupom e finalize de novo.';
        }

        $apresentado = $cotacao['shipping'][(string) $opcao['key']] ?? null;
        $total = Price::total($subtotal, $desconto, (int) $opcao['price_cents']);

        if (!is_array($apresentado)
            || (int) ($apresentado['price_cents'] ?? -1) !== (int) $opcao['price_cents']
            || (int) ($apresentado['total_cents'] ?? -1) !== $total
        ) {
            return 'O total do pedido mudou desde o checkout. Confira os valores e finalize de novo.';
        }

        return null;
    }

    /**
     * O retrato da cotação ainda corresponde ao que está no banco? Compara o
     * usuário, o endereço escolhido, o subtotal e as impressões do endereço e
     * dos itens — tudo com dados locais.
     *
     * @param array<string, mixed>       $cotacao
     * @param array<string, mixed>       $endereco
     * @param list<array<string, mixed>> $itens
     */
    private static function quoteMatches(
        array $cotacao,
        int $userId,
        int $addressId,
        array $endereco,
        array $itens,
        int $subtotal
    ): bool {
        return (int) $cotacao['user_id'] === $userId
            && (int) $cotacao['address_id'] === $addressId
            && (int) $cotacao['subtotal_cents'] === $subtotal
            && hash_equals((string) $cotacao['address'], self::addressStamp($endereco))
            && hash_equals((string) $cotacao['items'], self::itemsStamp($itens));
    }

    /**
     * A opção escolhida entre as cotadas: a chave informada ou, sem escolha, a
     * primeira — a mesma regra de antes. Chave explícita que não existe não
     * vira outra modalidade: devolve null e o pedido não fecha.
     *
     * @param list<array{key: string, label: string, price_cents: int, price_label: string, days: string, note: string}> $options
     *
     * @return array{key: string, label: string, price_cents: int, price_label: string, days: string, note: string}|null
     */
    private static function pickOption(array $options, string $shippingKey): ?array
    {
        if ($options === []) {
            return null;
        }

        if ($shippingKey === '') {
            return $options[0];
        }

        foreach ($options as $opcao) {
            if (($opcao['key'] ?? '') === $shippingKey) {
                return $opcao;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $itens
     */
    private static function subtotalOf(array $itens): int
    {
        return Price::subtotal($itens);
    }

    /**
     * Guarda o código de rastreio do pedido. Devolve a mensagem de erro, ou
     * null quando salvou.
     */
    public function saveTracking(string $number, string $code): ?string
    {
        $codigo = trim($code);

        if (mb_strlen($codigo) > 60) {
            return 'Código de rastreio: até 60 caracteres.';
        }

        if ($codigo !== '' && preg_match('/^[A-Za-z0-9 .-]+$/', $codigo) !== 1) {
            return 'Código de rastreio: use letras, números, ponto, hífen ou espaço.';
        }

        $existe = $this->pdo->prepare('SELECT 1 FROM orders WHERE number = :numero LIMIT 1');
        $existe->execute([':numero' => $number]);

        if ($existe->fetchColumn() === false) {
            return 'Pedido não encontrado.';
        }

        $this->pdo->prepare('UPDATE orders SET tracking_code = :codigo WHERE number = :numero')
            ->execute([':codigo' => $codigo, ':numero' => $number]);

        return null;
    }

    /**
     * Cancelamento pelo próprio cliente, só enquanto o pedido aguarda
     * pagamento — depois disso, quem decide é a loja. A peça volta ao estoque
     * na mesma transação e o motivo contado pelo cliente entra no histórico.
     * Devolve a mensagem de erro, ou null quando cancelou.
     */
    public function cancelForUser(int $userId, string $number, string $reason = ''): ?string
    {
        if ($userId <= 0 || $number === '') {
            return 'Pedido não encontrado.';
        }

        $motivo = self::cancelReason($reason);

        if ($motivo === null) {
            return 'Conte o motivo do cancelamento (de 3 a 200 caracteres).';
        }

        $this->pdo->beginTransaction();

        try {
            $consulta = $this->pdo->prepare(
                'SELECT id, status FROM orders
                  WHERE user_id = :user AND number = :numero
                  LIMIT 1 FOR UPDATE'
            );

            $consulta->execute([':user' => $userId, ':numero' => $number]);
            $pedido = $consulta->fetch();

            if ($pedido === false) {
                $this->pdo->rollBack();

                return 'Pedido não encontrado.';
            }

            if ((string) $pedido['status'] !== 'aguardando_pagamento') {
                $this->pdo->rollBack();

                return 'Este pedido já saiu do aguardando pagamento. Fale com a loja para cancelar.';
            }

            $this->pdo->prepare("UPDATE orders SET status = 'cancelado' WHERE id = :id")
                ->execute([':id' => (int) $pedido['id']]);

            $this->returnStock(
                (int) $pedido['id'],
                'cliente',
                '',
                sprintf('Pedido cancelado: %s', (string) $motivo)
            );

            $this->recordEvent((int) $pedido['id'], 'aguardando_pagamento', 'cancelado', 'cliente', '', $motivo);

            $this->pdo->commit();

            return null;
        } catch (Throwable $erro) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $erro;
        }
    }

    /**
     * Histórico do pedido, do mais antigo para o mais novo. O autor já sai
     * pronto para a tela ("Cliente", "Loja · Felipe"), porque quem sabe quem
     * mudou é o serviço, não a view.
     *
     * @return list<array<string, mixed>>
     */
    public function historyForOrder(int $orderId): array
    {
        $consulta = $this->pdo->prepare(
            'SELECT from_status, to_status, actor, actor_name, reason, created_at
               FROM order_events
              WHERE order_id = :pedido
              ORDER BY created_at ASC, id ASC'
        );

        $consulta->bindValue(':pedido', $orderId, PDO::PARAM_INT);
        $consulta->execute();

        $historico = [];

        foreach ($consulta->fetchAll() as $linha) {
            $de = (string) ($linha['from_status'] ?? '');
            $nome = trim((string) ($linha['actor_name'] ?? ''));

            $historico[] = [
                'date' => date('d/m/Y H:i', strtotime((string) $linha['created_at'])),
                'from' => $de !== '' ? self::statusLabel($de) : '',
                'to' => self::statusLabel((string) $linha['to_status']),
                'actor' => (string) $linha['actor'] === 'cliente' ? 'Cliente' : 'Loja',
                'actor_name' => $nome,
                'reason' => (string) ($linha['reason'] ?? ''),
            ];
        }

        return $historico;
    }

    /**
     * Motivo do cancelamento que ficou no histórico: a última linha que levou
     * o pedido para Cancelado e trouxe texto. Serve ao aviso por e-mail, que
     * repete o motivo registrado em vez de pedir que alguém digite de novo.
     * Devolve '' quando o histórico não tem a linha (não deveria acontecer).
     *
     * @param array<string, mixed> $order pedido no formato de `adminOrder()`
     */
    public static function cancelReasonFromHistory(array $order): string
    {
        $motivo = '';

        foreach ((array) ($order['history'] ?? []) as $evento) {
            if ((string) ($evento['to'] ?? '') === self::STATUS_LABELS['cancelado']
                && (string) ($evento['reason'] ?? '') !== ''
            ) {
                $motivo = (string) $evento['reason'];
            }
        }

        return $motivo;
    }

    /**
     * Grava uma linha do histórico. Roda dentro da transação que acabou de
     * mudar a situação, para o histórico não contar mudança que não aconteceu.
     */
    private function recordEvent(
        int $orderId,
        string $from,
        string $to,
        string $actor,
        string $actorName = '',
        ?string $reason = null
    ): void {
        $nome = trim($actorName);

        $this->pdo->prepare(
            'INSERT INTO order_events (order_id, from_status, to_status, actor, actor_name, reason)
             VALUES (:pedido, :de, :para, :autor, :nome, :motivo)'
        )->execute([
            ':pedido' => $orderId,
            ':de' => $from,
            ':para' => $to,
            ':autor' => $actor,
            ':nome' => $nome !== '' ? mb_substr($nome, 0, 80) : null,
            ':motivo' => $reason,
        ]);
    }

    /**
     * Motivo do cancelamento: texto livre aparado, de 3 a 200 caracteres.
     * Devolve null quando não serve, e aí o cancelamento não acontece — melhor
     * recusar do que guardar um histórico com "." no lugar do motivo.
     */
    private static function cancelReason(string $reason): ?string
    {
        $texto = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');
        $tamanho = mb_strlen($texto);

        if ($tamanho < self::REASON_MIN || $tamanho > self::REASON_LIMIT) {
            return null;
        }

        return $texto;
    }

    /**
     * Nota opcional da mudança de situação — o motivo só é obrigatório no
     * cancelamento. Junta os espaços, apara e corta no limite da coluna.
     */
    private static function note(string $reason): ?string
    {
        $texto = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');

        return $texto === '' ? null : mb_substr($texto, 0, self::REASON_LIMIT);
    }

    public static function statusLabel(string $status): string
    {
        return self::STATUS_LABELS[$status] ?? 'Em análise';
    }

    /**
     * Situações possíveis a partir da atual, com o rótulo já pronto para o
     * formulário do painel.
     *
     * @return array<string, string>
     */
    public static function nextStatuses(string $status): array
    {
        $opcoes = [];

        foreach (self::NEXT_STATUSES[$status] ?? [] as $proximo) {
            $opcoes[$proximo] = self::statusLabel($proximo);
        }

        return $opcoes;
    }

    /**
     * Itens do carrinho com as linhas travadas para o fechamento.
     *
     * Com `$lock`, precisa rodar dentro da transação: o FOR UPDATE impede que
     * duas abas fechem o mesmo carrinho ao mesmo tempo e vendam o mesmo estoque
     * duas vezes. A ordem por variante mantém a ordem de travamento estável, o
     * que evita deadlock com o CartService. Sem `$lock` é a mesma leitura que a
     * cotação usa antes de abrir a transação.
     *
     * @return list<array<string, mixed>>
     */
    private function cartItems(int $userId, bool $lock = false): array
    {
        $consulta = $this->pdo->prepare(
            'SELECT ci.variant_id,
                    ci.quantity,
                    v.size,
                    v.sku,
                    p.name,
                    p.slug,
                    p.price_cents,
                    p.weight_grams,
                    p.is_active,
                    COALESCE(s.quantity, 0) AS stock_quantity,
                    COALESCE(s.reserved, 0) AS stock_reserved
               FROM cart_items ci
               INNER JOIN carts c ON c.id = ci.cart_id
               INNER JOIN product_variants v ON v.id = ci.variant_id
               INNER JOIN products p ON p.id = v.product_id
               LEFT JOIN stock s ON s.variant_id = v.id
              WHERE c.user_id = :user
              ORDER BY ci.variant_id' . ($lock ? ' FOR UPDATE' : '')
        );

        $consulta->bindValue(':user', $userId, PDO::PARAM_INT);
        $consulta->execute();

        return $consulta->fetchAll();
    }

    /**
     * @param list<array<string, mixed>> $itens
     */
    private function checkStock(array $itens): ?string
    {
        foreach ($itens as $item) {
            $tamanho = (string) $item['size'];
            $nome = (string) $item['name'];

            if ((int) $item['is_active'] !== 1) {
                return sprintf('%s (tamanho %s) saiu da loja. Remova o item para continuar.', $nome, $tamanho);
            }

            $disponivel = max(0, (int) $item['stock_quantity'] - (int) $item['stock_reserved']);
            $quantidade = (int) $item['quantity'];

            if ($quantidade <= $disponivel) {
                continue;
            }

            if ($disponivel === 0) {
                return sprintf('O tamanho %s de %s esgotou. Remova o item para continuar.', $tamanho, $nome);
            }

            return $disponivel === 1
                ? sprintf('Resta 1 unidade do tamanho %s de %s. Ajuste a quantidade.', $tamanho, $nome)
                : sprintf('Restam %d unidades do tamanho %s de %s. Ajuste a quantidade.', $disponivel, $tamanho, $nome);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $endereco
     * @param array{key: string, label: string, price_cents: int, price_label: string, days: string, note: string} $opcao
     *
     * @return array{0: int, 1: string}
     */
    private function insertOrder(
        int $userId,
        array $endereco,
        int $subtotal,
        int $pecas,
        array $opcao,
        int $desconto = 0,
        ?array $cupom = null,
    ): array
    {
        $frete = $opcao['price_cents'];
        // O número legível nasce do id, que só existe depois do INSERT: a linha
        // entra com um marcador aleatório e é renomeada logo em seguida, ainda
        // dentro da transação. A coluna continua NOT NULL e UNIQUE.
        $consulta = $this->pdo->prepare(
            'INSERT INTO orders
                (number, user_id, status, pieces, subtotal_cents, shipping_cents, coupon_id, coupon_code, discount_cents, total_cents,
                 ship_label, shipping_label, ship_recipient_encrypted, ship_postal_code, ship_street_encrypted,
                 ship_number_encrypted, ship_complement_encrypted, ship_district_encrypted,
                 ship_city_encrypted, ship_state)
             VALUES
                (:marcador, :user, :status, :pieces, :subtotal, :frete, :coupon_id, :coupon_code, :desconto, :total,
                 :label, :shipping_label, :recipient, :postal_code, :street, :numero_endereco, :complement,
                 :district, :city, :state)'
        );

        $consulta->bindValue(':marcador', 'tmp-' . bin2hex(random_bytes(8)));
        $consulta->bindValue(':user', $userId, PDO::PARAM_INT);
        $consulta->bindValue(':status', 'aguardando_pagamento');
        $consulta->bindValue(':pieces', $pecas, PDO::PARAM_INT);
        $consulta->bindValue(':subtotal', $subtotal, PDO::PARAM_INT);
        $consulta->bindValue(':frete', $frete, PDO::PARAM_INT);
        $consulta->bindValue(':desconto', $desconto, PDO::PARAM_INT);
        $consulta->bindValue(':total', Price::total($subtotal, $desconto, $frete), PDO::PARAM_INT);

        if ($cupom === null) {
            $consulta->bindValue(':coupon_id', null, PDO::PARAM_NULL);
            $consulta->bindValue(':coupon_code', null, PDO::PARAM_NULL);
        } else {
            $consulta->bindValue(':coupon_id', (int) $cupom['id'], PDO::PARAM_INT);
            $consulta->bindValue(':coupon_code', (string) $cupom['code']);
        }
        $consulta->bindValue(':label', $endereco['label']);
        $consulta->bindValue(':shipping_label', $this->shippingLabel($opcao));
        $consulta->bindValue(':recipient', Crypto::encrypt((string) $endereco['recipient'], self::ADDRESS_CONTEXT . '.recipient'));
        $consulta->bindValue(':postal_code', (string) $endereco['postal_code']);
        $consulta->bindValue(':street', Crypto::encrypt((string) $endereco['street'], self::ADDRESS_CONTEXT . '.street'));
        $consulta->bindValue(':numero_endereco', Crypto::encrypt((string) $endereco['number'], self::ADDRESS_CONTEXT . '.number'));

        if ((string) $endereco['complement'] === '') {
            $consulta->bindValue(':complement', null, PDO::PARAM_NULL);
        } else {
            $consulta->bindValue(':complement', Crypto::encrypt((string) $endereco['complement'], self::ADDRESS_CONTEXT . '.complement'));
        }

        $consulta->bindValue(':district', Crypto::encrypt((string) $endereco['district'], self::ADDRESS_CONTEXT . '.district'));
        $consulta->bindValue(':city', Crypto::encrypt((string) $endereco['city'], self::ADDRESS_CONTEXT . '.city'));
        $consulta->bindValue(':state', (string) $endereco['state']);
        $consulta->execute();

        $id = (int) $this->pdo->lastInsertId();
        $numero = self::NUMBER_PREFIX . str_pad((string) $id, 6, '0', STR_PAD_LEFT);

        $this->pdo->prepare('UPDATE orders SET number = :numero WHERE id = :id')
            ->execute([':numero' => $numero, ':id' => $id]);

        return [$id, $numero];
    }

    /**
     * O que o cliente escolheu, do jeito que aparece no pedido: "Entrega · SP ·
     * 5 a 12 dias úteis" ou "Retirada na loja".
     *
     * @param array{label: string, days: string} $opcao
     */
    private function shippingLabel(array $opcao): string
    {
        $rotulo = $opcao['label'];

        if ($opcao['days'] !== '' && $opcao['days'] !== 'Combinada com a loja') {
            $rotulo .= ' · ' . $opcao['days'];
        }

        return mb_substr($rotulo, 0, 60);
    }

    /**
     * @param list<array<string, mixed>> $itens
     */
    private function insertItems(int $orderId, array $itens): void
    {
        $consulta = $this->pdo->prepare(
            'INSERT INTO order_items
                (order_id, variant_id, product_name, product_slug, variant_size, sku,
                 unit_price_cents, quantity, line_total_cents)
             VALUES
                (:order, :variant, :name, :slug, :size, :sku, :preco, :quantidade, :linha)'
        );

        foreach ($itens as $item) {
            $preco = (int) $item['price_cents'];
            $quantidade = (int) $item['quantity'];

            $consulta->bindValue(':order', $orderId, PDO::PARAM_INT);
            $consulta->bindValue(':variant', (int) $item['variant_id'], PDO::PARAM_INT);
            $consulta->bindValue(':name', (string) $item['name']);
            $consulta->bindValue(':slug', (string) $item['slug']);
            $consulta->bindValue(':size', (string) $item['size']);
            $consulta->bindValue(':sku', (string) $item['sku']);
            $consulta->bindValue(':preco', $preco, PDO::PARAM_INT);
            $consulta->bindValue(':quantidade', $quantidade, PDO::PARAM_INT);
            $consulta->bindValue(':linha', Price::lineTotal($preco, $quantidade), PDO::PARAM_INT);
            $consulta->execute();
        }
    }

    /**
     * Baixa o estoque vendido. A condição no WHERE repete a conferência dentro
     * do próprio UPDATE: se a linha mudasse entre a leitura e a gravação, nada
     * é debitado e a transação cai.
     *
     * Cada baixa vira uma linha em `stock_movements`, gravada na mesma
     * transação: o histórico não pode divergir do saldo.
     *
     * @param list<array<string, mixed>> $itens
     */
    private function debitStock(array $itens, int $orderId, string $numero): void
    {
        $consulta = $this->pdo->prepare(
            'UPDATE stock
                SET quantity = quantity - :quantidade
              WHERE variant_id = :variant
                AND quantity - reserved >= :conferencia'
        );

        $saldo = $this->pdo->prepare('SELECT quantity FROM stock WHERE variant_id = :variant LIMIT 1');
        $movimentos = new StockMovementRepository($this->pdo);

        foreach ($itens as $item) {
            $quantidade = (int) $item['quantity'];
            $variantId = (int) $item['variant_id'];

            $consulta->bindValue(':quantidade', $quantidade, PDO::PARAM_INT);
            $consulta->bindValue(':variant', $variantId, PDO::PARAM_INT);
            $consulta->bindValue(':conferencia', $quantidade, PDO::PARAM_INT);
            $consulta->execute();

            if ($consulta->rowCount() !== 1) {
                throw new RuntimeException('O estoque mudou durante o fechamento do pedido.');
            }

            $saldo->bindValue(':variant', $variantId, PDO::PARAM_INT);
            $saldo->execute();

            $movimentos->record(
                $variantId,
                StockMovementRepository::SALE,
                -$quantidade,
                (int) $saldo->fetchColumn(),
                $orderId,
                sprintf('Pedido %s', $numero),
                'cliente'
            );
        }
    }

    /**
     * Devolve ao estoque as peças de um pedido cancelado. Skipped quando a
     * variação não existe mais: aí não há saldo para somar. Cada devolução vira
     * uma linha de `cancelamento`, com quem cancelou e por quê.
     */
    private function returnStock(int $orderId, string $actor, string $actorName, string $reason): void
    {
        $consulta = $this->pdo->prepare(
            'SELECT oi.variant_id, oi.quantity
               FROM order_items oi
               INNER JOIN stock s ON s.variant_id = oi.variant_id
              WHERE oi.order_id = :order'
        );

        $consulta->bindValue(':order', $orderId, PDO::PARAM_INT);
        $consulta->execute();

        $somar = $this->pdo->prepare(
            'UPDATE stock SET quantity = quantity + :quantidade WHERE variant_id = :variant'
        );
        $saldo = $this->pdo->prepare('SELECT quantity FROM stock WHERE variant_id = :variant LIMIT 1');
        $movimentos = new StockMovementRepository($this->pdo);

        foreach ($consulta->fetchAll() as $item) {
            $quantidade = (int) $item['quantity'];
            $variantId = (int) $item['variant_id'];

            $somar->bindValue(':quantidade', $quantidade, PDO::PARAM_INT);
            $somar->bindValue(':variant', $variantId, PDO::PARAM_INT);
            $somar->execute();

            $saldo->bindValue(':variant', $variantId, PDO::PARAM_INT);
            $saldo->execute();

            $movimentos->record(
                $variantId,
                StockMovementRepository::CANCELLATION,
                $quantidade,
                (int) $saldo->fetchColumn(),
                $orderId,
                $reason,
                $actor,
                $actorName
            );
        }
    }

    private function clearCart(int $userId): void
    {
        $consulta = $this->pdo->prepare(
            'DELETE ci
               FROM cart_items ci
               INNER JOIN carts c ON c.id = ci.cart_id
              WHERE c.user_id = :user'
        );

        $consulta->bindValue(':user', $userId, PDO::PARAM_INT);
        $consulta->execute();
    }

    /**
     * Itens de todos os pedidos da página em uma consulta só.
     *
     * @param list<int> $orderIds
     *
     * @return array<int, list<array<string, mixed>>>
     */
    private function itemsForOrders(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $marcadores = implode(', ', array_fill(0, count($orderIds), '?'));

        $consulta = $this->pdo->prepare(
            "SELECT order_id,
                    product_name,
                    product_slug,
                    variant_size,
                    sku,
                    quantity,
                    unit_price_cents,
                    line_total_cents
               FROM order_items
              WHERE order_id IN ({$marcadores})
              ORDER BY order_id, id"
        );

        $consulta->execute($orderIds);

        $porPedido = [];

        foreach ($consulta->fetchAll() as $linha) {
            $porPedido[(int) $linha['order_id']][] = [
                'name' => (string) $linha['product_name'],
                'slug' => (string) $linha['product_slug'],
                'size' => (string) $linha['variant_size'],
                'sku' => (string) $linha['sku'],
                'quantity' => (int) $linha['quantity'],
                'price' => Price::format((int) $linha['unit_price_cents']),
                'price_cents' => (int) $linha['unit_price_cents'],
                'line_total' => Price::format((int) $linha['line_total_cents']),
                'line_total_cents' => (int) $linha['line_total_cents'],
            ];
        }

        return $porPedido;
    }

    /**
     * @param list<array<string, mixed>> $linhas
     * @return list<int>
     */
    private function ids(array $linhas): array
    {
        return array_map(static fn (array $linha): int => (int) $linha['id'], $linhas);
    }

    /**
     * Monta o pedido com o endereço decifrado e os valores formatados. Os
     * campos de cliente só existem nas consultas do painel.
     *
     * @param array<string, mixed> $linha
     * @param list<array<string, mixed>> $itens
     *
     * @return array<string, mixed>
     */
    private function hydrateOrder(array $linha, array $itens): array
    {
        $status = (string) $linha['status'];

        $pedido = [
            'id' => (int) $linha['id'],
            'number' => (string) $linha['number'],
            'date' => date('d/m/Y', strtotime((string) $linha['created_at'])),
            'created_at' => (string) $linha['created_at'],
            'status' => $status,
            'status_label' => self::statusLabel($status),
            'next_statuses' => self::nextStatuses($status),
            'pieces' => (int) $linha['pieces'],
            'subtotal' => Price::format((int) $linha['subtotal_cents']),
            'subtotal_cents' => (int) $linha['subtotal_cents'],
            'coupon_code' => (string) ($linha['coupon_code'] ?? ''),
            'discount_cents' => (int) ($linha['discount_cents'] ?? 0),
            'discount' => Price::format((int) ($linha['discount_cents'] ?? 0)),
            'shipping_cents' => (int) $linha['shipping_cents'],
            'shipping' => (int) $linha['shipping_cents'] > 0
                ? Price::format((int) $linha['shipping_cents'])
                : ((string) ($linha['shipping_label'] ?? '') !== '' ? 'Grátis' : 'A calcular'),
            'shipping_label' => (string) ($linha['shipping_label'] ?? ''),
            'tracking_code' => (string) ($linha['tracking_code'] ?? ''),
            'total' => Price::format((int) $linha['total_cents']),
            'total_cents' => (int) $linha['total_cents'],
            'address' => [
                'label' => (string) $linha['ship_label'],
                'recipient' => Crypto::decrypt((string) $linha['ship_recipient_encrypted'], self::ADDRESS_CONTEXT . '.recipient'),
                'postal_code' => (string) $linha['ship_postal_code'],
                'street' => Crypto::decrypt((string) $linha['ship_street_encrypted'], self::ADDRESS_CONTEXT . '.street'),
                'number' => Crypto::decrypt((string) $linha['ship_number_encrypted'], self::ADDRESS_CONTEXT . '.number'),
                'complement' => $linha['ship_complement_encrypted'] !== null
                    ? Crypto::decrypt((string) $linha['ship_complement_encrypted'], self::ADDRESS_CONTEXT . '.complement')
                    : '',
                'district' => Crypto::decrypt((string) $linha['ship_district_encrypted'], self::ADDRESS_CONTEXT . '.district'),
                'city' => Crypto::decrypt((string) $linha['ship_city_encrypted'], self::ADDRESS_CONTEXT . '.city'),
                'state' => (string) $linha['ship_state'],
            ],
            'items' => $itens,
        ];

        if (isset($linha['customer_name'], $linha['customer_email'])) {
            $pedido['customer'] = [
                'name' => (string) $linha['customer_name'],
                'email' => (string) $linha['customer_email'],
            ];
        }

        return $pedido;
    }
}

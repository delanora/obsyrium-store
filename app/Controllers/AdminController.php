<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database\Connection;
use App\Repositories\AdminRepository;
use App\Repositories\AuditLogRepository;
use App\Repositories\LoginAttemptRepository;
use App\Repositories\StockMovementRepository;
use App\Repositories\PasswordAttemptRepository;
use App\Services\AdminAccountService;
use App\Services\AdminAuthService;
use App\Services\CouponService;
use App\Services\ReviewService;
use App\Services\AdminTeamService;
use App\Services\AuditService;
use App\Services\CategoryService;
use App\Services\ContactService;
use App\Services\CustomerService;
use App\Services\DashboardService;
use App\Services\HomeHeroService;
use App\Services\LoginThrottle;
use App\Services\MailService;
use App\Services\MelhorEnvioService;
use App\Services\OrderService;
use App\Services\PageService;
use App\Services\ProductAdminService;
use App\Services\ShippingService;
use App\Services\SizeGuideService;
use App\Services\StockService;
use App\Services\StoreSettingsService;
use App\Support\AdminRole;
use App\Support\AfterResponse;
use App\Support\Auth;
use App\Support\Cep;
use App\Support\Csrf;
use App\Support\Session;
use Config\Env;
use Throwable;

/**
 * Painel da administração: login, dashboard, pedidos e estoque.
 *
 * Toda rota além do login passa por `admin($permissao)`, que confere a sessão de
 * administrador e a capacidade exigida pela ação antes de qualquer leitura.
 * Toda escrita exige CSRF e responde com 303 para o navegador não repetir o
 * envio.
 */
final class AdminController
{
    private const TITLE_LOGIN = 'Entrar — Administração Obsyrium';

    public function showLogin(): void
    {
        if ($this->auth()->currentAdmin() !== null) {
            $this->redirect('/admin');
        }

        $this->renderLogin();
    }

    public function login(): void
    {
        if (!$this->csrfOk()) {
            return;
        }

        $erro = $this->auth()->login($_POST, (string) ($_SERVER['REMOTE_ADDR'] ?? ''));

        if ($erro === null) {
            Session::flash('success', 'Painel aberto.');
            $this->redirect('/admin');
        }

        $this->renderLogin(['credentials' => $erro], (string) ($_POST['email'] ?? ''));
    }

    public function logout(): void
    {
        if (!$this->csrfOk()) {
            return;
        }

        $this->auth()->logout();
        Session::flash('success', 'Você saiu do painel.');
        $this->redirect('/admin/login');
    }

    public function dashboard(): void
    {
        $admin = $this->admin('painel.ver');

        $this->render('dashboard', 'Dashboard — Administração Obsyrium', $admin, 'dashboard', [
            'resumo' => (new DashboardService(Connection::get()))->summary(),
        ]);
    }

    public function orders(): void
    {
        $admin = $this->admin('pedidos.ver');

        $pedidos = (new OrderService(Connection::get()))->adminOrders(
            isset($_GET['status']) ? (string) $_GET['status'] : '',
            isset($_GET['q']) ? (string) $_GET['q'] : '',
            isset($_GET['de']) ? (string) $_GET['de'] : '',
            isset($_GET['ate']) ? (string) $_GET['ate'] : '',
            (int) ($_GET['pagina'] ?? 1)
        );

        $this->render('orders', 'Pedidos — Administração Obsyrium', $admin, 'pedidos', [
            'pedidos' => $pedidos,
            'filtro' => $pedidos['status'],
        ]);
    }

    /**
     * Baixa em CSV os pedidos que a lista está mostrando, com os mesmos filtros
     * de situação, busca e período. É um GET porque só lê dados; a sessão de
     * administrador é conferida em `admin()` e o `no-store` evita que o arquivo
     * fique no cache do navegador.
     *
     * O arquivo sai com BOM e separado por ponto e vírgula, que é o que o Excel
     * em português espera para reconhecer colunas e decimais. Campos de texto
     * que começam com fórmula recebem apóstrofo, para a planilha não executar
     * nada que tenha vindo de nome de cliente ou de código de rastreio.
     */
    public function exportOrders(): void
    {
        $this->admin('pedidos.ver');

        $pedidos = (new OrderService(Connection::get()))->adminOrdersForExport(
            isset($_GET['status']) ? (string) $_GET['status'] : '',
            isset($_GET['q']) ? (string) $_GET['q'] : '',
            isset($_GET['de']) ? (string) $_GET['de'] : '',
            isset($_GET['ate']) ? (string) $_GET['ate'] : ''
        );

        http_response_code(200);
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="obsyrium-pedidos-' . date('Y-m-d') . '.csv"');
        header('Cache-Control: no-store');

        $saida = fopen('php://output', 'w');

        if ($saida === false) {
            return;
        }

        // Sem o BOM o Excel abre os acentos errados.
        fwrite($saida, "\xEF\xBB\xBF");

        fputcsv($saida, [
            'Pedido', 'Data', 'Situação', 'Cliente', 'E-mail', 'Peças',
            'Subtotal', 'Frete', 'Total', 'Entrega', 'Rastreio', 'Cidade', 'UF',
        ], ';', '"', '');

        foreach ($pedidos as $pedido) {
            fputcsv($saida, [
                self::csvText((string) $pedido['number']),
                date('d/m/Y H:i', strtotime((string) $pedido['created_at'])),
                self::csvText((string) $pedido['status_label']),
                self::csvText((string) ($pedido['customer']['name'] ?? 'Cliente removido')),
                self::csvText((string) ($pedido['customer']['email'] ?? '')),
                (int) $pedido['pieces'],
                self::csvMoney((int) $pedido['subtotal_cents']),
                self::csvMoney((int) $pedido['shipping_cents']),
                self::csvMoney((int) $pedido['total_cents']),
                self::csvText((string) $pedido['shipping_label']),
                self::csvText((string) $pedido['tracking_code']),
                self::csvText((string) $pedido['address']['city']),
                self::csvText((string) $pedido['address']['state']),
            ], ';', '"', '');
        }

        fclose($saida);
        exit;
    }

    /**
     * Texto de célula do CSV: apóstrofo na frente quando o primeiro caractere
     * faria o Excel tratar o conteúdo como fórmula.
     */
    private static function csvText(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'" . $value : $value;
    }

    /** Valor em reais com vírgula decimal e sem separador de milhar. */
    private static function csvMoney(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '');
    }

    /**
     * Lista de separação do pedido: uma folha branca, fora do layout do painel,
     * com as peças para separar e conferir. O link do detalhe abre em outra aba,
     * então quem imprime não perde o painel.
     *
     * @param array<string, string> $params
     */
    public function pickList(array $params): void
    {
        $this->admin('pedidos.ver');

        $pedido = (new OrderService(Connection::get()))->adminOrder((string) ($params['number'] ?? ''));

        if ($pedido === null) {
            Session::flash('error', 'Pedido não encontrado.');
            $this->redirect('/admin/pedidos');
        }

        http_response_code(200);
        header('Content-Type: text/html; charset=UTF-8');

        $basePath = dirname(__DIR__, 2);
        $adminPedido = $pedido;
        $title = 'Lista de separação — ' . (string) $pedido['number'];
        $content = $basePath . '/resources/views/admin/pick-list.php';

        require $basePath . '/resources/views/layouts/print.php';
        exit;
    }

    /**
     * Etiqueta de envio: a folha que vai colada no pacote, com remetente,
     * destinatário em corpo grande, peças e rastreio. Abre em outra aba pelo
     * detalhe do pedido, então imprimir não perde o painel.
     *
     * @param array<string, string> $params
     */
    public function shippingLabel(array $params): void
    {
        $this->admin('pedidos.ver');

        $pedido = (new OrderService(Connection::get()))->adminOrder((string) ($params['number'] ?? ''));

        if ($pedido === null) {
            http_response_code(404);
            header('Content-Type: text/html; charset=UTF-8');

            require dirname(__DIR__, 2) . '/resources/views/errors/404.php';

            return;
        }

        $loja = new StoreSettingsService(Connection::get());

        $basePath = dirname(__DIR__, 2);
        $adminPedido = $pedido;
        $adminRemetente = $loja->senderLines();
        $title = 'Etiqueta — ' . (string) $pedido['number'];
        $content = $basePath . '/resources/views/admin/etiqueta.php';

        http_response_code(200);
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');

        require $basePath . '/resources/views/layouts/print.php';
        exit;
    }

    /**
     * @param array<string, string> $params
     */
    public function order(array $params): void
    {
        $admin = $this->admin('pedidos.ver');
        $numero = (string) ($params['number'] ?? '');
        $pedido = (new OrderService(Connection::get()))->adminOrder($numero);

        if ($pedido === null) {
            Session::flash('error', 'Pedido não encontrado.');
            $this->redirect('/admin/pedidos');
        }

        $this->render('order', sprintf('Pedido %s — Administração Obsyrium', $numero), $admin, 'pedidos', [
            'pedido' => $pedido,
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function changeStatus(array $params): void
    {
        $admin = $this->admin('pedidos.gerir');

        $numero = (string) ($params['number'] ?? '');

        if (!$this->csrfOk()) {
            return;
        }

        $novoStatus = (string) ($_POST['status'] ?? '');
        $motivo = trim((string) ($_POST['reason'] ?? ''));
        $erro = (new OrderService(Connection::get()))->changeStatus(
            $numero,
            $novoStatus,
            $motivo,
            (string) ($admin['name'] ?? '')
        );

        if ($erro !== null) {
            Session::flash('error', $erro);
        } else {
            Session::flash('success', sprintf(
                'Pedido %s agora está como %s.',
                $numero,
                mb_strtolower(OrderService::statusLabel($novoStatus))
            ));

            $this->auditService()->record(
                'pedido.situacao',
                sprintf('Pedido %s passou para %s', $numero, mb_strtolower(OrderService::statusLabel($novoStatus))),
                'pedido'
            );

            AfterResponse::run(function () use ($numero, $novoStatus): void {
                $this->notifyCustomer($numero, $novoStatus);
            });
        }

        $this->redirect('/admin/pedidos/' . rawurlencode($numero));
    }

    /**
     * Avisa o cliente nas quatro mudanças que ele precisa saber: pagamento
     * aprovado, pedido enviado, pedido cancelado e pedido entregue. Roda depois
     * do commit e nunca derruba a mudança de situação: falha de SMTP só aparece
     * no log.
     */
    private function notifyCustomer(string $number, string $status): void
    {
        if (!in_array($status, ['pago', 'enviado', 'cancelado', 'entregue'], true)) {
            return;
        }

        try {
            $pedido = (new OrderService(Connection::get()))->adminOrder($number);

            if ($pedido === null || !isset($pedido['customer']['email'])) {
                return;
            }

            $mail = new MailService();
            $email = (string) $pedido['customer']['email'];
            $nome = (string) $pedido['customer']['name'];

            if ($status === 'pago') {
                $mail->sendOrderPaid($email, $nome, $pedido);
            } elseif ($status === 'cancelado') {
                $mail->sendOrderCancelled(
                    $email,
                    $nome,
                    $pedido,
                    OrderService::cancelReasonFromHistory($pedido),
                    true
                );
            } elseif ($status === 'entregue') {
                $mail->sendOrderDelivered($email, $nome, $pedido);
            } else {
                $mail->sendOrderShipped($email, $nome, $pedido);
            }
        } catch (Throwable $erro) {
            error_log(sprintf('[mail] pedido %s sem aviso de %s: %s', $number, $status, $erro->getMessage()));
        }
    }

    public function stock(): void
    {
        $admin = $this->admin('estoque.ver');

        $estoque = (new StockService(Connection::get()))->page(
            (string) ($_GET['aba'] ?? 'todos'),
            (string) ($_GET['ordem'] ?? 'produto'),
            (string) ($_GET['direcao'] ?? 'asc'),
            (int) ($_GET['pagina'] ?? 1)
        );

        $this->render('estoque', 'Estoque — Administração Obsyrium', $admin, 'estoque', [
            'estoque' => $estoque,
        ]);
    }

    /**
     * Histórico de venda, cancelamento e ajuste manual, do mais novo para o
     * mais antigo, com quantidade, motivo, responsável e data.
     */
    public function stockMovements(): void
    {
        $admin = $this->admin('estoque.ver');

        $movimentos = (new StockMovementRepository(Connection::get()))
            ->page((int) ($_GET['pagina'] ?? 1));

        $this->render(
            'estoque-movimentacoes',
            'Movimentações de estoque — Administração Obsyrium',
            $admin,
            'estoque',
            ['movimentos' => $movimentos]
        );
    }

    public function saveStock(): void
    {
        $admin = $this->admin('estoque.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $variacaoId = (int) ($_POST['variant_id'] ?? 0);
        $esperado = (int) ($_POST['atual'] ?? 0);
        $saldo = trim((string) ($_POST['quantity'] ?? ''));
        $motivo = trim((string) ($_POST['reason'] ?? ''));

        if (preg_match('/^\d{1,5}$/', $saldo) !== 1) {
            Session::flash('error', sprintf(
                'Informe o saldo em número inteiro, de 0 a %d.',
                StockService::MAX_QUANTITY
            ));
            $this->redirect($this->stockUrl($_POST));
        }

        $erro = (new StockService(Connection::get()))->update(
            $variacaoId,
            (int) $saldo,
            $esperado,
            $motivo,
            (string) ($admin['name'] ?? '')
        );

        if ($erro === null) {
            $this->auditService()->record(
                'estoque.ajuste',
                sprintf('Variação #%d com saldo %d', $variacaoId, (int) $saldo),
                'estoque',
                $variacaoId
            );
        }

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Saldo atualizado.');

        $this->redirect($this->stockUrl($_POST));
    }

    /**
     * Lixeira: tira o modelo de linha (sai da loja e das abas de produtos
     * ativos). O saldo fica como está.
     */
    public function discontinue(): void
    {
        $this->admin('estoque.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $resultado = (new StockService(Connection::get()))
            ->setLine((int) ($_POST['product_id'] ?? 0), false);

        Session::flash(
            isset($resultado['error']) ? 'error' : 'success',
            $resultado['error'] ?? sprintf('%s saiu de linha.', (string) $resultado['product'])
        );

        $this->redirect($this->stockUrl($_POST));
    }

    /**
     * Carrinho da aba fora de linha: devolve o modelo à loja. Se não houver
     * saldo, ele reaparece esgotado.
     */
    public function restore(): void
    {
        $this->admin('estoque.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $resultado = (new StockService(Connection::get()))
            ->setLine((int) ($_POST['product_id'] ?? 0), true);

        Session::flash(
            isset($resultado['error']) ? 'error' : 'success',
            $resultado['error'] ?? sprintf('%s voltou para a loja.', (string) $resultado['product'])
        );

        $this->redirect($this->stockUrl($_POST));
    }

    /**
     * Cadastro de um modelo novo: mesma tela do produto, com tamanhos e saldo
     * inicial no lugar da galeria de fotos.
     */
    public function newProduct(): void
    {
        $this->renderNewProduct($this->admin('catalogo.gerir'));
    }

    public function createProduct(): void
    {
        $admin = $this->admin('catalogo.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $resultado = $this->products()->create($_POST);

        if (isset($resultado['id'])) {
            $id = (int) $resultado['id'];
            [$fotos, $falhas] = $this->enviarFotosDoModelo($id);

            if ($falhas !== []) {
                Session::flash('error', sprintf('Modelo criado, mas as fotos ficaram: %s', implode(' ', $falhas)));
            } else {
                Session::flash('success', $fotos > 0
                    ? sprintf('Modelo criado com %d foto%s.', $fotos, $fotos === 1 ? '' : 's')
                    : 'Modelo criado. Envie as fotos para ele aparecer na vitrine.');
            }

            $this->auditService()->record(
                'produto.criado',
                sprintf('Produto #%d criado', $id),
                'produto',
                $id
            );

            $this->redirect($this->productUrl($id, $_POST));
        }

        $this->renderNewProduct($admin, $resultado['errors'], $resultado['values']);
    }

    /**
     * Envia as fotos escolhidas no formulário de criação do modelo.
     *
     * O `<input multiple>` chega em `$_FILES` como listas paralelas (nome,
     * tipo, temporário, erro e tamanho); aqui cada arquivo vira uma entrada
     * única, no mesmo formato do envio de uma foto pela página de edição.
     *
     * @return array{0: int, 1: list<string>} quantas entraram e os erros
     */
    private function enviarFotosDoModelo(int $id): array
    {
        $arquivos = $_FILES['photos'] ?? null;

        if (!is_array($arquivos) || !is_array($arquivos['name'] ?? null)) {
            return [0, []];
        }

        $resultado = $this->products()->uploadMany($id, $arquivos);

        return [$resultado['uploaded'], $resultado['errors']];
    }

    public function categories(): void
    {
        $this->renderCategories($this->admin('catalogo.gerir'));
    }

    public function createCategory(): void
    {
        $admin = $this->admin('catalogo.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $resultado = (new CategoryService(Connection::get()))->create($_POST);

        if ($resultado['errors'] !== []) {
            $this->renderCategories($admin, $resultado['errors'], $resultado['values']);

            return;
        }

        $novoId = (int) ($resultado['id'] ?? 0);

        $this->auditService()->record(
            'categoria.criada',
            sprintf('Categoria "%s" criada', (string) ($resultado['values']['name'] ?? '')),
            'categoria',
            $novoId > 0 ? $novoId : null
        );

        Session::flash('success', sprintf('Categoria "%s" criada.', (string) ($resultado['values']['name'] ?? '')));

        $this->redirect('/admin/categorias');
    }

    /**
     * Edita nome, categoria principal e visibilidade de uma categoria.
     *
     * @param array<string, string> $params
     */
    public function updateCategory(array $params): void
    {
        $admin = $this->admin('catalogo.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $resultado = (new CategoryService(Connection::get()))->update($id, $_POST);

        if ($resultado['errors'] !== []) {
            $this->renderCategories($admin, $resultado['errors'], [], $id, $resultado['values']);

            return;
        }

        $this->auditService()->record(
            'categoria.editada',
            sprintf('Categoria #%d salva como "%s"', $id, (string) ($resultado['values']['name'] ?? '')),
            'categoria',
            $id
        );

        Session::flash('success', sprintf('Categoria "%s" salva.', (string) ($resultado['values']['name'] ?? '')));

        $this->redirect($this->categoryUrl($id));
    }

    /**
     * Sobe a categoria uma posição entre as irmãs.
     *
     * @param array<string, string> $params
     */
    public function moveCategoryUp(array $params): void
    {
        $this->admin('catalogo.gerir');
        $this->moveCategory($params, -1);
    }

    /**
     * Desce a categoria uma posição entre as irmãs.
     *
     * @param array<string, string> $params
     */
    public function moveCategoryDown(array $params): void
    {
        $this->admin('catalogo.gerir');
        $this->moveCategory($params, 1);
    }

    /**
     * Apaga uma categoria que não tenha subcategoria nem produto ligado.
     */
    public function deleteCategory(): void
    {
        $this->admin('catalogo.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($_POST['categoria_apagar'] ?? 0);
        $erro = (new CategoryService(Connection::get()))->delete($id);

        if ($erro === null) {
            $this->auditService()->record('categoria.apagada', sprintf('Categoria #%d apagada', $id), 'categoria', $id);
        }

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Categoria apagada.');

        $this->redirect($this->categoryBackUrl((string) ($_POST['voltar_para'] ?? '')));
    }

    /**
     * @param array<string, string> $params
     */
    private function moveCategory(array $params, int $direction): void
    {
        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $erro = (new CategoryService(Connection::get()))->move($id, $direction);

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Ordem das categorias atualizada.');

        $this->redirect($this->categoryUrl($id));
    }

    /**
     * Aba da categoria depois de uma ação.
     */
    private function categoryUrl(int $id): string
    {
        return $id > 0
            ? '/admin/categorias?' . http_build_query(['categoria' => $id])
            : '/admin/categorias';
    }

    /**
     * Página de volta depois de apagar a categoria: o formulário do produto que
     * pediu a exclusão ou a tela de categorias.
     */
    private function categoryBackUrl(string $caminho): string
    {
        return preg_match('#^/admin/estoque/(?:novo|produto/\d+)$#', $caminho) === 1
            ? $caminho
            : '/admin/categorias';
    }

    public function pages(): void
    {
        $this->renderPages($this->admin('conteudo.gerir'));
    }

    /**
     * Guia de medidas: largura e comprimento de cada tamanho, mostrados na
     * página do produto quando houver medida preenchida.
     */
    public function sizeGuide(): void
    {
        $this->renderSizeGuide($this->admin('conteudo.gerir'));
    }

    public function saveSizeGuide(): void
    {
        $admin = $this->admin('conteudo.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $resultado = (new SizeGuideService(Connection::get()))->save($_POST);

        if ($resultado['errors'] !== []) {
            $this->renderSizeGuide($admin, $resultado['errors'], $resultado['values']);

            return;
        }

        $this->auditService()->record('conteudo.medidas', 'Guia de medidas atualizado', 'guia', null);

        Session::flash('success', 'Guia de medidas salvo.');

        $this->redirect('/admin/guia-de-medidas');
    }

    /**
     * Aba do frete: taxa e prazo por estado, frete grátis e retirada.
     */
    public function shipping(): void
    {
        $this->renderShipping($this->admin('frete.gerir'));
    }

    public function saveShipping(): void
    {
        $admin = $this->admin('frete.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $resultado = (new ShippingService(Connection::get()))->save($_POST);

        if ($resultado['errors'] !== []) {
            $this->renderShipping($admin, $resultado['errors'], $resultado['values']);

            return;
        }

        $this->auditService()->record('frete.config', 'Tabela de frete salva', 'frete', null);

        Session::flash('success', 'Frete salvo.');

        $this->redirect('/admin/frete');
    }

    /**
     * Dados oficiais da loja: razão social, documento e endereço do remetente.
     *
     * A etiqueta de envio usa esse endereço no bloco de devolução; sem ele a
     * folha imprime só o destinatário.
     */
    public function store(): void
    {
        $this->renderStore($this->admin('loja.gerir'));
    }

    public function saveStore(): void
    {
        $admin = $this->admin('loja.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $resultado = (new StoreSettingsService(Connection::get()))->save($_POST);

        if ($resultado['errors'] !== []) {
            $this->renderStore($admin, $resultado['errors'], $resultado['values']);

            return;
        }

        $this->auditService()->record(
            'loja.dados',
            sprintf('Dados da loja salvos (%s)', (string) ($resultado['values']['legal_name'] ?? '')),
            'loja',
            null
        );

        Session::flash('success', 'Dados da loja salvos.');

        $this->redirect('/admin/loja');
    }

    /**
     * Começa a autorização OAuth do Melhor Envio: guarda o `state` na sessão e
     * manda o administrador para o painel do Melhor Envio escolher a conta.
     */
    public function connectMelhorEnvio(): void
    {
        $this->admin('frete.gerir');

        // O Melhor Envio só devolve o navegador para o endereço cadastrado no
        // aplicativo, que é o `APP_URL` — o domínio oficial da loja. Começar a
        // conexão por outro endereço (o IP da rede, por exemplo) faria a volta
        // cair em outro host, sem a sessão do painel, e um `redirect_uri`
        // diferente do cadastrado é recusado pelo Melhor Envio.
        if (!$this->onOfficialUrl()) {
            header('Location: ' . $this->melhorEnvioConnectUrl(), true, 303);
            exit;
        }

        $pdo = Connection::get();
        $servico = new MelhorEnvioService($pdo);
        $config = (new ShippingService($pdo))->settings();
        $state = bin2hex(random_bytes(16));
        $url = $servico->authorizeUrl($config, $this->melhorEnvioRedirect(), $state);

        if ($url === null) {
            Session::flash('error', $servico->lastError());
            $this->redirect('/admin/frete');
        }

        Session::put('melhorenvio_state', $state);

        header('Location: ' . $url, true, 303);
        exit;
    }

    /**
     * Testa o par Client ID/Secret contra o `/oauth/token`, sem depender de uma
     * autorização nova — se o Melhor Envio recusar a credencial, a mensagem diz
     * isso em vez de culpar o código.
     */
    public function testMelhorEnvio(): void
    {
        $this->admin('frete.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $pdo = Connection::get();
        $erro = (new MelhorEnvioService($pdo))
            ->verifyCredentials((new ShippingService($pdo))->settings());

        Session::flash(
            $erro === null ? 'success' : 'error',
            $erro ?? 'Credenciais aceitas pelo Melhor Envio. Agora clique em Conectar.'
        );

        $this->redirect('/admin/frete');
    }

    /**
     * Volta da autorização com o `code`: confere o `state` guardado na sessão e
     * troca o código pelos tokens da conta.
     */
    public function melhorEnvioCallback(): void
    {
        $this->admin('frete.gerir');

        $esperado = (string) Session::get('melhorenvio_state', '');
        Session::forget('melhorenvio_state');

        $recebido = (string) ($_GET['state'] ?? '');
        $codigo = (string) ($_GET['code'] ?? '');
        $recusa = (string) ($_GET['error'] ?? '');

        if ($recusa !== '') {
            Session::flash('error', 'A autorização no Melhor Envio foi recusada.');
            $this->redirect('/admin/frete');
        }

        if ($esperado === '' || $recebido === '' || !hash_equals($esperado, $recebido)) {
            Session::flash('error', 'A autorização expirou. Clique em Conectar de novo.');
            $this->redirect('/admin/frete');
        }

        if ($codigo === '') {
            Session::flash('error', 'O Melhor Envio não devolveu o código de autorização.');
            $this->redirect('/admin/frete');
        }

        $pdo = Connection::get();
        $servico = new MelhorEnvioService($pdo);
        $config = (new ShippingService($pdo))->settings();

        if (!$servico->exchangeCode($config, $codigo, $this->melhorEnvioRedirect())) {
            Session::flash('error', $servico->lastError());
            $this->redirect('/admin/frete');
        }

        $this->auditService()->record('frete.conexao', 'Conta do Melhor Envio conectada', 'frete', null);

        Session::flash('success', 'Conta do Melhor Envio conectada. Já dá para testar um CEP.');

        $this->redirect('/admin/frete');
    }

    public function disconnectMelhorEnvio(): void
    {
        $this->admin('frete.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        (new MelhorEnvioService(Connection::get()))->disconnect();

        $this->auditService()->record('frete.conexao', 'Conta do Melhor Envio desconectada', 'frete', null);

        Session::flash('success', 'Conta do Melhor Envio desconectada. O frete volta para a tabela por estado.');

        $this->redirect('/admin/frete');
    }

    /**
     * Endereço de volta da autorização: precisa ser exatamente o cadastrado no
     * aplicativo do Melhor Envio.
     */
    private function melhorEnvioRedirect(): string
    {
        return rtrim((string) Env::get('APP_URL', ''), '/') . '/admin/frete/melhor-envio/callback';
    }

    private function melhorEnvioConnectUrl(): string
    {
        return rtrim((string) Env::get('APP_URL', ''), '/') . '/admin/frete/melhor-envio/conectar';
    }

    /**
     * O painel está aberto no endereço do `APP_URL`? A sessão (e o `state` da
     * autorização) vale por host, e o retorno do Melhor Envio cai sempre no
     * `APP_URL`; por isso a conexão só começa por ele.
     */
    private function onOfficialUrl(): bool
    {
        $oficial = parse_url((string) Env::get('APP_URL', ''), PHP_URL_HOST);

        if (!is_string($oficial) || $oficial === '') {
            return true;
        }

        $atual = (string) ($_SERVER['HTTP_HOST'] ?? '');
        $atual = preg_replace('/:\d+$/', '', $atual) ?? $atual;

        return strcasecmp($atual, $oficial) === 0;
    }

    /**
     * Guarda o código de rastreio do pedido, editado no detalhe do pedido.
     *
     * @param array<string, string> $params
     */
    public function saveTracking(array $params): void
    {
        $this->admin('pedidos.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $numero = (string) ($params['number'] ?? '');
        $erro = (new OrderService(Connection::get()))
            ->saveTracking($numero, (string) ($_POST['tracking_code'] ?? ''));

        if ($erro === null) {
            $this->auditService()->record(
                'pedido.rastreio',
                sprintf('Rastreio do pedido %s salvo', $numero),
                'pedido'
            );
        }

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Código de rastreio salvo.');

        $this->redirect('/admin/pedidos/' . rawurlencode($numero));
    }

    /**
     * Salva o cabeçalho da página (linha de cima, título, introdução e nota).
     *
     * @param array<string, string> $params
     */
    public function savePage(array $params): void
    {
        $admin = $this->admin('conteudo.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $resultado = (new PageService(Connection::get()))->save($id, $_POST);

        if ($resultado['errors'] !== []) {
            $this->renderPages($admin, $resultado['errors'], $resultado['values'], $id);

            return;
        }

        $this->auditService()->record(
            'conteudo.pagina',
            sprintf('Página #%d salva ("%s")', $id, (string) ($resultado['values']['title'] ?? '')),
            'pagina',
            $id
        );

        Session::flash('success', sprintf('Página "%s" salva.', (string) ($resultado['values']['title'] ?? '')));

        $this->redirect($this->pageUrl($id));
    }

    /**
     * Cria um bloco vazio no fim da página, para o painel preencher.
     *
     * @param array<string, string> $params
     */
    public function addPageBlock(array $params): void
    {
        $this->admin('conteudo.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $erro = (new PageService(Connection::get()))->addBlock($id);

        if ($erro === null) {
            $this->auditService()->record('conteudo.bloco', sprintf('Bloco criado na página #%d', $id), 'pagina', $id);
        }

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Bloco criado. Escreva o texto e salve.');

        $this->redirect($this->pageUrl($id));
    }

    /**
     * Salva o texto de um bloco.
     *
     * @param array<string, string> $params
     */
    public function updatePageBlock(array $params): void
    {
        $admin = $this->admin('conteudo.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $blocoId = (int) ($params['block'] ?? 0);
        $resultado = (new PageService(Connection::get()))->saveBlock($id, $blocoId, $_POST);

        if ($resultado['errors'] !== []) {
            $this->renderPages($admin, $resultado['errors'], [], $id, $blocoId, $resultado['values']);

            return;
        }

        $this->auditService()->record(
            'conteudo.bloco',
            sprintf('Bloco #%d da página #%d salvo', $blocoId, $id),
            'pagina',
            $id
        );

        Session::flash('success', 'Bloco salvo.');

        $this->redirect($this->pageUrl($id));
    }

    /**
     * @param array<string, string> $params
     */
    public function removePageBlock(array $params): void
    {
        $this->admin('conteudo.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $blocoId = (int) ($params['block'] ?? 0);
        $erro = (new PageService(Connection::get()))->removeBlock($id, $blocoId);

        if ($erro === null) {
            $this->auditService()->record(
                'conteudo.bloco',
                sprintf('Bloco #%d apagado da página #%d', $blocoId, $id),
                'pagina',
                $id
            );
        }

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Bloco apagado.');

        $this->redirect($this->pageUrl($id));
    }

    /**
     * @param array<string, string> $params
     */
    public function movePageBlockUp(array $params): void
    {
        $this->admin('conteudo.gerir');
        $this->movePageBlock($params, -1);
    }

    /**
     * @param array<string, string> $params
     */
    public function movePageBlockDown(array $params): void
    {
        $this->admin('conteudo.gerir');
        $this->movePageBlock($params, 1);
    }

    /**
     * @param array<string, string> $params
     */
    private function movePageBlock(array $params, int $direction): void
    {
        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $erro = (new PageService(Connection::get()))->moveBlock($id, (int) ($params['block'] ?? 0), $direction);

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Ordem dos blocos atualizada.');

        $this->redirect($this->pageUrl($id));
    }

    private function pageUrl(int $id): string
    {
        return $id > 0
            ? '/admin/paginas?' . http_build_query(['pagina' => $id])
            : '/admin/paginas';
    }

    /**
     * Canais de atendimento exibidos na página Contato.
     */
    public function contact(): void
    {
        $this->renderContact($this->admin('conteudo.gerir'));
    }

    public function saveContact(): void
    {
        $admin = $this->admin('conteudo.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $resultado = (new ContactService(Connection::get()))->saveSettings($_POST);

        if ($resultado['errors'] !== []) {
            $this->renderContact($admin, $resultado['errors'], $resultado['values']);

            return;
        }

        $this->auditService()->record('conteudo.contato', 'Canais de contato atualizados', 'contato', null);

        Session::flash('success', 'Canais de contato atualizados.');

        $this->redirect('/admin/contato');
    }

    /**
     * @param array<string, mixed> $admin
     * @param list<string> $erros
     * @param array<string, string> $valores
     */
    private function renderContact(array $admin, array $erros = [], array $valores = []): void
    {
        $servico = new ContactService(Connection::get());

        $this->render('contato', 'Contato — Administração Obsyrium', $admin, 'contato', [
            'contato' => $servico->settings(),
            'erros' => $erros,
            'valores' => $valores,
        ]);
    }

    /**
     * Caixa de entrada com as abas Todas, Contatos, Ideias, Não lidas e
     * Lixeira.
     */
    public function messages(): void
    {
        $this->renderMessages($this->admin('mensagens.gerir'));
    }

    public function markMessage(): void
    {
        $this->admin('mensagens.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $mensagemId = (int) ($_POST['mensagem'] ?? 0);
        $lida = (string) ($_POST['lida'] ?? '1') === '1';
        $erro = (new ContactService(Connection::get()))->markRead($mensagemId, $lida);

        if ($erro === null) {
            $this->auditService()->record(
                'mensagens.situacao',
                sprintf('Mensagem #%d marcada como %s', $mensagemId, $lida ? 'lida' : 'não lida'),
                'mensagem',
                $mensagemId
            );
        }

        Session::flash(
            $erro === null ? 'success' : 'error',
            $erro ?? ($lida ? 'Mensagem marcada como lida.' : 'Mensagem marcada como não lida.')
        );

        $this->redirect($this->messagesBackUrl((string) ($_POST['voltar'] ?? '')));
    }

    public function trashMessage(): void
    {
        $this->admin('mensagens.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $mensagemId = (int) ($_POST['mensagem'] ?? 0);
        $erro = (new ContactService(Connection::get()))->trash($mensagemId);

        if ($erro === null) {
            $this->auditService()->record('mensagens.situacao', sprintf('Mensagem #%d movida para a lixeira', $mensagemId), 'mensagem', $mensagemId);
        }

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Mensagem movida para a lixeira.');

        $this->redirect($this->messagesBackUrl((string) ($_POST['voltar'] ?? '')));
    }

    public function restoreMessage(): void
    {
        $this->admin('mensagens.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $mensagemId = (int) ($_POST['mensagem'] ?? 0);
        $erro = (new ContactService(Connection::get()))->restore($mensagemId);

        if ($erro === null) {
            $this->auditService()->record('mensagens.situacao', sprintf('Mensagem #%d restaurada', $mensagemId), 'mensagem', $mensagemId);
        }

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Mensagem restaurada.');

        $this->redirect($this->messagesBackUrl((string) ($_POST['voltar'] ?? '')));
    }

    public function deleteMessage(): void
    {
        $this->admin('mensagens.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $mensagemId = (int) ($_POST['mensagem'] ?? 0);
        $erro = (new ContactService(Connection::get()))->destroy($mensagemId);

        if ($erro === null) {
            $this->auditService()->record('mensagens.apagada', sprintf('Mensagem #%d apagada de vez', $mensagemId), 'mensagem', $mensagemId);
        }

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Mensagem apagada de vez.');

        $this->redirect($this->messagesBackUrl((string) ($_POST['voltar'] ?? '')));
    }

    /**
     * @param array<string, mixed> $admin
     */
    private function renderMessages(array $admin): void
    {
        $servico = new ContactService(Connection::get());
        $filtro = $this->messagesFilter((string) ($_GET['filtro'] ?? ''));

        $this->render('mensagens', 'Mensagens — Administração Obsyrium', $admin, 'mensagens', [
            'mensagens' => $servico->messages($filtro),
            'mensagensFiltro' => $filtro,
            'mensagensContagem' => $servico->counts(),
        ]);
    }

    private function messagesFilter(string $filtro): string
    {
        return in_array($filtro, [
            ContactService::FILTER_CONTACT,
            ContactService::FILTER_IDEA,
            ContactService::FILTER_UNREAD,
            ContactService::FILTER_TRASH,
        ], true) ? $filtro : ContactService::FILTER_ALL;
    }

    private function messagesBackUrl(string $filtro): string
    {
        $filtro = $this->messagesFilter($filtro);

        return '/admin/mensagens' . ($filtro === ContactService::FILTER_ALL ? '' : '?filtro=' . $filtro);
    }

    /**
     * Página inicial: as fotos do topo da loja e os textos de cada uma.
     */
    public function home(): void
    {
        $admin = $this->admin('conteudo.gerir');
        $servico = new HomeHeroService(Connection::get());

        $this->render('home', 'Página inicial — Administração Obsyrium', $admin, 'home', [
            'hero' => $servico->all(),
            'heroLimite' => $servico->limitLabel(),
            'heroMax' => HomeHeroService::MAX_SLIDES,
        ]);
    }

    public function uploadHero(): void
    {
        $this->admin('conteudo.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $arquivo = isset($_FILES['imagem']) && is_array($_FILES['imagem']) ? $_FILES['imagem'] : [];
        $resultado = (new HomeHeroService(Connection::get()))->upload($arquivo);

        if (!isset($resultado['error'])) {
            $this->auditService()->record('conteudo.hero', 'Foto adicionada ao topo da home', 'hero', null);
        }

        Session::flash(
            isset($resultado['error']) ? 'error' : 'success',
            $resultado['error'] ?? 'Foto adicionada ao topo da loja. Escreva o texto que aparece sobre ela.'
        );

        $this->redirect('/admin/pagina-inicial');
    }

    /**
     * Troca só a foto de um slide do topo; textos, ordem e visibilidade ficam.
     *
     * @param array<string, string> $params
     */
    public function replaceHeroPhoto(array $params): void
    {
        $this->admin('conteudo.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $arquivo = isset($_FILES['imagem']) && is_array($_FILES['imagem']) ? $_FILES['imagem'] : [];
        $resultado = (new HomeHeroService(Connection::get()))->replaceImage($id, $arquivo);

        if (!isset($resultado['error'])) {
            $this->auditService()->record('conteudo.hero', sprintf('Foto do slide #%d trocada', $id), 'hero', $id);
        }

        Session::flash(
            isset($resultado['error']) ? 'error' : 'success',
            $resultado['error'] ?? 'Foto trocada. Confira a descrição dela, que ainda fala da imagem anterior.'
        );

        $this->redirect('/admin/pagina-inicial');
    }

    /**
     * @param array<string, string> $params
     */
    public function saveHero(array $params): void
    {
        $this->admin('conteudo.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $erro = (new HomeHeroService(Connection::get()))->save($id, $_POST);

        if ($erro === null) {
            $this->auditService()->record('conteudo.hero', sprintf('Textos do slide #%d salvos', $id), 'hero', $id);
        }

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Textos da foto salvos.');

        $this->redirect('/admin/pagina-inicial');
    }

    /**
     * @param array<string, string> $params
     */
    public function removeHero(array $params): void
    {
        $this->admin('conteudo.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $erro = (new HomeHeroService(Connection::get()))->remove($id);

        if ($erro === null) {
            $this->auditService()->record('conteudo.hero', sprintf('Slide #%d apagado do topo da home', $id), 'hero', $id);
        }

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Foto apagada do topo da loja.');

        $this->redirect('/admin/pagina-inicial');
    }

    /**
     * Sobe a foto uma posição na ordem do topo.
     *
     * @param array<string, string> $params
     */
    public function moveHeroUp(array $params): void
    {
        $this->admin('conteudo.gerir');
        $this->moveHero($params, -1);
    }

    /**
     * Desce a foto uma posição na ordem do topo.
     *
     * @param array<string, string> $params
     */
    public function moveHeroDown(array $params): void
    {
        $this->admin('conteudo.gerir');
        $this->moveHero($params, 1);
    }

    /**
     * Editor do produto. É a tela do item da loja, com todos os campos
     * editáveis e as fotos sendo enviadas por ela.
     *
     * @param array<string, string> $params
     */
    public function product(array $params): void
    {
        $admin = $this->admin('catalogo.gerir');

        $this->renderProduct((int) ($params['id'] ?? 0), $admin);
    }

    /**
     * @param array<string, string> $params
     */
    public function saveProduct(array $params): void
    {
        $admin = $this->admin('catalogo.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $resultado = (new ProductAdminService(Connection::get()))->save($id, $_POST);

        if ($resultado['errors'] !== []) {
            $this->renderProduct($id, $admin, $resultado['errors'], $resultado['values']);

            return;
        }

        $this->auditService()->record('produto.editado', sprintf('Produto #%d atualizado', $id), 'produto', $id);

        Session::flash('success', 'Produto atualizado.');

        $this->redirect($this->stockUrl($_POST));
    }

    /**
     * @param array<string, string> $params
     */
    public function uploadPhoto(array $params): void
    {
        $this->admin('catalogo.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $arquivos = $_FILES['imagens'] ?? ($_FILES['imagem'] ?? []);
        $resultado = (new ProductAdminService(Connection::get()))->uploadMany(
            $id,
            is_array($arquivos) ? $arquivos : []
        );

        $this->flashFotos($resultado['uploaded'], $resultado['errors']);

        $this->redirect($this->productUrl($id, $_POST));
    }

    /**
     * Salva a descrição (texto alternativo) de uma foto do produto.
     *
     * @param array<string, string> $params
     */
    public function updatePhoto(array $params): void
    {
        $this->admin('catalogo.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $erro = (new ProductAdminService(Connection::get()))->updateAlt(
            $id,
            (int) ($params['image'] ?? 0),
            (string) ($_POST['alt'] ?? '')
        );

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Descrição da foto salva.');

        $this->redirect($this->productUrl($id, $_POST));
    }

    /**
     * Sobe a foto uma posição na ordem do produto.
     *
     * @param array<string, string> $params
     */
    public function movePhotoUp(array $params): void
    {
        $this->admin('catalogo.gerir');
        $this->movePhoto($params, -1);
    }

    /**
     * Desce a foto uma posição na ordem do produto.
     *
     * @param array<string, string> $params
     */
    public function movePhotoDown(array $params): void
    {
        $this->admin('catalogo.gerir');
        $this->movePhoto($params, 1);
    }

    /**
     * @param array<string, string> $params
     */
    private function movePhoto(array $params, int $direction): void
    {
        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $erro = (new ProductAdminService(Connection::get()))->moveImage(
            $id,
            (int) ($params['image'] ?? 0),
            $direction
        );

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Ordem das fotos atualizada.');

        $this->redirect($this->productUrl($id, $_POST));
    }

    /**
     * @param list<string> $falhas
     */
    private function flashFotos(int $enviadas, array $falhas): void
    {
        if ($falhas !== []) {
            Session::flash('error', $enviadas > 0
                ? sprintf('%d foto%s enviada%s, mas: %s', $enviadas, $enviadas === 1 ? '' : 's', $enviadas === 1 ? '' : 's', implode(' ', $falhas))
                : implode(' ', $falhas));

            return;
        }

        Session::flash('success', $enviadas === 1
            ? 'Foto enviada. Ela já aparece na página do produto.'
            : sprintf('%d fotos enviadas. Elas já aparecem na página do produto.', $enviadas));
    }

    /**
     * @param array<string, string> $params
     */
    public function removePhoto(array $params): void
    {
        $this->admin('catalogo.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $erro = (new ProductAdminService(Connection::get()))->removeImage($id, (int) ($_POST['image_id'] ?? 0));

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Foto apagada.');

        $this->redirect($this->productUrl($id, $_POST));
    }

    /**
     * Apaga uma cor do seletor. Se houver camisa em estoque com ela, nada muda.
     *
     * @param array<string, string> $params
     */
    public function deleteColor(array $params = []): void
    {
        $this->admin('catalogo.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $erro = $this->products()->deleteColor((string) ($_POST['cor_apagar'] ?? $_POST['color'] ?? ''));

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Cor apagada da lista.');

        $this->redirect($id > 0 ? $this->productUrl($id, $_POST) : '/admin/estoque/novo');
    }

    /**
     * Saldo de um tamanho salvo pela própria tela do produto.
     *
     * @param array<string, string> $params
     */
    public function saveProductStock(array $params): void
    {
        $admin = $this->admin('estoque.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $variacaoId = (int) ($_POST['variant_id'] ?? 0);
        $esperado = (int) ($_POST['atual'] ?? 0);
        $saldo = trim((string) ($_POST['quantity'] ?? ''));
        $motivo = trim((string) ($_POST['reason'] ?? ''));

        if (!$this->products()->hasVariant($id, $variacaoId)) {
            Session::flash('error', 'Tamanho não encontrado para este produto.');

            $this->redirect($this->productUrl($id, $_POST));
        }

        if (preg_match('/^\d{1,5}$/', $saldo) !== 1) {
            Session::flash('error', sprintf(
                'Informe o saldo em número inteiro, de 0 a %d.',
                StockService::MAX_QUANTITY
            ));

            $this->redirect($this->productUrl($id, $_POST));
        }

        $erro = (new StockService(Connection::get()))->update(
            $variacaoId,
            (int) $saldo,
            $esperado,
            $motivo,
            (string) ($admin['name'] ?? '')
        );

        if ($erro === null) {
            $this->auditService()->record(
                'estoque.ajuste',
                sprintf('Produto #%d, variação #%d com saldo %d', $id, $variacaoId, (int) $saldo),
                'estoque',
                $variacaoId
            );
        }

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Saldo atualizado.');

        $this->redirect($this->productUrl($id, $_POST));
    }

    /**
     * Confere a sessão e a capacidade exigida pela ação.
     *
     * A permissão vem explícita de cada ação: quem lê o método vê qual
     * capacidade ele exige, sem depender de pilha de chamadas. O mapa
     * `AdminRole::ACTION_PERMISSIONS` continua sendo a fonte conferida pelos
     * testes — um exige que toda ação pública esteja no mapa, outro lê este
     * arquivo e exige que cada ação chame `admin()` com a permissão do mapa.
     *
     * @return array<string, mixed>
     */
    private function admin(string $permission): array
    {
        $admin = Auth::admin();

        if ($admin === null) {
            Session::flash('error', 'Entre com uma conta de administração.');
            $this->redirect('/admin/login');
        }

        if (!AdminRole::allows((string) $admin['role'], $permission)) {
            $this->forbidden();
        }

        return $admin;
    }

    private function forbidden(): never
    {
        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');

        $adminAtual = Auth::admin();

        require dirname(__DIR__, 2) . '/resources/views/errors/403.php';

        exit;
    }

    private function auditService(): AuditService
    {
        return new AuditService(new AuditLogRepository(Connection::get()));
    }

    private function customerService(): CustomerService
    {
        return new CustomerService(Connection::get());
    }

    private function teamService(): AdminTeamService
    {
        return new AdminTeamService(new AdminRepository(Connection::get()));
    }

    public function customers(): void
    {
        $admin = $this->admin('clientes.ver');

        $clientes = $this->customerService()->list(
            isset($_GET['q']) ? (string) $_GET['q'] : '',
            (int) ($_GET['pagina'] ?? 1)
        );

        $this->render('clientes', 'Clientes — Administração Obsyrium', $admin, 'clientes', [
            'clientes' => $clientes,
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function customer(array $params): void
    {
        $admin = $this->admin('clientes.ver');
        $id = (int) ($params['id'] ?? 0);
        $cliente = $this->customerService()->detail($id);

        if ($cliente === null) {
            Session::flash('error', 'Cliente não encontrado.');
            $this->redirect('/admin/clientes');
        }

        $this->render('cliente', 'Cliente — Administração Obsyrium', $admin, 'clientes', [
            'cliente' => $cliente,
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function toggleCustomer(array $params): void
    {
        $this->admin('clientes.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $ativo = (string) ($_POST['is_active'] ?? '') === '1';
        $erro = $this->customerService()->setActive($id, $ativo);

        if ($erro === null) {
            $this->auditService()->record(
                'cliente.situacao',
                sprintf('Cliente #%d %s', $id, $ativo ? 'reativado' : 'desativado'),
                'cliente',
                $id
            );
        }

        Session::flash(
            $erro === null ? 'success' : 'error',
            $erro ?? ($ativo ? 'Cliente reativado.' : 'Cliente desativado.')
        );

        $this->redirect('/admin/clientes/' . $id);
    }

    public function team(): void
    {
        $admin = $this->admin('equipe.gerir');

        $this->renderTeam($admin, $this->teamService()->all());
    }

    public function createTeamMember(): void
    {
        $admin = $this->admin('equipe.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $resultado = $this->teamService()->create($_POST);

        if ($resultado['errors'] !== []) {
            $this->renderTeam($admin, $this->teamService()->all(), $resultado['errors'], $resultado['values']);

            return;
        }

        $this->auditService()->record(
            'equipe.criada',
            sprintf('Membro %s criado como %s', $resultado['email'], AdminRole::label($resultado['role'])),
            'admin',
            $resultado['id']
        );

        Session::flash('success', 'Membro da equipe criado.');
        $this->redirect('/admin/equipe');
    }

    /**
     * @param array<string, string> $params
     */
    public function updateTeamRole(array $params): void
    {
        $admin = $this->admin('equipe.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $papel = (string) ($_POST['role'] ?? '');
        $erro = $this->teamService()->updateRole($id, $papel, (int) $admin['id']);

        if ($erro === null) {
            $this->auditService()->record(
                'equipe.papel',
                sprintf('Membro #%d agora é %s', $id, AdminRole::label($papel)),
                'admin',
                $id
            );
        }

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Papel atualizado.');

        $this->redirect('/admin/equipe');
    }

    /**
     * @param array<string, string> $params
     */
    public function toggleTeamMember(array $params): void
    {
        $admin = $this->admin('equipe.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $id = (int) ($params['id'] ?? 0);
        $erro = $this->teamService()->toggle($id, (int) $admin['id']);

        if ($erro === null) {
            $this->auditService()->record(
                'equipe.situacao',
                sprintf('Acesso do membro #%d alterado', $id),
                'admin',
                $id
            );
        }

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Acesso atualizado.');

        $this->redirect('/admin/equipe');
    }

    public function audit(): void
    {
        $admin = $this->admin('auditoria.ver');
        $servico = $this->auditService();
        $acao = (string) ($_GET['acao'] ?? '');

        $this->render('auditoria', 'Auditoria — Administração Obsyrium', $admin, 'auditoria', [
            'auditoria' => $servico->page((int) ($_GET['pagina'] ?? 1), $acao),
            'acoes' => $servico->actions(),
        ]);
    }

    /**
     * @param array<string, mixed>  $admin
     * @param list<array<string, mixed>> $equipe
     * @param array<string, string> $erros
     * @param array<string, string> $valores
     */
    private function renderTeam(array $admin, array $equipe, array $erros = [], array $valores = []): void
    {
        $this->render('equipe', 'Equipe — Administração Obsyrium', $admin, 'equipe', [
            'equipe' => $equipe,
            'erros' => $erros,
            'valores' => $valores,
        ]);
    }

    private function products(): ProductAdminService
    {
        return new ProductAdminService(Connection::get());
    }

    private function auth(): AdminAuthService
    {
        $pdo = Connection::get();

        return new AdminAuthService(new AdminRepository($pdo), new LoginThrottle(new LoginAttemptRepository($pdo)));
    }

    /**
     * Reconstrói a URL do estoque a partir dos campos do formulário, só com os
     * valores que o serviço conhece: aba, coluna, direção e página.
     *
     * @param array<string, mixed> $dados
     */
    private function stockUrl(array $dados): string
    {
        return '/admin/estoque?' . http_build_query($this->stockFiltros($dados));
    }

    /**
     * @param array<string, mixed> $dados
     */
    private function productUrl(int $id, array $dados): string
    {
        return '/admin/estoque/produto/' . $id . '?' . http_build_query($this->stockFiltros($dados));
    }

    /**
     * @param array<string, mixed> $dados
     *
     * @return array<string, int|string>
     */
    private function stockFiltros(array $dados): array
    {
        $aba = (string) ($dados['aba'] ?? 'todos');
        $ordem = (string) ($dados['ordem'] ?? 'produto');
        $direcao = (string) ($dados['direcao'] ?? 'asc');

        return [
            'aba' => isset(StockService::TABS[$aba]) ? $aba : 'todos',
            'ordem' => isset(StockService::SORTABLE[$ordem]) ? $ordem : 'produto',
            'direcao' => strtolower($direcao) === 'desc' ? 'desc' : 'asc',
            'pagina' => max(1, (int) ($dados['pagina'] ?? 1)),
        ];
    }

    /**
     * @param array<string, mixed> $admin
     * @param list<string> $erros
     * @param array<string, mixed> $valores
     */
    private function renderProduct(int $id, array $admin, array $erros = [], array $valores = []): void
    {
        $servico = $this->products();
        $produto = $id > 0 ? $servico->find($id) : null;

        if ($produto === null) {
            Session::flash('error', 'Produto não encontrado.');
            $this->redirect($this->stockUrl($_GET));
        }

        $arvore = $servico->categories();
        [$marcadas, $subcategorias] = $this->estadoCategorias($produto['category_ids'], $arvore);

        $this->render(
            'produto',
            sprintf('%s — Administração Obsyrium', (string) $produto['name']),
            $admin,
            'estoque',
            [
                'produto' => $produto,
                'modo' => 'editar',
                'categorias' => $arvore,
                'categoriasMarcadas' => $marcadas,
                'subcategoriasMarcadas' => $subcategorias,
                'tamanhos' => ProductAdminService::SIZES,
                'tamanhosMarcados' => [],
                'erros' => $erros,
                'valores' => $valores,
                'precos' => $servico->priceTags($produto),
                'limiteFotos' => $servico->photoLimitLabel(),
                'maxFotos' => ProductAdminService::MAX_IMAGES,
                'cores' => $servico->colors(),
                'voltar' => $this->stockFiltros($_GET),
            ]
        );
    }

    /**
     * @param array<string, mixed> $admin
     * @param list<string> $erros
     * @param array<string, mixed> $valores
     */
    private function renderNewProduct(array $admin, array $erros = [], array $valores = []): void
    {
        $this->render('produto', 'Novo modelo — Administração Obsyrium', $admin, 'estoque', [
            'produto' => null,
            'modo' => 'novo',
            'categorias' => $this->products()->categories(),
            'categoriasMarcadas' => [],
            'subcategoriasMarcadas' => [],
            'tamanhos' => ProductAdminService::SIZES,
            'tamanhosMarcados' => [],
            'erros' => $erros,
            'valores' => $valores,
            'precos' => [],
            'limiteFotos' => $this->products()->photoLimitLabel(),
            'maxFotos' => ProductAdminService::MAX_IMAGES,
            'cores' => $this->products()->colors(),
            'voltar' => $this->stockFiltros($_GET),
        ]);
    }

    /**
     * @param array<string, mixed> $admin
     * @param list<string> $erros
     * @param array<int, array{chest: string, length: string}> $valores
     */
    /**
     * @param array<string, mixed> $admin
     * @param list<string> $erros
     * @param array<string, mixed> $valores
     */
    private function renderShipping(array $admin, array $erros = [], array $valores = []): void
    {
        $servico = new ShippingService(Connection::get());
        $config = $servico->settings();
        $teste = null;
        $cepTeste = Cep::normalize((string) ($_GET['teste_cep'] ?? ''));

        // Teste da cotação direto do painel: mesmo caminho do checkout, com o
        // CEP digitado e o peso padrão do pacote. Mostra o erro do Melhor Envio
        // sem precisar abrir o carrinho.
        if ($cepTeste !== '') {
            $opcoes = $servico->optionsForCep($cepTeste, 0, [[
                'id' => 'teste',
                'weight_grams' => $config['default_weight'],
                'quantity' => 1,
                'price_cents' => 0,
            ]]);
            $teste = [
                'cep' => $cepTeste,
                'opcoes' => $opcoes,
                'erro' => $servico->lastError(),
            ];
        }

        $this->render('frete', 'Frete — Administração Obsyrium', $admin, 'frete', [
            'taxas' => $servico->rates(),
            'config' => $config,
            'estados' => ShippingService::STATES,
            'erros' => $erros,
            'valores' => $valores,
            'teste' => $teste,
            'callback' => $this->melhorEnvioRedirect(),
        ]);
    }

    /**
     * @param array<string, mixed> $admin
     * @param list<string> $erros
     * @param array<string, string> $valores
     */
    private function renderStore(array $admin, array $erros = [], array $valores = []): void
    {
        $servico = new StoreSettingsService(Connection::get());

        $this->render('loja', 'Loja — Administração Obsyrium', $admin, 'loja', [
            'loja' => $servico->settings(),
            'lojaCompleta' => $servico->isComplete(),
            'estados' => ShippingService::STATES,
            'erros' => $erros,
            'valores' => $valores,
        ]);
    }

    private function renderSizeGuide(array $admin, array $erros = [], array $valores = []): void
    {
        $this->render('medidas', 'Guia de medidas — Administração Obsyrium', $admin, 'medidas', [
            'medidas' => (new SizeGuideService(Connection::get()))->rows(),
            'erros' => $erros,
            'valores' => $valores,
        ]);
    }

    /**
     * Aba das páginas institucionais: lista as páginas, mostra a escolhida e
     * os blocos dela prontos para editar.
     *
     * @param array<string, mixed> $admin
     * @param list<string> $erros
     * @param array<string, string> $valores
     * @param array<string, string> $valoresBloco
     */
    private function renderPages(
        array $admin,
        array $erros = [],
        array $valores = [],
        ?int $selecionar = null,
        int $blocoErro = 0,
        array $valoresBloco = []
    ): void {
        $servico = new PageService(Connection::get());
        $paginas = $servico->all();
        $id = $selecionar ?? (int) ($_GET['pagina'] ?? 0);
        $pagina = null;

        foreach ($paginas as $item) {
            if ((int) $item['id'] === $id) {
                $pagina = $item;
            }
        }

        $pagina = $pagina ?? ($paginas[0] ?? null);
        $completa = $pagina !== null ? $servico->find($pagina['id']) : null;

        $this->render('paginas', 'Páginas — Administração Obsyrium', $admin, 'paginas', [
            'paginas' => $paginas,
            'pagina' => $completa,
            'erros' => $erros,
            'valores' => $valores,
            'blocoErro' => $blocoErro,
            'valoresBloco' => $valoresBloco,
        ]);
    }

    /**
     * @param array<string, mixed> $admin
     * @param list<string> $erros
     * @param array<string, string> $valores
     */
    private function renderCategories(
        array $admin,
        array $erros = [],
        array $valores = [],
        ?int $selecionar = null,
        array $valoresEdicao = []
    ): void {
        $servico = new CategoryService(Connection::get());
        $arvore = $servico->tree();
        $id = $selecionar ?? (int) ($_GET['categoria'] ?? 0);
        $escolhida = $this->categoriaSelecionada($arvore, $id);

        $this->render('categorias', 'Categorias — Administração Obsyrium', $admin, 'categorias', [
            'arvore' => $arvore,
            'raizes' => $servico->roots(),
            'categoria' => $escolhida['categoria'],
            'categoriaRaiz' => $escolhida['raiz'],
            'erros' => $erros,
            'valores' => $valores,
            'valoresEdicao' => $valoresEdicao,
        ]);
    }

    /**
     * Categoria escolhida nas abas: vale raiz ou subcategoria; sem escolha ou
     * com um id que não existe, cai na primeira categoria.
     *
     * @param list<array<string, mixed>> $arvore
     *
     * @return array{categoria: array<string, mixed>|null, raiz: array<string, mixed>|null}
     */
    private function categoriaSelecionada(array $arvore, int $id): array
    {
        if ($arvore === []) {
            return ['categoria' => null, 'raiz' => null];
        }

        foreach ($arvore as $raiz) {
            if ((int) $raiz['id'] === $id) {
                return ['categoria' => $raiz, 'raiz' => $raiz];
            }

            foreach ($raiz['children'] as $filha) {
                if ((int) $filha['id'] === $id) {
                    return ['categoria' => $filha, 'raiz' => $raiz];
                }
            }
        }

        return ['categoria' => $arvore[0], 'raiz' => $arvore[0]];
    }

    /**
     * Separa as categorias do produto entre raízes marcadas e subcategorias
     * escolhidas, no formato que o formulário usa.
     *
     * @param list<int> $ids
     * @param list<array<string, mixed>> $arvore
     *
     * @return array{0: list<int>, 1: array<int, int>}
     */
    private function estadoCategorias(array $ids, array $arvore): array
    {
        $marcadas = [];
        $subcategorias = [];

        foreach ($arvore as $raiz) {
            $idRaiz = (int) $raiz['id'];

            if (in_array($idRaiz, $ids, true)) {
                $marcadas[] = $idRaiz;

                continue;
            }

            foreach ($raiz['children'] as $filha) {
                if (in_array((int) $filha['id'], $ids, true)) {
                    $subcategorias[$idRaiz] = (int) $filha['id'];
                }
            }
        }

        return [$marcadas, $subcategorias];
    }

    /**
     * @param array<string, string> $erros
     */
    private function renderLogin(array $erros = [], string $email = ''): void
    {
        http_response_code(200);
        header('Content-Type: text/html; charset=UTF-8');

        $basePath = dirname(__DIR__, 2);
        $title = self::TITLE_LOGIN;
        $errors = $erros;
        $old = ['email' => $email];
        $adminAtual = null;
        $adminAba = 'dashboard';
        $content = $basePath . '/resources/views/admin/login.php';

        require $basePath . '/resources/views/layouts/admin.php';
    }

    /**
     * @param array<string, mixed> $admin
     * @param array<string, mixed> $contexto
     */
    private function render(string $view, string $title, array $admin, string $aba, array $contexto): void
    {
        http_response_code(200);
        header('Content-Type: text/html; charset=UTF-8');

        $basePath = dirname(__DIR__, 2);
        $adminAtual = $admin;
        $adminAba = $aba;
        $adminPedidos = $contexto['pedidos'] ?? [];
        $adminFiltro = $contexto['filtro'] ?? '';
        $adminPedido = $contexto['pedido'] ?? null;
        $adminResumo = $contexto['resumo'] ?? [];
        $adminEstoque = $contexto['estoque'] ?? [];
        $adminProduto = $contexto['produto'] ?? null;
        $adminModo = $contexto['modo'] ?? 'editar';
        $adminCategorias = $contexto['categorias'] ?? [];
        $adminCategoriasMarcadas = $contexto['categoriasMarcadas'] ?? [];
        $adminSubcategoriasMarcadas = $contexto['subcategoriasMarcadas'] ?? [];
        $adminTamanhos = $contexto['tamanhos'] ?? [];
        $adminTamanhosMarcados = $contexto['tamanhosMarcados'] ?? [];
        $adminCategoriasArvore = $contexto['arvore'] ?? [];
        $adminCategoriasRaiz = $contexto['raizes'] ?? [];
        $adminCategoria = $contexto['categoria'] ?? null;
        $adminCategoriaRaiz = $contexto['categoriaRaiz'] ?? null;
        $adminErros = $contexto['erros'] ?? [];
        $adminValores = $contexto['valores'] ?? [];
        $adminCupons = $contexto['cupons'] ?? [];
        $adminAvaliacoes = $contexto['avaliacoes'] ?? [];
        $adminAvaliacaoFiltro = $contexto['avaliacaoFiltro'] ?? '';
        $adminAvaliacaoContagem = $contexto['avaliacaoContagem'] ?? [];
        $adminPrecos = $contexto['precos'] ?? [];
        $adminVoltar = $contexto['voltar'] ?? [];
        $adminLimiteFotos = $contexto['limiteFotos'] ?? '';
        $adminMaxFotos = $contexto['maxFotos'] ?? 0;
        $adminCores = $contexto['cores'] ?? [];
        $adminContato = $contexto['contato'] ?? [];
        $adminMensagens = $contexto['mensagens'] ?? [];
        $adminMensagensFiltro = $contexto['mensagensFiltro'] ?? ContactService::FILTER_ALL;
        $adminMensagensContagem = $contexto['mensagensContagem'] ?? [];
        $adminHero = $contexto['hero'] ?? [];
        $adminHeroLimite = (string) ($contexto['heroLimite'] ?? '');
        $adminHeroMax = (int) ($contexto['heroMax'] ?? 0);
        $adminMedidas = $contexto['medidas'] ?? [];
        $adminPaginas = $contexto['paginas'] ?? [];
        $adminPagina = $contexto['pagina'] ?? null;
        $adminBlocoErro = (int) ($contexto['blocoErro'] ?? 0);
        $adminValoresBloco = $contexto['valoresBloco'] ?? [];
        $adminTaxas = $contexto['taxas'] ?? [];
        $adminFreteConfig = $contexto['config'] ?? [];
        $adminEstados = $contexto['estados'] ?? [];
        $adminTeste = $contexto['teste'] ?? null;
        $adminCallback = (string) ($contexto['callback'] ?? '');
        $adminClientes = $contexto['clientes'] ?? [];
        $adminCliente = $contexto['cliente'] ?? null;
        $adminEquipe = $contexto['equipe'] ?? [];
        $adminAuditoria = $contexto['auditoria'] ?? [];
        $adminAcoes = $contexto['acoes'] ?? [];
        $adminLoja = $contexto['loja'] ?? [];
        $adminLojaCompleta = (bool) ($contexto['lojaCompleta'] ?? false);

        // O contador da aba Mensagens aparece em todas as telas do painel; a
        // própria aba já calculou as contagens, então reaproveita o resultado.
        $adminMensagensNaoLidas = (int) ($adminMensagensContagem['nao_lidas']
            ?? (new ContactService(Connection::get()))->counts()['nao_lidas']);
        $content = $basePath . '/resources/views/admin/' . $view . '.php';

        require $basePath . '/resources/views/layouts/admin.php';
    }

    /**
     * @param array<string, string> $params
     */
    private function moveHero(array $params, int $direction): void
    {
        if (!$this->csrfOk()) {
            return;
        }

        $erro = (new HomeHeroService(Connection::get()))->move((int) ($params['id'] ?? 0), $direction);

        Session::flash($erro === null ? 'success' : 'error', $erro ?? 'Ordem das fotos do topo atualizada.');

        $this->redirect('/admin/pagina-inicial');
    }

    /**
     * Conta de quem está no painel: nome, e-mail e papel só para leitura, mais o
     * formulário de troca de senha. Vale para administrador e operador — cada um
     * cuida da própria senha.
     */
    public function account(): void
    {
        $this->renderAccount($this->admin('painel.ver'));
    }

    public function updatePassword(): void
    {
        $admin = $this->admin('painel.ver');

        if (!$this->csrfOk()) {
            return;
        }

        $erros = (new AdminAccountService(
            new AdminRepository(Connection::get()),
            new PasswordAttemptRepository(Connection::get())
        ))->changePassword(
            (int) $admin['id'],
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            $_POST
        );

        if ($erros !== []) {
            $this->renderAccount($admin, $erros);

            return;
        }

        // Senha nova pede sessão nova: o id da sessão e o token CSRF mudam, e um
        // cookie copiado antes da troca deixa de valer.
        Session::loginAdmin((int) $admin['id']);

        $this->auditService()->record(
            'conta.senha',
            sprintf('Senha do painel alterada por %s', (string) ($admin['email'] ?? '')),
            'admin',
            (int) $admin['id']
        );

        Session::flash('success', 'Senha alterada.');

        $this->redirect('/admin/conta');
    }

    /**
     * @param array<string, mixed> $admin
     * @param list<string> $erros
     */
    /**
     * Cupons: lista com o uso de cada um e o formulário de cadastro na mesma
     * tela. Não existe remover — desativar preserva o histórico dos pedidos que
     * já usaram o cupom.
     */
    public function coupons(): void
    {
        $this->renderCoupons($this->admin('cupons.gerir'));
    }

    public function saveCoupon(): void
    {
        $admin = $this->admin('cupons.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $servico = $this->couponService();
        $resultado = $servico->create($_POST);

        if ($resultado['errors'] !== []) {
            $this->renderCoupons($admin, $resultado['errors'], $_POST);

            return;
        }

        $cupom = $servico->findById($resultado['id']);

        $this->auditService()->record(
            'cupom.criado',
            sprintf('Cupom %s criado', (string) ($cupom['code'] ?? '')),
            'cupom',
            $resultado['id']
        );

        Session::flash('success', 'Cupom criado.');

        $this->redirect('/admin/cupons');
    }

    /**
     * @param array<string, string> $params
     */
    public function toggleCoupon(array $params): void
    {
        $admin = $this->admin('cupons.gerir');

        if (!$this->csrfOk()) {
            return;
        }

        $servico = $this->couponService();
        $id = (int) ($params['id'] ?? 0);
        $cupom = $servico->findById($id);

        if ($cupom === null) {
            http_response_code(404);
            header('Content-Type: text/html; charset=UTF-8');

            require dirname(__DIR__, 2) . '/resources/views/errors/404.php';

            exit;
        }

        $ativar = !$cupom['is_active'];
        $servico->setActive($id, $ativar);

        $this->auditService()->record(
            'cupom.situacao',
            sprintf('Cupom %s %s', (string) $cupom['code'], $ativar ? 'ativado' : 'desativado'),
            'cupom',
            $id
        );

        Session::flash('success', sprintf('Cupom %s %s.', (string) $cupom['code'], $ativar ? 'ativado' : 'desativado'));

        $this->redirect('/admin/cupons');
    }

    /**
     * Avaliações de produto: moderação. As pendentes são o filtro padrão,
     * porque são as que precisam de decisão para aparecer na vitrine.
     */
    public function reviews(): void
    {
        $admin = $this->admin('avaliacoes.gerir');

        $this->renderReviews($admin, (string) ($_GET['status'] ?? ReviewService::PENDING));
    }

    /**
     * @param array<string, string> $params
     */
    public function approveReview(array $params): void
    {
        $this->admin('avaliacoes.gerir');

        $this->moderateReview($params, ReviewService::APPROVED);
    }

    /**
     * @param array<string, string> $params
     */
    public function rejectReview(array $params): void
    {
        $this->admin('avaliacoes.gerir');

        $this->moderateReview($params, ReviewService::REJECTED);
    }

    /**
     * @param array<string, string> $params
     */
    private function moderateReview(array $params, string $status): void
    {
        if (!$this->csrfOk()) {
            return;
        }

        $servico = new ReviewService(Connection::get());
        $id = (int) ($params['id'] ?? 0);
        $avaliacao = $servico->find($id);

        if ($avaliacao === null) {
            http_response_code(404);
            header('Content-Type: text/html; charset=UTF-8');

            require dirname(__DIR__, 2) . '/resources/views/errors/404.php';

            exit;
        }

        $servico->moderate($id, $status);

        $aprovada = $status === ReviewService::APPROVED;

        $this->auditService()->record(
            $aprovada ? 'avaliacao.aprovada' : 'avaliacao.recusada',
            mb_substr(sprintf(
                'Avaliação de %s em %s %s',
                (string) $avaliacao['customer_email'],
                (string) $avaliacao['product_name'],
                $aprovada ? 'aprovada' : 'recusada'
            ), 0, 250),
            'avaliacao',
            $id
        );

        Session::flash('success', $aprovada ? 'Avaliação aprovada.' : 'Avaliação recusada.');

        $this->redirect('/admin/avaliacoes');
    }

    private function renderReviews(array $admin, string $status): void
    {
        $filtro = array_key_exists($status, ReviewService::LABELS) ? $status : '';
        $servico = new ReviewService(Connection::get());

        $this->render('avaliacoes', 'Avaliações — Administração Obsyrium', $admin, 'avaliacoes', [
            'avaliacoes' => $servico->listForAdmin($filtro),
            'avaliacaoFiltro' => $filtro,
            'avaliacaoContagem' => $servico->counts(),
        ]);
    }

    /**
     * @param list<string> $erros
     * @param array<string, mixed> $valores
     */
    private function renderCoupons(array $admin, array $erros = [], array $valores = []): void
    {
        $this->render('cupons', 'Cupons — Administração Obsyrium', $admin, 'cupons', [
            'cupons' => $this->couponService()->allWithUsage(),
            'erros' => $erros,
            'valores' => $valores,
        ]);
    }

    private function couponService(): CouponService
    {
        return new CouponService(Connection::get());
    }

    private function renderAccount(array $admin, array $erros = []): void
    {
        $this->render('conta', 'Minha conta — Administração Obsyrium', $admin, 'conta', [
            'erros' => $erros,
        ]);
    }

    private function csrfOk(): bool
    {
        if (Csrf::validate($_POST[Csrf::FIELD] ?? null)) {
            return true;
        }

        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');

        require dirname(__DIR__, 2) . '/resources/views/errors/403.php';

        return false;
    }

    private function redirect(string $path): never
    {
        header('Location: ' . $path, true, 303);
        exit;
    }
}

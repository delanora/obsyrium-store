<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database\Connection;
use App\Repositories\AddressRepository;
use App\Repositories\CouponAttemptRepository;
use App\Repositories\UserRepository;
use App\Services\AccountService;
use App\Services\CartService;
use App\Services\CouponService;
use App\Services\CouponThrottle;
use App\Services\MailService;
use App\Services\OrderService;
use App\Support\AfterResponse;
use App\Support\Auth;
use App\Support\Csrf;
use App\Support\Price;
use App\Support\Session;
use Throwable;

/**
 * Finalização da compra.
 *
 * A página mostra o resumo do carrinho, o total e o endereço de entrega
 * escolhido entre os que o cliente guardou no perfil. Confirmar grava o pedido
 * (OrderService), esvazia o carrinho e leva para a tela de confirmação, com o
 * número, o resumo gravado e os próximos passos. O pagamento entra na próxima
 * etapa: o pedido nasce aguardando pagamento.
 */
final class CheckoutController
{
    private const TITLE = 'Finalizar compra — Obsyrium Store';

    /** Código do cupom aplicado nesta sessão, conferido de novo a cada visita. */
    private const COUPON_KEY = 'checkout_coupon';

    /**
     * Cotação de cada endereço, guardada por id, com o retrato que o fechamento
     * confere: opções, assinatura do frete, itens, endereço e expiração.
     */
    private const QUOTES_KEY = 'checkout_quotes';

    public function show(): void
    {
        $this->pagina($this->itens());
    }

    /**
     * Aplica o cupom digitado. A conferência vale para o carrinho de agora: se o
     * carrinho mudar depois, a página confere de novo e derruba o cupom que
     * deixou de valer.
     */
    public function applyCoupon(): void
    {
        $itens = $this->itens();

        if (!Csrf::guard()) {
            return;
        }

        $usuarioId = (int) Session::userId();
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $limite = new CouponThrottle(new CouponAttemptRepository(Connection::get()));

        // O formulário de cupom não pode virar oráculo: depois de oito erros o
        // bloqueio vale até para o código certo.
        $bloqueio = $limite->blockedFor($usuarioId, $ip);

        if ($bloqueio !== null) {
            Session::flash('error', $bloqueio);
            $this->redirect('/checkout');
        }

        $avaliacao = (new CouponService(Connection::get()))->evaluate(
            (string) ($_POST['code'] ?? ''),
            $usuarioId,
            $this->subtotal($itens)
        );

        if (isset($avaliacao['error'])) {
            $limite->record($usuarioId, $ip);
            Session::forget(self::COUPON_KEY);
            Session::flash('error', $avaliacao['error']);
            $this->redirect('/checkout');
        }

        $limite->clear($usuarioId);
        Session::put(self::COUPON_KEY, (string) $avaliacao['coupon']['code']);
        Session::flash('success', sprintf('Cupom %s aplicado.', $avaliacao['coupon']['code']));

        $this->redirect('/checkout');
    }

    public function removeCoupon(): void
    {
        $this->itens();

        if (!Csrf::guard()) {
            return;
        }

        Session::forget(self::COUPON_KEY);
        Session::flash('success', 'Cupom removido.');

        $this->redirect('/checkout');
    }

    public function place(): void
    {
        $this->itens();

        if (!Csrf::guard()) {
            return;
        }

        $usuarioId = (int) Session::userId();
        $enderecoId = (int) ($_POST['address_id'] ?? 0);
        $estado = Session::get(self::QUOTES_KEY);
        $token = is_array($estado) && is_string($estado['token'] ?? null) ? (string) $estado['token'] : '';
        $cotacoes = is_array($estado) && is_array($estado['quotes'] ?? null) ? $estado['quotes'] : [];

        // A cotação que o cliente viu, guardada no servidor: o navegador só
        // manda o endereço e a modalidade, nunca preço ou total.
        $cotacao = isset($cotacoes[$enderecoId]) && is_array($cotacoes[$enderecoId])
            ? $cotacoes[$enderecoId]
            : null;

        // Sem retrato para o endereço escolhido (sessão antiga, POST direto),
        // não fecha: a próxima visita cota de novo e mostra o frete atual.
        // Recotar aqui para concluir a compra esconderia o preço do cliente.
        if ($cotacao === null) {
            Session::forget(self::QUOTES_KEY);
            Session::flash('error', 'A cotação do frete não está mais no checkout. Confira o frete e finalize de novo.');
            $this->redirect('/checkout');
        }

        // O formulário carrega o id opaco da renderização que mostrou os
        // valores: uma aba aberta antes de o checkout ser refeito não fecha.
        if ($token === '' || !hash_equals($token, (string) ($_POST['checkout_token'] ?? ''))) {
            Session::forget(self::QUOTES_KEY);
            Session::flash('error', 'Este checkout está desatualizado. Confira o frete e o total e finalize de novo.');
            $this->redirect('/checkout');
        }

        $pedido = (new OrderService(Connection::get()))->place(
            $usuarioId,
            $enderecoId,
            (string) ($_POST['shipping'] ?? ''),
            (string) (Session::get(self::COUPON_KEY) ?? ''),
            $cotacao,
            $token
        );

        if (isset($pedido['error'])) {
            // A próxima visita ao checkout cota de novo: o retrato guardado já
            // não vale.
            Session::forget(self::QUOTES_KEY);
            Session::flash('error', $pedido['error']);
            $this->redirect('/checkout');
        }

        Session::forget(self::COUPON_KEY);
        Session::forget(self::QUOTES_KEY);

        AfterResponse::run(function () use ($pedido): void {
            $this->sendOrderEmail($pedido['number']);
        });

        $this->redirect('/pedido/' . $pedido['number'] . '/confirmacao');
    }

    /**
     * Aviso de pedido recebido. Roda depois do commit: o pedido já está
     * gravado, e uma falha de SMTP não pode desfazer a compra.
     */
    private function sendOrderEmail(string $number): void
    {
        $usuario = Auth::user();

        if ($usuario === null) {
            return;
        }

        try {
            $pedido = (new OrderService(Connection::get()))
                ->orderForUser((int) $usuario['id'], $number);

            if ($pedido === null) {
                return;
            }

            (new MailService())->sendOrderPlaced(
                (string) $usuario['email'],
                (string) $usuario['name'],
                $pedido
            );
        } catch (Throwable $erro) {
            error_log(sprintf('[mail] pedido %s sem aviso ao cliente: %s', $number, $erro->getMessage()));
        }
    }

    /**
     * Confirmação do pedido recém-fechado: resumo do que ficou gravado, o que
     * acontece agora e o atalho para Compras. Só abre para o dono do pedido.
     *
     * @param array<string, string> $params
     */
    public function confirmation(array $params): void
    {
        if (Session::userId() === null) {
            Session::flash('error', 'Entre na sua conta para ver o pedido.');
            $this->redirect('/login');
        }

        $numero = (string) ($params['number'] ?? '');
        $pedido = (new OrderService(Connection::get()))
            ->orderForUser((int) Session::userId(), $numero);

        if ($pedido === null) {
            $this->naoEncontrado();
        }

        http_response_code(200);
        header('Content-Type: text/html; charset=UTF-8');

        $basePath = dirname(__DIR__, 2);
        $title = sprintf('Pedido %s confirmado — Obsyrium Store', $numero);
        $confirmacaoPedido = $pedido;
        $content = $basePath . '/resources/views/checkout/confirmation.php';

        $metaRobots = 'noindex, follow';

        require $basePath . '/resources/views/layouts/site.php';
    }

    /**
     * Carrinho vazio volta para /carrinho e visitante sem conta vai para a tela
     * de login com cadastro ao lado (comprar exige conta).
     *
     * @return array<int, array<string, mixed>>
     */
    private function itens(): array
    {
        $itens = CartService::forCurrentUser(Connection::get())->itemsForDisplay();

        if ($itens === []) {
            Session::flash('error', 'Seu carrinho está vazio.');
            $this->redirect('/carrinho');
        }

        // Visitante vai para a porta do checkout — login e cadastro lado a lado —
        // sem mensagem de erro: comprar exige conta, mas isso não é uma falha.
        if (Session::userId() === null) {
            $this->redirect('/login?compra=1');
        }

        return $itens;
    }

    /**
     * @param array<int, array<string, mixed>> $itens
     */
    private function pagina(array $itens): void
    {
        $usuarioId = (int) Session::userId();
        $enderecos = $this->servico()->addressesFor($usuarioId);

        $totalCentavos = Price::subtotal($itens);
        $pecas = 0;

        foreach ($itens as $item) {
            $pecas += (int) $item['quantity'];
        }

        $cupomAplicado = null;
        $cupomAviso = '';
        $descontoCentavos = 0;
        $codigoCupom = (string) (Session::get(self::COUPON_KEY) ?? '');

        if ($codigoCupom !== '') {
            $avaliacao = (new CouponService(Connection::get()))
                ->evaluate($codigoCupom, $usuarioId, $totalCentavos);

            if (isset($avaliacao['error'])) {
                Session::forget(self::COUPON_KEY);

                // O flash é um slot só: se já existe um aviso esperando esta
                // página (o de boas-vindas depois do login/cadastro, por
                // exemplo), ele fica e a queda do cupom aparece no resumo.
                if (Session::hasFlash()) {
                    $cupomAviso = sprintf(
                        'O cupom %s saiu do pedido. %s',
                        $codigoCupom,
                        $avaliacao['error']
                    );
                } else {
                    Session::flash('error', $avaliacao['error']);
                }
            } else {
                $cupomAplicado = $avaliacao['coupon'];
                $descontoCentavos = $avaliacao['discount_cents'];
            }
        }

        http_response_code(200);
        header('Content-Type: text/html; charset=UTF-8');

        $enderecoId = $this->enderecoEscolhido($enderecos);
        $pedidos = new OrderService(Connection::get());

        // O frete depende do CEP do endereço escolhido (e do peso do carrinho):
        // cada endereço leva as próprias opções, e o formulário troca o total
        // ao trocar a escolha. Com o Melhor Envio conectado vêm as
        // transportadoras cotadas; sem ele, a tabela por estado. A cotação roda
        // aqui, fora de qualquer transação, e o retrato fica na sessão para o
        // fechamento conferir sem cotar de novo.
        $checkoutFrete = [];
        $checkoutEntrega = '';
        $cotacoes = [];

        // Um id por renderização, repetido em cada endereço: o formulário só
        // fecha enquanto esta página for a atual.
        $checkoutToken = bin2hex(random_bytes(16));

        $cupomParaCotacao = $cupomAplicado === null ? null : [
            'code' => (string) $cupomAplicado['code'],
            'discount_cents' => $descontoCentavos,
        ];

        foreach ($enderecos as $endereco) {
            $cotacao = $pedidos->quoteForCheckout(
                $usuarioId,
                (int) $endereco['id'],
                $endereco,
                $itens,
                $cupomParaCotacao,
                $checkoutToken
            );
            $opcoes = $cotacao['options'];
            $checkoutFrete[(int) $endereco['id']] = $opcoes;
            $cotacoes[(int) $endereco['id']] = $cotacao['quote'];

            if ((int) $endereco['id'] === $enderecoId) {
                $checkoutEntrega = (string) ($opcoes[0]['key'] ?? '');
            }
        }

        Session::put(self::QUOTES_KEY, ['token' => $checkoutToken, 'quotes' => $cotacoes]);

        $basePath = dirname(__DIR__, 2);
        $title = self::TITLE;
        $checkoutItens = $itens;
        $checkoutEnderecos = $enderecos;
        $checkoutEnderecoId = $enderecoId;
        $checkoutPecas = $pecas;
        $checkoutTotal = Price::format($totalCentavos);
        $checkoutSubtotalCents = $totalCentavos;
        $checkoutCupom = $cupomAplicado;
        $checkoutCupomAviso = $cupomAviso;
        $checkoutDesconto = $descontoCentavos;
        $content = $basePath . '/resources/views/checkout/index.php';

        $metaRobots = 'noindex, follow';

        require $basePath . '/resources/views/layouts/site.php';
    }

    /**
     * Começa marcado o endereço principal e, na falta dele, o primeiro da
     * lista. O cliente pode trocar a escolha no próprio formulário.
     *
     * @param array<int, array<string, mixed>> $enderecos
     */
    private function enderecoEscolhido(array $enderecos): ?int
    {
        foreach ($enderecos as $endereco) {
            if ($endereco['is_default']) {
                return (int) $endereco['id'];
            }
        }

        return isset($enderecos[0]) ? (int) $enderecos[0]['id'] : null;
    }

    /**
     * @param array<int, array<string, mixed>> $itens
     */
    private function subtotal(array $itens): int
    {
        return Price::subtotal($itens);
    }

    private function servico(): AccountService
    {
        $pdo = Connection::get();

        return new AccountService(new UserRepository($pdo), new AddressRepository($pdo));
    }

    private function naoEncontrado(): never
    {
        http_response_code(404);
        header('Content-Type: text/html; charset=UTF-8');

        require dirname(__DIR__, 2) . '/resources/views/errors/404.php';

        exit;
    }

    private function redirect(string $path): never
    {
        header('Location: ' . $path, true, 303);
        exit;
    }
}

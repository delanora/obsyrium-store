<?php

declare(strict_types=1);

namespace App\Services;

use Config\Env;
use Config\Mail as MailConfig;
use PHPMailer\PHPMailer\PHPMailer;
use RuntimeException;
use Throwable;

/**
 * Envio de e-mail por SMTP.
 *
 * A conta sai inteira do `.env` (`config/Mail::smtp()`), e o construtor aceita
 * um mapa pronto para os testes enviarem a um SMTP falso na máquina. Falha de
 * envio vira `RuntimeException` com mensagem genérica: o detalhe do servidor
 * fica no `storage/logs/app.log`, nunca na tela do cliente.
 *
 * Os avisos transacionais (conta criada, pedido recebido, pagamento aprovado,
 * pedido enviado, pedido cancelado e pedido entregue) compartilham a moldura
 * `resources/views/emails/layout.php` e o resumo de pedido em
 * `emails/partials/order-summary.php`.
 */
final class MailService
{
    /**
     * @var array<string, mixed>|null
     */
    private ?array $config;

    /**
     * @param array<string, mixed>|null $config configuração pronta; sem ela, lê do .env
     */
    public function __construct(?array $config = null)
    {
        $this->config = $config;
    }

    public function isConfigured(): bool
    {
        return self::ready($this->settings());
    }

    /**
     * @throws RuntimeException quando o SMTP não está configurado ou recusa a mensagem
     */
    public function send(string $to, string $toName, string $subject, string $html, string $text = ''): void
    {
        $config = $this->settings();

        if (!self::ready($config)) {
            error_log('[mail] SMTP sem configuração completa: confira MAIL_HOST, MAIL_USERNAME e MAIL_PASSWORD no .env.');

            throw new RuntimeException('SMTP não configurado.');
        }

        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Destinatário inválido.');
        }

        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = (string) $config['host'];
        $mail->Port = (int) $config['port'];
        $mail->SMTPAuth = (string) $config['username'] !== '';
        $mail->Username = (string) $config['username'];
        $mail->Password = (string) $config['password'];
        $mail->SMTPSecure = match ((string) $config['encryption']) {
            'ssl' => PHPMailer::ENCRYPTION_SMTPS,
            'tls' => PHPMailer::ENCRYPTION_STARTTLS,
            default => '',
        };
        $mail->SMTPAutoTLS = $mail->SMTPSecure === PHPMailer::ENCRYPTION_STARTTLS;
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->Encoding = PHPMailer::ENCODING_BASE64;
        $mail->Timeout = 15;
        $mail->setFrom((string) $config['from_address'], (string) $config['from_name']);
        $mail->addAddress($to, $toName);
        $mail->Subject = $subject;
        $mail->isHTML(true);
        $mail->Body = $html;
        $mail->AltBody = $text;

        try {
            $mail->send();
        } catch (Throwable $erro) {
            error_log(sprintf(
                '[mail] falha ao enviar para %s via %s:%d (%s): %s',
                $to,
                (string) $config['host'],
                (int) $config['port'],
                (string) $config['encryption'],
                $erro->getMessage()
            ));

            throw new RuntimeException('Não foi possível enviar o e-mail.', 0, $erro);
        }
    }

    /**
     * Link de redefinição de senha, válido por `PASSWORD_RESET_TTL_MINUTES`.
     */
    public function sendPasswordReset(string $to, string $name, string $link, int $validityMinutes): void
    {
        $html = $this->renderEmail(
            'password-reset',
            [
                'nome' => $name,
                'link' => $link,
                'validade' => $validityMinutes,
            ],
            'Use o link para criar uma senha nova na Obsyrium Store.',
            'Minha conta',
            'Redefinir sua senha',
            'Você recebeu este e-mail porque alguém pediu a redefinição de senha desta conta.'
        );

        $texto = sprintf(
            "Olá, %s.\n\nRecebemos um pedido para redefinir a senha da sua conta na Obsyrium Store.\n\n"
            . "Abra este link para criar uma senha nova:\n%s\n\n"
            . "O link vale por %d minutos e só pode ser usado uma vez. Se não foi você que pediu, "
            . "ignore este e-mail: sua senha continua a mesma.\n",
            $name,
            $link,
            $validityMinutes
        );

        $this->send($to, $name, 'Redefinir sua senha — Obsyrium Store', $html, $texto);
    }

    /**
     * Confirmação de cadastro. A conta já nasce conectada, então o e-mail é um
     * "bem-vindo" com o caminho para o catálogo e para Minha conta.
     */
    public function sendAccountCreated(string $to, string $name): void
    {
        $site = $this->baseUrl();

        $html = $this->renderEmail(
            'account-created',
            [
                'nome' => $name,
                'email' => $to,
            ],
            'Sua conta na Obsyrium Store está pronta.',
            'Bem-vindo',
            'Sua conta está pronta',
            'Você recebeu este e-mail porque uma conta foi criada com este endereço na Obsyrium Store.'
        );

        $texto = sprintf(
            "Olá, %s.\n\nSua conta na Obsyrium Store foi criada. O endereço %s é o seu acesso daqui em diante.\n\n"
            . "Minha conta: %s/conta\nCatálogo: %s/catalogo\n\n"
            . "Não reconhece este cadastro? Responda este e-mail e falamos com você.\n",
            $name,
            $to,
            $site,
            $site
        );

        $this->send($to, $name, 'Bem-vindo à Obsyrium Store', $html, $texto);
    }

    /**
     * Pedido recebido: confirma itens, valores e entrega, ainda aguardando
     * pagamento.
     *
     * @param array<string, mixed> $order pedido no formato de `OrderService`
     */
    public function sendOrderPlaced(string $to, string $name, array $order): void
    {
        $dados = $this->orderViewData($order);
        $site = $this->baseUrl();

        $html = $this->renderEmail(
            'order-placed',
            $dados,
            sprintf('Recebemos seu pedido %s.', $dados['numero']),
            'Pedido ' . $dados['numero'],
            'Pedido recebido',
            'Você recebeu este e-mail porque fez um pedido na Obsyrium Store.'
        );

        $texto = sprintf(
            "Olá, %s.\n\nRecebemos seu pedido %s e ele está aguardando pagamento.\n\n%s\n"
            . "Acompanhe o pedido: %s/conta/compras\n\n"
            . "O pagamento é combinado direto com a loja. Quando for aprovado, você recebe outro aviso por e-mail.\n",
            $name,
            $dados['numero'],
            $this->orderTextSummary($dados),
            $site
        );

        $this->send(
            $to,
            $name,
            sprintf('Pedido %s recebido — Obsyrium Store', $dados['numero']),
            $html,
            $texto
        );
    }

    /**
     * Pagamento aprovado: o pedido entrou na separação.
     *
     * @param array<string, mixed> $order pedido no formato de `OrderService`
     */
    public function sendOrderPaid(string $to, string $name, array $order): void
    {
        $dados = $this->orderViewData($order);
        $site = $this->baseUrl();

        $html = $this->renderEmail(
            'order-paid',
            $dados,
            sprintf('O pagamento do pedido %s foi aprovado.', $dados['numero']),
            'Pedido ' . $dados['numero'],
            'Pagamento aprovado',
            'Você recebeu este e-mail porque o pagamento do seu pedido foi confirmado na Obsyrium Store.'
        );

        $texto = sprintf(
            "Olá, %s.\n\nO pagamento do pedido %s foi aprovado. Já estamos separando as suas peças.\n\n%s\n"
            . "Ver pedido: %s/conta/compras\n\n"
            . "O próximo aviso chega quando o pedido sair para entrega, com o código de rastreio.\n",
            $name,
            $dados['numero'],
            $this->orderTextSummary($dados),
            $site
        );

        $this->send(
            $to,
            $name,
            sprintf('Pagamento aprovado — pedido %s — Obsyrium Store', $dados['numero']),
            $html,
            $texto
        );
    }

    /**
     * Pedido enviado: leva o código de rastreio quando o painel já o salvou.
     *
     * @param array<string, mixed> $order pedido no formato de `OrderService`
     */
    public function sendOrderShipped(string $to, string $name, array $order): void
    {
        $dados = $this->orderViewData($order);
        $site = $this->baseUrl();

        $html = $this->renderEmail(
            'order-shipped',
            $dados,
            sprintf('O pedido %s saiu da loja.', $dados['numero']),
            'Pedido ' . $dados['numero'],
            'Pedido a caminho',
            'Você recebeu este e-mail porque o seu pedido saiu da Obsyrium Store.'
        );

        $rastreio = $dados['rastreio'] !== ''
            ? "Código de rastreio: {$dados['rastreio']}\n\n"
            : "O código de rastreio aparece em Minha conta assim que a transportadora o informar.\n\n";

        $texto = sprintf(
            "Olá, %s.\n\nO pedido %s saiu da loja e está a caminho.\n\n%s%s\n"
            . "Acompanhe o pedido: %s/conta/compras\n",
            $name,
            $dados['numero'],
            $rastreio,
            $this->orderTextSummary($dados),
            $site
        );

        $this->send(
            $to,
            $name,
            sprintf('Pedido %s enviado — Obsyrium Store', $dados['numero']),
            $html,
            $texto
        );
    }

    /**
     * Pedido cancelado, pelo cliente ou pela loja. O motivo é o mesmo que ficou
     * gravado no histórico do pedido, e `$byStore` só muda a frase de apoio:
     * quem cancelou no painel pode ter recebido pagamento antes.
     *
     * @param array<string, mixed> $order pedido no formato de `OrderService`
     */
    public function sendOrderCancelled(
        string $to,
        string $name,
        array $order,
        string $reason,
        bool $byStore = false
    ): void {
        $dados = $this->orderViewData($order);
        $motivo = trim($reason);
        $site = $this->baseUrl();

        $html = $this->renderEmail(
            'order-cancelled',
            $dados + ['motivo' => $motivo, 'pelaLoja' => $byStore],
            sprintf('O pedido %s foi cancelado.', $dados['numero']),
            'Pedido ' . $dados['numero'],
            'Pedido cancelado',
            'Você recebeu este e-mail porque um pedido da sua conta foi cancelado na Obsyrium Store.'
        );

        $texto = sprintf(
            "Olá, %s.\n\nO pedido %s foi cancelado%s. As peças voltaram ao estoque.\n\n"
            . "%s%s\n"
            . "Ver seus pedidos: %s/conta/compras\n\n"
            . "%s\n",
            $name,
            $dados['numero'],
            $byStore ? ' pela loja' : '',
            $motivo !== '' ? "Motivo registrado: {$motivo}\n\n" : '',
            $this->orderTextSummary($dados),
            $site,
            $byStore
                ? 'Se o pagamento já tinha sido combinado, responda este e-mail para acertarmos a devolução.'
                : 'Nenhuma cobrança será feita por este pedido.'
        );

        $this->send(
            $to,
            $name,
            sprintf('Pedido %s cancelado — Obsyrium Store', $dados['numero']),
            $html,
            $texto
        );
    }

    /**
     * Pedido entregue: fecha o ciclo. O rastreio já foi no aviso de envio, então
     * aqui a mensagem é só a confirmação e o caminho para falar com a loja.
     *
     * @param array<string, mixed> $order pedido no formato de `OrderService`
     */
    public function sendOrderDelivered(string $to, string $name, array $order): void
    {
        $dados = $this->orderViewData($order);
        $site = $this->baseUrl();

        $html = $this->renderEmail(
            'order-delivered',
            $dados,
            sprintf('O pedido %s foi entregue.', $dados['numero']),
            'Pedido ' . $dados['numero'],
            'Pedido entregue',
            'Você recebeu este e-mail porque o seu pedido foi entregue pela Obsyrium Store.'
        );

        $texto = sprintf(
            "Olá, %s.\n\nO pedido %s foi entregue. Esperamos que as peças tenham chegado como você imaginava.\n\n%s\n"
            . "Ver pedido: %s/conta/compras\n\n"
            . "Alguma peça não chegou como esperado? Responda este e-mail e resolvemos com você.\n",
            $name,
            $dados['numero'],
            $this->orderTextSummary($dados),
            $site
        );

        $this->send(
            $to,
            $name,
            sprintf('Pedido %s entregue — Obsyrium Store', $dados['numero']),
            $html,
            $texto
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        return $this->config ?? MailConfig::smtp();
    }

    /**
     * Endereço oficial da loja: é dele que saem o emblema, os botões e o
     * rodapé de todos os e-mails.
     */
    private function baseUrl(): string
    {
        return rtrim((string) Env::get('APP_URL', ''), '/');
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function ready(array $config): bool
    {
        return trim((string) ($config['host'] ?? '')) !== ''
            && trim((string) ($config['username'] ?? '')) !== ''
            && (string) ($config['password'] ?? '') !== ''
            && filter_var((string) ($config['from_address'] ?? ''), FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Só os campos que os templates usam, já formatados por `OrderService`.
     *
     * @param array<string, mixed> $order
     *
     * @return array<string, mixed>
     */
    private function orderViewData(array $order): array
    {
        return [
            'numero' => (string) ($order['number'] ?? ''),
            'itens' => is_array($order['items'] ?? null) ? $order['items'] : [],
            'subtotal' => (string) ($order['subtotal'] ?? ''),
            'desconto' => (string) ($order['discount'] ?? ''),
            'cupom' => (string) ($order['coupon_code'] ?? ''),
            'frete' => (string) ($order['shipping'] ?? ''),
            'total' => (string) ($order['total'] ?? ''),
            'entrega' => (string) ($order['shipping_label'] ?? ''),
            'rastreio' => (string) ($order['tracking_code'] ?? ''),
        ];
    }

    /**
     * Versão em texto do resumo, para quem lê o e-mail sem HTML.
     *
     * @param array<string, mixed> $dados
     */
    private function orderTextSummary(array $dados): string
    {
        $linhas = [];

        foreach ((array) $dados['itens'] as $item) {
            $linhas[] = sprintf(
                '- %dx %s (Tamanho %s) — %s',
                (int) ($item['quantity'] ?? 0),
                (string) ($item['name'] ?? ''),
                (string) ($item['size'] ?? ''),
                (string) ($item['line_total'] ?? '')
            );
        }

        $linhas[] = '';
        $linhas[] = 'Subtotal: ' . (string) $dados['subtotal'];

        if ((int) preg_replace('/\D+/', '', (string) $dados['desconto']) > 0) {
            $linhas[] = 'Desconto'
                . ((string) $dados['cupom'] !== '' ? ' (' . (string) $dados['cupom'] . ')' : '')
                . ': - ' . (string) $dados['desconto'];
        }

        $linhas[] = 'Entrega: ' . (string) $dados['frete'];
        $linhas[] = 'Total: ' . (string) $dados['total'];

        if ((string) $dados['entrega'] !== '') {
            $linhas[] = '';
            $linhas[] = 'Entrega: ' . (string) $dados['entrega'];
        }

        return implode("\n", $linhas) . "\n";
    }

    /**
     * Corpo do e-mail cercado pela moldura comum. O `$content` é o HTML das
     * linhas do card, produzido pela view específica.
     *
     * @param array<string, mixed> $dados
     */
    private function renderEmail(
        string $view,
        array $dados,
        string $preheader,
        string $eyebrow,
        string $title,
        string $footerNote
    ): string {
        $baseUrl = $this->baseUrl();

        return $this->render('layout', [
            'content' => $this->render($view, $dados + ['baseUrl' => $baseUrl]),
            'preheader' => $preheader,
            'eyebrow' => $eyebrow,
            'title' => $title,
            'footerNote' => $footerNote,
            'baseUrl' => $baseUrl,
        ]);
    }

    /**
     * @param array<string, mixed> $dados
     */
    private function render(string $view, array $dados): string
    {
        $arquivo = dirname(__DIR__, 2) . '/resources/views/emails/' . $view . '.php';

        extract($dados, EXTR_SKIP);

        ob_start();
        require $arquivo;

        return (string) ob_get_clean();
    }
}

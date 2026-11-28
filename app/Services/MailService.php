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
     * E-mail de redefinição: HTML desenhado em `resources/views/emails` e uma
     * versão em texto para quem lê o e-mail sem HTML.
     */
    public function sendPasswordReset(string $to, string $name, string $link, int $validityMinutes): void
    {
        // O emblema e o rodapé do e-mail apontam para o domínio oficial da
        // loja, o mesmo `APP_URL` que monta o link de redefinição.
        $baseUrl = rtrim((string) Env::get('APP_URL', ''), '/');

        $html = $this->render('password-reset', [
            'nome' => $name,
            'link' => $link,
            'validade' => $validityMinutes,
            'baseUrl' => $baseUrl,
        ]);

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
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        return $this->config ?? MailConfig::smtp();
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

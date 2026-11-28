<?php

declare(strict_types=1);

namespace Config;

/**
 * Parâmetros de SMTP lidos do .env.
 *
 * Nada de conta, host ou senha fica no código: o `.env` é quem manda, e a
 * senha de app do Gmail entra em `MAIL_PASSWORD` sem passar por arquivo
 * versionado. Sem chave preenchida, o serviço recusa o envio e registra o
 * motivo em `storage/logs/app.log`.
 */
final class Mail
{
    private const DEFAULT_PORT = 587;

    /**
     * @return array{host: string, port: int, encryption: string, username: string, password: string, from_address: string, from_name: string}
     */
    public static function smtp(): array
    {
        $usuario = trim((string) Env::get('MAIL_USERNAME', ''));
        $remetente = trim((string) Env::get('MAIL_FROM_ADDRESS', ''));
        $nome = trim((string) Env::get('MAIL_FROM_NAME', ''));

        return [
            'host' => trim((string) Env::get('MAIL_HOST', '')),
            'port' => Env::int('MAIL_PORT', self::DEFAULT_PORT),
            'encryption' => self::encryption(),
            'username' => $usuario,
            'password' => (string) Env::get('MAIL_PASSWORD', ''),
            'from_address' => $remetente !== '' ? $remetente : $usuario,
            'from_name' => $nome !== '' ? $nome : 'Obsyrium Store',
        ];
    }

    /**
     * `tls` fecha a conexão com STARTTLS na porta 587, `ssl` abre já cifrada na
     * 465 e `none` fica em texto puro (só para um SMTP de teste local). Qualquer
     * outro valor cai em `tls`, que é o padrão do Gmail.
     */
    private static function encryption(): string
    {
        $valor = strtolower(trim((string) Env::get('MAIL_ENCRYPTION', 'tls')));

        return in_array($valor, ['tls', 'ssl', 'none'], true) ? $valor : 'tls';
    }
}

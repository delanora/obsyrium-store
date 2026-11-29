<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Cep;
use App\Support\Cpf;
use PDO;

/**
 * Dados oficiais da loja: razão social, documento, telefone e endereço do
 * remetente.
 *
 * Ficam em `settings` porque são poucos campos e valem para a loja inteira —
 * não há histórico a guardar por linha. O uso imediato é a etiqueta de envio:
 * ela precisa do remetente completo para o pacote voltar se a entrega falhar.
 *
 * O documento é opcional (a loja pode estar em CPF), mas quando informado é
 * conferido: CPF de 11 dígitos e CNPJ de 14, cada um com os dígitos
 * verificadores. O telefone é guardado só com dígitos, como o WhatsApp do
 * contato, para o link e o texto saírem sempre iguais.
 */
final class StoreSettingsService
{
    /**
     * Campo do formulário => chave em `settings`.
     *
     * @var array<string, string>
     */
    public const KEYS = [
        'legal_name' => 'store_legal_name',
        'document' => 'store_document',
        'street' => 'store_address',
        'number' => 'store_number',
        'complement' => 'store_complement',
        'district' => 'store_district',
        'city' => 'store_city',
        'state' => 'store_state',
        'postal_code' => 'store_postal_code',
        'phone' => 'store_phone',
    ];

    public const MAX_NAME = 120;

    public const MAX_LINE = 120;

    public const MAX_NUMBER = 20;

    public const MAX_COMPLEMENT = 80;

    public const MAX_DOCUMENT = 14;

    public const MAX_PHONE = 13;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array<string, string>
     */
    public function settings(): array
    {
        $valores = [];

        foreach ($this->pdo->query('SELECT name, value FROM settings') as $linha) {
            $valores[(string) $linha['name']] = (string) $linha['value'];
        }

        $config = [];

        foreach (self::KEYS as $campo => $chave) {
            $config[$campo] = trim((string) ($valores[$chave] ?? ''));
        }

        return $config;
    }

    /**
     * O mínimo para a etiqueta sair com remetente: nome, rua, cidade, UF e um
     * CEP válido. Sem isso a folha ainda imprime, mas sem o bloco de devolução.
     */
    public function isComplete(): bool
    {
        $config = $this->settings();

        return $config['legal_name'] !== ''
            && $config['street'] !== ''
            && $config['number'] !== ''
            && $config['city'] !== ''
            && $config['state'] !== ''
            && Cep::isValid($config['postal_code']);
    }

    /**
     * @param array<string, mixed> $dados
     *
     * @return array{errors: list<string>, values: array<string, string>}
     */
    public function save(array $dados): array
    {
        $erros = [];

        $valores = [
            'legal_name' => trim((string) ($dados['legal_name'] ?? '')),
            'document' => preg_replace('/\D+/', '', (string) ($dados['document'] ?? '')) ?? '',
            'street' => trim((string) ($dados['street'] ?? '')),
            'number' => trim((string) ($dados['number'] ?? '')),
            'complement' => trim((string) ($dados['complement'] ?? '')),
            'district' => trim((string) ($dados['district'] ?? '')),
            'city' => trim((string) ($dados['city'] ?? '')),
            'state' => strtoupper(trim((string) ($dados['state'] ?? ''))),
            'postal_code' => Cep::normalize((string) ($dados['postal_code'] ?? '')),
            'phone' => preg_replace('/\D+/', '', (string) ($dados['phone'] ?? '')) ?? '',
        ];

        if (mb_strlen($valores['legal_name']) < 2 || mb_strlen($valores['legal_name']) > self::MAX_NAME) {
            $erros[] = sprintf('Razão social: escreva de 2 a %d caracteres.', self::MAX_NAME);
        }

        if ($valores['document'] !== '' && !$this->validDocument($valores['document'])) {
            $erros[] = 'CPF/CNPJ: informe 11 dígitos de um CPF ou 14 de um CNPJ válido, ou deixe em branco.';
        }

        if ($valores['street'] === '' || mb_strlen($valores['street']) > self::MAX_LINE) {
            $erros[] = sprintf('Rua: escreva até %d caracteres.', self::MAX_LINE);
        }

        if ($valores['number'] === '' || mb_strlen($valores['number']) > self::MAX_NUMBER) {
            $erros[] = sprintf('Número: escreva até %d caracteres (use "s/n" quando não houver).', self::MAX_NUMBER);
        }

        if (mb_strlen($valores['complement']) > self::MAX_COMPLEMENT) {
            $erros[] = sprintf('Complemento: até %d caracteres.', self::MAX_COMPLEMENT);
        }

        if ($valores['district'] === '' || mb_strlen($valores['district']) > self::MAX_LINE) {
            $erros[] = sprintf('Bairro: escreva até %d caracteres.', self::MAX_LINE);
        }

        if ($valores['city'] === '' || mb_strlen($valores['city']) > self::MAX_LINE) {
            $erros[] = sprintf('Cidade: escreva até %d caracteres.', self::MAX_LINE);
        }

        if (!in_array($valores['state'], ShippingService::STATES, true)) {
            $erros[] = 'UF: escolha um dos estados da lista.';
        }

        if (!Cep::isValid($valores['postal_code'])) {
            $erros[] = 'CEP: informe os oito dígitos.';
        }

        if ($valores['phone'] !== '' && (strlen($valores['phone']) < 10 || strlen($valores['phone']) > self::MAX_PHONE)) {
            $erros[] = 'Telefone: informe DDD e número, só dígitos (ex.: 11999999999), ou deixe em branco.';
        }

        if ($erros !== []) {
            return ['errors' => $erros, 'values' => $valores];
        }

        foreach (self::KEYS as $campo => $chave) {
            $this->store($chave, $valores[$campo]);
        }

        return ['errors' => [], 'values' => $valores];
    }

    /**
     * O remetente como a etiqueta imprime, linha por linha, sem vazios.
     *
     * @return list<string>
     */
    public function senderLines(): array
    {
        $config = $this->settings();
        $linhas = [];

        // Cada bloco só entra quando tem conteúdo: loja sem cadastro devolve
        // lista vazia, e a etiqueta mostra o aviso no lugar do remetente.
        if ($config['legal_name'] !== '') {
            $linhas[] = $config['legal_name'];
        }

        $documento = $this->formatDocument($config['document']);

        if ($documento !== '') {
            $linhas[] = 'CNPJ/CPF ' . $documento;
        }

        if ($config['street'] !== '' || $config['number'] !== '') {
            $linhas[] = rtrim($config['street'] . ', ' . $config['number'], ' ,')
                . ($config['complement'] !== '' ? ' — ' . $config['complement'] : '');
        }

        if ($config['district'] !== '' || $config['city'] !== '' || $config['state'] !== '') {
            $linhas[] = rtrim($config['district'] . ' · ' . $config['city'] . '/' . $config['state'], ' ·/');
        }

        if ($config['postal_code'] !== '') {
            $linhas[] = 'CEP ' . $this->formatCep($config['postal_code']);
        }

        if ($config['phone'] !== '') {
            $linhas[] = 'Tel. ' . $config['phone'];
        }

        return $linhas;
    }

    public function formatCep(string $cep): string
    {
        $digitos = preg_replace('/\D+/', '', $cep) ?? '';

        return strlen($digitos) === 8 ? substr($digitos, 0, 5) . '-' . substr($digitos, 5) : $cep;
    }

    private function formatDocument(string $documento): string
    {
        if (strlen($documento) === 11) {
            return substr($documento, 0, 3) . '.' . substr($documento, 3, 3) . '.'
                . substr($documento, 6, 3) . '-' . substr($documento, 9, 2);
        }

        if (strlen($documento) === 14) {
            return substr($documento, 0, 2) . '.' . substr($documento, 2, 3) . '.'
                . substr($documento, 5, 3) . '/' . substr($documento, 8, 4) . '-' . substr($documento, 12, 2);
        }

        return '';
    }

    private function validDocument(string $documento): bool
    {
        if (strlen($documento) === 11) {
            return Cpf::isValid($documento);
        }

        if (strlen($documento) !== 14 || preg_match('/^(\d)\1{13}$/', $documento) === 1) {
            return false;
        }

        // Dígitos verificadores do CNPJ: pesos 2..9 da direita para a esquerda,
        // com o resto virando 0 quando dá 10 ou 11.
        foreach ([[12, 5], [13, 6]] as [$posicao, $pesoInicial]) {
            $soma = 0;
            $peso = $pesoInicial;

            for ($i = 0; $i < $posicao; $i++) {
                $soma += (int) $documento[$i] * $peso;
                $peso = $peso === 2 ? 9 : $peso - 1;
            }

            $resto = $soma % 11;
            $digito = $resto < 2 ? 0 : 11 - $resto;

            if ((int) $documento[$posicao] !== $digito) {
                return false;
            }
        }

        return true;
    }

    private function store(string $nome, string $valor): void
    {
        $this->pdo->prepare(
            'INSERT INTO settings (name, value) VALUES (:name, :value)
             ON DUPLICATE KEY UPDATE value = VALUES(value)'
        )->execute([':name' => $nome, ':value' => $valor]);
    }
}

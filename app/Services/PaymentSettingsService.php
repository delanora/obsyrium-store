<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Price;
use PDO;
use Throwable;

/**
 * Condições comerciais de pagamento da loja.
 *
 * Ficam em `settings`, como os dados da loja e o frete: são poucos campos, valem
 * para a loja inteira e não há histórico por linha — o histórico das mudanças é
 * a auditoria do painel, que guarda quem alterou, quando e os valores anterior
 * e novo.
 *
 * O provedor, a moeda, a validade do Pix e a ausência de boleto são fixos nesta
 * etapa: só a configuração comercial muda. Nada aqui é cobrança — o gateway
 * ainda não está integrado, e estes números são o que a vitrine anuncia.
 *
 * Os valores gravados são textos em `settings`; `settings()` devolve os tipos
 * já convertidos e, se a linha estiver corrompida ou ausente, cai no padrão de
 * `DEFAULTS`. Instalação nova, portanto, não precisa de migration nem de seed.
 */
final class PaymentSettingsService
{
    /**
     * Campo do formulário => chave em `settings`.
     *
     * @var array<string, string>
     */
    public const KEYS = [
        'pix_enabled' => 'payment_pix_enabled',
        'pix_discount' => 'payment_pix_discount_percent',
        'card_enabled' => 'payment_card_enabled',
        'max_installments' => 'payment_max_installments',
        'min_installment' => 'payment_min_installment_cents',
        'stack_pix_coupon' => 'payment_stack_pix_coupon',
    ];

    /**
     * Padrão da loja quando não há configuração persistida.
     *
     * @var array<string, bool|int>
     */
    public const DEFAULTS = [
        'pix_enabled' => true,
        'pix_discount' => 5,
        'card_enabled' => true,
        'max_installments' => 3,
        'min_installment' => 3000,
        'stack_pix_coupon' => true,
    ];

    /**
     * O que o Mercado Pago dita nesta etapa e o painel só mostra.
     *
     * @var array<string, string|int|bool>
     */
    public const FIXED = [
        'provider' => 'mercadopago',
        'provider_label' => 'Mercado Pago',
        'currency' => 'BRL',
        'pix_expires_minutes' => 30,
        'boleto' => false,
    ];

    /** Rótulo de cada campo, usado nas mensagens e na auditoria. */
    public const LABELS = [
        'pix_enabled' => 'Desconto no Pix',
        'pix_discount' => 'Percentual do Pix',
        'card_enabled' => 'Cartão de crédito',
        'max_installments' => 'Máximo de parcelas',
        'min_installment' => 'Parcela mínima',
        'stack_pix_coupon' => 'Acumular Pix com cupom',
    ];

    public const MAX_DISCOUNT_PERCENT = 100;

    public const MAX_INSTALLMENTS = 12;

    /** Teto de valor aceito no formulário: R$ 1.000.000,00 em centavos. */
    public const MAX_MONEY_CENTS = 100_000_000;

    /**
     * Teto de uma linha de auditoria. A coluna `description` guarda 255
     * caracteres e `AuditService::record()` corta o excedente: ficar abaixo do
     * limite garante que nenhuma mudança se perca no corte.
     */
    public const AUDIT_DESCRIPTION_MAX = 150;

    public const AUDIT_PREFIX = 'Pagamentos: ';

    public const SAVE_ERROR = 'Não foi possível salvar as condições de pagamento. Tente de novo em instantes.';

    public const AUDIT_ERROR = 'Não foi possível registrar a alteração na auditoria e nada foi salvo. Tente de novo em instantes.';

    /** @var array<string, bool|int>|null */
    private static ?array $memo = null;

    /**
     * Contador de invalidações. `CommercialTerms` compara este número para
     * saber se o retrato que guardou ainda vale: a memória do serviço e o
     * retrato da requisição são descartados sempre juntos.
     */
    private static int $revision = 0;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Configuração da requisição: a primeira leitura fica guardada em memória
     * e vale para a vitrine inteira, então uma página com trinta produtos não
     * consulta `settings` trinta vezes. Nada é gravado em disco ou em sessão —
     * a próxima requisição lê de novo.
     *
     * @return array<string, bool|int>
     */
    public static function current(PDO $pdo): array
    {
        return self::$memo ??= (new self($pdo))->settings();
    }

    /**
     * Esquece a leitura guardada. O salvamento chama sozinho; os testes usam
     * quando gravam em `settings` por fora do serviço.
     */
    public static function forget(): void
    {
        self::$memo = null;
        self::$revision++;
    }

    public static function revision(): int
    {
        return self::$revision;
    }

    /**
     * @return array<string, bool|int>
     */
    public function settings(): array
    {
        $linhas = [];
        $consulta = $this->pdo->prepare('SELECT name, value FROM settings');
        $consulta->execute();

        foreach ($consulta->fetchAll() as $linha) {
            $linhas[(string) $linha['name']] = (string) $linha['value'];
        }

        return $this->hidratar($linhas);
    }

    /**
     * Valida o formulário inteiro antes de qualquer escrita e grava as seis
     * chaves numa única transação, junto com a auditoria: ou tudo entra, ou
     * nada muda.
     *
     * A leitura anterior acontece dentro da transação e com as linhas
     * bloqueadas (`SELECT ... FOR UPDATE`). As chaves ausentes são criadas com
     * os padrões antes do bloqueio, para que a primeira configuração também
     * seja serializada — sem isso, duas telas abertas numa instalação nova
     * gravariam em paralelo e a segunda auditoria não veria a primeira.
     *
     * @param array<string, mixed> $dados
     * @param callable(array<string, bool|int>, array<string, bool|int>): void $auditor
     *        Registra a alteração na mesma transação; qualquer erro dele desfaz
     *        também a gravação das configurações.
     *
     * @return array{errors: list<string>, values: array<string, bool|int>, previous: array<string, bool|int>}
     */
    public function save(array $dados, callable $auditor): array
    {
        $erros = [];

        $valores = [
            'pix_enabled' => $this->booleano($dados, 'pix_enabled', $erros),
            'pix_discount' => $this->percentual($dados, 'pix_discount', $erros),
            'card_enabled' => $this->booleano($dados, 'card_enabled', $erros),
            'max_installments' => $this->parcelas($dados, 'max_installments', $erros),
            'min_installment' => $this->dinheiro($dados, 'min_installment', $erros),
            'stack_pix_coupon' => $this->booleano($dados, 'stack_pix_coupon', $erros),
        ];

        if (!$valores['pix_enabled'] && !$valores['card_enabled']) {
            $erros[] = 'Deixe pelo menos uma modalidade ligada: Pix ou cartão de crédito.';
        }

        if ($erros !== []) {
            return ['errors' => $erros, 'values' => $valores, 'previous' => $this->settings()];
        }

        $anterior = null;
        $auditando = false;

        try {
            $this->pdo->beginTransaction();

            $anterior = $this->lockedSettings();
            $this->store($valores);

            $auditando = true;
            $auditor($anterior, $valores);
            $auditando = false;

            $this->pdo->commit();
        } catch (Throwable $erro) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            return [
                'errors' => [$auditando ? self::AUDIT_ERROR : self::SAVE_ERROR],
                'values' => $valores,
                'previous' => $anterior ?? self::DEFAULTS,
            ];
        }

        self::forget();

        // Os valores devolvidos são os que a própria transação gravou: nada é
        // relido depois do commit, então a auditoria não descreve um estado
        // que outra requisição já tenha mudado.
        return ['errors' => [], 'values' => $valores, 'previous' => $anterior ?? self::DEFAULTS];
    }

    /**
     * Linhas da auditoria: cada mudança fica inteira e o conjunto é dividido
     * em registros que cabem na coluna de 255 caracteres, para que o corte de
     * `AuditService::record()` não omita nenhuma alteração.
     *
     * @param array<string, bool|int> $anterior
     * @param array<string, bool|int> $novo
     *
     * @return list<string>
     */
    public function changeRecords(array $anterior, array $novo): array
    {
        $partes = [];

        foreach (self::LABELS as $campo => $rotulo) {
            if (($anterior[$campo] ?? null) === ($novo[$campo] ?? null)) {
                continue;
            }

            $partes[] = sprintf('%s: %s → %s', $rotulo, $this->exibir($campo, $anterior[$campo] ?? null), $this->exibir($campo, $novo[$campo] ?? null));
        }

        if ($partes === []) {
            return ['Condições de pagamento salvas sem alteração'];
        }

        $registros = [];
        $atual = '';

        foreach ($partes as $parte) {
            $candidato = $atual === '' ? $parte : $atual . '; ' . $parte;

            if ($atual !== '' && mb_strlen(self::AUDIT_PREFIX . $candidato) > self::AUDIT_DESCRIPTION_MAX) {
                $registros[] = self::AUDIT_PREFIX . $atual;
                $atual = $parte;

                continue;
            }

            $atual = $candidato;
        }

        $registros[] = self::AUDIT_PREFIX . $atual;

        return $registros;
    }

    private function exibir(string $campo, bool|int|null $valor): string
    {
        if ($valor === null) {
            return '—';
        }

        return match ($campo) {
            'pix_discount' => $valor . '%',
            'max_installments' => $valor . 'x',
            'min_installment' => Price::format((int) $valor),
            default => $valor ? 'ligado' : 'desligado',
        };
    }

    /**
     * @param array<string, string> $linhas
     *
     * @return array<string, bool|int>
     */
    private function hidratar(array $linhas): array
    {
        $padrao = self::DEFAULTS;

        return [
            'pix_enabled' => $this->booleanoGravado($linhas[self::KEYS['pix_enabled']] ?? null, (bool) $padrao['pix_enabled']),
            'pix_discount' => $this->inteiroGravado($linhas[self::KEYS['pix_discount']] ?? null, (int) $padrao['pix_discount'], 0, self::MAX_DISCOUNT_PERCENT),
            'card_enabled' => $this->booleanoGravado($linhas[self::KEYS['card_enabled']] ?? null, (bool) $padrao['card_enabled']),
            'max_installments' => $this->inteiroGravado($linhas[self::KEYS['max_installments']] ?? null, (int) $padrao['max_installments'], 1, self::MAX_INSTALLMENTS),
            'min_installment' => $this->inteiroGravado($linhas[self::KEYS['min_installment']] ?? null, (int) $padrao['min_installment'], 1, self::MAX_MONEY_CENTS),
            'stack_pix_coupon' => $this->booleanoGravado($linhas[self::KEYS['stack_pix_coupon']] ?? null, (bool) $padrao['stack_pix_coupon']),
        ];
    }

    private function booleanoGravado(?string $valor, bool $padrao): bool
    {
        return $valor === '1' ? true : ($valor === '0' ? false : $padrao);
    }

    private function inteiroGravado(?string $valor, int $padrao, int $minimo, int $maximo): int
    {
        if ($valor === null || preg_match('/^\d{1,10}$/', $valor) !== 1) {
            return $padrao;
        }

        $numero = (int) $valor;

        return $numero >= $minimo && $numero <= $maximo ? $numero : $padrao;
    }

    /**
     * @param array<string, mixed> $dados
     * @param list<string> $erros
     */
    private function booleano(array $dados, string $campo, array &$erros): bool
    {
        $valor = $this->texto($dados, $campo);

        if ($valor === null || !in_array($valor, ['0', '1'], true)) {
            $erros[] = sprintf('%s: envie 1 para ligar ou 0 para desligar.', self::LABELS[$campo]);

            return (bool) self::DEFAULTS[$campo];
        }

        return $valor === '1';
    }

    /**
     * @param array<string, mixed> $dados
     * @param list<string> $erros
     */
    private function percentual(array $dados, string $campo, array &$erros): int
    {
        $valor = $this->texto($dados, $campo);

        if ($valor === null || preg_match('/^\d{1,3}$/', $valor) !== 1) {
            $erros[] = 'Percentual do Pix: escreva um número inteiro de 0 a 100.';

            return (int) self::DEFAULTS[$campo];
        }

        $numero = (int) $valor;

        if ($numero > self::MAX_DISCOUNT_PERCENT) {
            $erros[] = 'Percentual do Pix: o desconto máximo é 100%.';

            return self::MAX_DISCOUNT_PERCENT;
        }

        return $numero;
    }

    /**
     * @param array<string, mixed> $dados
     * @param list<string> $erros
     */
    private function parcelas(array $dados, string $campo, array &$erros): int
    {
        $valor = $this->texto($dados, $campo);

        if ($valor === null || preg_match('/^\d{1,2}$/', $valor) !== 1) {
            $erros[] = 'Máximo de parcelas: escreva um número inteiro de 1 a 12.';

            return (int) self::DEFAULTS[$campo];
        }

        $numero = (int) $valor;

        if ($numero < 1 || $numero > self::MAX_INSTALLMENTS) {
            $erros[] = 'Máximo de parcelas: escolha de 1 a 12.';

            return (int) self::DEFAULTS[$campo];
        }

        return $numero;
    }

    /**
     * @param array<string, mixed> $dados
     * @param list<string> $erros
     */
    private function dinheiro(array $dados, string $campo, array &$erros): int
    {
        $valor = $this->texto($dados, $campo);
        $centavos = $valor === null ? null : Price::parse($valor);

        if ($centavos === null || $centavos <= 0 || $centavos > self::MAX_MONEY_CENTS) {
            $erros[] = 'Parcela mínima: informe um valor em reais maior que zero e de até R$ 1.000.000,00.';

            return (int) self::DEFAULTS[$campo];
        }

        return $centavos;
    }

    /**
     * Valor vindo do formulário: só texto ou inteiro. Array, objeto, null ou
     * campo ausente viram `null` — e `null` é sempre recusado por quem chama.
     *
     * @param array<string, mixed> $dados
     */
    private function texto(array $dados, string $campo): ?string
    {
        $valor = $dados[$campo] ?? null;

        if (is_string($valor)) {
            return trim($valor);
        }

        return is_int($valor) ? (string) $valor : null;
    }

    /**
     * Valores atuais, lidos dentro da transação e com as seis linhas
     * bloqueadas até o fim dela.
     *
     * O `INSERT IGNORE` cria as chaves ausentes com o padrão — o mesmo valor
     * que `settings()` já devolvia — para que exista uma linha a bloquear também
     * na primeira configuração. Se a transação falhar, esse padrão desaparece
     * junto com o resto.
     *
     * @return array<string, bool|int>
     */
    private function lockedSettings(): array
    {
        $this->write(self::DEFAULTS, true);

        $chaves = array_values(self::KEYS);
        $consulta = $this->pdo->prepare(
            'SELECT name, value FROM settings WHERE name IN ('
            . implode(', ', array_fill(0, count($chaves), '?'))
            . ') FOR UPDATE'
        );
        $consulta->execute($chaves);

        $linhas = [];

        foreach ($consulta->fetchAll() as $linha) {
            $linhas[(string) $linha['name']] = (string) $linha['value'];
        }

        return $this->hidratar($linhas);
    }

    /**
     * @param array<string, bool|int> $valores
     */
    private function store(array $valores): void
    {
        $this->write($valores, false);
    }

    /**
     * Grava as seis chaves numa instrução. Com `$ignorar`, as existentes ficam
     * como estão: é o que materializa os padrões antes do bloqueio.
     *
     * @param array<string, bool|int> $valores
     */
    private function write(array $valores, bool $ignorar): void
    {
        $partes = [];
        $parametros = [];

        foreach (self::KEYS as $campo => $chave) {
            $indice = 'v' . count($partes);
            $partes[] = sprintf('(:n%d, :%s)', count($partes), $indice);
            $parametros[':n' . (count($partes) - 1)] = $chave;
            $parametros[':' . $indice] = (string) (int) $valores[$campo];
        }

        $instrucao = ($ignorar ? 'INSERT IGNORE' : 'INSERT') . ' INTO settings (name, value) VALUES ' . implode(', ', $partes);

        if (!$ignorar) {
            $instrucao .= ' ON DUPLICATE KEY UPDATE value = VALUES(value)';
        }

        $this->pdo->prepare($instrucao)->execute($parametros);
    }
}

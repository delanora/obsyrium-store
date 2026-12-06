<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Price;
use PDO;

/**
 * Cupons de desconto: a regra de validade, o desconto calculado e o painel.
 *
 * O desconto vale sobre o subtotal das peças, nunca sobre o frete, e é
 * recalculado no servidor no fechamento do pedido: o valor que aparece na tela
 * é só uma prévia. O cupom é validado uma única vez por pedido (chave única em
 * `coupon_redemptions.order_id`), e cada uso é uma linha — é a contagem que
 * alimenta o limite de usos.
 */
final class CouponService
{
    public const KIND_PERCENT = 'percent';
    public const KIND_FIXED = 'fixed';

    private const MAX_PERCENT = 90;
    private const MIN_FIXED_CENTS = 100;
    private const MAX_CODE_LENGTH = 40;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function normalize(string $code): string
    {
        return mb_strtoupper(trim($code));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByCode(string $code, bool $lock = false): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT ' . self::COLUNAS . ' FROM coupons WHERE code = :code LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
        );

        $consulta->bindValue(':code', $this->normalize($code));
        $consulta->execute();

        $linha = $consulta->fetch();

        return $linha === false ? null : $this->hidratar($linha);
    }

    /**
     * Confere o cupom contra o carrinho de agora e devolve o desconto em
     * centavos. Não grava nada: quem grava é `redeem`, dentro da transação do
     * pedido.
     *
     * Com `$lock`, a linha do cupom é travada e os limites de uso são lidos na
     * versão atual das tabelas: a conferência enxerga o resgate que outra compra
     * gravou depois de o checkout começar.
     *
     * @return array{coupon: array<string, mixed>, discount_cents: int}|array{error: string}
     */
    public function evaluate(string $code, int $userId, int $subtotalCents, bool $lock = false): array
    {
        $codigo = $this->normalize($code);

        if ($codigo === '') {
            return ['error' => 'Informe o código do cupom.'];
        }

        $cupom = $this->findByCode($codigo, $lock);

        if ($cupom === null) {
            return ['error' => 'Cupom não encontrado. Confira o código.'];
        }

        if (!$cupom['is_active']) {
            return ['error' => 'Este cupom não está mais ativo.'];
        }

        $agora = date('Y-m-d H:i:s');

        if ($cupom['starts_at'] !== null && $agora < $cupom['starts_at']) {
            return ['error' => 'Este cupom ainda não está valendo.'];
        }

        if ($cupom['ends_at'] !== null && $agora > $cupom['ends_at']) {
            return ['error' => 'Este cupom expirou.'];
        }

        if ($subtotalCents < $cupom['min_subtotal_cents']) {
            return ['error' => sprintf(
                'Este cupom vale em compras a partir de %s.',
                Price::format($cupom['min_subtotal_cents'])
            )];
        }

        if ($cupom['max_uses'] !== null && $this->uses($cupom['id'], $lock) >= $cupom['max_uses']) {
            return ['error' => 'Este cupom já foi usado o número máximo de vezes.'];
        }

        if ($cupom['first_order_only'] && $this->hasOrders($userId, $lock)) {
            return ['error' => 'Este cupom é só para a primeira compra.'];
        }

        $desconto = $cupom['kind'] === self::KIND_PERCENT
            ? intdiv($subtotalCents * $cupom['value'], 100)
            : min($cupom['value'], $subtotalCents);

        if ($desconto <= 0) {
            return ['error' => 'Este cupom não gera desconto neste carrinho.'];
        }

        return ['coupon' => $cupom, 'discount_cents' => $desconto];
    }

    public function redeem(int $couponId, int $orderId, int $userId): void
    {
        $consulta = $this->pdo->prepare(
            'INSERT INTO coupon_redemptions (coupon_id, order_id, user_id)
             VALUES (:coupon_id, :order_id, :user_id)'
        );

        $consulta->bindValue(':coupon_id', $couponId, PDO::PARAM_INT);
        $consulta->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        $consulta->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $consulta->execute();
    }

    /**
     * Usos do cupom.
     *
     * Com `$current`, a leitura é travada: dentro da transação do pedido ela
     * enxerga os resgates já gravados por outra compra, e não o retrato que o
     * REPEATABLE READ fixou nas leituras anteriores do checkout. Sem isso, dois
     * checkouts simultâneos passariam os dois pelo teste do último uso.
     */
    public function uses(int $couponId, bool $current = false): int
    {
        $consulta = $this->pdo->prepare(
            'SELECT id FROM coupon_redemptions WHERE coupon_id = :id' . ($current ? ' FOR UPDATE' : '')
        );

        $consulta->bindValue(':id', $couponId, PDO::PARAM_INT);
        $consulta->execute();

        return count($consulta->fetchAll());
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function allWithUsage(): array
    {
        $consulta = $this->pdo->query(
            'SELECT ' . self::COLUNAS . ',
                    (SELECT COUNT(*) FROM coupon_redemptions r WHERE r.coupon_id = coupons.id) AS uses
               FROM coupons
              ORDER BY is_active DESC, created_at DESC'
        );

        return array_map(fn (array $linha): array => $this->hidratar($linha), $consulta->fetchAll());
    }

    /**
     * @param array<string, mixed> $dados
     *
     * @return array{errors: list<string>, id: int}
     */
    public function create(array $dados): array
    {
        $codigo = $this->normalize((string) ($dados['code'] ?? ''));
        $tipo = (string) ($dados['kind'] ?? self::KIND_PERCENT);
        $valor = $tipo === self::KIND_PERCENT
            ? $this->percentual($dados['value'] ?? '')
            : $this->centavos($dados['value'] ?? '');
        $minimo = $this->centavos($dados['min_subtotal'] ?? '');
        $limite = trim((string) ($dados['max_uses'] ?? ''));
        $primeira = !empty($dados['first_order_only']);
        $inicio = $this->data($dados['starts_at'] ?? '', false);
        $fim = $this->data($dados['ends_at'] ?? '', true);

        $erros = [];

        if (mb_strlen($codigo) < 3 || mb_strlen($codigo) > self::MAX_CODE_LENGTH) {
            $erros[] = 'O código precisa ter entre 3 e 40 caracteres.';
        } elseif (preg_match('/^[A-Z0-9-]+$/', $codigo) !== 1) {
            $erros[] = 'O código aceita só letras, números e hífen.';
        } elseif ($this->findByCode($codigo) !== null) {
            $erros[] = 'Já existe um cupom com este código.';
        }

        if (!in_array($tipo, [self::KIND_PERCENT, self::KIND_FIXED], true)) {
            $erros[] = 'Escolha desconto em porcentagem ou em valor fixo.';
        } elseif ($tipo === self::KIND_PERCENT && ($valor < 1 || $valor > self::MAX_PERCENT)) {
            $erros[] = 'A porcentagem precisa ficar entre 1% e 90%.';
        } elseif ($tipo === self::KIND_FIXED && $valor < self::MIN_FIXED_CENTS) {
            $erros[] = 'O desconto fixo precisa ser de pelo menos R$ 1,00.';
        }

        if ($minimo < 0) {
            $erros[] = 'O valor mínimo não pode ser negativo.';
        }

        if ($limite !== '' && (!ctype_digit($limite) || (int) $limite < 1)) {
            $erros[] = 'O limite de usos precisa ser um número inteiro maior que zero.';
        }

        if ($inicio === false) {
            $erros[] = 'Data de início inválida. Use o formato AAAA-MM-DD.';
        }

        if ($fim === false) {
            $erros[] = 'Data de fim inválida. Use o formato AAAA-MM-DD.';
        }

        if (is_string($inicio) && is_string($fim) && $inicio !== '' && $fim !== '' && $fim < $inicio) {
            $erros[] = 'A data de fim precisa ser depois da de início.';
        }

        if ($erros !== []) {
            return ['errors' => $erros, 'id' => 0];
        }

        $consulta = $this->pdo->prepare(
            'INSERT INTO coupons (code, kind, value, min_subtotal_cents, max_uses, first_order_only, starts_at, ends_at)
             VALUES (:code, :kind, :value, :minimo, :limite, :primeira, :inicio, :fim)'
        );

        $consulta->bindValue(':code', $codigo);
        $consulta->bindValue(':kind', $tipo);
        $consulta->bindValue(':value', $valor, PDO::PARAM_INT);
        $consulta->bindValue(':minimo', $minimo, PDO::PARAM_INT);
        $consulta->bindValue(':limite', $limite === '' ? null : (int) $limite, $limite === '' ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $consulta->bindValue(':primeira', $primeira ? 1 : 0, PDO::PARAM_INT);
        $consulta->bindValue(':inicio', $inicio === '' ? null : $inicio, $inicio === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $consulta->bindValue(':fim', $fim === '' ? null : $fim, $fim === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $consulta->execute();

        return ['errors' => [], 'id' => (int) $this->pdo->lastInsertId()];
    }

    public function setActive(int $id, bool $active): void
    {
        $consulta = $this->pdo->prepare('UPDATE coupons SET is_active = :active WHERE id = :id');
        $consulta->bindValue(':active', $active ? 1 : 0, PDO::PARAM_INT);
        $consulta->bindValue(':id', $id, PDO::PARAM_INT);
        $consulta->execute();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $consulta = $this->pdo->prepare('SELECT ' . self::COLUNAS . ' FROM coupons WHERE id = :id LIMIT 1');
        $consulta->bindValue(':id', $id, PDO::PARAM_INT);
        $consulta->execute();

        $linha = $consulta->fetch();

        return $linha === false ? null : $this->hidratar($linha);
    }

    private const COLUNAS = 'id, code, kind, value, min_subtotal_cents, max_uses, first_order_only,
                             starts_at, ends_at, is_active, created_at';

    private function hasOrders(int $userId, bool $current = false): bool
    {
        $consulta = $this->pdo->prepare(
            'SELECT 1 FROM orders WHERE user_id = :user LIMIT 1' . ($current ? ' FOR UPDATE' : '')
        );
        $consulta->bindValue(':user', $userId, PDO::PARAM_INT);
        $consulta->execute();

        return $consulta->fetchColumn() !== false;
    }

    /**
     * @param array<string, mixed> $linha
     *
     * @return array<string, mixed>
     */
    private function hidratar(array $linha): array
    {
        $tipo = (string) $linha['kind'];
        $valor = (int) $linha['value'];

        return [
            'id' => (int) $linha['id'],
            'code' => (string) $linha['code'],
            'kind' => $tipo,
            'value' => $valor,
            'value_label' => $tipo === self::KIND_PERCENT
                ? $valor . '%'
                : Price::format($valor),
            'min_subtotal_cents' => (int) $linha['min_subtotal_cents'],
            'min_subtotal' => Price::format((int) $linha['min_subtotal_cents']),
            'max_uses' => $linha['max_uses'] === null ? null : (int) $linha['max_uses'],
            'uses' => (int) ($linha['uses'] ?? 0),
            'first_order_only' => (int) $linha['first_order_only'] === 1,
            'starts_at' => $linha['starts_at'] === null ? null : (string) $linha['starts_at'],
            'ends_at' => $linha['ends_at'] === null ? null : (string) $linha['ends_at'],
            'is_active' => (int) $linha['is_active'] === 1,
            'created_at' => (string) $linha['created_at'],
        ];
    }

    /**
     * Porcentagem não é dinheiro: "10" vale dez por cento, não dez reais.
     */
    private function percentual(mixed $valor): int
    {
        $limpo = preg_replace('/\D+/', '', (string) $valor) ?? '';

        return $limpo === '' ? 0 : (int) $limpo;
    }

    /**
     * Converte "20", "20,50" ou "R$ 20,50" em centavos. Texto vazio é zero.
     */
    private function centavos(mixed $valor): int
    {
        if (is_int($valor)) {
            return $valor;
        }

        $limpo = preg_replace('/[^0-9,.]/', '', (string) $valor) ?? '';
        $limpo = str_replace(',', '.', $limpo);

        if ($limpo === '' || $limpo === '.') {
            return 0;
        }

        return (int) round((float) $limpo * 100);
    }

    /**
     * Campo de data vazio vira string vazia. A data de fim cobre o dia inteiro.
     *
     * @return string|false
     */
    private function data(mixed $valor, bool $fimDoDia): string|false
    {
        $texto = trim((string) $valor);

        if ($texto === '') {
            return '';
        }

        $data = \DateTimeImmutable::createFromFormat('!Y-m-d', $texto);

        if ($data === false || $data->format('Y-m-d') !== $texto) {
            return false;
        }

        return $data->format('Y-m-d') . ($fimDoDia ? ' 23:59:59' : ' 00:00:00');
    }
}

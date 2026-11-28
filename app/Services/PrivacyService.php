<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\AddressRepository;
use App\Repositories\CartRepository;
use App\Repositories\UserRepository;
use PDO;
use Throwable;

/**
 * Direitos do titular sobre os próprios dados (LGPD): exportar tudo o que a
 * loja guarda e encerrar a conta.
 *
 * A exclusão é lógica e anonimiza, não apaga o cliente da tabela: o pedido é
 * registro comercial e continua ligado à linha (FK `RESTRICT`). Nome, CPF,
 * telefone, e-mail e senha somem; os endereços são apagados de vez e o
 * endereço copiado para cada pedido vira um texto genérico, mantendo apenas
 * itens, valores, situação e UF.
 *
 * Enquanto houver pedido em andamento — aguardando pagamento, pago ou enviado —
 * a conta não é encerrada, porque a entrega ainda depende desses dados. Os
 * pedidos fechados (entregue ou cancelado) são anonimizados normalmente.
 */
final class PrivacyService
{
    /**
     * A palavra que o cliente digita para confirmar. Evita exclusão por clique
     * acidental.
     */
    private const CONFIRM_WORD = 'EXCLUIR';

    public function __construct(
        private readonly PDO $pdo,
        private readonly UserRepository $users,
        private readonly AddressRepository $addresses,
        private readonly CartRepository $carts,
        private readonly LoginThrottle $throttle,
        private readonly OrderService $orders
    ) {
    }

    /**
     * Tudo o que a loja guarda sobre o cliente, pronto para virar JSON: conta,
     * endereços e histórico de compras. A senha (hash) não entra no arquivo.
     *
     * @return array<string, mixed>|null
     */
    public function export(int $userId): ?array
    {
        $usuario = $this->users->findById($userId);

        if ($usuario === null) {
            return null;
        }

        return [
            'exported_at' => date('c'),
            'account' => [
                'name' => $usuario['name'],
                'email' => $usuario['email'],
                'cpf' => $usuario['cpf'],
                'phone' => $usuario['phone'],
                'created_at' => $usuario['created_at'],
            ],
            'addresses' => array_map(
                static fn (array $endereco): array => [
                    'label' => $endereco['label'],
                    'recipient' => $endereco['recipient'],
                    'postal_code' => $endereco['postal_code'],
                    'street' => $endereco['street'],
                    'number' => $endereco['number'],
                    'complement' => $endereco['complement'],
                    'district' => $endereco['district'],
                    'city' => $endereco['city'],
                    'state' => $endereco['state'],
                    'is_default' => $endereco['is_default'],
                ],
                $this->addresses->allForUser($userId)
            ),
            'orders' => array_map([$this, 'exportOrder'], $this->orders->exportForUser($userId)),
        ];
    }

    /**
     * Encerra a conta. Devolve os erros por campo; vazio quando concluiu.
     *
     * @param array<string, mixed> $entrada
     *
     * @return array<string, string>
     */
    public function delete(int $userId, array $entrada): array
    {
        $usuario = $this->users->findById($userId);

        if ($usuario === null) {
            return ['delete_password' => 'Conta não encontrada.'];
        }

        $senha = (string) ($entrada['delete_password'] ?? '');
        $confirmacao = mb_strtoupper(trim((string) ($entrada['confirmation'] ?? '')));
        $erros = [];

        if ($senha === '') {
            $erros['delete_password'] = 'Confirme sua senha atual.';
        } elseif (!password_verify($senha, (string) $usuario['password'])) {
            $erros['delete_password'] = 'Senha atual incorreta.';
        }

        if ($confirmacao !== self::CONFIRM_WORD) {
            $erros['confirmation'] = sprintf('Digite %s para confirmar.', self::CONFIRM_WORD);
        }

        if ($erros !== []) {
            return $erros;
        }

        $abertos = $this->orders->openCountForUser($userId);

        if ($abertos > 0) {
            return ['delete_account' => $abertos === 1
                ? 'Você tem um pedido em andamento. Conclua ou cancele esse pedido antes de excluir a conta.'
                : sprintf('Você tem %d pedidos em andamento. Conclua ou cancele esses pedidos antes de excluir a conta.', $abertos)
            ];
        }

        $this->pdo->beginTransaction();

        try {
            $this->users->anonymize($userId, sprintf('removido-%d@obsyrium.invalid', $userId));
            $this->orders->anonymizeAddresses($userId);
            $this->addresses->purgeForUser($userId);
            $this->carts->purgeForUser($userId);
            $this->throttle->clear((string) $usuario['email']);

            $this->pdo->commit();

            return [];
        } catch (Throwable $erro) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $erro;
        }
    }

    /**
     * @param array<string, mixed> $pedido
     *
     * @return array<string, mixed>
     */
    private function exportOrder(array $pedido): array
    {
        return [
            'number' => $pedido['number'],
            'date' => $pedido['date'],
            'status' => $pedido['status_label'],
            'pieces' => $pedido['pieces'],
            'subtotal_cents' => $pedido['subtotal_cents'],
            'shipping_cents' => $pedido['shipping_cents'],
            'total_cents' => $pedido['total_cents'],
            'shipping' => $pedido['shipping_label'],
            'tracking_code' => $pedido['tracking_code'],
            'address' => $pedido['address'],
            'items' => array_map(
                static fn (array $item): array => [
                    'name' => $item['name'],
                    'size' => $item['size'],
                    'quantity' => $item['quantity'],
                    'unit_price_cents' => $item['price_cents'],
                    'line_total_cents' => $item['line_total_cents'],
                ],
                $pedido['items']
            ),
        ];
    }
}

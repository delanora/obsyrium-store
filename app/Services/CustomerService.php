<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\AddressRepository;
use App\Repositories\UserRepository;
use PDO;

/**
 * Clientes vistos pelo painel.
 *
 * CPF e telefone saem mascarados: a equipe precisa reconhecer a pessoa, não ler
 * o documento inteiro numa tela que fica aberta no balcão. A conta do próprio
 * administrador também passa por aqui — é a mesma ficha.
 */
final class CustomerService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array{itens: list<array<string, mixed>>, total: int, pagina: int, paginas: int, inicio: int, fim: int, busca: string}
     */
    public function list(string $search, int $page): array
    {
        return (new UserRepository($this->pdo))->adminList($search, $page);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function detail(int $id): ?array
    {
        $users = new UserRepository($this->pdo);
        $cliente = $users->adminFind($id);

        if ($cliente === null) {
            return null;
        }

        $sensiveis = $users->findSensitiveById($id);

        return $cliente + [
            'cpf' => self::maskCpf((string) ($sensiveis['cpf'] ?? '')),
            'phone' => self::maskPhone((string) ($sensiveis['phone'] ?? '')),
            'addresses' => (new AddressRepository($this->pdo))->allForUser($id),
            'orders' => $this->orders($id),
        ];
    }

    /**
     * @return string|null mensagem de erro, ou null quando mudou
     */
    public function setActive(int $id, bool $active): ?string
    {
        $users = new UserRepository($this->pdo);
        $cliente = $users->adminFind($id);

        if ($cliente === null) {
            return 'Cliente não encontrado.';
        }

        if ($cliente['deleted_at'] !== null) {
            return 'Esta conta foi excluída pelo cliente e não pode ser reativada.';
        }

        $users->setActive($id, $active);

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function orders(int $userId): array
    {
        $consulta = $this->pdo->prepare(
            'SELECT number, status, pieces, total_cents, created_at
               FROM orders
              WHERE user_id = :user
              ORDER BY id DESC
              LIMIT 20'
        );

        $consulta->bindValue(':user', $userId, PDO::PARAM_INT);
        $consulta->execute();

        return array_map(
            static fn (array $linha): array => [
                'number' => (string) $linha['number'],
                'status' => (string) $linha['status'],
                'status_label' => OrderService::statusLabel((string) $linha['status']),
                'pieces' => (int) $linha['pieces'],
                'total_cents' => (int) $linha['total_cents'],
                'created_at' => (string) $linha['created_at'],
            ],
            $consulta->fetchAll()
        );
    }

    private static function maskCpf(string $cpf): string
    {
        $digitos = preg_replace('/\D/', '', $cpf) ?? '';

        return strlen($digitos) === 11 ? '***.***.***-' . substr($digitos, -2) : '';
    }

    private static function maskPhone(string $phone): string
    {
        $digitos = preg_replace('/\D/', '', $phone) ?? '';

        if (strlen($digitos) < 8) {
            return '';
        }

        return '(' . substr($digitos, 0, 2) . ') *****-' . substr($digitos, -4);
    }
}

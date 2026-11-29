<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Crypto;
use PDO;

/**
 * Cliente da loja.
 *
 * CPF e telefone são gravados cifrados com o contexto do campo, então o texto
 * de um não abre no outro. A leitura padrão não decifra nada: o login e o
 * middleware só precisam de e-mail, hash, situação e datas. Quem mostra CPF ou
 * telefone na tela pede `findSensitiveById()`, e só ali a cifra é aberta.
 */
final class UserRepository
{
    private const CPF_CONTEXT = 'users.cpf';
    private const PHONE_CONTEXT = 'users.phone';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function emailExists(string $email): bool
    {
        $consulta = $this->pdo->prepare('SELECT 1 FROM users WHERE email = :email AND deleted_at IS NULL LIMIT 1');
        $consulta->bindValue(':email', $email);
        $consulta->execute();

        return $consulta->fetchColumn() !== false;
    }

    public function cpfExists(string $cpf): bool
    {
        $consulta = $this->pdo->prepare('SELECT 1 FROM users WHERE cpf_index = :indice LIMIT 1');
        $consulta->bindValue(':indice', Crypto::cpfIndex($cpf));
        $consulta->execute();

        return $consulta->fetchColumn() !== false;
    }

    /**
     * `$emailVerified` marca o endereço como confirmado pelo provedor social:
     * quem cria a conta pelo Google não recebe um link de confirmação porque o
     * Google já respondeu por ele.
     *
     * @param array{name: string, cpf: string, phone: string, email: string, password: string} $dados
     */
    public function create(array $dados, bool $emailVerified = false): int
    {
        $consulta = $this->pdo->prepare(
            'INSERT INTO users (name, cpf_encrypted, cpf_index, email, password, phone_encrypted, terms_accepted_at, email_verified_at)
             VALUES (:name, :cpf, :cpf_index, :email, :password, :phone, NOW(), :verified_at)'
        );

        $consulta->bindValue(':name', $dados['name']);
        $consulta->bindValue(':cpf', Crypto::encrypt($dados['cpf'], self::CPF_CONTEXT));
        $consulta->bindValue(':cpf_index', Crypto::cpfIndex($dados['cpf']));
        $consulta->bindValue(':email', $dados['email']);
        $consulta->bindValue(':password', $dados['password']);
        $consulta->bindValue(':phone', Crypto::encrypt($dados['phone'], self::PHONE_CONTEXT));

        if ($emailVerified) {
            $consulta->bindValue(':verified_at', date('Y-m-d H:i:s'));
        } else {
            $consulta->bindValue(':verified_at', null, PDO::PARAM_NULL);
        }

        $consulta->execute();

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Ficha sem dados pessoais decifrados: é o suficiente para autenticar e
     * para a conferência de cada requisição.
     *
     * @return array<string, mixed>|null
     */
    public function findByEmail(string $email): ?array
    {
        return $this->find('email = :valor', $email);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        return $this->find('id = :valor', $id);
    }

    /**
     * Ficha completa, com CPF e telefone decifrados. Usada apenas pela área do
     * cliente e pela exportação da LGPD.
     *
     * @return array<string, mixed>|null
     */
    public function findSensitiveById(int $id): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT id, name, cpf_encrypted, email, password, phone_encrypted, is_active, deleted_at, created_at
               FROM users
              WHERE id = :valor
              LIMIT 1'
        );

        $consulta->bindValue(':valor', $id, PDO::PARAM_INT);
        $consulta->execute();

        $linha = $consulta->fetch();

        if ($linha === false) {
            return null;
        }

        return $this->toUser($linha) + [
            'cpf' => Crypto::decrypt((string) $linha['cpf_encrypted'], self::CPF_CONTEXT),
            'phone' => $linha['phone_encrypted'] !== null
                ? Crypto::decrypt((string) $linha['phone_encrypted'], self::PHONE_CONTEXT)
                : '',
        ];
    }

    /**
     * Nome e telefone mudam pelo perfil do cliente. O telefone continua cifrado
     * e pode ser apagado (null) quando o cliente limpa o campo.
     */
    public function updateProfile(int $id, string $name, ?string $phone): void
    {
        $consulta = $this->pdo->prepare(
            'UPDATE users SET name = :name, phone_encrypted = :phone WHERE id = :id'
        );

        $consulta->bindValue(':name', $name);

        if ($phone === null) {
            $consulta->bindValue(':phone', null, PDO::PARAM_NULL);
        } else {
            $consulta->bindValue(':phone', Crypto::encrypt($phone, self::PHONE_CONTEXT));
        }

        $consulta->bindValue(':id', $id, PDO::PARAM_INT);
        $consulta->execute();
    }

    /**
     * O e-mail é o login do cliente e muda pelo perfil, sempre depois de
     * confirmar a senha atual. A unicidade fica a cargo do índice da tabela;
     * o serviço traduz a violação em mensagem.
     */
    public function updateEmail(int $id, string $email): void
    {
        $consulta = $this->pdo->prepare('UPDATE users SET email = :email WHERE id = :id');
        $consulta->bindValue(':email', $email);
        $consulta->bindValue(':id', $id, PDO::PARAM_INT);
        $consulta->execute();
    }

    /**
     * Anonimiza a conta encerrada sem apagar a linha: o pedido continua
     * apontando para ela (FK com RESTRICT), mas nome, CPF, telefone e senha
     * deixam de existir. O e-mail vira um endereço reservado em `.invalid`, e o
     * índice do CPF recebe um valor aleatório só para caber na chave única.
     */
    public function anonymize(int $id, string $anonymousEmail): void
    {
        $consulta = $this->pdo->prepare(
            'UPDATE users
                SET name = :name,
                    cpf_encrypted = :cpf,
                    cpf_index = :cpf_index,
                    email = :email,
                    password = :password,
                    phone_encrypted = NULL,
                    is_active = 0,
                    email_verified_at = NULL,
                    last_login_at = NULL,
                    deleted_at = NOW()
              WHERE id = :id AND deleted_at IS NULL'
        );

        $consulta->bindValue(':name', 'Cliente removido');
        $consulta->bindValue(':cpf', Crypto::encrypt('', self::CPF_CONTEXT));
        $consulta->bindValue(':cpf_index', bin2hex(random_bytes(32)));
        $consulta->bindValue(':email', $anonymousEmail);
        $consulta->bindValue(':password', password_hash(bin2hex(random_bytes(32)), PASSWORD_ARGON2ID));
        $consulta->bindValue(':id', $id, PDO::PARAM_INT);
        $consulta->execute();
    }

    public function touchLastLogin(int $id): void
    {
        $consulta = $this->pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = :id');
        $consulta->bindValue(':id', $id, PDO::PARAM_INT);
        $consulta->execute();
    }

    public function updatePasswordHash(int $id, string $hash): void
    {
        $consulta = $this->pdo->prepare('UPDATE users SET password = :hash, password_changed_at = NOW() WHERE id = :id');
        $consulta->bindValue(':hash', $hash);
        $consulta->bindValue(':id', $id, PDO::PARAM_INT);
        $consulta->execute();
    }

    /**
     * Lista de clientes do painel, com a quantidade de pedidos e o total gasto.
     * O total ignora pedido cancelado, que não é venda.
     *
     * @return array{itens: list<array<string, mixed>>, total: int, pagina: int, paginas: int, inicio: int, fim: int, busca: string}
     */
    public function adminList(string $busca, int $pagina, int $porPagina = 20): array
    {
        $busca = trim($busca);
        $pagina = max(1, $pagina);
        $condicao = $busca !== '' ? 'WHERE (u.name LIKE :like OR u.email LIKE :like)' : '';
        $parametros = $busca !== '' ? [':like' => '%' . $busca . '%'] : [];

        $contagem = $this->pdo->prepare('SELECT COUNT(*) FROM users u ' . $condicao);
        $contagem->execute($parametros);
        $total = (int) $contagem->fetchColumn();
        $paginas = max(1, (int) ceil($total / $porPagina));
        $pagina = min($pagina, $paginas);

        $consulta = $this->pdo->prepare(
            'SELECT u.id, u.name, u.email, u.is_active, u.deleted_at, u.created_at,
                    (SELECT COUNT(*) FROM orders o WHERE o.user_id = u.id) AS orders_count,
                    (SELECT COALESCE(SUM(o.total_cents), 0) FROM orders o
                      WHERE o.user_id = u.id AND o.status <> \'cancelado\') AS total_cents
               FROM users u
               ' . $condicao . '
              ORDER BY u.created_at DESC, u.id DESC
              LIMIT :limite OFFSET :deslocamento'
        );

        foreach ($parametros as $chave => $valor) {
            $consulta->bindValue($chave, $valor);
        }

        $consulta->bindValue(':limite', $porPagina, PDO::PARAM_INT);
        $consulta->bindValue(':deslocamento', ($pagina - 1) * $porPagina, PDO::PARAM_INT);
        $consulta->execute();

        $itens = array_map(
            static fn (array $linha): array => [
                'id' => (int) $linha['id'],
                'name' => (string) $linha['name'],
                'email' => (string) $linha['email'],
                'is_active' => (int) $linha['is_active'] === 1,
                'deleted_at' => $linha['deleted_at'],
                'created_at' => (string) $linha['created_at'],
                'orders_count' => (int) $linha['orders_count'],
                'total_cents' => (int) $linha['total_cents'],
            ],
            $consulta->fetchAll()
        );

        return [
            'itens' => $itens,
            'total' => $total,
            'pagina' => $pagina,
            'paginas' => $paginas,
            'inicio' => $total === 0 ? 0 : ($pagina - 1) * $porPagina + 1,
            'fim' => min($pagina * $porPagina, $total),
            'busca' => $busca,
        ];
    }

    /**
     * Linha do painel para um cliente, com os mesmos números da lista.
     *
     * @return array<string, mixed>|null
     */
    public function adminFind(int $id): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT u.id, u.name, u.email, u.is_active, u.deleted_at, u.created_at, u.last_login_at,
                    (SELECT COUNT(*) FROM orders o WHERE o.user_id = u.id) AS orders_count,
                    (SELECT COALESCE(SUM(o.total_cents), 0) FROM orders o
                      WHERE o.user_id = u.id AND o.status <> \'cancelado\') AS total_cents
               FROM users u
              WHERE u.id = :id
              LIMIT 1'
        );

        $consulta->bindValue(':id', $id, PDO::PARAM_INT);
        $consulta->execute();

        $linha = $consulta->fetch();

        return $linha === false ? null : [
            'id' => (int) $linha['id'],
            'name' => (string) $linha['name'],
            'email' => (string) $linha['email'],
            'is_active' => (int) $linha['is_active'] === 1,
            'deleted_at' => $linha['deleted_at'],
            'created_at' => (string) $linha['created_at'],
            'last_login_at' => $linha['last_login_at'],
            'orders_count' => (int) $linha['orders_count'],
            'total_cents' => (int) $linha['total_cents'],
        ];
    }

    /**
     * Desativar não apaga: o pedido continua preso à conta. O middleware
     * derruba a sessão do cliente na próxima requisição.
     */
    public function setActive(int $id, bool $active): void
    {
        $consulta = $this->pdo->prepare('UPDATE users SET is_active = :active WHERE id = :id');

        $consulta->bindValue(':active', $active ? 1 : 0, PDO::PARAM_INT);
        $consulta->bindValue(':id', $id, PDO::PARAM_INT);
        $consulta->execute();
    }

    /**
     * A condição é sempre literal deste arquivo — nunca vem da requisição.
     *
     * @return array<string, mixed>|null
     */
    private function find(string $condicao, int|string $valor): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT id, name, email, password, is_active, deleted_at, created_at
               FROM users
              WHERE ' . $condicao . '
              LIMIT 1'
        );

        $consulta->bindValue(':valor', $valor, is_int($valor) ? PDO::PARAM_INT : PDO::PARAM_STR);
        $consulta->execute();

        $linha = $consulta->fetch();

        return $linha === false ? null : $this->toUser($linha);
    }

    /**
     * @param array<string, mixed> $linha
     *
     * @return array<string, mixed>
     */
    private function toUser(array $linha): array
    {
        return [
            'id' => (int) $linha['id'],
            'name' => (string) $linha['name'],
            'email' => (string) $linha['email'],
            'password' => (string) $linha['password'],
            'is_active' => (int) $linha['is_active'] === 1,
            'deleted_at' => $linha['deleted_at'],
            'created_at' => (string) $linha['created_at'],
        ];
    }
}

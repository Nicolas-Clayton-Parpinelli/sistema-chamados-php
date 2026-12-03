<?php

declare(strict_types=1);

namespace App\Database;

use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * Camada fina sobre o PDO: todas as consultas usam prepared statements.
 */
final class Database
{
    /** Deadlock e falha de serialização: a transação inteira pode ser repetida com segurança. */
    private const RETRYABLE_STATES = ['40P01', '40001'];
    private const MAX_ATTEMPTS = 3;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Cria a conexão a partir de uma URL no formato postgres://usuario:senha@host:porta/banco?sslmode=require
     */
    public static function fromUrl(string $url): self
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['host'], $parts['path'])) {
            throw new InvalidArgumentException('DATABASE_URL inválida.');
        }

        parse_str($parts['query'] ?? '', $query);
        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s',
            $parts['host'],
            $parts['port'] ?? 5432,
            ltrim($parts['path'], '/'),
        );
        $sslMode = $query['sslmode'] ?? null;
        if (is_string($sslMode)) {
            $dsn .= ';sslmode=' . $sslMode;
        }

        $pdo = new PDO(
            $dsn,
            isset($parts['user']) ? rawurldecode($parts['user']) : null,
            isset($parts['pass']) ? rawurldecode($parts['pass']) : null,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 10,
            ],
        );
        // Limites de segurança: nenhuma consulta ou espera por trava segura a conexão indefinidamente.
        $pdo->exec("SET TIME ZONE 'UTC'; SET statement_timeout = '15s'; SET lock_timeout = '5s'; "
            . "SET idle_in_transaction_session_timeout = '30s'");

        return new self($pdo);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * @param array<string|int, mixed> $params
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string|int, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->run($sql, $params)->fetchAll();

        return $rows;
    }

    /**
     * @param array<string|int, mixed> $params
     */
    public function fetchValue(string $sql, array $params = []): mixed
    {
        $value = $this->run($sql, $params)->fetchColumn();

        return $value === false ? null : $value;
    }

    /**
     * @param array<string|int, mixed> $params
     */
    public function fetchInt(string $sql, array $params = []): int
    {
        return (int) $this->fetchValue($sql, $params);
    }

    /**
     * Executa INSERT/UPDATE/DELETE e devolve o número de linhas afetadas.
     *
     * @param array<string|int, mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /**
     * Executa um INSERT ... RETURNING id e devolve o id gerado.
     *
     * @param array<string|int, mixed> $params
     */
    public function insert(string $sql, array $params = []): int
    {
        if (!str_contains(strtoupper($sql), 'RETURNING')) {
            $sql .= ' RETURNING id';
        }

        return (int) $this->run($sql, $params)->fetchColumn();
    }

    /**
     * Trava nomeada até o fim da transação atual (ex.: limite de chamados por hora de um usuário).
     * Serializa só quem disputa a mesma chave; não trava nenhuma linha.
     */
    public function lockKey(string $namespace, int $id): void
    {
        $this->fetchValue('SELECT pg_advisory_xact_lock(hashtext(?), ?)', [$namespace, $id]);
    }

    /**
     * Executa o callback dentro de uma transação. Transações aninhadas reaproveitam a externa.
     * Em caso de deadlock ou falha de serialização, a transação é repetida (até 3 tentativas):
     * o callback só mexe no banco, então repetir é seguro.
     *
     * @template T
     * @param callable(self): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $callback($this);
        }

        for ($attempt = 1; ; $attempt++) {
            $this->pdo->beginTransaction();
            try {
                $result = $callback($this);
                $this->pdo->commit();

                return $result;
            } catch (Throwable $e) {
                $this->pdo->rollBack();
                if (!self::isRetryable($e) || $attempt >= self::MAX_ATTEMPTS) {
                    throw $e;
                }
                usleep(random_int(20_000, 80_000) * $attempt);
            }
        }
    }

    /**
     * Literal de array do PostgreSQL ('{1,2,3}') para listas de ids.
     *
     * @param list<int> $ids
     */
    public static function intArray(array $ids): string
    {
        return '{' . implode(',', array_map('intval', $ids)) . '}';
    }

    private static function isRetryable(Throwable $e): bool
    {
        return $e instanceof PDOException && in_array((string) $e->getCode(), self::RETRYABLE_STATES, true);
    }

    /**
     * @param array<string|int, mixed> $params
     */
    private function run(string $sql, array $params): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $name = is_int($key) ? $key + 1 : ':' . ltrim($key, ':');
            $type = match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $statement->bindValue($name, $value, $type);
        }
        $statement->execute();

        return $statement;
    }
}

<?php

declare(strict_types=1);

namespace App\Database;

use InvalidArgumentException;
use PDO;
use PDOStatement;
use Throwable;

/**
 * Camada fina sobre o PDO: todas as consultas usam prepared statements.
 */
final class Database
{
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
        $sslMode = is_string($query['sslmode'] ?? null) ? $query['sslmode'] : null;
        if ($sslMode !== null) {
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
        $pdo->exec("SET TIME ZONE 'UTC'");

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
     * Executa o callback dentro de uma transação. Transações aninhadas reaproveitam a externa.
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

        $this->pdo->beginTransaction();
        try {
            $result = $callback($this);
            $this->pdo->commit();

            return $result;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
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

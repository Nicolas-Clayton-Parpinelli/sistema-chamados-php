<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Database\ConnectionError;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ConnectionErrorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function messages(): iterable
    {
        yield 'conexão recusada' => ['SQLSTATE[08006] [7] connection to server at "db" (10.0.0.2), port 5432 failed: Connection refused', true];
        yield 'tempo esgotado' => ['SQLSTATE[08006] [7] connection to server at "pooler" failed: timeout expired', true];
        yield 'servidor iniciando' => ['SQLSTATE[57P03] [7] FATAL: the database system is starting up', true];
        yield 'conexões esgotadas' => ['SQLSTATE[53300] FATAL: too many connections for role', true];
        yield 'senha errada' => ['SQLSTATE[08006] [7] connection to server failed: FATAL: password authentication failed for user "app"', false];
        yield 'banco inexistente' => ['SQLSTATE[08006] [7] connection to server failed: FATAL: database "chamados" does not exist', false];
        yield 'usuário do pooler inexistente' => ['SQLSTATE[08006] [7] connection to server failed: FATAL: Tenant or user not found', false];
        yield 'erro de SQL' => ['SQLSTATE[42P01]: Undefined table: 7 ERROR: relation "x" does not exist', false];
    }

    #[DataProvider('messages')]
    public function testOnlyConnectionProblemsAreTemporary(string $message, bool $temporary): void
    {
        self::assertSame($temporary, ConnectionError::isTemporary(new PDOException($message)));
    }

    public function testErrorsOutsideTheDatabaseAreNeverTemporary(): void
    {
        self::assertFalse(ConnectionError::isTemporary(new RuntimeException('SQLSTATE[08006] parecido, mas não é do PDO')));
        self::assertSame(75, ConnectionError::EXIT_TEMPORARY);
    }
}

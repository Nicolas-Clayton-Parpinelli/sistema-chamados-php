<?php

declare(strict_types=1);

namespace App\Database;

use PDOException;
use Throwable;

/**
 * Separa "o banco ainda não está aceitando conexões" (vale tentar de novo daqui a pouco) de
 * erros que nunca vão passar sozinhos: senha errada, migration alterada, configuração inválida.
 */
final class ConnectionError
{
    /**
     * Código de saída para falha temporária (EX_TEMPFAIL do sysexits.h): o entrypoint do container
     * só tenta de novo quando o migrate sai com ele.
     */
    public const EXIT_TEMPORARY = 75;

    /**
     * SQLSTATE de falha temporária: classe 08 (conexão recusada, rede, pooler acordando),
     * 57P03 (o servidor está iniciando) e 53300 (conexões esgotadas).
     */
    public static function isTemporary(Throwable $e): bool
    {
        if (!$e instanceof PDOException) {
            return false;
        }
        $state = self::sqlState($e);
        // O libpq devolve 08006 também quando o servidor responde e recusa (senha errada, banco ou
        // usuário inexistente, regra do pg_hba): isso não muda sozinho, então não é temporário.
        if (in_array($state, ['08004', '28000', '28P01', '3D000'], true)
            || preg_match('/password authentication failed|no pg_hba\.conf entry|does not exist|Tenant or user not found/i', $e->getMessage()) === 1) {
            return false;
        }

        return str_starts_with($state, '08') || $state === '57P03' || $state === '53300';
    }

    private static function sqlState(PDOException $e): string
    {
        if (is_array($e->errorInfo) && is_string($e->errorInfo[0] ?? null) && $e->errorInfo[0] !== '') {
            return $e->errorInfo[0];
        }
        // Falha no new PDO(): o SQLSTATE vem só na mensagem ("SQLSTATE[08006] [7] ...").
        if (preg_match('/SQLSTATE\[([0-9A-Z]{5})\]/', $e->getMessage(), $m) === 1) {
            return $m[1];
        }

        return is_string($e->getCode()) ? $e->getCode() : '';
    }
}

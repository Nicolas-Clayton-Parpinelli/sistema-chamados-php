<?php

declare(strict_types=1);

namespace App\Database;

use App\Exception\BusinessRuleException;
use PDOException;

/**
 * Erros do PostgreSQL que nascem de duas pessoas agindo ao mesmo tempo, ou de uma regra que só o
 * banco consegue garantir, viram uma mensagem de negócio (422) em vez de "erro interno":
 * - 23505: alguém gravou o mesmo registro antes (ex.: segunda OS ativa para o chamado);
 * - 23514: um gatilho de regra recusou a mudança (ex.: o técnico foi desativado no meio do aceite).
 *   As mensagens dos gatilhos já são frases para o usuário; as de CHECK comuns, não;
 * - 55P03, 40001 e 40P01: trava ocupada ou impasse que continuou depois das novas tentativas.
 */
final class ConflictError
{
    public const UNIQUE_VIOLATION = '23505';
    public const CHECK_VIOLATION = '23514';
    public const LOCK_NOT_AVAILABLE = '55P03';
    public const SERIALIZATION_FAILURE = '40001';
    public const DEADLOCK_DETECTED = '40P01';

    private const HANDLED = [
        self::UNIQUE_VIOLATION,
        self::CHECK_VIOLATION,
        self::LOCK_NOT_AVAILABLE,
        self::SERIALIZATION_FAILURE,
        self::DEADLOCK_DETECTED,
    ];

    /** A mensagem para o usuário, ou null se o erro não é desse tipo (continua sendo um erro 500). */
    public static function toBusinessRule(PDOException $e): ?BusinessRuleException
    {
        $state = (string) $e->getCode();
        if (!in_array($state, self::HANDLED, true)) {
            return null;
        }

        return new BusinessRuleException(match ($state) {
            self::UNIQUE_VIOLATION => 'Esta ação acabou de ser feita por outra pessoa. Atualize a página e confira.',
            self::CHECK_VIOLATION => self::triggerMessage($e->getMessage())
                ?? 'Os dados mudaram enquanto a ação era feita e ela não pôde ser concluída. Atualize a página e tente de novo.',
            default => 'Outra pessoa está alterando estes dados agora. Tente de novo em alguns segundos.',
        }, previous: $e);
    }

    /** Texto de um RAISE EXCEPTION dos gatilhos ("ERROR:  <frase>"), ou null se for um CHECK comum. */
    private static function triggerMessage(string $driverMessage): ?string
    {
        if (preg_match('/ERROR:\s+(.+?)(?:\n|$)/', $driverMessage, $m) !== 1 || str_contains($m[1], 'violates check constraint')) {
            return null;
        }

        return rtrim($m[1], '.') . '.';
    }
}

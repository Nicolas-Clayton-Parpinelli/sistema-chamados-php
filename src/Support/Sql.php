<?php

declare(strict_types=1);

namespace App\Support;

use BackedEnum;

/**
 * Auxiliares para montar SQL a partir dos enums do domínio, sem repetir listas de status no código.
 */
final class Sql
{
    /**
     * Lista para IN (...): os valores vêm de enums (constantes do código), nunca de entrada do usuário.
     *
     * @param list<BackedEnum> $cases
     */
    public static function in(array $cases): string
    {
        return implode(', ', array_map(
            static fn (BackedEnum $case): string => "'" . str_replace("'", "''", (string) $case->value) . "'",
            $cases,
        ));
    }

}

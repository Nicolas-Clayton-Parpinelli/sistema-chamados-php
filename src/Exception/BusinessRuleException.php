<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Regra de negócio violada (ex.: OS já aceita por outro técnico). Volta à página anterior com o aviso.
 */
final class BusinessRuleException extends AppException
{
    public function httpStatus(): int
    {
        return 422;
    }
}

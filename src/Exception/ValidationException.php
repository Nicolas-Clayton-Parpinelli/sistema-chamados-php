<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Dados de formulário inválidos, com uma mensagem por campo.
 */
final class ValidationException extends AppException
{
    /**
     * @param array<string, string> $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('Revise os campos destacados.');
    }

    public function httpStatus(): int
    {
        return 422;
    }
}

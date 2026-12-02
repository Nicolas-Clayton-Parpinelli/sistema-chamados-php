<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Registro inexistente ou que o usuário não pode ver (responder 404 nos dois casos não revela o que existe).
 */
final class NotFoundException extends AppException
{
    public function __construct(string $message = 'Registro não encontrado.')
    {
        parent::__construct($message);
    }

    public function httpStatus(): int
    {
        return 404;
    }
}

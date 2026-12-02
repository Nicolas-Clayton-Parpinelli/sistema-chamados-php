<?php

declare(strict_types=1);

namespace App\Exception;

final class AuthorizationException extends AppException
{
    public function __construct(string $message = 'Você não tem permissão para esta ação.')
    {
        parent::__construct($message);
    }

    public function httpStatus(): int
    {
        return 403;
    }
}

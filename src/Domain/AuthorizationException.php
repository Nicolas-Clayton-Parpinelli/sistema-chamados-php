<?php

declare(strict_types=1);

namespace App\Domain;

use RuntimeException;

/**
 * O usuário autenticado não tem permissão para a ação (vira HTTP 403).
 */
final class AuthorizationException extends RuntimeException
{
    public function __construct(string $message = 'Você não tem permissão para esta ação.')
    {
        parent::__construct($message);
    }
}

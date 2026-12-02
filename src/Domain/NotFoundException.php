<?php

declare(strict_types=1);

namespace App\Domain;

use RuntimeException;

final class NotFoundException extends RuntimeException
{
    public function __construct(string $message = 'Registro não encontrado.')
    {
        parent::__construct($message);
    }
}

<?php

declare(strict_types=1);

namespace App\Exception;

final class MethodNotAllowedException extends AppException
{
    public function __construct()
    {
        parent::__construct('Esta ação não aceita esse tipo de requisição.');
    }

    public function httpStatus(): int
    {
        return 405;
    }
}

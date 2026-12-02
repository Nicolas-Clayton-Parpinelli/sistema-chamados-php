<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

/**
 * Base das exceções da aplicação. A mensagem é segura para mostrar ao usuário
 * e o status HTTP define como o Kernel responde.
 */
abstract class AppException extends RuntimeException
{
    abstract public function httpStatus(): int;
}

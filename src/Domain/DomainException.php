<?php

declare(strict_types=1);

namespace App\Domain;

use RuntimeException;

/**
 * Regra de negócio violada. A mensagem é segura para mostrar ao usuário.
 */
class DomainException extends RuntimeException
{
}

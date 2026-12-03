<?php

declare(strict_types=1);

namespace App\Domain;

/** Filtro de cadastros ativos/desativados (usuários e empresas). */
enum ActivityFilter: string
{
    case Active = 'active';
    case Inactive = 'inactive';

    public function isActive(): bool
    {
        return $this === self::Active;
    }
}

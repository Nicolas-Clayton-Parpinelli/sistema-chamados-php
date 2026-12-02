<?php

declare(strict_types=1);

namespace App\Domain;

enum TechnicianRole: string
{
    case Primary = 'primary';
    case Support = 'support';

    public function label(): string
    {
        return match ($this) {
            self::Primary => 'Técnico principal',
            self::Support => 'Apoio',
        };
    }
}

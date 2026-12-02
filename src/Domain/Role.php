<?php

declare(strict_types=1);

namespace App\Domain;

enum Role: string
{
    case Admin = 'admin';
    case Attendant = 'attendant';
    case Technician = 'technician';
    case Client = 'client';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Administrador',
            self::Attendant => 'Atendente',
            self::Technician => 'Técnico',
            self::Client => 'Cliente',
        };
    }

    /** Administrador e atendente fazem a triagem e gerenciam chamados. */
    public function isStaff(): bool
    {
        return $this === self::Admin || $this === self::Attendant;
    }

    /** Equipe interna (inclui técnicos): pode ver comentários internos. */
    public function isInternal(): bool
    {
        return $this !== self::Client;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Agrupamentos de situação usados nas listagens de chamados (além das situações individuais).
 */
enum TicketListView: string
{
    /** Tudo que ainda não terminou. */
    case Active = 'active';
    /** Aguardando alguém assumir (aberto ou reaberto). */
    case Queue = 'queue';
    case All = 'all';

    /**
     * @return list<TicketStatus>|null null = sem filtro de situação
     */
    public function statuses(): ?array
    {
        return match ($this) {
            self::Active => TicketStatus::activeCases(),
            self::Queue => TicketStatus::queueCases(),
            self::All => null,
        };
    }
}

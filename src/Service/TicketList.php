<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\Ticket;
use App\Support\Paginator;

/** Página da listagem de chamados. */
final class TicketList
{
    /**
     * @param list<Ticket> $tickets
     * @param array<string, int> $counts
     */
    public function __construct(
        public readonly array $tickets,
        public readonly Paginator $paginator,
        public readonly array $counts,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\TicketEvent;
use App\Domain\TicketEventType;
use App\Domain\TicketStatus;
use App\Support\Clock;
use App\Support\Sql;

final class TicketEventRepository
{
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Registra um item na linha do tempo. Use argumentos nomeados para os opcionais:
     *   record($id, TicketEventType::Assumed, 'Chamado assumido', actorId: $user->id, from: $old, to: $new);
     */
    public function record(
        int $ticketId,
        TicketEventType $type,
        string $description,
        ?int $actorId = null,
        ?TicketStatus $from = null,
        ?TicketStatus $to = null,
        ?int $workOrderId = null,
    ): void {
        $this->db->execute(
            'INSERT INTO ticket_events (ticket_id, work_order_id, user_id, action, description, old_status, new_status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$ticketId, $workOrderId, $actorId, $type->value, $description, $from?->value, $to?->value, $this->clock->sql()],
        );
    }

    /**
     * @param bool $includeInternal false para a empresa cliente: esconde os eventos de bastidor
     * @return list<TicketEvent>
     */
    public function forTicket(int $ticketId, bool $includeInternal): array
    {
        $filter = $includeInternal ? '' : 'AND e.action NOT IN (' . Sql::in(TicketEventType::internalCases()) . ')';
        $rows = $this->db->fetchAll(
            "SELECT e.*, u.name AS user_name FROM ticket_events e LEFT JOIN users u ON u.id = e.user_id
             WHERE e.ticket_id = ? {$filter} ORDER BY e.created_at, e.id",
            [$ticketId],
        );

        return array_map(TicketEvent::fromRow(...), $rows);
    }
}

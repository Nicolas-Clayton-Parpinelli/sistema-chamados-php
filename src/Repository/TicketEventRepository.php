<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\TicketEvent;
use App\Support\Clock;

final class TicketEventRepository
{
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {
    }

    public function record(
        int $ticketId,
        ?int $userId,
        string $action,
        string $description,
        ?string $oldStatus = null,
        ?string $newStatus = null,
        ?int $workOrderId = null,
        ?string $at = null,
    ): void {
        $this->db->execute(
            'INSERT INTO ticket_events (ticket_id, work_order_id, user_id, action, description, old_status, new_status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$ticketId, $workOrderId, $userId, $action, $description, $oldStatus, $newStatus, $at ?? $this->clock->sql()],
        );
    }

    /**
     * @return list<TicketEvent>
     */
    public function forTicket(int $ticketId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT e.*, u.name AS user_name FROM ticket_events e LEFT JOIN users u ON u.id = e.user_id
             WHERE e.ticket_id = ? ORDER BY e.created_at, e.id',
            [$ticketId],
        );

        return array_map(TicketEvent::fromRow(...), $rows);
    }
}

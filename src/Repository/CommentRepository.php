<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\Comment;
use App\Support\Clock;

final class CommentRepository
{
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {
    }

    public function create(int $ticketId, int $userId, string $body, bool $internal): int
    {
        return $this->db->insert(
            'INSERT INTO ticket_comments (ticket_id, user_id, body, is_internal, created_at) VALUES (?, ?, ?, ?, ?)',
            [$ticketId, $userId, $body, $internal, $this->clock->sql()],
        );
    }

    /**
     * @return list<Comment>
     */
    public function forTicket(int $ticketId, bool $includeInternal): array
    {
        $internalFilter = $includeInternal ? '' : 'AND NOT c.is_internal';
        $rows = $this->db->fetchAll(
            "SELECT c.*, u.name AS author_name, u.role AS author_role
             FROM ticket_comments c JOIN users u ON u.id = c.user_id
             WHERE c.ticket_id = ? {$internalFilter}
             ORDER BY c.created_at, c.id",
            [$ticketId],
        );

        return array_map(Comment::fromRow(...), $rows);
    }
}

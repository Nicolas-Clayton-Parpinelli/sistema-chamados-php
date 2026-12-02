<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\Notification;

final class NotificationRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param list<int> $userIds
     */
    public function createMany(array $userIds, ?int $ticketId, string $type, string $message): void
    {
        foreach (array_unique($userIds) as $userId) {
            $this->db->execute(
                'INSERT INTO notifications (user_id, ticket_id, type, message) VALUES (?, ?, ?, ?)',
                [$userId, $ticketId, $type, $message],
            );
        }
    }

    /**
     * @return list<Notification>
     */
    public function forUser(int $userId, int $limit, int $offset = 0, bool $unreadOnly = false): array
    {
        $filter = $unreadOnly ? 'AND read_at IS NULL' : '';
        $rows = $this->db->fetchAll(
            "SELECT * FROM notifications WHERE user_id = ? {$filter} ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?",
            [$userId, $limit, $offset],
        );

        return array_map(Notification::fromRow(...), $rows);
    }

    public function countForUser(int $userId): int
    {
        return $this->db->fetchInt('SELECT COUNT(*) FROM notifications WHERE user_id = ?', [$userId]);
    }

    public function countUnread(int $userId): int
    {
        return $this->db->fetchInt('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL', [$userId]);
    }

    public function find(int $id, int $userId): ?Notification
    {
        $row = $this->db->fetchOne('SELECT * FROM notifications WHERE id = ? AND user_id = ?', [$id, $userId]);

        return $row === null ? null : Notification::fromRow($row);
    }

    public function markRead(int $id, int $userId): void
    {
        $this->db->execute(
            'UPDATE notifications SET read_at = now() WHERE id = ? AND user_id = ? AND read_at IS NULL',
            [$id, $userId],
        );
    }

    public function markAllRead(int $userId): int
    {
        return $this->db->execute('UPDATE notifications SET read_at = now() WHERE user_id = ? AND read_at IS NULL', [$userId]);
    }

    public function deleteReadOlderThan(string $threshold): int
    {
        return $this->db->execute('DELETE FROM notifications WHERE read_at IS NOT NULL AND created_at < ?', [$threshold]);
    }
}

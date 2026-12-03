<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\Notification;
use App\Domain\NotificationType;
use App\Support\Clock;

final class NotificationRepository
{
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Grava a mesma notificação para vários usuários num único INSERT. Usuários desativados ficam de fora.
     *
     * @param list<int> $userIds
     */
    public function createMany(array $userIds, ?int $ticketId, NotificationType $type, string $message): void
    {
        if ($userIds === []) {
            return;
        }
        $this->db->execute(
            'INSERT INTO notifications (user_id, ticket_id, type, message, created_at)
             SELECT u.id, ?::bigint, ?, ?, ?::timestamptz
             FROM users u WHERE u.id = ANY (?::bigint[]) AND u.is_active',
            [$ticketId, $type->value, $message, $this->clock->sql(), Database::intArray($userIds)],
        );
    }

    /**
     * @return list<Notification>
     */
    public function forUser(int $userId, int $limit, int $offset = 0): array
    {
        $rows = $this->db->fetchAll(
            'SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?',
            [$userId, $limit, $offset],
        );

        return array_map(Notification::fromRow(...), $rows);
    }

    public function countForUser(int $userId, int $limit): int
    {
        return $this->db->fetchInt('SELECT COUNT(*) FROM (SELECT 1 FROM notifications WHERE user_id = ? LIMIT ?) AS found', [$userId, $limit]);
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
            'UPDATE notifications SET read_at = ? WHERE id = ? AND user_id = ? AND read_at IS NULL',
            [$this->clock->sql(), $id, $userId],
        );
    }

    public function markAllRead(int $userId): int
    {
        return $this->db->execute(
            'UPDATE notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL',
            [$this->clock->sql(), $userId],
        );
    }

    /**
     * Apaga até $limit notificações vencidas: lidas antes de $readBefore, ou qualquer uma (mesmo não
     * lida) antes de $anyBefore. Em lotes, para a limpeza nunca virar um DELETE gigante.
     */
    public function deleteExpired(string $readBefore, string $anyBefore, int $limit): int
    {
        return $this->db->execute(
            'DELETE FROM notifications WHERE id IN (
                SELECT id FROM notifications WHERE (read_at IS NOT NULL AND created_at < ?) OR created_at < ? LIMIT ?
            )',
            [$readBefore, $anyBefore, $limit],
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;

final class AuditLogRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function record(?int $userId, string $action, ?string $details, ?string $ip, ?string $userAgent): void
    {
        $this->db->execute(
            'INSERT INTO audit_logs (user_id, action, details, ip_address, user_agent) VALUES (?, ?, ?, ?, ?)',
            [$userId, $action, $details, $ip, $userAgent === null ? null : mb_substr($userAgent, 0, 255)],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function latest(int $limit, int $offset, string $action = ''): array
    {
        $filter = $action !== '' ? 'WHERE l.action = ?' : '';
        $params = $action !== '' ? [$action, $limit, $offset] : [$limit, $offset];

        return $this->db->fetchAll(
            "SELECT l.*, u.name AS user_name, u.email AS user_email FROM audit_logs l
             LEFT JOIN users u ON u.id = l.user_id {$filter}
             ORDER BY l.created_at DESC, l.id DESC LIMIT ? OFFSET ?",
            $params,
        );
    }

    public function count(string $action = ''): int
    {
        return $action !== ''
            ? $this->db->fetchInt('SELECT COUNT(*) FROM audit_logs WHERE action = ?', [$action])
            : $this->db->fetchInt('SELECT COUNT(*) FROM audit_logs');
    }

    /**
     * @return list<string>
     */
    public function actions(): array
    {
        return array_map(
            static fn (array $r): string => (string) $r['action'],
            $this->db->fetchAll('SELECT DISTINCT action FROM audit_logs ORDER BY action'),
        );
    }

    public function deleteOlderThan(string $threshold): int
    {
        return $this->db->execute('DELETE FROM audit_logs WHERE created_at < ?', [$threshold]);
    }
}

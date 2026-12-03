<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\AuditAction;
use App\Support\Clock;

final class AuditLogRepository
{
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {
    }

    public function record(?int $userId, AuditAction $action, ?string $details, ?string $ip, ?string $userAgent): void
    {
        $this->db->execute(
            'INSERT INTO audit_logs (user_id, action, details, ip_address, user_agent, created_at) VALUES (?, ?, ?, ?::inet, ?, ?)',
            [
                $userId,
                $action->value,
                $details === null ? null : mb_substr($details, 0, 500),
                $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null,
                $userAgent === null ? null : mb_substr($userAgent, 0, 255),
                $this->clock->sql(),
            ],
        );
    }

    /**
     * Já existe registro desta ação vindo deste IP desde $since? (evita que um robô encha a auditoria)
     */
    public function recentFromIp(AuditAction $action, string $ip, string $since): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM audit_logs WHERE action = ? AND ip_address = ?::inet AND created_at >= ? LIMIT 1',
            [$action->value, $ip, $since],
        ) !== null;
    }

    /**
     * @return list<array{id: int, action: AuditAction, details: ?string, ip: ?string, user_name: ?string, created_at: string}>
     */
    public function latest(int $limit, int $offset, ?AuditAction $action = null): array
    {
        $filter = $action !== null ? 'WHERE l.action = ?' : '';
        $params = $action !== null ? [$action->value, $limit, $offset] : [$limit, $offset];
        $rows = $this->db->fetchAll(
            "SELECT l.id, l.action, l.details, host(l.ip_address) AS ip, l.created_at, u.name AS user_name
             FROM audit_logs l LEFT JOIN users u ON u.id = l.user_id {$filter}
             ORDER BY l.created_at DESC, l.id DESC LIMIT ? OFFSET ?",
            $params,
        );

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'action' => AuditAction::tryFrom((string) $r['action']) ?? AuditAction::AccessDenied,
            'details' => isset($r['details']) ? (string) $r['details'] : null,
            'ip' => isset($r['ip']) ? (string) $r['ip'] : null,
            'user_name' => isset($r['user_name']) ? (string) $r['user_name'] : null,
            'created_at' => (string) $r['created_at'],
        ], $rows);
    }

    public function count(?AuditAction $action = null): int
    {
        return $action !== null
            ? $this->db->fetchInt('SELECT COUNT(*) FROM audit_logs WHERE action = ?', [$action->value])
            : $this->db->fetchInt('SELECT COUNT(*) FROM audit_logs');
    }

    /**
     * @return list<AuditAction>
     */
    public function actionsInUse(): array
    {
        $rows = $this->db->fetchAll('SELECT DISTINCT action FROM audit_logs ORDER BY action');

        return array_values(array_filter(array_map(static fn (array $r): ?AuditAction => AuditAction::tryFrom((string) $r['action']), $rows)));
    }

    public function deleteOlderThan(string $threshold): int
    {
        return $this->db->execute('DELETE FROM audit_logs WHERE created_at < ?', [$threshold]);
    }
}

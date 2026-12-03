<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\AuditAction;
use App\Domain\AuditEntry;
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

    /** Esta pessoa já teve esta ação registrada desde $since? (evita encher a auditoria com repetições) */
    public function recentFromUser(AuditAction $action, int $userId, string $since): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM audit_logs WHERE action = ? AND user_id = ? AND created_at >= ? LIMIT 1',
            [$action->value, $userId, $since],
        ) !== null;
    }

    /** Registro anônimo desta ação vindo da rede ($network em CIDR, ex.: 203.0.113.9/32 ou 2001:db8::/64). */
    public function recentFromNetwork(AuditAction $action, string $network, string $since): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM audit_logs WHERE action = ? AND user_id IS NULL AND ip_address <<= ?::cidr AND created_at >= ? LIMIT 1',
            [$action->value, $network, $since],
        ) !== null;
    }

    /**
     * @return list<AuditEntry>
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

        return array_map(static fn (array $r): AuditEntry => new AuditEntry(
            id: (int) $r['id'],
            action: AuditAction::tryFrom((string) $r['action']),
            actionCode: (string) $r['action'],
            details: isset($r['details']) ? (string) $r['details'] : null,
            ip: isset($r['ip']) ? (string) $r['ip'] : null,
            userName: isset($r['user_name']) ? (string) $r['user_name'] : null,
            createdAt: (string) $r['created_at'],
        ), $rows);
    }

    /** Quantos registros há, contando no máximo até $limit (ver Paginator::countLimit). */
    public function count(?AuditAction $action, int $limit): int
    {
        $filter = $action !== null ? 'WHERE action = ?' : '';
        $params = $action !== null ? [$action->value, $limit] : [$limit];

        return $this->db->fetchInt("SELECT COUNT(*) FROM (SELECT 1 FROM audit_logs {$filter} LIMIT ?) AS found", $params);
    }

    /** Apaga até $limit registros anteriores a $threshold (em lotes, como as notificações). */
    public function deleteOlderThan(string $threshold, int $limit): int
    {
        return $this->db->execute(
            'DELETE FROM audit_logs WHERE id IN (SELECT id FROM audit_logs WHERE created_at < ? ORDER BY created_at LIMIT ?)',
            [$threshold, $limit],
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Support\Clock;

/**
 * Consultas agregadas para relatórios e painéis. Tudo calculado no banco.
 */
final class ReportRepository
{
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array{created: int, resolved: int, active: int, avg_resolution_hours: ?float, avg_first_response_minutes: ?float, sla_rate: ?float, overdue: int, reopened: int}
     */
    public function summary(string $since, ?int $companyId = null): array
    {
        $companyFilter = $companyId !== null ? 'AND t.company_id = ' . (int) $companyId : '';
        $row = $this->db->fetchOne(
            "SELECT
                COUNT(*) FILTER (WHERE t.created_at >= :since) AS created,
                COUNT(*) FILTER (WHERE t.resolved_at >= :since) AS resolved,
                COUNT(*) FILTER (WHERE t.status NOT IN ('resolved', 'closed', 'cancelled')) AS active,
                AVG(EXTRACT(EPOCH FROM (t.resolved_at - t.created_at)) / 3600)
                    FILTER (WHERE t.resolved_at >= :since) AS avg_resolution_hours,
                AVG(EXTRACT(EPOCH FROM (t.assumed_at - t.created_at)) / 60)
                    FILTER (WHERE t.assumed_at >= :since) AS avg_first_response_minutes,
                COUNT(*) FILTER (WHERE t.reopen_count > 0 AND t.created_at >= :since) AS reopened
             FROM tickets t WHERE TRUE {$companyFilter}",
            ['since' => $since],
        ) ?? [];

        $sla = $this->db->fetchOne(
            "SELECT COUNT(*) FILTER (WHERE w.completed_at <= w.deadline_at) AS on_time, COUNT(*) AS total
             FROM work_orders w JOIN tickets t ON t.id = w.ticket_id
             WHERE w.status = 'completed' AND w.completed_at >= ? {$companyFilter}",
            [$since],
        ) ?? [];

        $overdue = $this->db->fetchInt(
            "SELECT COUNT(*) FROM work_orders w JOIN tickets t ON t.id = w.ticket_id
             WHERE w.status IN ('available', 'in_progress') AND w.deadline_at < ? {$companyFilter}",
            [$this->clock->sql()],
        );

        $slaTotal = (int) ($sla['total'] ?? 0);

        return [
            'created' => (int) ($row['created'] ?? 0),
            'resolved' => (int) ($row['resolved'] ?? 0),
            'active' => (int) ($row['active'] ?? 0),
            'avg_resolution_hours' => isset($row['avg_resolution_hours']) ? round((float) $row['avg_resolution_hours'], 1) : null,
            'avg_first_response_minutes' => isset($row['avg_first_response_minutes']) ? round((float) $row['avg_first_response_minutes']) : null,
            'sla_rate' => $slaTotal > 0 ? round(100 * (int) $sla['on_time'] / $slaTotal, 1) : null,
            'overdue' => $overdue,
            'reopened' => (int) ($row['reopened'] ?? 0),
        ];
    }

    /**
     * @return array<string, int> valor do enum => quantidade de chamados abertos no período
     */
    public function countBy(string $column, string $since): array
    {
        if (!in_array($column, ['status', 'priority', 'category'], true)) {
            throw new \InvalidArgumentException('Coluna inválida.');
        }
        $rows = $this->db->fetchAll(
            "SELECT {$column} AS key, COUNT(*) AS total FROM tickets WHERE created_at >= ? GROUP BY {$column} ORDER BY total DESC",
            [$since],
        );
        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row['key']] = (int) $row['total'];
        }

        return $result;
    }

    /**
     * Chamados abertos e resolvidos por dia (dias sem movimento aparecem com zero).
     *
     * @return list<array{day: string, created: int, resolved: int}>
     */
    public function daily(int $days, string $timezone): array
    {
        $rows = $this->db->fetchAll(
            "WITH days AS (
                SELECT generate_series(
                    (CAST(:now AS timestamptz) AT TIME ZONE :tz)::date - (:days - 1),
                    (CAST(:now AS timestamptz) AT TIME ZONE :tz)::date,
                    interval '1 day'
                )::date AS day
             )
             SELECT d.day::text AS day,
                    (SELECT COUNT(*) FROM tickets t WHERE (t.created_at AT TIME ZONE :tz)::date = d.day) AS created,
                    (SELECT COUNT(*) FROM tickets t WHERE (t.resolved_at AT TIME ZONE :tz)::date = d.day) AS resolved
             FROM days d ORDER BY d.day",
            ['tz' => $timezone, 'days' => $days, 'now' => $this->clock->sql()],
        );

        return array_map(static fn (array $r): array => [
            'day' => (string) $r['day'],
            'created' => (int) $r['created'],
            'resolved' => (int) $r['resolved'],
        ], $rows);
    }

    /**
     * @return list<array{id: int, name: string, assignments: int, completed: int, active: int, avg_hours: ?float, on_time_rate: ?float}>
     */
    public function technicianPerformance(string $since): array
    {
        $rows = $this->db->fetchAll(
            "SELECT u.id, u.name,
                    COUNT(m.work_order_id) AS assignments,
                    COUNT(m.work_order_id) FILTER (WHERE m.status = 'completed') AS completed,
                    COUNT(m.work_order_id) FILTER (WHERE m.status = 'working' AND w.status = 'in_progress') AS active,
                    AVG(EXTRACT(EPOCH FROM (m.completed_at - m.joined_at)) / 3600)
                        FILTER (WHERE m.status = 'completed') AS avg_hours,
                    COUNT(*) FILTER (WHERE m.status = 'completed' AND m.completed_at <= w.deadline_at) AS on_time
             FROM users u
             LEFT JOIN work_order_technicians m ON m.technician_id = u.id AND m.joined_at >= ?
             LEFT JOIN work_orders w ON w.id = m.work_order_id
             WHERE u.role = 'technician' AND u.is_active
             GROUP BY u.id, u.name
             ORDER BY completed DESC, u.name",
            [$since],
        );

        return array_map(static function (array $r): array {
            $completed = (int) $r['completed'];

            return [
                'id' => (int) $r['id'],
                'name' => (string) $r['name'],
                'assignments' => (int) $r['assignments'],
                'completed' => $completed,
                'active' => (int) $r['active'],
                'avg_hours' => $r['avg_hours'] !== null ? round((float) $r['avg_hours'], 1) : null,
                'on_time_rate' => $completed > 0 ? round(100 * (int) $r['on_time'] / $completed, 1) : null,
            ];
        }, $rows);
    }

    /**
     * @return list<array{id: int, name: string, assumed: int, avg_response_minutes: ?float}>
     */
    public function attendantPerformance(string $since): array
    {
        $rows = $this->db->fetchAll(
            "SELECT u.id, u.name, COUNT(t.id) AS assumed,
                    AVG(EXTRACT(EPOCH FROM (t.assumed_at - t.created_at)) / 60) AS avg_response_minutes
             FROM users u
             LEFT JOIN tickets t ON t.assigned_to = u.id AND t.assumed_at >= ?
             WHERE u.role IN ('attendant', 'admin') AND u.is_active
             GROUP BY u.id, u.name
             ORDER BY assumed DESC, u.name",
            [$since],
        );

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'assumed' => (int) $r['assumed'],
            'avg_response_minutes' => $r['avg_response_minutes'] !== null ? round((float) $r['avg_response_minutes']) : null,
        ], $rows);
    }

    /**
     * @return list<array{id: int, name: string, total: int, active: int}>
     */
    public function topCompanies(string $since, int $limit = 5): array
    {
        $rows = $this->db->fetchAll(
            "SELECT c.id, c.name, COUNT(t.id) AS total,
                    COUNT(t.id) FILTER (WHERE t.status NOT IN ('resolved', 'closed', 'cancelled')) AS active
             FROM companies c JOIN tickets t ON t.company_id = c.id AND t.created_at >= ?
             GROUP BY c.id, c.name ORDER BY total DESC, c.name LIMIT ?",
            [$since, $limit],
        );

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'total' => (int) $r['total'],
            'active' => (int) $r['active'],
        ], $rows);
    }
}

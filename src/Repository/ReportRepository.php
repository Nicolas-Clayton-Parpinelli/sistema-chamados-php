<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\MemberStatus;
use App\Domain\Role;
use App\Domain\TicketStatus;
use App\Domain\WorkOrderStatus;
use App\Support\Clock;
use App\Support\Sql;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Consultas agregadas para relatórios e painéis. Cada métrica usa uma consulta que
 * filtra por uma coluna indexada (created_at, resolved_at, completed_at), sem varrer a tabela toda.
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
        $company = $companyId !== null ? ' AND t.company_id = :company' : '';
        $params = ['since' => $since] + ($companyId !== null ? ['company' => $companyId] : []);

        $opened = $this->db->fetchOne(
            "SELECT COUNT(*) AS created, COUNT(*) FILTER (WHERE t.reopen_count > 0) AS reopened,
                    AVG(EXTRACT(EPOCH FROM (t.assumed_at - t.created_at)) / 60) AS first_response
             FROM tickets t WHERE t.created_at >= :since{$company}",
            $params,
        ) ?? [];
        $resolved = $this->db->fetchOne(
            "SELECT COUNT(*) AS resolved, AVG(EXTRACT(EPOCH FROM (t.resolved_at - t.created_at)) / 3600) AS hours
             FROM tickets t WHERE t.resolved_at >= :since{$company}",
            $params,
        ) ?? [];
        $sla = $this->db->fetchOne(
            "SELECT COUNT(*) FILTER (WHERE w.completed_at <= w.deadline_at) AS on_time, COUNT(*) AS total
             FROM work_orders w JOIN tickets t ON t.id = w.ticket_id
             WHERE w.status = :completed AND w.completed_at >= :since{$company}",
            $params + ['completed' => WorkOrderStatus::Completed->value],
        ) ?? [];

        $currentParams = $companyId !== null ? ['company' => $companyId] : [];
        $active = $this->db->fetchInt("SELECT COUNT(*) FROM tickets t WHERE NOT t.is_finished{$company}", $currentParams);
        $overdue = $this->db->fetchInt(
            'SELECT COUNT(*) FROM work_orders w JOIN tickets t ON t.id = w.ticket_id
             WHERE w.status IN (' . Sql::in(WorkOrderStatus::activeCases()) . ") AND w.deadline_at < :now{$company}",
            $currentParams + ['now' => $this->clock->sql()],
        );

        $slaTotal = (int) ($sla['total'] ?? 0);

        return [
            'created' => (int) ($opened['created'] ?? 0),
            'resolved' => (int) ($resolved['resolved'] ?? 0),
            'active' => $active,
            'avg_resolution_hours' => isset($resolved['hours']) ? round((float) $resolved['hours'], 1) : null,
            'avg_first_response_minutes' => isset($opened['first_response']) ? round((float) $opened['first_response']) : null,
            'sla_rate' => $slaTotal > 0 ? round(100 * (int) $sla['on_time'] / $slaTotal, 1) : null,
            'overdue' => $overdue,
            'reopened' => (int) ($opened['reopened'] ?? 0),
        ];
    }

    /**
     * @return array<string, int> valor do enum => quantidade de chamados abertos no período
     */
    public function countBy(string $column, string $since): array
    {
        if (!in_array($column, ['status', 'priority', 'category'], true)) {
            throw new InvalidArgumentException('Coluna inválida.');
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
     * Chamados abertos e resolvidos por dia no fuso local (dias sem movimento aparecem com zero).
     * Uma passada por coluna com GROUP BY, em vez de uma subconsulta por dia.
     *
     * @return list<array{day: string, created: int, resolved: int}>
     */
    public function daily(int $days, string $timezone): array
    {
        $today = $this->clock->now()->setTimezone(new DateTimeZone($timezone))->setTime(0, 0);
        $start = $today->modify('-' . ($days - 1) . ' days');

        $rows = $this->db->fetchAll(
            "WITH days AS (
                 SELECT generate_series(CAST(:start AS date), CAST(:end AS date), interval '1 day')::date AS day
             ),
             created AS (
                 SELECT (created_at AT TIME ZONE :tz)::date AS day, COUNT(*) AS total
                 FROM tickets WHERE created_at >= :since GROUP BY 1
             ),
             resolved AS (
                 SELECT (resolved_at AT TIME ZONE :tz)::date AS day, COUNT(*) AS total
                 FROM tickets WHERE resolved_at >= :since GROUP BY 1
             )
             SELECT d.day::text AS day, COALESCE(c.total, 0) AS created, COALESCE(r.total, 0) AS resolved
             FROM days d
             LEFT JOIN created c ON c.day = d.day
             LEFT JOIN resolved r ON r.day = d.day
             ORDER BY d.day",
            [
                'start' => $start->format('Y-m-d'),
                'end' => $today->format('Y-m-d'),
                'tz' => $timezone,
                'since' => $this->clock->sql($start->setTimezone(new DateTimeZone('UTC'))),
            ],
        );

        return array_map(static fn (array $r): array => [
            'day' => (string) $r['day'],
            'created' => (int) $r['created'],
            'resolved' => (int) $r['resolved'],
        ], $rows);
    }

    /**
     * @return list<array{id: int, name: string, assignments: int, completed: int, active: int, left: int, avg_hours: ?float, on_time_rate: ?float}>
     */
    public function technicianPerformance(string $since, ?int $technicianId = null): array
    {
        $only = $technicianId !== null ? ' AND u.id = :technician' : '';
        $rows = $this->db->fetchAll(
            "SELECT u.id, u.name,
                    COUNT(m.work_order_id) AS assignments,
                    COUNT(m.work_order_id) FILTER (WHERE m.status = :completed) AS completed,
                    COUNT(m.work_order_id) FILTER (WHERE m.status = :working AND w.status = :in_progress) AS active,
                    COUNT(m.work_order_id) FILTER (WHERE m.status = :left) AS left_count,
                    AVG(EXTRACT(EPOCH FROM (m.completed_at - m.joined_at)) / 3600) FILTER (WHERE m.status = :completed) AS avg_hours,
                    COUNT(m.work_order_id) FILTER (WHERE m.status = :completed AND m.completed_at <= w.deadline_at) AS on_time
             FROM users u
             LEFT JOIN work_order_technicians m ON m.technician_id = u.id AND m.joined_at >= :since
             LEFT JOIN work_orders w ON w.id = m.work_order_id
             WHERE u.role = :role AND u.is_active{$only}
             GROUP BY u.id, u.name
             ORDER BY completed DESC, u.name",
            [
                'since' => $since,
                'role' => Role::Technician->value,
                'completed' => MemberStatus::Completed->value,
                'working' => MemberStatus::Working->value,
                'left' => MemberStatus::Left->value,
                'in_progress' => WorkOrderStatus::InProgress->value,
            ] + ($technicianId !== null ? ['technician' => $technicianId] : []),
        );

        return array_map(static function (array $r): array {
            $completed = (int) $r['completed'];

            return [
                'id' => (int) $r['id'],
                'name' => (string) $r['name'],
                'assignments' => (int) $r['assignments'],
                'completed' => $completed,
                'active' => (int) $r['active'],
                'left' => (int) $r['left_count'],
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
            'SELECT u.id, u.name, COUNT(t.id) AS assumed,
                    AVG(EXTRACT(EPOCH FROM (t.assumed_at - t.created_at)) / 60) AS avg_response_minutes
             FROM users u
             LEFT JOIN tickets t ON t.assigned_to = u.id AND t.assumed_at >= ?
             WHERE u.role IN (' . Sql::in([Role::Attendant, Role::Admin]) . ') AND u.is_active
             GROUP BY u.id, u.name
             ORDER BY assumed DESC, u.name',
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
            'SELECT c.id, c.name, COUNT(t.id) AS total,
                    COUNT(t.id) FILTER (WHERE t.status IN (' . Sql::in(TicketStatus::activeCases()) . ')) AS active
             FROM companies c JOIN tickets t ON t.company_id = c.id AND t.created_at >= ?
             GROUP BY c.id, c.name ORDER BY total DESC, c.name LIMIT ?',
            [$since, $limit],
        );

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'total' => (int) $r['total'],
            'active' => (int) $r['active'],
        ], $rows);
    }

    /**
     * Partes concluídas fora do prazo no período, com o motivo informado pelo técnico (as mais recentes).
     *
     * @return list<array{work_order_id: int, ticket_id: int, technician: string, reason: string, completed_at: string}>
     */
    public function delayReasons(string $since, int $limit = 10): array
    {
        $rows = $this->db->fetchAll(
            'SELECT w.id AS work_order_id, w.ticket_id, u.name AS technician, m.delay_reason, m.completed_at
             FROM work_order_technicians m
             JOIN work_orders w ON w.id = m.work_order_id
             JOIN users u ON u.id = m.technician_id
             WHERE m.delay_reason IS NOT NULL AND m.completed_at >= ?
             ORDER BY m.completed_at DESC LIMIT ?',
            [$since, $limit],
        );

        return array_map(static fn (array $r): array => [
            'work_order_id' => (int) $r['work_order_id'],
            'ticket_id' => (int) $r['ticket_id'],
            'technician' => (string) $r['technician'],
            'reason' => (string) $r['delay_reason'],
            'completed_at' => (string) $r['completed_at'],
        ], $rows);
    }

    /** Início do dia local de N dias atrás, em UTC (para filtros de período). */
    public function periodStart(int $days, string $timezone): string
    {
        $local = $this->clock->now()->setTimezone(new DateTimeZone($timezone))->setTime(0, 0)->modify('-' . ($days - 1) . ' days');

        return $this->clock->sql($local->setTimezone(new DateTimeZone('UTC')));
    }
}

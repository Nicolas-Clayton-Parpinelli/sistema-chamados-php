<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\WorkOrder;
use App\Domain\WorkOrderMember;
use App\Domain\WorkOrderStatus;
use App\Support\Clock;

final class WorkOrderRepository
{
    private const SELECT = 'SELECT w.*, t.title AS ticket_title, t.category, t.address, c.name AS company_name,
                                   u.name AS created_by_name
                            FROM work_orders w
                            JOIN tickets t ON t.id = w.ticket_id
                            JOIN companies c ON c.id = t.company_id
                            JOIN users u ON u.id = w.created_by';

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {
    }

    public function find(int $id): ?WorkOrder
    {
        $row = $this->db->fetchOne(self::SELECT . ' WHERE w.id = ?', [$id]);
        if ($row === null) {
            return null;
        }

        return WorkOrder::fromRow($row, $this->team([$id])[$id] ?? []);
    }

    /**
     * Trava a OS para a transação corrente (SELECT ... FOR UPDATE).
     * É o que impede dois técnicos de aceitarem a mesma OS ao mesmo tempo.
     *
     * @return array<string, mixed>|null
     */
    public function lock(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM work_orders WHERE id = ? FOR UPDATE', [$id]);
    }

    /**
     * @return list<WorkOrder>
     */
    public function forTicket(int $ticketId): array
    {
        $rows = $this->db->fetchAll(self::SELECT . ' WHERE w.ticket_id = ? ORDER BY w.created_at DESC', [$ticketId]);

        return $this->hydrate($rows);
    }

    public function activeIdForTicket(int $ticketId): ?int
    {
        $id = $this->db->fetchValue(
            "SELECT id FROM work_orders WHERE ticket_id = ? AND status IN ('available', 'in_progress')",
            [$ticketId],
        );

        return $id === null ? null : (int) $id;
    }

    /**
     * @return list<WorkOrder>
     */
    public function available(int $limit = 50): array
    {
        $rows = $this->db->fetchAll(
            self::SELECT . " WHERE w.status = 'available'
             ORDER BY CASE w.priority WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END, w.deadline_at
             LIMIT ?",
            [$limit],
        );

        return $this->hydrate($rows);
    }

    /**
     * @return list<WorkOrder>
     */
    public function forTechnician(int $technicianId, bool $activeOnly, int $limit = 50): array
    {
        $statusFilter = $activeOnly ? "AND w.status IN ('available', 'in_progress')" : '';
        $rows = $this->db->fetchAll(
            self::SELECT . " WHERE EXISTS (SELECT 1 FROM work_order_technicians m
                                           WHERE m.work_order_id = w.id AND m.technician_id = ?)
             {$statusFilter}
             ORDER BY CASE WHEN w.status IN ('available', 'in_progress') THEN 0 ELSE 1 END, w.deadline_at
             LIMIT ?",
            [$technicianId, $limit],
        );

        return $this->hydrate($rows);
    }

    /**
     * @param array{status?: string, search?: string} $filters
     * @return list<WorkOrder>
     */
    public function list(array $filters, int $limit, int $offset): array
    {
        [$where, $params] = $this->filters($filters);
        $params[] = $limit;
        $params[] = $offset;
        $rows = $this->db->fetchAll(
            self::SELECT . " WHERE {$where}
             ORDER BY CASE WHEN w.status IN ('available', 'in_progress') THEN 0 ELSE 1 END, w.deadline_at
             LIMIT ? OFFSET ?",
            $params,
        );

        return $this->hydrate($rows);
    }

    /**
     * @param array{status?: string, search?: string} $filters
     */
    public function count(array $filters): int
    {
        [$where, $params] = $this->filters($filters);

        return $this->db->fetchInt(
            "SELECT COUNT(*) FROM work_orders w JOIN tickets t ON t.id = w.ticket_id JOIN companies c ON c.id = t.company_id
             WHERE {$where}",
            $params,
        );
    }

    /**
     * @param array{ticket_id: int, created_by: int, priority: string, deadline_at: string, notes: ?string} $data
     */
    public function create(array $data): int
    {
        return $this->db->insert(
            'INSERT INTO work_orders (ticket_id, created_by, priority, deadline_at, notes, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$data['ticket_id'], $data['created_by'], $data['priority'], $data['deadline_at'], $data['notes'], $this->clock->sql(), $this->clock->sql()],
        );
    }

    /**
     * @param array<string, mixed> $extra
     */
    public function changeStatus(int $id, WorkOrderStatus $status, array $extra = []): void
    {
        $allowed = ['accepted_at', 'completed_at', 'cancelled_at', 'cancel_reason'];
        $sets = ['status = ?', 'updated_at = now()'];
        $params = [$status->value];
        foreach ($extra as $column => $value) {
            if (!in_array($column, $allowed, true)) {
                throw new \InvalidArgumentException("Coluna não permitida: {$column}");
            }
            $sets[] = "{$column} = ?";
            $params[] = $value;
        }
        $params[] = $id;
        $this->db->execute('UPDATE work_orders SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
    }

    public function addMember(int $workOrderId, int $technicianId, string $role, string $joinedAt): void
    {
        $this->db->execute(
            'INSERT INTO work_order_technicians (work_order_id, technician_id, role, joined_at) VALUES (?, ?, ?, ?)',
            [$workOrderId, $technicianId, $role, $joinedAt],
        );
    }

    public function removeMember(int $workOrderId, int $technicianId): void
    {
        $this->db->execute(
            'DELETE FROM work_order_technicians WHERE work_order_id = ? AND technician_id = ?',
            [$workOrderId, $technicianId],
        );
    }

    public function completeMember(int $workOrderId, int $technicianId, ?string $notes, string $completedAt): void
    {
        $this->db->execute(
            "UPDATE work_order_technicians SET status = 'completed', notes = ?, completed_at = ?
             WHERE work_order_id = ? AND technician_id = ?",
            [$notes, $completedAt, $workOrderId, $technicianId],
        );
    }

    /**
     * Promove o técnico de apoio mais antigo a principal. Devolve o id promovido ou null.
     */
    public function promoteOldestSupport(int $workOrderId): ?int
    {
        $id = $this->db->fetchValue(
            "UPDATE work_order_technicians SET role = 'primary'
             WHERE work_order_id = ? AND technician_id = (
                 SELECT technician_id FROM work_order_technicians
                 WHERE work_order_id = ? AND role = 'support'
                 ORDER BY joined_at, technician_id LIMIT 1
             )
             RETURNING technician_id",
            [$workOrderId, $workOrderId],
        );

        return $id === null ? null : (int) $id;
    }

    /**
     * @return array{total: int, completed: int}
     */
    public function memberProgress(int $workOrderId): array
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS total, COUNT(*) FILTER (WHERE status = 'completed') AS completed
             FROM work_order_technicians WHERE work_order_id = ?",
            [$workOrderId],
        ) ?? [];

        return ['total' => (int) ($row['total'] ?? 0), 'completed' => (int) ($row['completed'] ?? 0)];
    }

    /**
     * @return list<int>
     */
    public function memberIds(int $workOrderId): array
    {
        $rows = $this->db->fetchAll('SELECT technician_id FROM work_order_technicians WHERE work_order_id = ?', [$workOrderId]);

        return array_map(static fn (array $r): int => (int) $r['technician_id'], $rows);
    }

    /**
     * OS disponíveis há mais de X minutos que ainda não foram escalonadas.
     *
     * @return list<array<string, mixed>>
     */
    public function unclaimedSince(string $threshold): array
    {
        return $this->db->fetchAll(
            "SELECT w.id, w.ticket_id FROM work_orders w
             WHERE w.status = 'available' AND w.escalated_at IS NULL AND w.created_at < ?",
            [$threshold],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function overdueNotNotified(string $now): array
    {
        return $this->db->fetchAll(
            "SELECT w.id, w.ticket_id, t.assigned_to FROM work_orders w JOIN tickets t ON t.id = w.ticket_id
             WHERE w.status IN ('available', 'in_progress') AND w.deadline_at < ? AND w.overdue_notified_at IS NULL",
            [$now],
        );
    }

    public function resetEscalation(int $id): void
    {
        $this->db->execute('UPDATE work_orders SET escalated_at = NULL WHERE id = ?', [$id]);
    }

    public function markEscalated(int $id, string $at): void
    {
        $this->db->execute('UPDATE work_orders SET escalated_at = ? WHERE id = ?', [$at, $id]);
    }

    public function markOverdueNotified(int $id, string $at): void
    {
        $this->db->execute('UPDATE work_orders SET overdue_notified_at = ? WHERE id = ?', [$at, $id]);
    }

    /**
     * Carrega as equipes de várias OS numa única consulta (evita N+1).
     *
     * @param list<int> $ids
     * @return array<int, list<WorkOrderMember>>
     */
    private function team(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->db->fetchAll(
            "SELECT m.*, u.name, u.phone FROM work_order_technicians m JOIN users u ON u.id = m.technician_id
             WHERE m.work_order_id IN ({$placeholders})
             ORDER BY CASE m.role WHEN 'primary' THEN 0 ELSE 1 END, m.joined_at",
            $ids,
        );
        $teams = [];
        foreach ($rows as $row) {
            $teams[(int) $row['work_order_id']][] = WorkOrderMember::fromRow($row);
        }

        return $teams;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<WorkOrder>
     */
    private function hydrate(array $rows): array
    {
        $teams = $this->team(array_map(static fn (array $r): int => (int) $r['id'], $rows));

        return array_map(static fn (array $r): WorkOrder => WorkOrder::fromRow($r, $teams[(int) $r['id']] ?? []), $rows);
    }

    /**
     * @param array{status?: string, search?: string} $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function filters(array $filters): array
    {
        $where = ['TRUE'];
        $params = [];
        $status = $filters['status'] ?? '';
        if ($status === 'active') {
            $where[] = "w.status IN ('available', 'in_progress')";
        } elseif ($status === 'overdue') {
            $where[] = "w.status IN ('available', 'in_progress') AND w.deadline_at < ?";
            $params[] = $this->clock->sql();
        } elseif (WorkOrderStatus::tryFrom($status) !== null) {
            $where[] = 'w.status = ?';
            $params[] = $status;
        }
        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $where[] = '(t.title ILIKE ? OR c.name ILIKE ?)';
            $term = '%' . like_escape($search) . '%';
            $params[] = $term;
            $params[] = $term;
        }

        return [implode(' AND ', $where), $params];
    }
}

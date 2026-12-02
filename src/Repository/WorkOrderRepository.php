<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\MemberStatus;
use App\Domain\Priority;
use App\Domain\TechnicianRole;
use App\Domain\WorkOrder;
use App\Domain\WorkOrderMember;
use App\Domain\WorkOrderStatus;
use App\Exception\BusinessRuleException;
use App\Support\Clock;
use App\Support\Sql;
use InvalidArgumentException;

final class WorkOrderRepository
{
    private const SELECT = 'SELECT w.*, t.title AS ticket_title, t.category, t.address, c.name AS company_name,
                                   u.name AS created_by_name
                            FROM work_orders w
                            JOIN tickets t ON t.id = w.ticket_id
                            JOIN companies c ON c.id = t.company_id
                            JOIN users u ON u.id = w.created_by';

    private const TRANSITION_COLUMNS = ['accepted_at', 'completed_at', 'cancelled_at', 'cancel_reason', 'escalated_at'];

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

        return WorkOrder::fromRow($row, $this->teams([$id])[$id] ?? []);
    }

    /** Chamado da OS, lido sem trava (para travar o chamado primeiro e respeitar a ordem de travas). */
    public function ticketIdOf(int $id): ?int
    {
        $ticketId = $this->db->fetchValue('SELECT ticket_id FROM work_orders WHERE id = ?', [$id]);

        return $ticketId === null ? null : (int) $ticketId;
    }

    /**
     * Trava a OS (SELECT ... FOR UPDATE) e devolve a situação atual.
     * É o que impede dois técnicos de aceitarem a mesma OS ao mesmo tempo.
     */
    public function lock(int $id): ?WorkOrderStatus
    {
        $status = $this->db->fetchValue('SELECT status FROM work_orders WHERE id = ? FOR UPDATE', [$id]);

        return is_string($status) ? WorkOrderStatus::from($status) : null;
    }

    /**
     * Muda a situação da OS respeitando as transições de WorkOrderStatus.
     *
     * @param array<string, mixed> $extra
     */
    public function transition(int $id, WorkOrderStatus $from, WorkOrderStatus $to, array $extra = []): void
    {
        if (!$from->canTransitionTo($to)) {
            throw new BusinessRuleException("Uma OS \"{$from->label()}\" não pode passar para \"{$to->label()}\".");
        }
        $sets = ['status = ?', 'updated_at = ?'];
        $params = [$to->value, $this->clock->sql()];
        foreach ($extra as $column => $value) {
            if (!in_array($column, self::TRANSITION_COLUMNS, true)) {
                throw new InvalidArgumentException("Coluna não permitida: {$column}");
            }
            $sets[] = "{$column} = ?";
            $params[] = $value;
        }
        array_push($params, $id, $from->value);

        if ($this->db->execute('UPDATE work_orders SET ' . implode(', ', $sets) . ' WHERE id = ? AND status = ?', $params) === 0) {
            throw new BusinessRuleException('A OS mudou de situação enquanto você agia. Atualize a página e confira.');
        }
    }

    /**
     * @return list<WorkOrder>
     */
    public function forTicket(int $ticketId): array
    {
        return $this->hydrate($this->db->fetchAll(self::SELECT . ' WHERE w.ticket_id = ? ORDER BY w.created_at DESC', [$ticketId]));
    }


    /**
     * @return list<WorkOrder>
     */
    public function available(int $limit = 50): array
    {
        return $this->hydrate($this->db->fetchAll(
            self::SELECT . ' WHERE w.status = ? ORDER BY w.priority_rank, w.deadline_at LIMIT ?',
            [WorkOrderStatus::Available->value, $limit],
        ));
    }

    public function countAvailable(): int
    {
        return $this->db->fetchInt('SELECT COUNT(*) FROM work_orders WHERE status = ?', [WorkOrderStatus::Available->value]);
    }

    /**
     * OS de que o técnico participa (ou participou, quando $activeOnly = false).
     *
     * @return list<WorkOrder>
     */
    public function forTechnician(int $technicianId, bool $activeOnly, int $limit = 50): array
    {
        $statusFilter = $activeOnly
            ? 'AND w.status IN (' . Sql::in(WorkOrderStatus::activeCases()) . ') AND m.status <> ' . Sql::in([MemberStatus::Left])
            : '';

        return $this->hydrate($this->db->fetchAll(
            self::SELECT . " JOIN work_order_technicians m ON m.work_order_id = w.id AND m.technician_id = ?
             WHERE TRUE {$statusFilter}
             ORDER BY w.status IN (" . Sql::in(WorkOrderStatus::activeCases()) . ') DESC, w.deadline_at
             LIMIT ?',
            [$technicianId, $limit],
        ));
    }

    /**
     * @param array{status?: string, search?: string} $filters
     * @return list<WorkOrder>
     */
    public function list(array $filters, int $limit, int $offset): array
    {
        [$where, $params] = $this->filters($filters);
        array_push($params, $limit, $offset);

        return $this->hydrate($this->db->fetchAll(
            self::SELECT . " WHERE {$where}
             ORDER BY w.status IN (" . Sql::in(WorkOrderStatus::activeCases()) . ') DESC, w.deadline_at
             LIMIT ? OFFSET ?',
            $params,
        ));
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

    public function create(int $ticketId, int $createdBy, Priority $priority, string $deadlineAt, ?string $notes): int
    {
        $now = $this->clock->sql();

        return $this->db->insert(
            'INSERT INTO work_orders (ticket_id, created_by, priority, deadline_at, notes, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$ticketId, $createdBy, $priority->value, $deadlineAt, $notes, $now, $now],
        );
    }

    /**
     * Prioridade mudou antes de algum técnico aceitar: a OS acompanha, com novo prazo.
     */
    public function reprioritize(int $id, Priority $priority, string $deadlineAt): void
    {
        $this->db->execute(
            'UPDATE work_orders SET priority = ?, deadline_at = ?, updated_at = ? WHERE id = ? AND status = ?',
            [$priority->value, $deadlineAt, $this->clock->sql(), $id, WorkOrderStatus::Available->value],
        );
    }

    public function createdAt(int $id): ?string
    {
        $value = $this->db->fetchValue('SELECT created_at FROM work_orders WHERE id = ?', [$id]);

        return is_string($value) ? $value : null;
    }

    public function addMember(int $workOrderId, int $technicianId, TechnicianRole $role): void
    {
        // Quem saiu e volta reaproveita a mesma linha (a chave é OS + técnico).
        $this->db->execute(
            'INSERT INTO work_order_technicians (work_order_id, technician_id, role, status, joined_at)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (work_order_id, technician_id) DO UPDATE
                SET role = EXCLUDED.role, status = EXCLUDED.status, joined_at = EXCLUDED.joined_at,
                    left_at = NULL, leave_reason = NULL, notes = NULL, completed_at = NULL',
            [$workOrderId, $technicianId, $role->value, MemberStatus::Working->value, $this->clock->sql()],
        );
    }

    /**
     * Registra a saída do técnico. A linha fica no histórico com o motivo.
     */
    public function markLeft(int $workOrderId, int $technicianId, string $reason): void
    {
        $this->db->execute(
            "UPDATE work_order_technicians SET status = ?, role = 'support', left_at = ?, leave_reason = ?
             WHERE work_order_id = ? AND technician_id = ? AND status = ?",
            [MemberStatus::Left->value, $this->clock->sql(), $reason, $workOrderId, $technicianId, MemberStatus::Working->value],
        );
    }

    public function completeMember(int $workOrderId, int $technicianId, string $notes): void
    {
        $this->db->execute(
            'UPDATE work_order_technicians SET status = ?, notes = ?, completed_at = ?
             WHERE work_order_id = ? AND technician_id = ? AND status = ?',
            [MemberStatus::Completed->value, $notes, $this->clock->sql(), $workOrderId, $technicianId, MemberStatus::Working->value],
        );
    }

    /**
     * Promove o técnico de apoio mais antigo (ainda na OS) a principal. Devolve o id promovido ou null.
     */
    public function promoteOldestSupport(int $workOrderId): ?int
    {
        $id = $this->db->fetchValue(
            'UPDATE work_order_technicians SET role = ?
             WHERE work_order_id = ? AND technician_id = (
                 SELECT technician_id FROM work_order_technicians
                 WHERE work_order_id = ? AND role = ? AND status <> ?
                 ORDER BY joined_at, technician_id LIMIT 1
             )
             RETURNING technician_id',
            [TechnicianRole::Primary->value, $workOrderId, $workOrderId, TechnicianRole::Support->value, MemberStatus::Left->value],
        );

        return $id === null ? null : (int) $id;
    }

    /**
     * Progresso da equipe atual (quem saiu não conta).
     *
     * @return array{total: int, completed: int}
     */
    public function memberProgress(int $workOrderId): array
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) FILTER (WHERE status <> ?) AS total, COUNT(*) FILTER (WHERE status = ?) AS completed
             FROM work_order_technicians WHERE work_order_id = ?',
            [MemberStatus::Left->value, MemberStatus::Completed->value, $workOrderId],
        ) ?? [];

        return ['total' => (int) ($row['total'] ?? 0), 'completed' => (int) ($row['completed'] ?? 0)];
    }

    /**
     * Técnicos que estão na equipe agora (para avisos).
     *
     * @return list<int>
     */
    public function currentMemberIds(int $workOrderId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT technician_id FROM work_order_technicians WHERE work_order_id = ? AND status <> ?',
            [$workOrderId, MemberStatus::Left->value],
        );

        return array_map(static fn (array $r): int => (int) $r['technician_id'], $rows);
    }

    /**
     * Texto de solução do chamado: o relatório de cada técnico, na ordem em que concluíram.
     */
    public function completionSummary(int $workOrderId): ?string
    {
        $summary = $this->db->fetchValue(
            "SELECT string_agg(u.name || ': ' || m.notes, E'\\n' ORDER BY m.completed_at)
             FROM work_order_technicians m JOIN users u ON u.id = m.technician_id
             WHERE m.work_order_id = ? AND m.status = ?",
            [$workOrderId, MemberStatus::Completed->value],
        );

        return is_string($summary) ? $summary : null;
    }

    /**
     * Marca o escalonamento só se a OS ainda estiver disponível e sem marca (idempotente mesmo com
     * duas rotinas rodando juntas). Devolve true se esta chamada fez a marcação.
     */
    public function markEscalated(int $id): bool
    {
        return $this->db->fetchValue(
            'UPDATE work_orders SET escalated_at = ? WHERE id = ? AND status = ? AND escalated_at IS NULL RETURNING id',
            [$this->clock->sql(), $id, WorkOrderStatus::Available->value],
        ) !== null;
    }

    public function markOverdueNotified(int $id): bool
    {
        return $this->db->fetchValue(
            'UPDATE work_orders SET overdue_notified_at = ?
             WHERE id = ? AND status IN (' . Sql::in(WorkOrderStatus::activeCases()) . ') AND overdue_notified_at IS NULL RETURNING id',
            [$this->clock->sql(), $id],
        ) !== null;
    }

    public function resetEscalation(int $id): void
    {
        $this->db->execute('UPDATE work_orders SET escalated_at = NULL WHERE id = ?', [$id]);
    }

    /**
     * OS disponíveis desde antes de $threshold que ainda não foram escalonadas.
     *
     * @return list<array{id: int, ticket_id: int}>
     */
    public function unclaimedSince(string $threshold): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id, ticket_id FROM work_orders WHERE status = ? AND escalated_at IS NULL AND created_at < ?',
            [WorkOrderStatus::Available->value, $threshold],
        );

        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'ticket_id' => (int) $r['ticket_id']], $rows);
    }

    /**
     * OS com prazo estourado ainda não avisadas, com o atendente e a equipe atual (uma consulta só).
     *
     * @return list<array{id: int, ticket_id: int, recipients: list<int>}>
     */
    public function overdueNotNotified(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT w.id, w.ticket_id, t.assigned_to,
                    COALESCE(json_agg(m.technician_id) FILTER (WHERE m.technician_id IS NOT NULL), \'[]\') AS members
             FROM work_orders w
             JOIN tickets t ON t.id = w.ticket_id
             LEFT JOIN work_order_technicians m ON m.work_order_id = w.id AND m.status <> ?
             WHERE w.status IN (' . Sql::in(WorkOrderStatus::activeCases()) . ') AND w.deadline_at < ? AND w.overdue_notified_at IS NULL
             GROUP BY w.id, t.assigned_to',
            [MemberStatus::Left->value, $this->clock->sql()],
        );

        return array_map(static function (array $r): array {
            /** @var list<int> $members */
            $members = json_decode((string) $r['members'], true) ?: [];
            if ($r['assigned_to'] !== null) {
                $members[] = (int) $r['assigned_to'];
            }

            return ['id' => (int) $r['id'], 'ticket_id' => (int) $r['ticket_id'], 'recipients' => array_values(array_unique(array_map('intval', $members)))];
        }, $rows);
    }

    /**
     * Carrega as equipes de várias OS numa única consulta (evita N+1).
     *
     * @param list<int> $ids
     * @return array<int, list<WorkOrderMember>>
     */
    private function teams(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            "SELECT m.*, u.name, u.phone FROM work_order_technicians m JOIN users u ON u.id = m.technician_id
             WHERE m.work_order_id = ANY (?::bigint[])
             ORDER BY m.status = 'left', m.role = 'support', m.joined_at",
            [Database::intArray($ids)],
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
        $teams = $this->teams(array_map(static fn (array $r): int => (int) $r['id'], $rows));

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
            $where[] = 'w.status IN (' . Sql::in(WorkOrderStatus::activeCases()) . ')';
        } elseif ($status === 'overdue') {
            $where[] = 'w.status IN (' . Sql::in(WorkOrderStatus::activeCases()) . ') AND w.deadline_at < ?';
            $params[] = $this->clock->sql();
        } elseif (WorkOrderStatus::tryFrom($status) !== null) {
            $where[] = 'w.status = ?';
            $params[] = $status;
        }
        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $where[] = '(t.title ILIKE ? OR c.name ILIKE ?)';
            $term = '%' . like_escape($search) . '%';
            array_push($params, $term, $term);
        }

        return [implode(' AND ', $where), $params];
    }
}

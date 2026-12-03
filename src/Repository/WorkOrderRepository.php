<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\MemberStatus;
use App\Domain\Priority;
use App\Domain\TechnicianRole;
use App\Domain\WorkOrder;
use App\Domain\WorkOrderFilters;
use App\Domain\WorkOrderListView;
use App\Domain\WorkOrderMember;
use App\Domain\WorkOrderStatus;
use App\Exception\BusinessRuleException;
use App\Support\Clock;
use App\Support\Sql;

final class WorkOrderRepository
{
    use ConditionalStatusUpdate;

    private const SELECT = 'SELECT w.*, t.title AS ticket_title, t.category, t.address, c.name AS company_name,
                                   u.name AS created_by_name
                            FROM work_orders w
                            JOIN tickets t ON t.id = w.ticket_id
                            JOIN companies c ON c.id = t.company_id
                            JOIN users u ON u.id = w.created_by';

    private const TRANSITION_COLUMNS = ['accepted_at', 'completed_at', 'cancelled_at', 'cancel_reason', 'escalated_at', 'available_since'];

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
        if ($to === WorkOrderStatus::Available) {
            // Voltou para a fila: o tempo sem técnico (escalonamento) conta a partir de agora.
            $extra += ['available_since' => $this->clock->sql(), 'escalated_at' => null];
        }
        $this->updateStatus('work_orders', $id, $from, $to, $extra, self::TRANSITION_COLUMNS, 'A OS mudou de situação enquanto você agia. Atualize a página e confira.');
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
        // Subconsulta (e não JOIN): quem saiu e voltou tem duas passagens na mesma OS, e a OS
        // apareceria duas vezes. Em aberto primeiro, pelo prazo; depois as finalizadas mais recentes.
        $memberFilter = $activeOnly ? 'AND m.status <> ' . Sql::in([MemberStatus::Left]) : '';
        $statusFilter = $activeOnly ? 'AND w.is_active' : '';

        return $this->hydrate($this->db->fetchAll(
            self::SELECT . " WHERE w.id IN (SELECT m.work_order_id FROM work_order_technicians m WHERE m.technician_id = ? {$memberFilter})
             {$statusFilter}
             ORDER BY w.is_active DESC, CASE WHEN w.is_active THEN w.deadline_at END, w.id DESC
             LIMIT ?",
            [$technicianId, $limit],
        ));
    }

    /**
     * @return list<WorkOrder>
     */
    public function list(WorkOrderFilters $filters, int $limit, int $offset): array
    {
        [$where, $params] = $this->filters($filters);
        array_push($params, $limit, $offset);

        // Ordem coberta pelo índice work_orders_listing_idx (ativas primeiro, depois por prazo).
        return $this->hydrate($this->db->fetchAll(
            self::SELECT . " WHERE {$where} ORDER BY w.is_active DESC, w.deadline_at, w.id LIMIT ? OFFSET ?",
            $params,
        ));
    }

    /** Quantas OS a listagem tem, contando no máximo até $limit (ver Paginator::countLimit). */
    public function count(WorkOrderFilters $filters, int $limit): int
    {
        [$where, $params] = $this->filters($filters);
        // As junções só são necessárias quando a busca olha o título do chamado ou a empresa.
        $joins = $filters->search !== '' ? 'JOIN tickets t ON t.id = w.ticket_id JOIN companies c ON c.id = t.company_id' : '';
        $params[] = $limit;

        return $this->db->fetchInt("SELECT COUNT(*) FROM (SELECT 1 FROM work_orders w {$joins} WHERE {$where} LIMIT ?) AS found", $params);
    }

    public function create(int $ticketId, int $createdBy, Priority $priority, string $deadlineAt, ?string $notes): int
    {
        $now = $this->clock->sql();

        return $this->db->insert(
            'INSERT INTO work_orders (ticket_id, created_by, priority, deadline_at, notes, created_at, updated_at, available_since)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$ticketId, $createdBy, $priority->value, $deadlineAt, $notes, $now, $now, $now],
        );
    }

    /**
     * Prioridade mudou antes de algum técnico aceitar: a OS acompanha, com novo prazo.
     */
    /**
     * Nova prioridade na OS ativa. Com $deadlineAt nulo, o prazo atual é mantido (OS já aceita).
     */
    public function reprioritize(int $id, Priority $priority, ?string $deadlineAt): void
    {
        $this->db->execute(
            'UPDATE work_orders SET priority = ?, deadline_at = COALESCE(?, deadline_at), updated_at = ?
             WHERE id = ? AND status IN (?, ?)',
            [$priority->value, $deadlineAt, $this->clock->sql(), $id, WorkOrderStatus::Available->value, WorkOrderStatus::InProgress->value],
        );
    }

    public function createdAt(int $id): ?string
    {
        $value = $this->db->fetchValue('SELECT created_at FROM work_orders WHERE id = ?', [$id]);

        return is_string($value) ? $value : null;
    }

    public function addMember(int $workOrderId, int $technicianId, TechnicianRole $role): void
    {
        // Cada passagem é uma linha nova: quem saiu e volta mantém a passagem anterior no histórico.
        $this->db->execute(
            'INSERT INTO work_order_technicians (work_order_id, technician_id, role, status, joined_at) VALUES (?, ?, ?, ?, ?)',
            [$workOrderId, $technicianId, $role->value, MemberStatus::Working->value, $this->clock->sql()],
        );
    }

    /**
     * Registra a saída do técnico. A linha fica no histórico com o motivo.
     */
    public function markLeft(int $workOrderId, int $technicianId, string $reason): void
    {
        $this->db->execute(
            'UPDATE work_order_technicians SET status = ?, role = ?, left_at = ?, leave_reason = ?
             WHERE work_order_id = ? AND technician_id = ? AND status = ?',
            [MemberStatus::Left->value, TechnicianRole::Support->value, $this->clock->sql(), $reason, $workOrderId, $technicianId, MemberStatus::Working->value],
        );
    }

    public function completeMember(int $workOrderId, int $technicianId, string $notes, ?string $delayReason = null): void
    {
        $this->db->execute(
            'UPDATE work_order_technicians SET status = ?, notes = ?, delay_reason = ?, completed_at = ?
             WHERE work_order_id = ? AND technician_id = ? AND status = ?',
            [MemberStatus::Completed->value, $notes, $delayReason, $this->clock->sql(), $workOrderId, $technicianId, MemberStatus::Working->value],
        );
    }

    /**
     * Promove o técnico de apoio mais antigo (ainda na OS) a principal. Devolve o id promovido ou null.
     */
    public function promoteOldestSupport(int $workOrderId): ?int
    {
        $id = $this->db->fetchValue(
            'UPDATE work_order_technicians SET role = ?
             WHERE id = (
                 SELECT id FROM work_order_technicians
                 WHERE work_order_id = ? AND role = ? AND status <> ?
                 ORDER BY joined_at, id LIMIT 1
             )
             RETURNING technician_id',
            [TechnicianRole::Primary->value, $workOrderId, TechnicianRole::Support->value, MemberStatus::Left->value],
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
     * OS em andamento em que o técnico ainda tem parte pendente.
     *
     * @return list<int>
     */
    public function activeAssignmentsOf(int $technicianId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT w.id FROM work_order_technicians m JOIN work_orders w ON w.id = m.work_order_id
             WHERE m.technician_id = ? AND m.status = ? AND w.status = ? ORDER BY w.id',
            [$technicianId, MemberStatus::Working->value, WorkOrderStatus::InProgress->value],
        );

        return array_map(static fn (array $r): int => (int) $r['id'], $rows);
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

    /**
     * OS disponíveis desde antes de $threshold que ainda não foram escalonadas.
     *
     * @return list<array{id: int, ticket_id: int}>
     */
    public function unclaimedSince(string $threshold): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id, ticket_id FROM work_orders WHERE status = ? AND escalated_at IS NULL AND available_since < ?',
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
            'SELECT m.*, u.name, u.phone FROM work_order_technicians m JOIN users u ON u.id = m.technician_id
             WHERE m.work_order_id = ANY (?::bigint[])
             ORDER BY m.status = ?, m.role = ?, m.joined_at, m.id',
            [Database::intArray($ids), MemberStatus::Left->value, TechnicianRole::Support->value],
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
     * @return array{0: string, 1: list<mixed>}
     */
    private function filters(WorkOrderFilters $filters): array
    {
        $where = ['TRUE'];
        $params = [];
        $status = $filters->status;
        if ($status instanceof WorkOrderStatus) {
            $where[] = 'w.status = ?';
            $params[] = $status->value;
        } elseif ($status !== WorkOrderListView::All) {
            $where[] = 'w.is_active';
            if ($status === WorkOrderListView::Overdue) {
                $where[] = 'w.deadline_at < ?';
                $params[] = $this->clock->sql();
            }
        }
        if ($filters->search !== '') {
            $term = '%' . like_escape($filters->search) . '%';
            $number = ltrim((string) preg_replace('/\D/', '', $filters->search), '0');
            // "OS-00012", "os12" ou "12" também acham pelo número da OS.
            if (preg_match('/^(os-?)?\d+$/i', $filters->search) === 1 && $number !== '' && strlen($number) <= 18) {
                $where[] = '(w.id = ? OR t.title ILIKE ? OR c.name ILIKE ?)';
                array_push($params, (int) $number, $term, $term);
            } else {
                $where[] = '(t.title ILIKE ? OR c.name ILIKE ?)';
                array_push($params, $term, $term);
            }
        }

        return [implode(' AND ', $where), $params];
    }
}

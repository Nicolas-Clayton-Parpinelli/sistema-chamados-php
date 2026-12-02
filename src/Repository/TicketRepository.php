<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\Role;
use App\Domain\Ticket;
use App\Domain\TicketStatus;
use App\Domain\User;
use App\Support\Clock;

/**
 * Consultas de chamados. A visibilidade por perfil é aplicada aqui (escopo),
 * para que nenhuma listagem vaze chamados de outra empresa.
 */
final class TicketRepository
{
    private const SELECT = "SELECT t.*, c.name AS company_name, o.name AS opened_by_name, a.name AS assigned_to_name,
                                   (SELECT w.id FROM work_orders w
                                     WHERE w.ticket_id = t.id AND w.status IN ('available', 'in_progress')
                                     LIMIT 1) AS active_work_order_id
                            FROM tickets t
                            JOIN companies c ON c.id = t.company_id
                            JOIN users o ON o.id = t.opened_by
                            LEFT JOIN users a ON a.id = t.assigned_to";

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {
    }

    public function find(int $id): ?Ticket
    {
        $row = $this->db->fetchOne(self::SELECT . ' WHERE t.id = ?', [$id]);

        return $row === null ? null : Ticket::fromRow($row);
    }

    /**
     * Trava a linha do chamado até o fim da transação (evita duas ações simultâneas no mesmo chamado).
     */
    public function lockStatus(int $id): ?TicketStatus
    {
        $status = $this->db->fetchValue('SELECT status FROM tickets WHERE id = ? FOR UPDATE', [$id]);

        return is_string($status) ? TicketStatus::from($status) : null;
    }

    /**
     * @param array{status?: string, priority?: string, category?: string, search?: string, scope?: string, company_id?: int} $filters
     * @return list<Ticket>
     */
    public function list(User $viewer, array $filters, int $limit, int $offset): array
    {
        [$where, $params] = $this->where($viewer, $filters);
        $params[] = $limit;
        $params[] = $offset;

        $rows = $this->db->fetchAll(
            self::SELECT . " WHERE {$where}
             ORDER BY CASE WHEN t.status IN ('resolved', 'closed', 'cancelled') THEN 1 ELSE 0 END,
                      CASE t.priority WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END,
                      t.created_at DESC
             LIMIT ? OFFSET ?",
            $params,
        );

        return array_map(Ticket::fromRow(...), $rows);
    }

    /**
     * @param array{status?: string, priority?: string, category?: string, search?: string, scope?: string, company_id?: int} $filters
     */
    public function count(User $viewer, array $filters): int
    {
        [$where, $params] = $this->where($viewer, $filters);

        return $this->db->fetchInt("SELECT COUNT(*) FROM tickets t WHERE {$where}", $params);
    }

    /**
     * Contagem por status dentro do que o usuário pode ver.
     *
     * @return array<string, int>
     */
    public function countByStatus(User $viewer): array
    {
        [$where, $params] = $this->where($viewer, []);
        $rows = $this->db->fetchAll("SELECT t.status, COUNT(*) AS total FROM tickets t WHERE {$where} GROUP BY t.status", $params);
        $result = array_fill_keys(array_map(static fn (TicketStatus $s): string => $s->value, TicketStatus::cases()), 0);
        foreach ($rows as $row) {
            $result[(string) $row['status']] = (int) $row['total'];
        }

        return $result;
    }

    /**
     * @param array{company_id: int, opened_by: int, title: string, description: string, category: string, priority: string, address: ?string} $data
     */
    public function create(array $data): int
    {
        return $this->db->insert(
            'INSERT INTO tickets (company_id, opened_by, title, description, category, priority, address, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$data['company_id'], $data['opened_by'], $data['title'], $data['description'], $data['category'], $data['priority'], $data['address'],
                $this->clock->sql(), $this->clock->sql()],
        );
    }

    /**
     * @param array{title: string, description: string, category: string, address: ?string} $data
     */
    public function updateContent(int $id, array $data): void
    {
        $this->db->execute(
            'UPDATE tickets SET title = ?, description = ?, category = ?, address = ?, updated_at = now() WHERE id = ?',
            [$data['title'], $data['description'], $data['category'], $data['address'], $id],
        );
    }

    public function updatePriority(int $id, string $priority): void
    {
        $this->db->execute('UPDATE tickets SET priority = ?, updated_at = now() WHERE id = ?', [$priority, $id]);
    }

    /**
     * Muda o status e, opcionalmente, outras colunas de controle (assumed_at, resolution etc.).
     * As colunas aceitas são fixas para não abrir espaço para SQL dinâmico.
     *
     * @param array<string, mixed> $extra
     */
    public function changeStatus(int $id, TicketStatus $status, array $extra = []): void
    {
        $allowed = ['assigned_to', 'assumed_at', 'resolved_at', 'closed_at', 'cancelled_at', 'resolution', 'cancel_reason'];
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
        $this->db->execute('UPDATE tickets SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
    }

    public function incrementReopenCount(int $id): void
    {
        $this->db->execute('UPDATE tickets SET reopen_count = reopen_count + 1 WHERE id = ?', [$id]);
    }

    /**
     * O técnico participa (ou participou) de alguma OS deste chamado?
     */
    public function technicianInvolved(int $ticketId, int $technicianId): bool
    {
        return $this->db->fetchInt(
            "SELECT COUNT(*) FROM work_orders w
             LEFT JOIN work_order_technicians m ON m.work_order_id = w.id AND m.technician_id = ?
             WHERE w.ticket_id = ? AND (m.technician_id IS NOT NULL OR w.status = 'available')",
            [$technicianId, $ticketId],
        ) > 0;
    }

    /**
     * @param array{status?: string, priority?: string, category?: string, search?: string, scope?: string, company_id?: int} $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function where(User $viewer, array $filters): array
    {
        $where = ['TRUE'];
        $params = [];

        // Escopo de visibilidade por perfil.
        if ($viewer->role === Role::Client) {
            $where[] = 't.company_id = ?';
            $params[] = (int) $viewer->companyId;
        } elseif ($viewer->role === Role::Technician) {
            $where[] = "EXISTS (SELECT 1 FROM work_orders w
                                LEFT JOIN work_order_technicians m ON m.work_order_id = w.id AND m.technician_id = ?
                                WHERE w.ticket_id = t.id AND (m.technician_id IS NOT NULL OR w.status = 'available'))";
            $params[] = $viewer->id;
        }

        $status = $filters['status'] ?? '';
        if ($status === 'active') {
            $where[] = "t.status NOT IN ('resolved', 'closed', 'cancelled')";
        } elseif ($status === 'queue') {
            $where[] = "t.status IN ('open', 'reopened')";
        } elseif (TicketStatus::tryFrom($status) !== null) {
            $where[] = 't.status = ?';
            $params[] = $status;
        }
        if (in_array($filters['priority'] ?? '', ['low', 'medium', 'high'], true)) {
            $where[] = 't.priority = ?';
            $params[] = $filters['priority'];
        }
        if (($filters['category'] ?? '') !== '') {
            $where[] = 't.category = ?';
            $params[] = $filters['category'];
        }
        if (($filters['scope'] ?? '') === 'mine') {
            $where[] = 't.assigned_to = ?';
            $params[] = $viewer->id;
        }
        if (isset($filters['company_id']) && $filters['company_id'] > 0) {
            $where[] = 't.company_id = ?';
            $params[] = $filters['company_id'];
        }
        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $digits = ltrim((string) preg_replace('/\D/', '', $search), '0');
            if (preg_match('/^(ch-?)?\d+$/i', $search) === 1 && $digits !== '') {
                $where[] = 't.id = ?';
                $params[] = (int) $digits;
            } else {
                $where[] = '(t.title ILIKE ? OR t.description ILIKE ?)';
                $term = '%' . like_escape($search) . '%';
                $params[] = $term;
                $params[] = $term;
            }
        }

        return [implode(' AND ', $where), $params];
    }
}

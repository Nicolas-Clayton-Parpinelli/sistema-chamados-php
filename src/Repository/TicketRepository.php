<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\Category;
use App\Domain\Priority;
use App\Domain\Role;
use App\Domain\Ticket;
use App\Domain\TicketStatus;
use App\Domain\User;
use App\Domain\WorkOrderStatus;
use App\Exception\BusinessRuleException;
use App\Support\Clock;
use App\Support\Sql;
use InvalidArgumentException;

/**
 * Consultas e gravações de chamados.
 * - A visibilidade por perfil é aplicada no próprio WHERE: nenhuma listagem vaza chamados de outra empresa.
 * - Toda mudança de situação passa por transition(), que impõe a máquina de estados de TicketStatus.
 */
final class TicketRepository
{
    private const SELECT = 'SELECT t.*, c.name AS company_name, o.name AS opened_by_name, a.name AS assigned_to_name, w.id AS active_work_order_id
                            FROM tickets t
                            JOIN companies c ON c.id = t.company_id
                            JOIN users o ON o.id = t.opened_by
                            LEFT JOIN users a ON a.id = t.assigned_to
                            LEFT JOIN work_orders w ON w.ticket_id = t.id AND w.status IN (%s)';

    /** Colunas que podem mudar junto com a situação. Lista fixa: nada de SQL montado com nome vindo de fora. */
    private const TRANSITION_COLUMNS = ['assigned_to', 'assumed_at', 'resolved_at', 'closed_at', 'cancelled_at', 'resolution', 'cancel_reason'];

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {
    }

    public function find(int $id): ?Ticket
    {
        $row = $this->db->fetchOne($this->select() . ' WHERE t.id = ?', [$id]);

        return $row === null ? null : Ticket::fromRow($row);
    }

    /**
     * Trava a linha do chamado até o fim da transação e devolve a situação atual.
     * Ordem de travas do sistema: sempre o chamado antes da OS (evita deadlock).
     */
    public function lock(int $id): ?TicketStatus
    {
        $status = $this->db->fetchValue('SELECT status FROM tickets WHERE id = ? FOR UPDATE', [$id]);

        return is_string($status) ? TicketStatus::from($status) : null;
    }

    /**
     * Muda a situação respeitando a máquina de estados. O UPDATE só acontece se o chamado
     * ainda estiver em $from (proteção contra duas pessoas agindo ao mesmo tempo).
     *
     * @param array<string, mixed> $extra colunas de controle (assumed_at, resolution...)
     */
    public function transition(int $id, TicketStatus $from, TicketStatus $to, array $extra = []): void
    {
        if (!$from->canTransitionTo($to)) {
            throw new BusinessRuleException("Um chamado \"{$from->label()}\" não pode passar para \"{$to->label()}\".");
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

        $changed = $this->db->execute('UPDATE tickets SET ' . implode(', ', $sets) . ' WHERE id = ? AND status = ?', $params);
        if ($changed === 0) {
            throw new BusinessRuleException('O chamado mudou de situação enquanto você agia. Atualize a página e confira.');
        }
    }

    /**
     * @param array{status?: string, priority?: string, category?: string, search?: string, scope?: string, company_id?: int} $filters
     * @return list<Ticket>
     */
    public function list(User $viewer, array $filters, int $limit, int $offset): array
    {
        [$where, $params] = $this->where($viewer, $filters);
        array_push($params, $limit, $offset);

        $rows = $this->db->fetchAll(
            $this->select() . " WHERE {$where} ORDER BY t.is_finished, t.priority_rank, t.created_at DESC LIMIT ? OFFSET ?",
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
     * Contagem por situação dentro do que o usuário pode ver.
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
     * Quantos chamados o usuário abriu desde $since (limite anti-abuso).
     */
    public function countOpenedBySince(int $userId, string $since): int
    {
        return $this->db->fetchInt('SELECT COUNT(*) FROM tickets WHERE opened_by = ? AND created_at >= ?', [$userId, $since]);
    }

    /**
     * @param array{company_id: int, opened_by: int, title: string, description: string, category: Category, priority: Priority, address: ?string} $data
     */
    public function create(array $data): int
    {
        $now = $this->clock->sql();

        return $this->db->insert(
            'INSERT INTO tickets (company_id, opened_by, title, description, category, priority, address, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$data['company_id'], $data['opened_by'], $data['title'], $data['description'], $data['category']->value,
                $data['priority']->value, $data['address'], $now, $now],
        );
    }

    /**
     * @param array{title: string, description: string, category: Category, address: ?string} $data
     */
    public function updateContent(int $id, array $data): void
    {
        $this->db->execute(
            'UPDATE tickets SET title = ?, description = ?, category = ?, address = ?, updated_at = ? WHERE id = ?',
            [$data['title'], $data['description'], $data['category']->value, $data['address'], $this->clock->sql(), $id],
        );
    }

    public function updatePriority(int $id, Priority $priority): void
    {
        $this->db->execute('UPDATE tickets SET priority = ?, updated_at = ? WHERE id = ?', [$priority->value, $this->clock->sql(), $id]);
    }

    public function incrementReopenCount(int $id): void
    {
        $this->db->execute('UPDATE tickets SET reopen_count = reopen_count + 1 WHERE id = ?', [$id]);
    }

    /**
     * O técnico pode ver o chamado? (participa ou participou de uma OS dele, ou há OS disponível)
     */
    public function technicianCanSee(int $ticketId, int $technicianId): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM tickets t WHERE t.id = ? AND ' . self::technicianScope(), [$ticketId, $technicianId]) !== null;
    }

    /**
     * Regra única de visibilidade do técnico, usada nas listagens e na Policy.
     * Espera um parâmetro: o id do técnico.
     */
    private static function technicianScope(): string
    {
        return sprintf(
            "EXISTS (SELECT 1 FROM work_orders w2
                     LEFT JOIN work_order_technicians m ON m.work_order_id = w2.id AND m.technician_id = ?
                     WHERE w2.ticket_id = t.id AND (m.technician_id IS NOT NULL OR w2.status = '%s'))",
            WorkOrderStatus::Available->value,
        );
    }

    private function select(): string
    {
        return sprintf(self::SELECT, Sql::in(WorkOrderStatus::activeCases()));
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
            $where[] = self::technicianScope();
            $params[] = $viewer->id;
        }

        $status = $filters['status'] ?? '';
        if ($status === 'active') {
            $where[] = 'NOT t.is_finished';
        } elseif ($status === 'queue') {
            $where[] = 't.status IN (' . Sql::in(TicketStatus::queueCases()) . ')';
        } elseif (TicketStatus::tryFrom($status) !== null) {
            $where[] = 't.status = ?';
            $params[] = $status;
        }
        $priority = Priority::tryFrom($filters['priority'] ?? '');
        if ($priority !== null) {
            $where[] = 't.priority = ?';
            $params[] = $priority->value;
        }
        $category = Category::tryFrom($filters['category'] ?? '');
        if ($category !== null) {
            $where[] = 't.category = ?';
            $params[] = $category->value;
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
            $number = ltrim((string) preg_replace('/\D/', '', $search), '0');
            if (preg_match('/^(ch-?)?\d+$/i', $search) === 1 && $number !== '') {
                $where[] = 't.id = ?';
                $params[] = (int) $number;
            } else {
                $where[] = '(t.title ILIKE ? OR t.description ILIKE ?)';
                $term = '%' . like_escape($search) . '%';
                array_push($params, $term, $term);
            }
        }

        return [implode(' AND ', $where), $params];
    }
}

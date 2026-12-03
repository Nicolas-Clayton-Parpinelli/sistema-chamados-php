<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\Category;
use App\Domain\Priority;
use App\Domain\Role;
use App\Domain\Ticket;
use App\Domain\TicketCounts;
use App\Domain\TicketFilters;
use App\Domain\TicketListView;
use App\Domain\TicketStatus;
use App\Domain\User;
use App\Domain\WorkOrderStatus;
use App\Exception\BusinessRuleException;
use App\Support\Clock;
use App\Support\Sql;

/**
 * Consultas e gravações de chamados.
 * - A visibilidade por perfil é aplicada no próprio WHERE: nenhuma listagem vaza chamados de outra empresa.
 * - Toda mudança de situação passa por transition(), que impõe a máquina de estados de TicketStatus.
 */
final class TicketRepository
{
    use ConditionalStatusUpdate;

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
        $this->updateStatus('tickets', $id, $from, $to, $extra, self::TRANSITION_COLUMNS, 'O chamado mudou de situação enquanto você agia. Atualize a página e confira.');
    }

    /**
     * Troca o responsável de um chamado que ainda tem dono (transferência ou usuário que saiu da equipe).
     *
     * @param list<TicketStatus> $allowed situações em que a troca vale
     */
    public function reassign(int $id, int $ownerId, array $allowed): void
    {
        $changed = $this->db->execute(
            'UPDATE tickets SET assigned_to = ?, updated_at = ? WHERE id = ? AND status IN (' . Sql::in($allowed) . ')',
            [$ownerId, $this->clock->sql(), $id],
        );
        if ($changed === 0) {
            throw new BusinessRuleException('A situação do chamado mudou e ele não pode mais ser transferido. Atualize a página e confira.');
        }
    }

    /**
     * Chamados que ainda são do usuário (em atendimento ou resolvidos), para transferir antes de desativá-lo.
     *
     * @return list<int>
     */
    public function ownedBy(int $userId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id FROM tickets WHERE assigned_to = ? AND status IN (' . Sql::in(TicketStatus::ownedCases()) . ') ORDER BY id',
            [$userId],
        );

        return array_map(static fn (array $r): int => (int) $r['id'], $rows);
    }

    /**
     * Resolvidos há mais tempo que o limite, sem resposta do cliente (encerramento automático).
     *
     * @return list<int>
     */
    public function resolvedBefore(string $threshold, int $limit): array
    {
        // "Sem resposta" vale a partir da última mensagem do cliente: quem respondeu pela conversa
        // (em vez de clicar em Reabrir) ganha de novo o prazo inteiro, e a equipe é avisada.
        $rows = $this->db->fetchAll(
            "SELECT t.id FROM tickets t
             WHERE t.status = ? AND t.resolved_at < ?
               AND NOT EXISTS (
                   SELECT 1 FROM ticket_comments c JOIN users u ON u.id = c.user_id
                   WHERE c.ticket_id = t.id AND u.role = 'client' AND c.created_at >= ?
               )
             ORDER BY t.resolved_at LIMIT ?",
            [TicketStatus::Resolved->value, $threshold, $threshold, $limit],
        );

        return array_map(static fn (array $r): int => (int) $r['id'], $rows);
    }

    /**
     * @return list<Ticket>
     */
    public function list(User $viewer, TicketFilters $filters, int $limit, int $offset): array
    {
        [$where, $params] = $this->where($viewer, $filters);
        array_push($params, $limit, $offset);

        $rows = $this->db->fetchAll(
            $this->select() . " WHERE {$where} ORDER BY t.is_finished, t.priority_rank, t.created_at DESC LIMIT ? OFFSET ?",
            $params,
        );

        return array_map(Ticket::fromRow(...), $rows);
    }

    /** Quantos chamados a listagem tem, contando no máximo até $limit (ver Paginator::countLimit). */
    public function count(User $viewer, TicketFilters $filters, int $limit): int
    {
        [$where, $params] = $this->where($viewer, $filters);
        $params[] = $limit;

        return $this->db->fetchInt("SELECT COUNT(*) FROM (SELECT 1 FROM tickets t WHERE {$where} LIMIT ?) AS found", $params);
    }

    /**
     * Contagem das situações pedidas, dentro do que o usuário pode ver (usa tickets_status_idx).
     *
     * @param list<TicketStatus> $statuses as não pedidas ficam com 0
     */
    public function countByStatus(User $viewer, array $statuses): TicketCounts
    {
        [$where, $params] = $this->where($viewer, new TicketFilters(TicketListView::All));
        $rows = $this->db->fetchAll(
            "SELECT t.status, COUNT(*) AS total FROM tickets t WHERE {$where} AND t.status IN (" . Sql::in($statuses) . ') GROUP BY t.status',
            $params,
        );
        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row['status']] = (int) $row['total'];
        }

        return new TicketCounts($result);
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
     * Regra única de visibilidade do técnico, usada nas listagens e na Policy (espera um parâmetro:
     * o id do técnico). O técnico vê os chamados esperando um técnico (a OS ativa está disponível para todos) e os
     * das OS de que participa ou participou. "Esperando técnico" é a própria situação do chamado:
     * a máquina de estados só põe o chamado nela enquanto a OS ativa está disponível, então o filtro
     * usa o índice de situação em vez de procurar OS a OS. A participação parte do índice por técnico.
     * Medido com 200 mil chamados e 10 mil OS no histórico do técnico: de 50–170 ms para 20–40 ms.
     */
    private static function technicianScope(): string
    {
        return sprintf(
            "(t.status = '%s' OR t.id IN (SELECT m.ticket_id FROM work_order_technicians wt JOIN work_orders m ON m.id = wt.work_order_id WHERE wt.technician_id = ?))",
            TicketStatus::AwaitingTechnician->value,
        );
    }

    private function select(): string
    {
        return sprintf(self::SELECT, Sql::in(WorkOrderStatus::activeCases()));
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function where(User $viewer, TicketFilters $filters): array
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

        $statuses = $filters->statuses();
        if ($filters->status === TicketListView::Active) {
            $where[] = 'NOT t.is_finished';
        } elseif ($statuses !== null) {
            $where[] = 't.status IN (' . Sql::in($statuses) . ')';
        }
        if ($filters->priority !== null) {
            $where[] = 't.priority = ?';
            $params[] = $filters->priority->value;
        }
        if ($filters->category !== null) {
            $where[] = 't.category = ?';
            $params[] = $filters->category->value;
        }
        if ($filters->mine) {
            $where[] = 't.assigned_to = ?';
            $params[] = $viewer->id;
        }
        if ($filters->companyId !== null) {
            $where[] = 't.company_id = ?';
            $params[] = $filters->companyId;
        }
        $search = $filters->search;
        if ($search !== '') {
            $number = ltrim((string) preg_replace('/\D/', '', $search), '0');
            if (preg_match('/^(ch-?)?\d+$/i', $search) === 1 && $number !== '' && strlen($number) <= 18) {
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

<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;

final class WorkOrder
{
    /**
     * @param list<WorkOrderMember> $team
     */
    public function __construct(
        public readonly int $id,
        public readonly int $ticketId,
        public readonly string $ticketTitle,
        public readonly string $companyName,
        public readonly Category $category,
        public readonly ?string $address,
        public readonly int $createdBy,
        public readonly string $createdByName,
        public readonly WorkOrderStatus $status,
        public readonly Priority $priority,
        public readonly DateTimeImmutable $deadlineAt,
        public readonly ?string $notes,
        public readonly ?string $cancelReason,
        public readonly DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $acceptedAt,
        public readonly ?DateTimeImmutable $completedAt,
        public readonly array $team = [],
    ) {
    }

    /**
     * @param array<string, mixed> $row
     * @param list<WorkOrderMember> $team
     */
    public static function fromRow(array $row, array $team = []): self
    {
        return new self(
            id: (int) $row['id'],
            ticketId: (int) $row['ticket_id'],
            ticketTitle: (string) ($row['ticket_title'] ?? ''),
            companyName: (string) ($row['company_name'] ?? ''),
            category: Category::from((string) ($row['category'] ?? 'other')),
            address: isset($row['address']) ? (string) $row['address'] : null,
            createdBy: (int) $row['created_by'],
            createdByName: (string) ($row['created_by_name'] ?? ''),
            status: WorkOrderStatus::from((string) $row['status']),
            priority: Priority::from((string) $row['priority']),
            deadlineAt: new DateTimeImmutable((string) $row['deadline_at']),
            notes: isset($row['notes']) ? (string) $row['notes'] : null,
            cancelReason: isset($row['cancel_reason']) ? (string) $row['cancel_reason'] : null,
            createdAt: new DateTimeImmutable((string) $row['created_at']),
            acceptedAt: isset($row['accepted_at']) ? new DateTimeImmutable((string) $row['accepted_at']) : null,
            completedAt: isset($row['completed_at']) ? new DateTimeImmutable((string) $row['completed_at']) : null,
            team: $team,
        );
    }

    public function code(): string
    {
        return self::formatCode($this->id);
    }

    public static function formatCode(int $id): string
    {
        return sprintf('OS-%05d', $id);
    }

    public function isOverdue(DateTimeImmutable $now): bool
    {
        return $this->status->isActive() && $this->deadlineAt < $now;
    }

    /** Técnico que está na equipe agora (quem saiu não conta). */
    public function member(int $technicianId): ?WorkOrderMember
    {
        foreach ($this->team as $member) {
            if ($member->technicianId === $technicianId && $member->isCurrent()) {
                return $member;
            }
        }

        return null;
    }

    public function primary(): ?WorkOrderMember
    {
        foreach ($this->team as $member) {
            if ($member->isPrimary()) {
                return $member;
            }
        }

        return null;
    }

    /**
     * @return list<WorkOrderMember>
     */
    public function currentTeam(): array
    {
        return array_values(array_filter($this->team, static fn (WorkOrderMember $m): bool => $m->isCurrent()));
    }

    /** O técnico participa ou já participou desta OS (mesmo que tenha saído). */
    public function hadMember(int $technicianId): bool
    {
        foreach ($this->team as $member) {
            if ($member->technicianId === $technicianId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ninguém está trabalhando, mas a OS segue em andamento: alguém saiu sem concluir e os que
     * ficaram já tinham terminado. Cabe à equipe de atendimento chamar substituto ou concluir.
     */
    public function awaitingDecision(): bool
    {
        $current = $this->currentTeam();

        return $this->status === WorkOrderStatus::InProgress
            && $current !== []
            && array_filter($current, static fn (WorkOrderMember $m): bool => !$m->isCompleted()) === [];
    }

    /**
     * Versão para o cliente: sem as orientações internas, sem quem saiu e sem o telefone dos técnicos.
     */
    public function forClient(): self
    {
        return new self(
            id: $this->id,
            ticketId: $this->ticketId,
            ticketTitle: $this->ticketTitle,
            companyName: $this->companyName,
            category: $this->category,
            address: $this->address,
            createdBy: $this->createdBy,
            createdByName: $this->createdByName,
            status: $this->status,
            priority: $this->priority,
            deadlineAt: $this->deadlineAt,
            notes: null,
            cancelReason: $this->cancelReason,
            createdAt: $this->createdAt,
            acceptedAt: $this->acceptedAt,
            completedAt: $this->completedAt,
            team: array_map(static fn (WorkOrderMember $m): WorkOrderMember => $m->withoutContact(), $this->currentTeam()),
        );
    }
}

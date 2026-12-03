<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;

final class WorkOrderMember
{
    public function __construct(
        public readonly int $technicianId,
        public readonly string $name,
        public readonly ?string $phone,
        public readonly TechnicianRole $role,
        public readonly MemberStatus $status,
        public readonly ?string $notes,
        public readonly DateTimeImmutable $joinedAt,
        public readonly ?DateTimeImmutable $completedAt,
        public readonly ?DateTimeImmutable $leftAt = null,
        public readonly ?string $leaveReason = null,
        public readonly ?string $delayReason = null,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            technicianId: (int) $row['technician_id'],
            name: (string) $row['name'],
            phone: isset($row['phone']) ? (string) $row['phone'] : null,
            role: TechnicianRole::from((string) $row['role']),
            status: MemberStatus::from((string) $row['status']),
            notes: isset($row['notes']) ? (string) $row['notes'] : null,
            joinedAt: new DateTimeImmutable((string) $row['joined_at']),
            completedAt: isset($row['completed_at']) ? new DateTimeImmutable((string) $row['completed_at']) : null,
            leftAt: isset($row['left_at']) ? new DateTimeImmutable((string) $row['left_at']) : null,
            leaveReason: isset($row['leave_reason']) ? (string) $row['leave_reason'] : null,
            delayReason: isset($row['delay_reason']) ? (string) $row['delay_reason'] : null,
        );
    }

    public function isCompleted(): bool
    {
        return $this->status === MemberStatus::Completed;
    }

    /** Ainda faz parte da equipe (não saiu). */
    public function isCurrent(): bool
    {
        return $this->status !== MemberStatus::Left;
    }

    public function isPrimary(): bool
    {
        return $this->role === TechnicianRole::Primary && $this->isCurrent();
    }

    public function initials(): string
    {
        return mb_strtoupper(mb_substr($this->name, 0, 1));
    }

    public function withoutContact(): self
    {
        return new self($this->technicianId, $this->name, null, $this->role, $this->status, $this->notes, $this->joinedAt, $this->completedAt);
    }
}

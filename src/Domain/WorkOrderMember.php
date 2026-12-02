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
        public readonly bool $completed,
        public readonly ?string $notes,
        public readonly DateTimeImmutable $joinedAt,
        public readonly ?DateTimeImmutable $completedAt,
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
            completed: $row['status'] === 'completed',
            notes: isset($row['notes']) ? (string) $row['notes'] : null,
            joinedAt: new DateTimeImmutable((string) $row['joined_at']),
            completedAt: isset($row['completed_at']) ? new DateTimeImmutable((string) $row['completed_at']) : null,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;

/**
 * Chamado (modelo de leitura). Linhas do banco viram objetos tipados, com enums no lugar de strings.
 */
final class Ticket
{
    public function __construct(
        public readonly int $id,
        public readonly int $companyId,
        public readonly string $companyName,
        public readonly int $openedBy,
        public readonly string $openedByName,
        public readonly ?int $assignedTo,
        public readonly ?string $assignedToName,
        public readonly string $title,
        public readonly string $description,
        public readonly Category $category,
        public readonly Priority $priority,
        public readonly TicketStatus $status,
        public readonly ?string $address,
        public readonly ?string $resolution,
        public readonly ?string $cancelReason,
        public readonly int $reopenCount,
        public readonly DateTimeImmutable $createdAt,
        public readonly DateTimeImmutable $updatedAt,
        public readonly ?DateTimeImmutable $resolvedAt,
        public readonly ?DateTimeImmutable $closedAt,
        public readonly ?int $activeWorkOrderId = null,
        public readonly ?DateTimeImmutable $assumedAt = null,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            companyId: (int) $row['company_id'],
            companyName: (string) ($row['company_name'] ?? ''),
            openedBy: (int) $row['opened_by'],
            openedByName: (string) ($row['opened_by_name'] ?? ''),
            assignedTo: isset($row['assigned_to']) ? (int) $row['assigned_to'] : null,
            assignedToName: isset($row['assigned_to_name']) ? (string) $row['assigned_to_name'] : null,
            title: (string) $row['title'],
            description: (string) $row['description'],
            category: Category::from((string) $row['category']),
            priority: Priority::from((string) $row['priority']),
            status: TicketStatus::from((string) $row['status']),
            address: isset($row['address']) ? (string) $row['address'] : null,
            resolution: isset($row['resolution']) ? (string) $row['resolution'] : null,
            cancelReason: isset($row['cancel_reason']) ? (string) $row['cancel_reason'] : null,
            reopenCount: (int) ($row['reopen_count'] ?? 0),
            createdAt: new DateTimeImmutable((string) $row['created_at']),
            updatedAt: new DateTimeImmutable((string) $row['updated_at']),
            resolvedAt: isset($row['resolved_at']) ? new DateTimeImmutable((string) $row['resolved_at']) : null,
            closedAt: isset($row['closed_at']) ? new DateTimeImmutable((string) $row['closed_at']) : null,
            activeWorkOrderId: isset($row['active_work_order_id']) ? (int) $row['active_work_order_id'] : null,
            assumedAt: isset($row['assumed_at']) ? new DateTimeImmutable((string) $row['assumed_at']) : null,
        );
    }

    /** Código amigável exibido na interface, ex.: CH-00042. */
    public function code(): string
    {
        return self::formatCode($this->id);
    }

    public static function formatCode(int $id): string
    {
        return sprintf('CH-%05d', $id);
    }
}

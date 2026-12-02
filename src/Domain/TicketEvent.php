<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;

/**
 * Item da linha do tempo do chamado.
 */
final class TicketEvent
{
    public function __construct(
        public readonly TicketEventType $type,
        public readonly string $description,
        public readonly ?string $userName,
        public readonly ?int $workOrderId,
        public readonly DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            type: TicketEventType::from((string) $row['action']),
            description: (string) $row['description'],
            userName: isset($row['user_name']) ? (string) $row['user_name'] : null,
            workOrderId: isset($row['work_order_id']) ? (int) $row['work_order_id'] : null,
            createdAt: new DateTimeImmutable((string) $row['created_at']),
        );
    }
}

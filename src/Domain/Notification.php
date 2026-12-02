<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;

final class Notification
{
    public function __construct(
        public readonly int $id,
        public readonly ?int $ticketId,
        public readonly NotificationType $type,
        public readonly string $message,
        public readonly bool $isRead,
        public readonly DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            ticketId: isset($row['ticket_id']) ? (int) $row['ticket_id'] : null,
            type: NotificationType::from((string) $row['type']),
            message: (string) $row['message'],
            isRead: $row['read_at'] !== null,
            createdAt: new DateTimeImmutable((string) $row['created_at']),
        );
    }
}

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
        public readonly string $action,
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
            action: (string) $row['action'],
            description: (string) $row['description'],
            userName: isset($row['user_name']) ? (string) $row['user_name'] : null,
            workOrderId: isset($row['work_order_id']) ? (int) $row['work_order_id'] : null,
            createdAt: new DateTimeImmutable((string) $row['created_at']),
        );
    }

    /** Ícone do sprite conforme o tipo do evento. */
    public function icon(): string
    {
        return match (true) {
            str_contains($this->action, 'CANCEL') => 'x-circle',
            str_contains($this->action, 'COMPLETE'), $this->action === 'RESOLVED', $this->action === 'CLOSED' => 'check-circle',
            str_contains($this->action, 'OVERDUE'), str_contains($this->action, 'ESCALATED') => 'alert',
            str_contains($this->action, 'TECHNICIAN'), $this->action === 'WO_ACCEPTED' => 'users',
            str_starts_with($this->action, 'WO_') => 'clipboard',
            $this->action === 'REOPENED' => 'rotate',
            $this->action === 'ATTACHMENT_ADDED' => 'paperclip',
            default => 'dot',
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;

final class Comment
{
    public function __construct(
        public readonly int $id,
        public readonly int $userId,
        public readonly string $authorName,
        public readonly Role $authorRole,
        public readonly string $body,
        public readonly bool $isInternal,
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
            userId: (int) $row['user_id'],
            authorName: (string) $row['author_name'],
            authorRole: Role::from((string) $row['author_role']),
            body: (string) $row['body'],
            isInternal: (bool) $row['is_internal'],
            createdAt: new DateTimeImmutable((string) $row['created_at']),
        );
    }
}

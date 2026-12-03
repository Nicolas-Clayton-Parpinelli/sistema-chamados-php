<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;

/**
 * Metadados do anexo. O conteúdo binário só é lido no download.
 */
final class Attachment
{
    public function __construct(
        public readonly int $id,
        public readonly int $ticketId,
        public readonly string $originalName,
        public readonly string $mimeType,
        public readonly int $sizeBytes,
        public readonly string $uploadedByName,
        public readonly DateTimeImmutable $createdAt,
        public readonly string $sha256 = '',
    ) {
    }

    /** Identifica o conteúdo (que nunca muda para o mesmo anexo): o navegador revalida sem baixar de novo. */
    public function etag(): string
    {
        return '"' . $this->sha256 . '"';
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            ticketId: (int) $row['ticket_id'],
            originalName: (string) $row['original_name'],
            mimeType: (string) $row['mime_type'],
            sizeBytes: (int) $row['size_bytes'],
            uploadedByName: (string) ($row['uploaded_by_name'] ?? ''),
            createdAt: new DateTimeImmutable((string) $row['created_at']),
            sha256: (string) ($row['sha256'] ?? ''),
        );
    }

    /** Imagens e PDF abrem no navegador (com CSP restrita); os demais tipos são sempre baixados. */
    public function opensInBrowser(): bool
    {
        return str_starts_with($this->mimeType, 'image/') || $this->mimeType === 'application/pdf';
    }
}

<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\Attachment;
use PDO;

/**
 * Anexos ficam no próprio PostgreSQL (BYTEA). Assim o sistema roda em hospedagens com
 * disco efêmero (como o plano gratuito do Render) sem perder arquivos a cada deploy.
 */
final class AttachmentRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function create(int $ticketId, int $userId, string $name, string $mime, string $content): int
    {
        $statement = $this->db->pdo()->prepare(
            'INSERT INTO attachments (ticket_id, uploaded_by, original_name, mime_type, size_bytes, sha256, content)
             VALUES (?, ?, ?, ?, ?, ?, ?) RETURNING id',
        );
        $statement->bindValue(1, $ticketId, PDO::PARAM_INT);
        $statement->bindValue(2, $userId, PDO::PARAM_INT);
        $statement->bindValue(3, $name);
        $statement->bindValue(4, $mime);
        $statement->bindValue(5, strlen($content), PDO::PARAM_INT);
        $statement->bindValue(6, hash('sha256', $content));
        $statement->bindValue(7, $content, PDO::PARAM_LOB);
        $statement->execute();

        return (int) $statement->fetchColumn();
    }

    /**
     * @return list<Attachment>
     */
    public function forTicket(int $ticketId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT a.id, a.ticket_id, a.original_name, a.mime_type, a.size_bytes, a.created_at, u.name AS uploaded_by_name
             FROM attachments a JOIN users u ON u.id = a.uploaded_by
             WHERE a.ticket_id = ? ORDER BY a.created_at',
            [$ticketId],
        );

        return array_map(Attachment::fromRow(...), $rows);
    }

    public function find(int $id): ?Attachment
    {
        $row = $this->db->fetchOne(
            'SELECT a.id, a.ticket_id, a.original_name, a.mime_type, a.size_bytes, a.created_at, u.name AS uploaded_by_name
             FROM attachments a JOIN users u ON u.id = a.uploaded_by WHERE a.id = ?',
            [$id],
        );

        return $row === null ? null : Attachment::fromRow($row);
    }

    public function content(int $id): string
    {
        $statement = $this->db->pdo()->prepare('SELECT content FROM attachments WHERE id = ?');
        $statement->execute([$id]);
        $content = $statement->fetchColumn();

        return is_resource($content) ? (string) stream_get_contents($content) : (string) $content;
    }

    public function countForTicket(int $ticketId): int
    {
        return $this->db->fetchInt('SELECT COUNT(*) FROM attachments WHERE ticket_id = ?', [$ticketId]);
    }
}

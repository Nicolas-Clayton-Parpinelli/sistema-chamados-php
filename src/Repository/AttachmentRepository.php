<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\Attachment;
use App\Support\Clock;
use PDO;

/**
 * Anexos ficam no próprio PostgreSQL (BYTEA). Assim o sistema roda em hospedagens com
 * disco efêmero (como o plano gratuito do Render) sem perder arquivos a cada deploy.
 * O tamanho máximo por arquivo é pequeno (configurável), o que mantém o download em memória aceitável.
 */
final class AttachmentRepository
{
    private const SELECT = 'SELECT a.id, a.ticket_id, a.original_name, a.mime_type, a.size_bytes, a.sha256, a.created_at, u.name AS uploaded_by_name
                            FROM attachments a JOIN users u ON u.id = a.uploaded_by';

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {
    }

    public function create(int $ticketId, int $userId, string $name, string $mime, string $content): int
    {
        $statement = $this->db->pdo()->prepare(
            'INSERT INTO attachments (ticket_id, uploaded_by, original_name, mime_type, size_bytes, sha256, content, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
        );
        $statement->bindValue(1, $ticketId, PDO::PARAM_INT);
        $statement->bindValue(2, $userId, PDO::PARAM_INT);
        $statement->bindValue(3, $name);
        $statement->bindValue(4, $mime);
        $statement->bindValue(5, strlen($content), PDO::PARAM_INT);
        $statement->bindValue(6, hash('sha256', $content));
        $statement->bindValue(7, $content, PDO::PARAM_LOB);
        $statement->bindValue(8, $this->clock->sql());
        $statement->execute();

        return (int) $statement->fetchColumn();
    }

    /**
     * @return list<Attachment>
     */
    public function forTicket(int $ticketId): array
    {
        return array_map(
            Attachment::fromRow(...),
            $this->db->fetchAll(self::SELECT . ' WHERE a.ticket_id = ? ORDER BY a.created_at', [$ticketId]),
        );
    }

    public function find(int $id): ?Attachment
    {
        $row = $this->db->fetchOne(self::SELECT . ' WHERE a.id = ?', [$id]);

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

    /** Bytes enviados por uma empresa desde $since (limite da demonstração). */
    public function bytesForCompanySince(int $companyId, string $since): int
    {
        return $this->db->fetchInt(
            'SELECT COALESCE(SUM(a.size_bytes), 0) FROM attachments a JOIN tickets t ON t.id = a.ticket_id
             WHERE t.company_id = ? AND a.created_at >= ?',
            [$companyId, $since],
        );
    }
}

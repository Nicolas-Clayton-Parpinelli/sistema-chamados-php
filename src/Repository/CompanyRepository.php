<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\ActivityFilter;
use App\Domain\Company;
use App\Domain\Role;
use App\Domain\TicketStatus;
use App\Support\Clock;
use App\Support\Sql;

final class CompanyRepository
{
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {
    }

    public function find(int $id): ?Company
    {
        $row = $this->db->fetchOne('SELECT * FROM companies WHERE id = ?', [$id]);

        return $row === null ? null : Company::fromRow($row);
    }

    /**
     * @param array{search?: string, status?: ?ActivityFilter} $filters
     * @return list<Company>
     */
    public function list(array $filters, int $limit, int $offset): array
    {
        [$where, $params] = $this->filters($filters);
        array_push($params, $limit, $offset);

        // Contagens agregadas numa passada por tabela (sem subconsulta por linha).
        $rows = $this->db->fetchAll(
            'WITH page AS (
                 SELECT c.* FROM companies c WHERE ' . $where . ' ORDER BY c.is_active DESC, c.name LIMIT ? OFFSET ?
             ),
             ticket_counts AS (
                 SELECT t.company_id, COUNT(*) AS total_tickets,
                        COUNT(*) FILTER (WHERE t.status IN (' . Sql::in(TicketStatus::activeCases()) . ')) AS open_tickets
                 FROM tickets t WHERE t.company_id IN (SELECT id FROM page) GROUP BY t.company_id
             ),
             user_counts AS (
                 SELECT u.company_id, COUNT(*) AS user_count
                 FROM users u WHERE u.is_active AND u.role = ' . Sql::in([Role::Client]) . ' AND u.company_id IN (SELECT id FROM page)
                 GROUP BY u.company_id
             )
             SELECT p.*, COALESCE(tc.total_tickets, 0) AS total_tickets, COALESCE(tc.open_tickets, 0) AS open_tickets,
                    COALESCE(uc.user_count, 0) AS user_count
             FROM page p
             LEFT JOIN ticket_counts tc ON tc.company_id = p.id
             LEFT JOIN user_counts uc ON uc.company_id = p.id
             ORDER BY p.is_active DESC, p.name',
            $params,
        );

        return array_map(Company::fromRow(...), $rows);
    }

    /**
     * @param array{search?: string, status?: ?ActivityFilter} $filters
     */
    public function count(array $filters, int $limit): int
    {
        [$where, $params] = $this->filters($filters);
        $params[] = $limit;

        return $this->db->fetchInt("SELECT COUNT(*) FROM (SELECT 1 FROM companies c WHERE {$where} LIMIT ?) AS found", $params);
    }

    /**
     * @return list<Company>
     */
    public function allActive(): array
    {
        return array_map(Company::fromRow(...), $this->db->fetchAll('SELECT * FROM companies WHERE is_active ORDER BY name'));
    }

    public function cnpjExists(string $cnpj, ?int $exceptId = null): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM companies WHERE cnpj = ? AND id <> ?', [$cnpj, $exceptId ?? 0]) !== null;
    }

    /**
     * @param array{name: string, cnpj: string, email: string, phone: ?string, address: ?string, city: ?string, state: ?string} $data
     */
    public function create(array $data): int
    {
        $now = $this->clock->sql();

        return $this->db->insert(
            'INSERT INTO companies (name, cnpj, email, phone, address, city, state, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$data['name'], $data['cnpj'], $data['email'], $data['phone'], $data['address'], $data['city'], $data['state'], $now, $now],
        );
    }

    /**
     * @param array{name: string, cnpj: string, email: string, phone: ?string, address: ?string, city: ?string, state: ?string} $data
     */
    public function update(int $id, array $data): void
    {
        $this->db->execute(
            'UPDATE companies SET name = ?, cnpj = ?, email = ?, phone = ?, address = ?, city = ?, state = ?, updated_at = ?
             WHERE id = ?',
            [$data['name'], $data['cnpj'], $data['email'], $data['phone'], $data['address'], $data['city'], $data['state'],
                $this->clock->sql(), $id],
        );
    }

    public function setActive(int $id, bool $active): void
    {
        $this->db->execute('UPDATE companies SET is_active = ?, updated_at = ? WHERE id = ?', [$active, $this->clock->sql(), $id]);
    }

    /**
     * @param array{search?: string, status?: ?ActivityFilter} $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function filters(array $filters): array
    {
        $where = ['TRUE'];
        $params = [];
        $search = $filters['search'] ?? '';
        if ($search !== '') {
            $term = '%' . like_escape($search) . '%';
            $digits = (string) preg_replace('/\D/', '', $search);
            if ($digits !== '') {
                $where[] = '(c.name ILIKE ? OR c.email ILIKE ? OR c.cnpj LIKE ?)';
                array_push($params, $term, $term, '%' . $digits . '%');
            } else {
                $where[] = '(c.name ILIKE ? OR c.email ILIKE ?)';
                array_push($params, $term, $term);
            }
        }
        $status = $filters['status'] ?? null;
        if ($status !== null) {
            $where[] = $status->isActive() ? 'c.is_active' : 'NOT c.is_active';
        }

        return [implode(' AND ', $where), $params];
    }
}

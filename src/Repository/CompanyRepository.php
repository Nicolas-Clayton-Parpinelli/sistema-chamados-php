<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\Company;

final class CompanyRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function find(int $id): ?Company
    {
        $row = $this->db->fetchOne('SELECT * FROM companies WHERE id = ?', [$id]);

        return $row === null ? null : Company::fromRow($row);
    }

    /**
     * @param array{search?: string, status?: string} $filters
     * @return list<Company>
     */
    public function list(array $filters, int $limit, int $offset): array
    {
        [$where, $params] = $this->filters($filters);
        $params[] = $limit;
        $params[] = $offset;

        $rows = $this->db->fetchAll(
            "SELECT c.*,
                    (SELECT COUNT(*) FROM tickets t WHERE t.company_id = c.id) AS total_tickets,
                    (SELECT COUNT(*) FROM tickets t WHERE t.company_id = c.id
                       AND t.status NOT IN ('resolved', 'closed', 'cancelled')) AS open_tickets,
                    (SELECT COUNT(*) FROM users u WHERE u.company_id = c.id AND u.is_active) AS user_count
             FROM companies c
             WHERE {$where}
             ORDER BY c.is_active DESC, c.name
             LIMIT ? OFFSET ?",
            $params,
        );

        return array_map(Company::fromRow(...), $rows);
    }

    /**
     * @param array{search?: string, status?: string} $filters
     */
    public function count(array $filters): int
    {
        [$where, $params] = $this->filters($filters);

        return $this->db->fetchInt("SELECT COUNT(*) FROM companies c WHERE {$where}", $params);
    }

    /**
     * @return list<Company>
     */
    public function allActive(): array
    {
        return array_map(
            Company::fromRow(...),
            $this->db->fetchAll('SELECT * FROM companies WHERE is_active ORDER BY name'),
        );
    }

    public function cnpjExists(string $cnpj, ?int $exceptId = null): bool
    {
        return $this->db->fetchInt('SELECT COUNT(*) FROM companies WHERE cnpj = ? AND id <> ?', [$cnpj, $exceptId ?? 0]) > 0;
    }

    /**
     * @param array{name: string, cnpj: string, email: string, phone: ?string, address: ?string, city: ?string, state: ?string} $data
     */
    public function create(array $data): int
    {
        return $this->db->insert(
            'INSERT INTO companies (name, cnpj, email, phone, address, city, state) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$data['name'], $data['cnpj'], $data['email'], $data['phone'], $data['address'], $data['city'], $data['state']],
        );
    }

    /**
     * @param array{name: string, cnpj: string, email: string, phone: ?string, address: ?string, city: ?string, state: ?string} $data
     */
    public function update(int $id, array $data): void
    {
        $this->db->execute(
            'UPDATE companies SET name = ?, cnpj = ?, email = ?, phone = ?, address = ?, city = ?, state = ?, updated_at = now()
             WHERE id = ?',
            [$data['name'], $data['cnpj'], $data['email'], $data['phone'], $data['address'], $data['city'], $data['state'], $id],
        );
    }

    public function setActive(int $id, bool $active): void
    {
        $this->db->execute('UPDATE companies SET is_active = ?, updated_at = now() WHERE id = ?', [$active, $id]);
    }

    /**
     * @param array{search?: string, status?: string} $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function filters(array $filters): array
    {
        $where = ['TRUE'];
        $params = [];
        $search = $filters['search'] ?? '';
        if ($search !== '') {
            $where[] = '(c.name ILIKE ? OR c.email ILIKE ? OR c.cnpj LIKE ?)';
            $term = '%' . like_escape($search) . '%';
            $digits = preg_replace('/\D/', '', $search);
            $params[] = $term;
            $params[] = $term;
            $params[] = '%' . ($digits === '' ? $search : $digits) . '%';
        }
        if (($filters['status'] ?? '') === 'active') {
            $where[] = 'c.is_active';
        } elseif (($filters['status'] ?? '') === 'inactive') {
            $where[] = 'NOT c.is_active';
        }

        return [implode(' AND ', $where), $params];
    }
}

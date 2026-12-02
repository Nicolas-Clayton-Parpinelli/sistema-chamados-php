<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\Role;
use App\Domain\User;

final class UserRepository
{
    private const SELECT = 'SELECT u.id, u.name, u.email, u.role, u.company_id, u.is_active, u.phone,
                                   u.last_login_at, u.created_at, c.name AS company_name
                            FROM users u
                            LEFT JOIN companies c ON c.id = u.company_id';

    public function __construct(private readonly Database $db)
    {
    }

    public function find(int $id): ?User
    {
        $row = $this->db->fetchOne(self::SELECT . ' WHERE u.id = ?', [$id]);

        return $row === null ? null : User::fromRow($row);
    }

    /**
     * Linha completa (inclui o hash da senha) para autenticação.
     *
     * @return array<string, mixed>|null
     */
    public function findCredentialsByEmail(string $email): ?array
    {
        return $this->db->fetchOne(
            'SELECT u.*, c.is_active AS company_active
             FROM users u LEFT JOIN companies c ON c.id = u.company_id
             WHERE lower(u.email) = lower(?)',
            [$email],
        );
    }

    public function passwordHash(int $id): ?string
    {
        $hash = $this->db->fetchValue('SELECT password_hash FROM users WHERE id = ?', [$id]);

        return is_string($hash) ? $hash : null;
    }

    public function emailExists(string $email, ?int $exceptId = null): bool
    {
        return $this->db->fetchInt(
            'SELECT COUNT(*) FROM users WHERE lower(email) = lower(?) AND id <> ?',
            [$email, $exceptId ?? 0],
        ) > 0;
    }

    /**
     * @param array{search?: string, role?: string, status?: string} $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters, int $limit, int $offset): array
    {
        [$where, $params] = $this->filters($filters);
        $params[] = $limit;
        $params[] = $offset;

        return $this->db->fetchAll(
            self::SELECT . " WHERE {$where} ORDER BY u.is_active DESC, u.name LIMIT ? OFFSET ?",
            $params,
        );
    }

    /**
     * @param array{search?: string, role?: string, status?: string} $filters
     */
    public function count(array $filters): int
    {
        [$where, $params] = $this->filters($filters);

        return $this->db->fetchInt("SELECT COUNT(*) FROM users u WHERE {$where}", $params);
    }

    /**
     * @return list<User>
     */
    public function activeByRole(Role ...$roles): array
    {
        $placeholders = implode(',', array_fill(0, count($roles), '?'));
        $rows = $this->db->fetchAll(
            self::SELECT . " WHERE u.is_active AND u.role IN ({$placeholders}) ORDER BY u.name",
            array_map(static fn (Role $r): string => $r->value, $roles),
        );

        return array_map(User::fromRow(...), $rows);
    }

    /**
     * @return list<int>
     */
    public function activeIdsByRole(Role ...$roles): array
    {
        return array_map(static fn (User $u): int => $u->id, $this->activeByRole(...$roles));
    }

    /**
     * @return list<int>
     */
    public function activeClientIds(int $companyId): array
    {
        $rows = $this->db->fetchAll(
            "SELECT id FROM users WHERE company_id = ? AND role = 'client' AND is_active",
            [$companyId],
        );

        return array_map(static fn (array $r): int => (int) $r['id'], $rows);
    }

    /**
     * @param array{name: string, email: string, password_hash: string, role: string, company_id: ?int, phone: ?string} $data
     */
    public function create(array $data): int
    {
        return $this->db->insert(
            'INSERT INTO users (name, email, password_hash, role, company_id, phone) VALUES (?, ?, ?, ?, ?, ?)',
            [$data['name'], $data['email'], $data['password_hash'], $data['role'], $data['company_id'], $data['phone']],
        );
    }

    /**
     * @param array{name: string, email: string, role: string, company_id: ?int, phone: ?string} $data
     */
    public function update(int $id, array $data): void
    {
        $this->db->execute(
            'UPDATE users SET name = ?, email = ?, role = ?, company_id = ?, phone = ?, updated_at = now() WHERE id = ?',
            [$data['name'], $data['email'], $data['role'], $data['company_id'], $data['phone'], $id],
        );
    }

    public function updateProfile(int $id, string $name, ?string $phone): void
    {
        $this->db->execute('UPDATE users SET name = ?, phone = ?, updated_at = now() WHERE id = ?', [$name, $phone, $id]);
    }

    public function updatePassword(int $id, string $hash): void
    {
        $this->db->execute('UPDATE users SET password_hash = ?, updated_at = now() WHERE id = ?', [$hash, $id]);
    }

    public function setActive(int $id, bool $active): void
    {
        $this->db->execute('UPDATE users SET is_active = ?, updated_at = now() WHERE id = ?', [$active, $id]);
    }

    public function touchLastLogin(int $id): void
    {
        $this->db->execute('UPDATE users SET last_login_at = now() WHERE id = ?', [$id]);
    }

    public function countActiveAdmins(): int
    {
        return $this->db->fetchInt("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active");
    }

    /**
     * @param array{search?: string, role?: string, status?: string} $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function filters(array $filters): array
    {
        $where = ['TRUE'];
        $params = [];
        if (($filters['search'] ?? '') !== '') {
            $where[] = '(u.name ILIKE ? OR u.email ILIKE ?)';
            $term = '%' . like_escape($filters['search'] ?? '') . '%';
            $params[] = $term;
            $params[] = $term;
        }
        if (($filters['role'] ?? '') !== '' && Role::tryFrom($filters['role'] ?? '') !== null) {
            $where[] = 'u.role = ?';
            $params[] = $filters['role'];
        }
        if (($filters['status'] ?? '') === 'active') {
            $where[] = 'u.is_active';
        } elseif (($filters['status'] ?? '') === 'inactive') {
            $where[] = 'NOT u.is_active';
        }

        return [implode(' AND ', $where), $params];
    }
}

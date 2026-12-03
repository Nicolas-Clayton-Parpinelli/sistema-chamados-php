<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Domain\ActivityFilter;
use App\Domain\Role;
use App\Domain\User;
use App\Support\Clock;
use App\Support\Sql;

final class UserRepository
{
    private const SELECT = 'SELECT u.id, u.name, u.email, u.role, u.company_id, u.is_active, u.phone, u.last_login_at,
                                   c.name AS company_name, c.is_active AS company_active
                            FROM users u
                            LEFT JOIN companies c ON c.id = u.company_id';

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {
    }

    public function find(int $id): ?User
    {
        $row = $this->db->fetchOne(self::SELECT . ' WHERE u.id = ?', [$id]);

        return $row === null ? null : User::fromRow($row);
    }

    public function findByEmail(string $email): ?User
    {
        $row = $this->db->fetchOne(self::SELECT . ' WHERE lower(u.email) = lower(?)', [$email]);

        return $row === null ? null : User::fromRow($row);
    }

    public function passwordHash(int $id): ?string
    {
        $hash = $this->db->fetchValue('SELECT password_hash FROM users WHERE id = ?', [$id]);

        return is_string($hash) ? $hash : null;
    }

    public function emailExists(string $email, ?int $exceptId = null): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM users WHERE lower(email) = lower(?) AND id <> ?',
            [$email, $exceptId ?? 0],
        ) !== null;
    }

    /**
     * @param array{search?: string, role?: ?Role, status?: ?ActivityFilter} $filters
     * @return list<User>
     */
    public function list(array $filters, int $limit, int $offset): array
    {
        [$where, $params] = $this->filters($filters);
        array_push($params, $limit, $offset);

        return array_map(
            User::fromRow(...),
            $this->db->fetchAll(self::SELECT . " WHERE {$where} ORDER BY u.is_active DESC, u.name LIMIT ? OFFSET ?", $params),
        );
    }

    /**
     * @param array{search?: string, role?: ?Role, status?: ?ActivityFilter} $filters
     */
    public function count(array $filters, int $limit): int
    {
        [$where, $params] = $this->filters($filters);
        $params[] = $limit;

        return $this->db->fetchInt("SELECT COUNT(*) FROM (SELECT 1 FROM users u WHERE {$where} LIMIT ?) AS found", $params);
    }

    /**
     * @return list<User>
     */
    public function activeByRole(Role ...$roles): array
    {
        return array_map(
            User::fromRow(...),
            $this->db->fetchAll(self::SELECT . ' WHERE u.is_active AND u.role IN (' . Sql::in(array_values($roles)) . ') ORDER BY u.name'),
        );
    }

    /**
     * @return list<int>
     */
    public function activeIdsByRole(Role ...$roles): array
    {
        $rows = $this->db->fetchAll('SELECT id FROM users WHERE is_active AND role IN (' . Sql::in(array_values($roles)) . ')');

        return array_map(static fn (array $r): int => (int) $r['id'], $rows);
    }

    /**
     * @return list<int>
     */
    public function activeClientIds(int $companyId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id FROM users WHERE company_id = ? AND role = ? AND is_active',
            [$companyId, Role::Client->value],
        );

        return array_map(static fn (array $r): int => (int) $r['id'], $rows);
    }

    /**
     * @param array{name: string, email: string, password_hash: string, role: Role, company_id: ?int, phone: ?string} $data
     */
    public function create(array $data): int
    {
        $now = $this->clock->sql();

        return $this->db->insert(
            'INSERT INTO users (name, email, password_hash, role, company_id, phone, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$data['name'], $data['email'], $data['password_hash'], $data['role']->value, $data['company_id'], $data['phone'], $now, $now],
        );
    }

    /**
     * @param array{name: string, email: string, role: Role, company_id: ?int, phone: ?string} $data
     */
    public function update(int $id, array $data): void
    {
        $this->db->execute(
            'UPDATE users SET name = ?, email = ?, role = ?, company_id = ?, phone = ?, updated_at = ? WHERE id = ?',
            [$data['name'], $data['email'], $data['role']->value, $data['company_id'], $data['phone'], $this->clock->sql(), $id],
        );
    }

    public function updateProfile(int $id, string $name, ?string $phone): void
    {
        $this->db->execute('UPDATE users SET name = ?, phone = ?, updated_at = ? WHERE id = ?', [$name, $phone, $this->clock->sql(), $id]);
    }

    public function updatePassword(int $id, string $hash): void
    {
        $this->db->execute('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?', [$hash, $this->clock->sql(), $id]);
    }

    public function setActive(int $id, bool $active): void
    {
        $this->db->execute('UPDATE users SET is_active = ?, updated_at = ? WHERE id = ?', [$active, $this->clock->sql(), $id]);
    }

    public function touchLastLogin(int $id): void
    {
        $this->db->execute('UPDATE users SET last_login_at = ? WHERE id = ?', [$this->clock->sql(), $id]);
    }

    /**
     * Quantos administradores ativos existem, contados sob uma trava consultiva só para isso:
     * duas mudanças que tiram alguém de administrador passam uma de cada vez, e a segunda já vê a
     * primeira. Não trava linhas de usuários, então não entra na disputa com os casos de uso de
     * chamado e OS (que leem o usuário com FOR SHARE pelos gatilhos).
     */
    public function countActiveAdminsLocked(): int
    {
        $this->db->lockKey('users.active-admins', 0);

        return (int) $this->db->fetchValue('SELECT count(*) FROM users WHERE role = ? AND is_active', [Role::Admin->value]);
    }

    /** Relê e trava o usuário (dentro de uma transação), depois de travados os chamados e as OS dele. */
    public function lockForUpdate(int $id): ?User
    {
        $row = $this->db->fetchOne(self::SELECT . ' WHERE u.id = ? FOR UPDATE OF u', [$id]);

        return $row === null ? null : User::fromRow($row);
    }

    /**
     * @param array{search?: string, role?: ?Role, status?: ?ActivityFilter} $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function filters(array $filters): array
    {
        $where = ['TRUE'];
        $params = [];
        $search = $filters['search'] ?? '';
        if ($search !== '') {
            $where[] = '(u.name ILIKE ? OR u.email ILIKE ?)';
            $term = '%' . like_escape($search) . '%';
            array_push($params, $term, $term);
        }
        $role = $filters['role'] ?? null;
        if ($role !== null) {
            $where[] = 'u.role = ?';
            $params[] = $role->value;
        }
        $status = $filters['status'] ?? null;
        if ($status !== null) {
            $where[] = $status->isActive() ? 'u.is_active' : 'NOT u.is_active';
        }

        return [implode(' AND ', $where), $params];
    }
}

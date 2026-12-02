<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Usuário autenticado (imutável). Montado a partir da linha da tabela users.
 */
final class User
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $email,
        public readonly Role $role,
        public readonly ?int $companyId,
        public readonly bool $isActive,
        public readonly ?string $phone = null,
        public readonly ?string $companyName = null,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            name: (string) $row['name'],
            email: (string) $row['email'],
            role: Role::from((string) $row['role']),
            companyId: isset($row['company_id']) ? (int) $row['company_id'] : null,
            isActive: (bool) $row['is_active'],
            phone: isset($row['phone']) ? (string) $row['phone'] : null,
            companyName: isset($row['company_name']) ? (string) $row['company_name'] : null,
        );
    }

    public function is(Role ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    public function firstName(): string
    {
        return explode(' ', trim($this->name))[0];
    }

    public function initials(): string
    {
        $parts = preg_split('/\s+/', trim($this->name)) ?: [];
        $first = mb_substr($parts[0] ?? '', 0, 1);
        $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';

        return mb_strtoupper($first . $last);
    }
}

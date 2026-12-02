<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;

/**
 * Usuário (imutável). Montado a partir da linha da tabela users com o nome e a situação da empresa.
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
        public readonly bool $companyActive = true,
        public readonly ?DateTimeImmutable $lastLoginAt = null,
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
            companyActive: !isset($row['company_active']) || (bool) $row['company_active'],
            lastLoginAt: isset($row['last_login_at']) ? new DateTimeImmutable((string) $row['last_login_at']) : null,
        );
    }

    /**
     * Pode usar o sistema: conta ativa e, se for cliente, empresa ativa.
     */
    public function canSignIn(): bool
    {
        return $this->isActive && ($this->role !== Role::Client || $this->companyActive);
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

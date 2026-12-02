<?php

declare(strict_types=1);

namespace App\Domain;

use App\Support\Cnpj;

final class Company
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $cnpj,
        public readonly string $email,
        public readonly ?string $phone,
        public readonly ?string $address,
        public readonly ?string $city,
        public readonly ?string $state,
        public readonly bool $isActive,
        public readonly int $openTickets = 0,
        public readonly int $totalTickets = 0,
        public readonly int $userCount = 0,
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
            cnpj: (string) $row['cnpj'],
            email: (string) $row['email'],
            phone: isset($row['phone']) ? (string) $row['phone'] : null,
            address: isset($row['address']) ? (string) $row['address'] : null,
            city: isset($row['city']) ? (string) $row['city'] : null,
            state: isset($row['state']) ? trim((string) $row['state']) : null,
            isActive: (bool) $row['is_active'],
            openTickets: (int) ($row['open_tickets'] ?? 0),
            totalTickets: (int) ($row['total_tickets'] ?? 0),
            userCount: (int) ($row['user_count'] ?? 0),
        );
    }

    public function formattedCnpj(): string
    {
        return Cnpj::format($this->cnpj);
    }
}

<?php

declare(strict_types=1);

namespace App\Http;

use App\Domain\Role;

final class Route
{
    /**
     * @param array{0: class-string, 1: string} $handler
     * @param list<Role>|null $roles
     */
    public function __construct(
        public readonly string $method,
        public readonly string $pattern,
        public readonly string $regex,
        public readonly array $handler,
        public readonly bool $auth,
        public readonly ?array $roles,
    ) {
    }

    public function allows(Role $role): bool
    {
        return $this->roles === null || in_array($role, $this->roles, true);
    }
}

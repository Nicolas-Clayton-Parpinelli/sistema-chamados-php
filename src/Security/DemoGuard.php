<?php

declare(strict_types=1);

namespace App\Security;

use App\Database\Database;
use App\Domain\Role;

/**
 * Proteções do modo demonstração: as contas exibidas na tela de login (e as empresas delas)
 * não podem ser alteradas, desativadas nem bloqueadas por erro de senha vindo de outra pessoa.
 * Fora do modo demonstração, nada aqui tem efeito.
 */
final class DemoGuard
{
    /** @var list<int>|null */
    private ?array $companyIds = null;

    /**
     * @param list<string> $protectedEmails
     */
    public function __construct(
        private readonly Database $db,
        private readonly bool $enabled,
        private readonly array $protectedEmails,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function protectsEmail(string $email): bool
    {
        return $this->enabled && in_array(mb_strtolower(trim($email)), $this->protectedEmails, true);
    }

    public function protectsCompany(int $companyId): bool
    {
        if (!$this->enabled) {
            return false;
        }
        if ($this->companyIds === null) {
            $rows = $this->db->fetchAll(
                'SELECT DISTINCT company_id FROM users WHERE role = ? AND lower(email) = ANY (?::text[])',
                [Role::Client->value, '{' . implode(',', array_map(static fn (string $e): string => '"' . addcslashes($e, '"\\') . '"', $this->protectedEmails)) . '}'],
            );
            $this->companyIds = array_map(static fn (array $r): int => (int) $r['company_id'], $rows);
        }

        return in_array($companyId, $this->companyIds, true);
    }
}

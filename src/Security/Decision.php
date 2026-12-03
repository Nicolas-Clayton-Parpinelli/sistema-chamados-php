<?php

declare(strict_types=1);

namespace App\Security;

use App\Exception\AuthorizationException;
use App\Exception\BusinessRuleException;

/**
 * Resposta da Policy para uma ação. Separa os dois motivos de recusa, que têm tratamentos diferentes:
 * - forbid: o perfil não pode fazer isso (403, registrado na auditoria);
 * - invalid: o perfil pode, mas a situação atual não permite (422, com a explicação para o usuário).
 * As telas usam só $allowed para decidir quais botões mostrar.
 */
final class Decision
{
    private function __construct(
        public readonly bool $allowed,
        public readonly string $reason,
        private readonly bool $forbidden,
    ) {
    }

    public static function allow(): self
    {
        return new self(true, '', false);
    }

    public static function forbid(string $reason = 'Você não tem permissão para esta ação.'): self
    {
        return new self(false, $reason, true);
    }

    public static function invalid(string $reason): self
    {
        return new self(false, $reason, false);
    }

    public static function when(bool $condition, string $invalidReason): self
    {
        return $condition ? self::allow() : self::invalid($invalidReason);
    }

    /** Encadeia: se esta já recusou, mantém a recusa; senão, vale a próxima. */
    public function then(callable $next): self
    {
        return $this->allowed ? $next() : $this;
    }

    public function authorize(): void
    {
        if ($this->allowed) {
            return;
        }
        throw $this->forbidden ? new AuthorizationException($this->reason) : new BusinessRuleException($this->reason);
    }
}

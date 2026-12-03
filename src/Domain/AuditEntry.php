<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Linha da auditoria para a tela. Ação que a versão atual não conhece (registro antigo) fica com
 * $action nulo e aparece pelo código gravado, nunca como outra ação.
 */
final class AuditEntry
{
    public function __construct(
        public readonly int $id,
        public readonly ?AuditAction $action,
        public readonly string $actionCode,
        public readonly ?string $details,
        public readonly ?string $ip,
        public readonly ?string $userName,
        public readonly string $createdAt,
    ) {
    }

    public function label(): string
    {
        return $this->action?->label() ?? $this->actionCode;
    }

    public function tone(): string
    {
        return $this->action?->tone() ?? 'neutral';
    }
}

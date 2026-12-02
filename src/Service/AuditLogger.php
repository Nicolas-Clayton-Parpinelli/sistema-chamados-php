<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\AuditAction;
use App\Repository\AuditLogRepository;

/**
 * Registra eventos de segurança e de administração com IP e navegador da requisição atual.
 */
final class AuditLogger
{
    private ?string $ip = null;
    private ?string $userAgent = null;

    public function __construct(private readonly AuditLogRepository $logs)
    {
    }

    public function setContext(?string $ip, ?string $userAgent): void
    {
        $this->ip = $ip;
        $this->userAgent = $userAgent;
    }

    public function log(?int $userId, AuditAction $action, ?string $details = null): void
    {
        $this->logs->record($userId, $action, $details, $this->ip, $this->userAgent);
    }
}

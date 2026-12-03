<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\AuditAction;
use App\Repository\AuditLogRepository;
use App\Support\Clock;

/**
 * Registra eventos de segurança e de administração com IP e navegador da requisição atual.
 */
final class AuditLogger
{
    private ?string $ip = null;
    private ?string $userAgent = null;

    private const THROTTLE_MINUTES = 10;

    public function __construct(
        private readonly AuditLogRepository $logs,
        private readonly Clock $clock,
    ) {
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

    /**
     * Para eventos que qualquer visitante consegue provocar (CSRF inválido, acesso negado):
     * no máximo um registro por ação e IP a cada THROTTLE_MINUTES, para a auditoria não virar lixo.
     */
    public function logThrottled(?int $userId, AuditAction $action, ?string $details = null): void
    {
        $since = $this->clock->sql($this->clock->now()->modify('-' . self::THROTTLE_MINUTES . ' minutes'));
        if ($this->ip !== null && $this->logs->recentFromIp($action, $this->ip, $since)) {
            return;
        }
        $this->log($userId, $action, $details);
    }
}

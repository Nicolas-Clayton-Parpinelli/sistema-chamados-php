<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\AuditAction;
use App\Repository\AuditLogRepository;
use App\Support\Clock;
use App\Support\IpRange;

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
     * Para eventos que qualquer um consegue repetir à vontade (CSRF inválido, acesso negado): no
     * máximo um registro a cada THROTTLE_MINUTES por ação e por pessoa logada; para visitantes
     * anônimos, por ação e rede (IPv4 inteiro ou o /64 do IPv6). Assim a auditoria não vira lixo e,
     * numa empresa atrás de um mesmo IP, o 403 de um usuário não esconde o de outro.
     */
    public function logThrottled(?int $userId, AuditAction $action, ?string $details = null): void
    {
        $since = $this->clock->sql($this->clock->now()->modify('-' . self::THROTTLE_MINUTES . ' minutes'));
        $recent = $userId !== null
            ? $this->logs->recentFromUser($action, $userId, $since)
            : $this->ip !== null && $this->logs->recentFromNetwork($action, IpRange::network($this->ip), $since);
        if ($recent) {
            return;
        }
        $this->log($userId, $action, $details);
    }
}

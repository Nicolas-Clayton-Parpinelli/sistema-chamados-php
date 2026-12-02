<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\Database;
use App\Domain\NotificationType;
use App\Domain\TicketEventType;
use App\Domain\WorkOrder;
use App\Repository\AuditLogRepository;
use App\Repository\MetaRepository;
use App\Repository\NotificationRepository;
use App\Repository\TicketEventRepository;
use App\Repository\WorkOrderRepository;
use App\Security\DatabaseSessionHandler;
use App\Security\LoginThrottle;
use App\Support\Clock;

/**
 * Rotinas periódicas: escalonamento de OS paradas, alerta de prazo estourado e limpeza.
 * Roda pelo comando `php bin/console maintenance:run` (cron) e também depois da resposta das
 * requisições, no máximo a cada 5 minutos (útil em hospedagem sem cron).
 *
 * Cada alerta é marcado com um UPDATE condicional (markEscalated/markOverdueNotified): se duas
 * execuções rodarem juntas, só a que conseguiu marcar cria evento e notificações.
 */
final class MaintenanceService
{
    public const ESCALATION_MINUTES = 30;
    public const INTERVAL_MINUTES = 5;
    private const KEY = 'maintenance.last_run';

    public function __construct(
        private readonly Database $db,
        private readonly WorkOrderRepository $workOrders,
        private readonly TicketEventRepository $events,
        private readonly NotificationService $notifier,
        private readonly NotificationRepository $notifications,
        private readonly AuditLogRepository $auditLogs,
        private readonly LoginThrottle $throttle,
        private readonly DatabaseSessionHandler $sessions,
        private readonly MetaRepository $meta,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Executa só se a última execução tiver mais de INTERVAL_MINUTES (reserva atômica).
     */
    public function runIfDue(): bool
    {
        if (!$this->meta->claim(self::KEY, self::INTERVAL_MINUTES)) {
            return false;
        }
        $this->run();

        return true;
    }

    /**
     * @return array{escalated: int, overdue: int, cleaned: int}
     */
    public function run(): array
    {
        $now = $this->clock->now();

        return [
            'escalated' => $this->escalateUnclaimed(),
            'overdue' => $this->notifyOverdue(),
            'cleaned' => $this->notifications->deleteReadOlderThan($this->clock->sql($now->modify('-90 days')))
                + $this->auditLogs->deleteOlderThan($this->clock->sql($now->modify('-365 days')))
                + $this->throttle->purgeExpired()
                + $this->sessions->gc(0),
        ];
    }

    /** OS sem técnico há mais de 30 minutos: avisa atendentes e administradores (uma vez por OS). */
    private function escalateUnclaimed(): int
    {
        $threshold = $this->clock->sql($this->clock->now()->modify('-' . self::ESCALATION_MINUTES . ' minutes'));
        $count = 0;
        foreach ($this->workOrders->unclaimedSince($threshold) as $row) {
            $count += (int) $this->db->transaction(function () use ($row): bool {
                if (!$this->workOrders->markEscalated($row['id'])) {
                    return false;
                }
                $code = WorkOrder::formatCode($row['id']);
                $this->events->record(
                    $row['ticket_id'],
                    TicketEventType::WorkOrderEscalated,
                    sprintf('%s sem técnico há mais de %d minutos', $code, self::ESCALATION_MINUTES),
                    workOrderId: $row['id'],
                );
                $this->notifier->notifyStaff(
                    $row['ticket_id'],
                    NotificationType::WorkOrderEscalated,
                    sprintf('%s está sem técnico há mais de %d minutos.', $code, self::ESCALATION_MINUTES),
                );

                return true;
            });
        }

        return $count;
    }

    /** Prazo estourado: avisa a equipe atual da OS e o atendente responsável (uma vez por OS). */
    private function notifyOverdue(): int
    {
        $count = 0;
        foreach ($this->workOrders->overdueNotNotified() as $row) {
            $count += (int) $this->db->transaction(function () use ($row): bool {
                if (!$this->workOrders->markOverdueNotified($row['id'])) {
                    return false;
                }
                $code = WorkOrder::formatCode($row['id']);
                $this->events->record($row['ticket_id'], TicketEventType::WorkOrderOverdue, "{$code} ultrapassou o prazo", workOrderId: $row['id']);
                $this->notifier->notify($row['recipients'], $row['ticket_id'], NotificationType::WorkOrderOverdue, "{$code} está atrasada: o prazo terminou.");

                return true;
            });
        }

        return $count;
    }
}

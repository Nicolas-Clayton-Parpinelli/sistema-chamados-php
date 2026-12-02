<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\Database;
use App\Repository\AuditLogRepository;
use App\Repository\MetaRepository;
use App\Repository\NotificationRepository;
use App\Repository\TicketEventRepository;
use App\Repository\WorkOrderRepository;
use App\Security\LoginThrottle;
use App\Support\Clock;

/**
 * Rotinas periódicas: escalonamento de OS paradas, alerta de prazo estourado e limpeza.
 * Roda pelo comando `php bin/console maintenance:run` (cron) e também de forma automática,
 * no máximo a cada 5 minutos, durante as requisições (útil em hospedagem sem cron).
 */
class MaintenanceService
{
    public const ESCALATION_MINUTES = 30;

    public function __construct(
        private readonly Database $db,
        private readonly WorkOrderRepository $workOrders,
        private readonly TicketEventRepository $events,
        private readonly NotificationService $notifier,
        private readonly NotificationRepository $notifications,
        private readonly AuditLogRepository $auditLogs,
        private readonly LoginThrottle $throttle,
        private readonly MetaRepository $meta,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Executa somente se a última execução tiver sido há mais de $intervalMinutes.
     */
    public function runIfDue(int $intervalMinutes = 5): bool
    {
        $now = $this->clock->now();
        $claimed = $this->meta->claimIfOlderThan(
            'maintenance.last_run',
            $this->clock->sql($now),
            $this->clock->sql($now->modify("-{$intervalMinutes} minutes")),
        );
        if ($claimed) {
            $this->run();
        }

        return $claimed;
    }

    /**
     * @return array{escalated: int, overdue: int, cleaned: int}
     */
    public function run(): array
    {
        $now = $this->clock->now();
        $nowSql = $this->clock->sql($now);

        // 1) OS sem técnico há mais de 30 minutos: avisa atendentes e administradores (uma vez).
        $escalated = 0;
        $threshold = $this->clock->sql($now->modify('-' . self::ESCALATION_MINUTES . ' minutes'));
        foreach ($this->workOrders->unclaimedSince($threshold) as $row) {
            $id = (int) $row['id'];
            $ticketId = (int) $row['ticket_id'];
            $this->db->transaction(function () use ($id, $ticketId, $nowSql): void {
                $this->workOrders->markEscalated($id, $nowSql);
                $this->events->record($ticketId, null, 'WO_ESCALATED', sprintf('OS-%05d sem técnico há mais de %d minutos', $id, self::ESCALATION_MINUTES), null, null, $id);
            });
            $this->notifier->notifyStaff($ticketId, 'work_order_escalated', sprintf('OS-%05d está sem técnico há mais de %d minutos.', $id, self::ESCALATION_MINUTES));
            $escalated++;
        }

        // 2) Prazo estourado: avisa a equipe da OS, o atendente responsável e os administradores (uma vez).
        $overdue = 0;
        foreach ($this->workOrders->overdueNotNotified($nowSql) as $row) {
            $id = (int) $row['id'];
            $ticketId = (int) $row['ticket_id'];
            $this->db->transaction(function () use ($id, $ticketId, $nowSql): void {
                $this->workOrders->markOverdueNotified($id, $nowSql);
                $this->events->record($ticketId, null, 'WO_OVERDUE', sprintf('OS-%05d ultrapassou o prazo', $id), null, null, $id);
            });
            $message = sprintf('OS-%05d está atrasada: o prazo terminou.', $id);
            $assigned = isset($row['assigned_to']) ? (int) $row['assigned_to'] : null;
            $this->notifier->notify([...$this->workOrders->memberIds($id), $assigned], $ticketId, 'work_order_overdue', $message);
            $overdue++;
        }

        // 3) Limpeza: notificações lidas com mais de 90 dias, auditoria com mais de 1 ano, travas expiradas.
        $cleaned = $this->notifications->deleteReadOlderThan($this->clock->sql($now->modify('-90 days')))
            + $this->auditLogs->deleteOlderThan($this->clock->sql($now->modify('-365 days')))
            + $this->throttle->purgeExpired();

        return ['escalated' => $escalated, 'overdue' => $overdue, 'cleaned' => $cleaned];
    }
}

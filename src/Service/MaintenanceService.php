<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\Database;
use App\Domain\Limits;
use App\Domain\NotificationType;
use App\Domain\TicketEventType;
use App\Domain\TicketStatus;
use App\Domain\WorkOrder;
use App\Exception\NotFoundException;
use App\Repository\AuditLogRepository;
use App\Repository\MetaRepository;
use App\Repository\NotificationRepository;
use App\Repository\TicketEventRepository;
use App\Repository\TicketRepository;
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
    private const AUTO_CLOSE_BATCH = 25;
    /** Limpeza em lotes: um período sem rodar não vira um DELETE enorme preso no statement_timeout. */
    private const CLEANUP_BATCH = 5000;

    public function __construct(
        private readonly Database $db,
        private readonly WorkOrderRepository $workOrders,
        private readonly TicketRepository $tickets,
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
     * @return array{escalated: int, overdue: int, auto_closed: int, cleaned: int}
     */
    public function run(): array
    {
        $now = $this->clock->now();

        return [
            'escalated' => $this->escalateUnclaimed(),
            'overdue' => $this->notifyOverdue(),
            'auto_closed' => $this->autoCloseResolved(),
            'cleaned' => $this->notifications->deleteExpired(
                $this->clock->sql($now->modify('-' . Limits::READ_NOTIFICATIONS_RETENTION_DAYS . ' days')),
                $this->clock->sql($now->modify('-' . Limits::NOTIFICATIONS_RETENTION_DAYS . ' days')),
                self::CLEANUP_BATCH,
            )
                + $this->auditLogs->deleteOlderThan($this->clock->sql($now->modify('-' . Limits::AUDIT_RETENTION_DAYS . ' days')), self::CLEANUP_BATCH)
                + $this->throttle->purgeExpired()
                + $this->sessions->gc(0),
        ];
    }

    /**
     * Chamado resolvido sem resposta do cliente por AUTO_CLOSE_DAYS dias é encerrado automaticamente.
     * Assim a janela de reabertura passa a contar sempre, e os indicadores não ficam presos em "resolvido".
     */
    private function autoCloseResolved(): int
    {
        $threshold = $this->clock->sql($this->clock->now()->modify('-' . Limits::AUTO_CLOSE_DAYS . ' days'));
        $count = 0;
        // Lote pequeno: a rotina roda a cada 5 minutos depois de uma requisição, então nunca segura
        // um processo do servidor por muito tempo; o que sobrar fica para a próxima rodada.
        foreach ($this->tickets->resolvedBefore($threshold, self::AUTO_CLOSE_BATCH) as $ticketId) {
            $count += (int) $this->db->transaction(function () use ($ticketId): bool {
                if ($this->tickets->lock($ticketId) !== TicketStatus::Resolved) {
                    return false;
                }
                $ticket = $this->tickets->find($ticketId) ?? throw new NotFoundException();
                $this->tickets->transition($ticket->id, TicketStatus::Resolved, TicketStatus::Closed, ['closed_at' => $this->clock->sql()]);
                $this->events->record(
                    $ticket->id,
                    TicketEventType::AutoClosed,
                    'Encerrado automaticamente: ' . Limits::AUTO_CLOSE_DAYS . ' dias sem resposta do cliente depois da solução ou da última mensagem dele',
                    from: TicketStatus::Resolved,
                    to: TicketStatus::Closed,
                );
                $this->notifier->notifyCompany(
                    $ticket->companyId,
                    $ticket->id,
                    NotificationType::TicketAutoClosed,
                    "O chamado {$ticket->code()} foi encerrado automaticamente. Se o problema voltar, você pode reabri-lo em até " . Limits::REOPEN_WINDOW_DAYS . ' dias.',
                );

                return true;
            });
        }

        return $count;
    }

    /** OS disponível há mais de 30 minutos sem técnico: avisa atendentes e administradores (uma vez a cada entrada na fila). */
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

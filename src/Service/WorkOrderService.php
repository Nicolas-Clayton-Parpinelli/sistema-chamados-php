<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\Database;
use App\Domain\DepartureOutcome;
use App\Domain\Limits;
use App\Domain\NotificationType;
use App\Domain\Role;
use App\Domain\TechnicianRole;
use App\Domain\Ticket;
use App\Domain\TicketEventType;
use App\Domain\TicketStatus;
use App\Domain\User;
use App\Domain\WorkOrder;
use App\Domain\WorkOrderMember;
use App\Domain\WorkOrderStatus;
use App\Exception\AuthorizationException;
use App\Exception\BusinessRuleException;
use App\Exception\NotFoundException;
use App\Repository\TicketEventRepository;
use App\Repository\TicketRepository;
use App\Repository\UserRepository;
use App\Repository\WorkOrderRepository;
use App\Security\Policy;
use App\Support\Clock;
use App\Support\Validator;

/**
 * Ciclo de vida da ordem de serviço: criação, aceite (o primeiro técnico vira o principal),
 * equipe com apoio, saída de técnicos, conclusão por partes e cancelamento.
 *
 * Toda operação trava primeiro o chamado e depois a OS. Como o chamado é sempre o primeiro,
 * duas ações simultâneas nunca esperam uma pela outra em ordem cruzada (sem deadlock).
 */
final class WorkOrderService
{
    public const MAX_TECHNICIANS = 5;

    public function __construct(
        private readonly Database $db,
        private readonly WorkOrderRepository $workOrders,
        private readonly TicketRepository $tickets,
        private readonly UserRepository $users,
        private readonly TicketEventRepository $events,
        private readonly NotificationService $notifier,
        private readonly Policy $policy,
        private readonly Clock $clock,
    ) {
    }

    public function get(User $viewer, int $id): WorkOrder
    {
        $workOrder = $this->workOrders->find($id);
        if ($workOrder === null || !$this->policy->viewWorkOrder($viewer, $workOrder)) {
            throw new NotFoundException('Ordem de serviço não encontrada.');
        }

        return $workOrder;
    }

    public function create(User $actor, int $ticketId, ?string $notes): int
    {
        $v = new Validator(['notes' => (string) $notes]);
        $v->field('notes', 'as orientações')->length(0, Limits::NOTES_MAX);
        $v->assertValid();
        $notes = $v->nullable('notes');

        return $this->db->transaction(function () use ($actor, $ticketId, $notes): int {
            $this->tickets->lock($ticketId) ?? throw new NotFoundException('Chamado não encontrado.');
            $ticket = $this->tickets->find($ticketId) ?? throw new NotFoundException('Chamado não encontrado.');
            if (!$this->policy->createWorkOrder($actor, $ticket)) {
                throw new BusinessRuleException('A OS só pode ser criada para um chamado em triagem e sem OS ativa.');
            }

            $deadline = $ticket->priority->deadlineFrom($this->clock->now());
            $id = $this->workOrders->create($ticket->id, $actor->id, $ticket->priority, $this->clock->sql($deadline), $notes);
            $this->tickets->transition($ticket->id, $ticket->status, TicketStatus::AwaitingTechnician);
            $code = WorkOrder::formatCode($id);
            $this->events->record(
                $ticket->id,
                TicketEventType::WorkOrderCreated,
                sprintf('%s criada (prazo de %dh pela prioridade %s)', $code, $ticket->priority->slaHours(), mb_strtolower($ticket->priority->label())),
                actorId: $actor->id,
                from: $ticket->status,
                to: TicketStatus::AwaitingTechnician,
                workOrderId: $id,
            );

            $this->notifier->notifyTechnicians($ticket->id, NotificationType::WorkOrderAvailable, "Nova {$code} disponível: {$ticket->title} ({$ticket->companyName}).");
            $this->notifier->notifyCompany($ticket->companyId, $ticket->id, NotificationType::WorkOrderCreated, "Seu chamado {$ticket->code()} foi encaminhado para a equipe técnica.");

            return $id;
        });
    }

    /**
     * Aceite com trava de linha: se dois técnicos clicarem juntos, o segundo recebe um aviso claro.
     */
    public function accept(User $actor, int $workOrderId): void
    {
        $this->inLockedWorkOrder($workOrderId, function (Ticket $ticket, WorkOrder $workOrder) use ($actor): void {
            if (!$this->policy->acceptWorkOrder($actor, $workOrder)) {
                throw $actor->role === Role::Technician
                    ? new BusinessRuleException('Esta OS já foi aceita por outro técnico.')
                    : new AuthorizationException('Apenas técnicos podem aceitar ordens de serviço.');
            }

            $this->workOrders->addMember($workOrder->id, $actor->id, TechnicianRole::Primary);
            $this->workOrders->transition($workOrder->id, WorkOrderStatus::Available, WorkOrderStatus::InProgress, ['accepted_at' => $this->clock->sql()]);
            $this->tickets->transition($ticket->id, $ticket->status, TicketStatus::InProgress);
            $this->events->record(
                $ticket->id,
                TicketEventType::WorkOrderAccepted,
                "{$actor->name} aceitou a {$workOrder->code()} e é o técnico principal",
                actorId: $actor->id,
                from: $ticket->status,
                to: TicketStatus::InProgress,
                workOrderId: $workOrder->id,
            );

            $this->notifier->notifyCompany($ticket->companyId, $ticket->id, NotificationType::WorkOrderAccepted, "O técnico {$actor->name} vai atender o chamado {$ticket->code()}.");
            $this->notifier->notify([$ticket->assignedTo], $ticket->id, NotificationType::WorkOrderAccepted, "{$workOrder->code()} aceita por {$actor->name}.");
        });
    }

    public function addTechnician(User $actor, int $workOrderId, int $technicianId): void
    {
        $this->inLockedWorkOrder($workOrderId, function (Ticket $ticket, WorkOrder $workOrder) use ($actor, $technicianId): void {
            if (!$this->policy->addTechnician($actor, $workOrder)) {
                throw new AuthorizationException('Só o técnico principal ou a equipe de atendimento podem chamar apoio.');
            }
            $technician = $this->users->find($technicianId);
            if ($technician === null || $technician->role !== Role::Technician || !$technician->isActive) {
                throw new BusinessRuleException('Selecione um técnico ativo.');
            }
            if ($workOrder->member($technicianId) !== null) {
                throw new BusinessRuleException("{$technician->name} já está nesta OS.");
            }
            if (count($workOrder->currentTeam()) >= self::MAX_TECHNICIANS) {
                throw new BusinessRuleException('Limite de ' . self::MAX_TECHNICIANS . ' técnicos por OS atingido.');
            }

            $this->workOrders->addMember($workOrder->id, $technicianId, TechnicianRole::Support);
            $this->events->record(
                $ticket->id,
                TicketEventType::TechnicianAdded,
                "{$technician->name} entrou como apoio",
                actorId: $actor->id,
                workOrderId: $workOrder->id,
            );
            $this->notifier->notify(
                [$technicianId],
                $ticket->id,
                NotificationType::TechnicianAdded,
                "Você foi chamado como apoio na {$workOrder->code()}: {$workOrder->ticketTitle}.",
            );
        });
    }

    public function removeTechnician(User $actor, int $workOrderId, int $technicianId, string $reason): DepartureOutcome
    {
        $reason = Validator::text($reason, 'o motivo da remoção', Limits::REASON_MIN);

        return $this->inLockedWorkOrder($workOrderId, function (Ticket $ticket, WorkOrder $workOrder) use ($actor, $technicianId, $reason): DepartureOutcome {
            if (!$this->policy->removeTechnician($actor, $workOrder)) {
                throw new AuthorizationException('Só a equipe de atendimento pode remover técnicos.');
            }
            $outcome = $this->departure($actor, $ticket, $workOrder, $technicianId, $reason, TicketEventType::TechnicianRemoved, "removido(a) por {$actor->name}");
            $this->notifier->notify(
                [$technicianId],
                $ticket->id,
                NotificationType::TechnicianRemoved,
                "Você foi removido da {$workOrder->code()}. Motivo: {$reason}",
            );

            return $outcome;
        });
    }

    /**
     * Técnico sai da OS no meio do atendimento (ex.: urgência pessoal) e o atendente é avisado.
     */
    public function leave(User $actor, int $workOrderId, string $reason): DepartureOutcome
    {
        $reason = Validator::text($reason, 'o motivo da saída', Limits::REASON_MIN);

        return $this->inLockedWorkOrder($workOrderId, function (Ticket $ticket, WorkOrder $workOrder) use ($actor, $reason): DepartureOutcome {
            if (!$this->policy->leaveWorkOrder($actor, $workOrder)) {
                throw new BusinessRuleException('Você não tem uma parte pendente nesta OS.');
            }
            $outcome = $this->departure($actor, $ticket, $workOrder, $actor->id, $reason, TicketEventType::TechnicianLeft, 'saiu da OS');
            $this->notifier->notifyOwnerOrStaff(
                $ticket->assignedTo,
                $ticket->id,
                NotificationType::TechnicianLeft,
                "{$actor->name} saiu da {$workOrder->code()}. Motivo: {$reason}",
            );

            return $outcome;
        });
    }

    /**
     * Cada técnico conclui a própria parte com um relatório. Quando o último conclui, a OS fecha
     * e o chamado fica resolvido com os relatórios como solução. Fora do prazo, o relatório precisa
     * justificar o atraso (texto mais longo).
     *
     * @return bool true se esta conclusão finalizou a OS
     */
    public function completePart(User $actor, int $workOrderId, string $notes): bool
    {
        return $this->inLockedWorkOrder($workOrderId, function (Ticket $ticket, WorkOrder $workOrder) use ($actor, $notes): bool {
            if (!$this->policy->completeWorkOrderPart($actor, $workOrder)) {
                throw new BusinessRuleException('Você não tem uma parte pendente nesta OS.');
            }
            $overdue = $workOrder->isOverdue($this->clock->now());
            $notes = $overdue
                ? Validator::text($notes, 'a justificativa do atraso', Limits::OVERDUE_JUSTIFICATION_MIN, Limits::TEXT_MAX, 'notes')
                : Validator::text($notes, 'o relatório do atendimento', Limits::WORK_REPORT_MIN, Limits::TEXT_MAX, 'notes');

            $this->workOrders->completeMember($workOrder->id, $actor->id, $notes);
            $this->events->record(
                $ticket->id,
                TicketEventType::TechnicianCompleted,
                ($overdue ? 'Parte concluída fora do prazo: ' : 'Parte concluída: ') . $notes,
                actorId: $actor->id,
                workOrderId: $workOrder->id,
            );

            $progress = $this->workOrders->memberProgress($workOrder->id);
            if ($progress['completed'] < $progress['total']) {
                $this->notifier->notify(
                    $this->workOrders->currentMemberIds($workOrder->id),
                    $ticket->id,
                    NotificationType::WorkOrderProgress,
                    "{$actor->name} concluiu a parte dele na {$workOrder->code()} ({$progress['completed']} de {$progress['total']}).",
                    $actor->id,
                );

                return false;
            }

            $this->finish($actor, $ticket, $workOrder);

            return true;
        });
    }

    public function cancel(User $actor, int $workOrderId, string $reason): void
    {
        $reason = Validator::text($reason, 'o motivo do cancelamento', Limits::REASON_MIN);

        $this->inLockedWorkOrder($workOrderId, function (Ticket $ticket, WorkOrder $workOrder) use ($actor, $reason): void {
            if (!$this->policy->cancelWorkOrder($actor, $workOrder)) {
                throw new BusinessRuleException('Esta OS não pode mais ser cancelada.');
            }
            $team = $this->workOrders->currentMemberIds($workOrder->id);
            $this->workOrders->transition($workOrder->id, $workOrder->status, WorkOrderStatus::Cancelled, [
                'cancelled_at' => $this->clock->sql(),
                'cancel_reason' => $reason,
            ]);
            // O chamado volta para a triagem: o atendente decide se cria outra OS ou resolve de outro jeito.
            $this->tickets->transition($ticket->id, $ticket->status, TicketStatus::Assumed);
            $this->events->record(
                $ticket->id,
                TicketEventType::WorkOrderCancelled,
                "{$workOrder->code()} cancelada: {$reason}",
                actorId: $actor->id,
                from: $ticket->status,
                to: TicketStatus::Assumed,
                workOrderId: $workOrder->id,
            );
            $this->notifier->notify($team, $ticket->id, NotificationType::WorkOrderCancelled, "A {$workOrder->code()} foi cancelada. Motivo: {$reason}", $actor->id);
        });
    }

    /**
     * Abre a transação com a ordem de travas do sistema (chamado → OS), relê os dois já travados,
     * confere se o usuário pode ver a OS e entrega ao caso de uso.
     *
     * @template T
     * @param callable(Ticket, WorkOrder): T $action
     * @return T
     */
    private function inLockedWorkOrder(int $workOrderId, callable $action): mixed
    {
        // ticket_id nunca muda, então pode ser lido antes de travar.
        $ticketId = $this->workOrders->ticketIdOf($workOrderId) ?? throw new NotFoundException('Ordem de serviço não encontrada.');

        return $this->db->transaction(function () use ($ticketId, $workOrderId, $action): mixed {
            $this->tickets->lock($ticketId);
            $this->workOrders->lock($workOrderId);
            $ticket = $this->tickets->find($ticketId) ?? throw new NotFoundException('Chamado não encontrado.');
            $workOrder = $this->workOrders->find($workOrderId) ?? throw new NotFoundException('Ordem de serviço não encontrada.');

            return $action($ticket, $workOrder);
        });
    }

    /**
     * Saída de um técnico (removido ou por conta própria), com as regras de continuidade:
     * - a linha do técnico fica no histórico com o motivo (status "saiu");
     * - se era o principal, o apoio mais antigo é promovido;
     * - se ninguém sobrou, a OS volta a ficar disponível para todos os técnicos;
     * - se todos os que ficaram já concluíram, a OS é finalizada.
     */
    private function departure(
        User $actor,
        Ticket $ticket,
        WorkOrder $workOrder,
        int $technicianId,
        string $reason,
        TicketEventType $eventType,
        string $verb,
    ): DepartureOutcome {
        if ($workOrder->status !== WorkOrderStatus::InProgress) {
            throw new BusinessRuleException('A equipe só pode ser alterada com a OS em andamento.');
        }
        $member = $workOrder->member($technicianId) ?? throw new BusinessRuleException('Este técnico não está na OS.');
        if ($member->isCompleted()) {
            throw new BusinessRuleException('Este técnico já concluiu a parte dele e não pode sair.');
        }

        $this->workOrders->markLeft($workOrder->id, $technicianId, $reason);
        $this->events->record($ticket->id, $eventType, "{$member->name} {$verb}: {$reason}", actorId: $actor->id, workOrderId: $workOrder->id);

        $remaining = array_values(array_filter(
            $workOrder->currentTeam(),
            static fn (WorkOrderMember $m): bool => $m->technicianId !== $technicianId,
        ));

        if ($remaining === []) {
            $this->workOrders->transition($workOrder->id, WorkOrderStatus::InProgress, WorkOrderStatus::Available, ['accepted_at' => null]);
            $this->workOrders->resetEscalation($workOrder->id);
            $this->tickets->transition($ticket->id, $ticket->status, TicketStatus::AwaitingTechnician);
            $this->events->record(
                $ticket->id,
                TicketEventType::WorkOrderReleased,
                "{$workOrder->code()} voltou a ficar disponível para os técnicos",
                from: $ticket->status,
                to: TicketStatus::AwaitingTechnician,
                workOrderId: $workOrder->id,
            );
            $this->notifier->notifyTechnicians(
                $ticket->id,
                NotificationType::WorkOrderAvailable,
                "{$workOrder->code()} voltou a ficar disponível: {$workOrder->ticketTitle}.",
                $technicianId,
            );

            return DepartureOutcome::ReturnedToQueue;
        }

        if ($member->isPrimary()) {
            $promoted = $this->workOrders->promoteOldestSupport($workOrder->id);
            if ($promoted !== null) {
                $name = $this->users->find($promoted)?->name ?? 'Técnico';
                $this->events->record($ticket->id, TicketEventType::TechnicianPromoted, "{$name} passou a ser o técnico principal", workOrderId: $workOrder->id);
                $this->notifier->notify([$promoted], $ticket->id, NotificationType::TechnicianPromoted, "Você agora é o técnico principal da {$workOrder->code()}.");
            }
        }

        $stillWorking = array_filter($remaining, static fn (WorkOrderMember $m): bool => !$m->isCompleted());
        if ($stillWorking === []) {
            $this->finish($actor, $ticket, $workOrder);

            return DepartureOutcome::Finished;
        }

        return DepartureOutcome::Continues;
    }

    /** Todos os técnicos concluíram: fecha a OS e marca o chamado como resolvido. */
    private function finish(User $actor, Ticket $ticket, WorkOrder $workOrder): void
    {
        $now = $this->clock->sql();
        $this->workOrders->transition($workOrder->id, WorkOrderStatus::InProgress, WorkOrderStatus::Completed, ['completed_at' => $now]);
        $this->tickets->transition($ticket->id, $ticket->status, TicketStatus::Resolved, [
            'resolved_at' => $now,
            'resolution' => $this->workOrders->completionSummary($workOrder->id),
        ]);
        $this->events->record(
            $ticket->id,
            TicketEventType::WorkOrderCompleted,
            "{$workOrder->code()} concluída por toda a equipe",
            actorId: $actor->id,
            from: $ticket->status,
            to: TicketStatus::Resolved,
            workOrderId: $workOrder->id,
        );

        $this->notifier->notifyCompany(
            $ticket->companyId,
            $ticket->id,
            NotificationType::TicketResolved,
            "O atendimento do chamado {$ticket->code()} foi concluído. Confira e confirme o encerramento.",
        );
        $this->notifier->notify([$ticket->assignedTo], $ticket->id, NotificationType::WorkOrderCompleted, "{$workOrder->code()} concluída.");
    }
}

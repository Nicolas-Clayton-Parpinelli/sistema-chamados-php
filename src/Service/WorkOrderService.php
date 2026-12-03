<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\Database;
use App\Domain\DepartureOutcome;
use App\Domain\Limits;
use App\Domain\MemberStatus;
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
 * Toda operação trava primeiro o chamado e depois a OS; a linha do usuário só é travada depois
 * (gatilhos de perfil, com FOR SHARE). Com a ordem fixa chamado → OS → usuário, duas ações
 * simultâneas não esperam uma pela outra em ordem cruzada; se o PostgreSQL ainda assim acusar um
 * impasse, Database::transaction() repete a transação.
 * Quem não pode ver a OS recebe 404 em qualquer ação, igual à leitura. A exceção é o aceite:
 * o técnico que perdeu a disputa recebe o motivo da Policy (outro aceitou, OS cancelada...).
 */
final class WorkOrderService
{
    public function __construct(
        private readonly Database $db,
        private readonly WorkOrderRepository $workOrders,
        private readonly TicketRepository $tickets,
        private readonly TicketAccess $access,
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
            $ticket = $this->access->lockVisible($actor, $ticketId);
            $this->policy->createWorkOrder($actor, $ticket)->authorize();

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
        $this->withLockedWorkOrder($workOrderId, function (Ticket $ticket, WorkOrder $workOrder) use ($actor): void {
            // Na disputa do aceite o técnico viu a OS disponível segundos antes e pode não vê-la mais
            // (outro aceitou, ou ela foi cancelada). Para técnicos, o motivo vem da Policy com a situação
            // real da OS; os outros perfis continuam recebendo 404 para o que não podem ver.
            if ($actor->role !== Role::Technician && !$this->policy->viewWorkOrder($actor, $workOrder)) {
                throw new NotFoundException('Ordem de serviço não encontrada.');
            }
            $this->policy->acceptWorkOrder($actor, $workOrder)->authorize();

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
            $this->notifier->notifyOwnerOrStaff($ticket->assignedTo, $ticket->id, NotificationType::WorkOrderAccepted, "{$workOrder->code()} aceita por {$actor->name}.");
        });
    }

    public function addTechnician(User $actor, int $workOrderId, int $technicianId): void
    {
        $this->inLockedWorkOrder($actor, $workOrderId, function (Ticket $ticket, WorkOrder $workOrder) use ($actor, $technicianId): void {
            $this->policy->addTechnician($actor, $workOrder)->authorize();
            $technician = $this->users->find($technicianId);
            if ($technician === null || $technician->role !== Role::Technician || !$technician->isActive) {
                throw new BusinessRuleException('Selecione um técnico ativo.');
            }
            if ($workOrder->member($technicianId) !== null) {
                throw new BusinessRuleException("{$technician->name} já está nesta OS.");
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

        return $this->inLockedWorkOrder($actor, $workOrderId, function (Ticket $ticket, WorkOrder $workOrder) use ($actor, $technicianId, $reason): DepartureOutcome {
            $this->policy->removeTechnician($actor, $workOrder)->authorize();

            return $this->remove($actor, $ticket, $workOrder, $technicianId, $reason);
        });
    }

    /**
     * Técnico sai da OS no meio do atendimento (ex.: urgência pessoal) e o atendente é avisado.
     */
    public function leave(User $actor, int $workOrderId, string $reason): DepartureOutcome
    {
        $reason = Validator::text($reason, 'o motivo da saída', Limits::REASON_MIN);

        return $this->inLockedWorkOrder($actor, $workOrderId, function (Ticket $ticket, WorkOrder $workOrder) use ($actor, $reason): DepartureOutcome {
            $this->policy->leaveWorkOrder($actor, $workOrder)->authorize();
            $outcome = $this->departure($actor, $ticket, $workOrder, $actor->id, $reason, TicketEventType::TechnicianLeft, 'saiu da OS');
            // "Aguardando decisão" já gerou o aviso próprio; nos outros casos o responsável sabe o que mudou.
            if ($outcome !== DepartureOutcome::AwaitingDecision) {
                $this->notifier->notifyOwnerOrStaff(
                    $ticket->assignedTo,
                    $ticket->id,
                    NotificationType::TechnicianLeft,
                    "{$actor->name} saiu da {$workOrder->code()} ({$reason}): " . $outcome->summary(),
                );
            }

            return $outcome;
        });
    }

    /**
     * Antes de desativar um técnico ou mudar o perfil dele: sai de todas as OS em andamento,
     * com as mesmas regras de continuidade de uma remoção (dentro da transação de quem chama).
     *
     * @return int de quantas OS ele saiu
     */
    public function releaseTechnician(User $actor, User $technician, string $reason): int
    {
        $released = 0;
        foreach ($this->workOrders->activeAssignmentsOf($technician->id) as $workOrderId) {
            $released += (int) $this->inLockedWorkOrder($actor, $workOrderId, function (Ticket $ticket, WorkOrder $workOrder) use ($actor, $technician, $reason): int {
                // Entre a lista e a trava ele pode ter concluído a parte dele ou a OS pode ter mudado.
                if ($workOrder->status !== WorkOrderStatus::InProgress || $workOrder->member($technician->id)?->status !== MemberStatus::Working) {
                    return 0;
                }
                $this->remove($actor, $ticket, $workOrder, $technician->id, $reason);

                return 1;
            });
        }

        return $released;
    }

    /**
     * Cada técnico conclui a própria parte com um relatório. Quando o último conclui, a OS fecha
     * e o chamado fica resolvido com os relatórios como solução. Fora do prazo, o relatório precisa
     * justificar o atraso (texto mais longo).
     *
     * @return bool true se esta conclusão finalizou a OS
     */
    /**
     * O técnico registra o que fez. Fora do prazo, o motivo do atraso é obrigatório e fica num campo
     * próprio (não misturado no relatório), para os relatórios separarem um do outro.
     */
    public function completePart(User $actor, int $workOrderId, string $notes, string $delayReason = ''): bool
    {
        return $this->inLockedWorkOrder($actor, $workOrderId, function (Ticket $ticket, WorkOrder $workOrder) use ($actor, $notes, $delayReason): bool {
            $this->policy->completeWorkOrderPart($actor, $workOrder)->authorize();
            $overdue = $workOrder->isOverdue($this->clock->now());
            $v = new Validator(['notes' => $notes, 'delay_reason' => $delayReason]);
            $v->field('notes', 'o relatório do atendimento')->required()->length(Limits::WORK_REPORT_MIN, Limits::TEXT_MAX);
            if ($overdue) {
                $v->field('delay_reason', 'o motivo do atraso')->required()->length(Limits::OVERDUE_JUSTIFICATION_MIN, Limits::TEXT_MAX);
            }
            $v->assertValid();
            $notes = trim($notes);
            $delayReason = $overdue ? trim($delayReason) : null;

            $this->workOrders->completeMember($workOrder->id, $actor->id, $notes, $delayReason);
            $this->events->record(
                $ticket->id,
                TicketEventType::TechnicianCompleted,
                $delayReason !== null ? "Parte concluída fora do prazo: {$notes} Motivo do atraso: {$delayReason}" : "Parte concluída: {$notes}",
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

    /**
     * Alguém saiu sem concluir e os que ficaram já terminaram: a equipe de atendimento conclui
     * a OS com uma justificativa (em vez de chamar um substituto).
     */
    public function finishByStaff(User $actor, int $workOrderId, string $justification): void
    {
        $justification = Validator::text($justification, 'a justificativa', Limits::OVERDUE_JUSTIFICATION_MIN, Limits::TEXT_MAX, 'justification');

        $this->inLockedWorkOrder($actor, $workOrderId, function (Ticket $ticket, WorkOrder $workOrder) use ($actor, $justification): void {
            $this->policy->finishWorkOrder($actor, $workOrder)->authorize();
            $this->events->record(
                $ticket->id,
                TicketEventType::TechnicianCompleted,
                "Concluída pela equipe de atendimento: {$justification}",
                actorId: $actor->id,
                workOrderId: $workOrder->id,
            );
            $this->finish($actor, $ticket, $workOrder, $justification);
        });
    }

    public function cancel(User $actor, int $workOrderId, string $reason): void
    {
        $reason = Validator::text($reason, 'o motivo do cancelamento', Limits::REASON_MIN);

        $this->inLockedWorkOrder($actor, $workOrderId, function (Ticket $ticket, WorkOrder $workOrder) use ($actor, $reason): void {
            $this->policy->cancelWorkOrder($actor, $workOrder)->authorize();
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
            $message = "A {$workOrder->code()} foi cancelada. Motivo: {$reason}";
            $this->notifier->notify([...$team, $ticket->assignedTo], $ticket->id, NotificationType::WorkOrderCancelled, $message, $actor->id);
            $this->notifier->notifyCompany(
                $ticket->companyId,
                $ticket->id,
                NotificationType::WorkOrderCancelled,
                "A visita técnica do chamado {$ticket->code()} foi cancelada. A equipe de atendimento segue com o seu chamado.",
            );
        });
    }

    /**
     * Abre a transação com a ordem de travas do sistema (chamado → OS), relê os dois já travados,
     * confere se o usuário pode ver a OS (404 se não puder) e entrega ao caso de uso.
     *
     * @template T
     * @param callable(Ticket, WorkOrder): T $action
     * @return T
     */
    private function inLockedWorkOrder(User $actor, int $workOrderId, callable $action): mixed
    {
        return $this->withLockedWorkOrder($workOrderId, function (Ticket $ticket, WorkOrder $workOrder) use ($actor, $action) {
            if (!$this->policy->viewWorkOrder($actor, $workOrder)) {
                throw new NotFoundException('Ordem de serviço não encontrada.');
            }

            return $action($ticket, $workOrder);
        });
    }

    /**
     * Trava o chamado e depois a OS (ordem fixa) e entrega as versões relidas já travadas.
     *
     * @template T
     * @param callable(Ticket, WorkOrder): T $action
     * @return T
     */
    private function withLockedWorkOrder(int $workOrderId, callable $action): mixed
    {
        // ticket_id nunca muda, então pode ser lido antes de travar.
        $ticketId = $this->workOrders->ticketIdOf($workOrderId) ?? throw new NotFoundException('Ordem de serviço não encontrada.');

        return $this->db->transaction(function () use ($ticketId, $workOrderId, $action) {
            $this->tickets->lock($ticketId);
            $this->workOrders->lock($workOrderId);
            $ticket = $this->tickets->find($ticketId) ?? throw new NotFoundException('Chamado não encontrado.');
            $workOrder = $this->workOrders->find($workOrderId) ?? throw new NotFoundException('Ordem de serviço não encontrada.');

            return $action($ticket, $workOrder);
        });
    }

    private function remove(User $actor, Ticket $ticket, WorkOrder $workOrder, int $technicianId, string $reason): DepartureOutcome
    {
        $outcome = $this->departure($actor, $ticket, $workOrder, $technicianId, $reason, TicketEventType::TechnicianRemoved, "removido(a) por {$actor->name}");
        $this->notifier->notify(
            [$technicianId],
            $ticket->id,
            NotificationType::TechnicianRemoved,
            "Você foi removido da {$workOrder->code()}. Motivo: {$reason}",
        );
        // O responsável pelo chamado fica sabendo do que aconteceu com a OS (inclusive quando a remoção
        // veio de uma desativação feita por outra pessoa e a OS voltou para a fila).
        if ($outcome !== DepartureOutcome::AwaitingDecision) {
            $this->notifier->notifyOwnerOrStaff(
                $ticket->assignedTo,
                $ticket->id,
                NotificationType::TechnicianRemoved,
                "Técnico removido da {$workOrder->code()}: " . $outcome->summary(),
                $actor->id,
            );
        }

        return $outcome;
    }

    /**
     * Saída de um técnico (removido ou por conta própria), com as regras de continuidade:
     * - a passagem do técnico fica no histórico com o motivo (status "saiu");
     * - se era o principal, o apoio mais antigo é promovido;
     * - se ninguém sobrou, a OS volta a ficar disponível para todos os técnicos;
     * - se todos os que ficaram já concluíram, a OS NÃO é finalizada sozinha: o responsável decide
     *   entre chamar um substituto e concluir a OS com justificativa.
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
                $name = $this->users->find($promoted)->name ?? 'Técnico';
                $this->events->record($ticket->id, TicketEventType::TechnicianPromoted, "{$name} passou a ser o técnico principal", workOrderId: $workOrder->id);
                $this->notifier->notify([$promoted], $ticket->id, NotificationType::TechnicianPromoted, "Você agora é o técnico principal da {$workOrder->code()}.");
            }
        }

        if (array_filter($remaining, static fn (WorkOrderMember $m): bool => !$m->isCompleted()) === []) {
            $this->events->record(
                $ticket->id,
                TicketEventType::WorkOrderAwaitingDecision,
                "{$workOrder->code()}: quem ficou já concluiu. Chame um substituto ou conclua a OS com justificativa.",
                workOrderId: $workOrder->id,
            );
            $this->notifier->notifyOwnerOrStaff(
                $ticket->assignedTo,
                $ticket->id,
                NotificationType::WorkOrderAwaitingDecision,
                "{$workOrder->code()} precisa de decisão: {$member->name} saiu sem concluir e o resto da equipe já terminou.",
                $actor->id,
            );

            return DepartureOutcome::AwaitingDecision;
        }

        return DepartureOutcome::Continues;
    }

    /** Fecha a OS e marca o chamado como resolvido. */
    private function finish(User $actor, Ticket $ticket, WorkOrder $workOrder, ?string $staffNote = null): void
    {
        $now = $this->clock->sql();
        $summary = $this->workOrders->completionSummary($workOrder->id) ?? '';
        if ($staffNote !== null) {
            $summary = trim($summary . "\nEquipe de atendimento: {$staffNote}");
        }
        $this->workOrders->transition($workOrder->id, WorkOrderStatus::InProgress, WorkOrderStatus::Completed, ['completed_at' => $now]);
        $this->tickets->transition($ticket->id, $ticket->status, TicketStatus::Resolved, ['resolved_at' => $now, 'resolution' => $summary]);
        $this->events->record(
            $ticket->id,
            TicketEventType::WorkOrderCompleted,
            "{$workOrder->code()} concluída",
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
        $this->notifier->notifyOwnerOrStaff($ticket->assignedTo, $ticket->id, NotificationType::WorkOrderCompleted, "{$workOrder->code()} concluída.", $actor->id);
    }
}

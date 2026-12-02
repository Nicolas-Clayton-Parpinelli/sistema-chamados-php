<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\Database;
use App\Domain\AuthorizationException;
use App\Domain\DomainException;
use App\Domain\NotFoundException;
use App\Domain\Role;
use App\Domain\TechnicianRole;
use App\Domain\Ticket;
use App\Domain\TicketStatus;
use App\Domain\User;
use App\Domain\WorkOrder;
use App\Domain\WorkOrderStatus;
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
 */
class WorkOrderService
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
        if ($workOrder === null || !$this->policy->viewWorkOrders($viewer)) {
            throw new NotFoundException('Ordem de serviço não encontrada.');
        }
        if ($viewer->role === Role::Technician
            && $workOrder->status !== WorkOrderStatus::Available
            && $workOrder->member($viewer->id) === null
        ) {
            throw new NotFoundException('Ordem de serviço não encontrada.');
        }

        return $workOrder;
    }

    public function create(User $actor, int $ticketId, ?string $notes): int
    {
        $notes = $notes !== null && trim($notes) !== '' ? trim($notes) : null;
        $v = new Validator(['notes' => (string) $notes]);
        $v->maxLength('notes', 2000, 'As orientações');
        $v->assertValid();

        [$workOrderId, $ticket] = $this->db->transaction(function () use ($actor, $ticketId, $notes): array {
            $this->tickets->lockStatus($ticketId) ?? throw new NotFoundException('Chamado não encontrado.');
            $ticket = $this->tickets->find($ticketId) ?? throw new NotFoundException();
            if (!$this->policy->createWorkOrder($actor, $ticket)) {
                throw new DomainException('A OS só pode ser criada para um chamado em triagem e sem OS ativa.');
            }

            $deadline = $ticket->priority->deadlineFrom($this->clock->now());
            $id = $this->workOrders->create([
                'ticket_id' => $ticketId,
                'created_by' => $actor->id,
                'priority' => $ticket->priority->value,
                'deadline_at' => $this->clock->sql($deadline),
                'notes' => $notes,
            ]);
            $this->tickets->changeStatus($ticketId, TicketStatus::AwaitingTechnician);
            $this->events->record(
                $ticketId,
                $actor->id,
                'WO_CREATED',
                sprintf('OS-%05d criada (prazo de %dh pela prioridade %s)', $id, $ticket->priority->slaHours(), mb_strtolower($ticket->priority->label())),
                $ticket->status->value,
                TicketStatus::AwaitingTechnician->value,
                $id,
            );

            return [$id, $ticket];
        });

        $code = sprintf('OS-%05d', $workOrderId);
        $this->notifier->notifyTechnicians($ticket->id, 'work_order_available', "Nova {$code} disponível: {$ticket->title} ({$ticket->companyName}).");
        $this->notifier->notifyCompany($ticket->companyId, $ticket->id, 'work_order_created', "Seu chamado {$ticket->code()} foi encaminhado para a equipe técnica.");

        return $workOrderId;
    }

    /**
     * Aceite com trava de linha: se dois técnicos clicarem juntos, só o primeiro leva.
     */
    public function accept(User $actor, int $workOrderId): void
    {
        if ($actor->role !== Role::Technician) {
            throw new AuthorizationException('Apenas técnicos podem aceitar ordens de serviço.');
        }

        $ticket = $this->db->transaction(function () use ($actor, $workOrderId): Ticket {
            $row = $this->workOrders->lock($workOrderId) ?? throw new NotFoundException('Ordem de serviço não encontrada.');
            if ($row['status'] !== WorkOrderStatus::Available->value) {
                throw new DomainException('Esta OS já foi aceita por outro técnico.');
            }
            $ticketId = (int) $row['ticket_id'];
            $this->tickets->lockStatus($ticketId);
            $now = $this->clock->sql();

            $this->workOrders->addMember($workOrderId, $actor->id, TechnicianRole::Primary->value, $now);
            $this->workOrders->changeStatus($workOrderId, WorkOrderStatus::InProgress, ['accepted_at' => $now]);
            $this->tickets->changeStatus($ticketId, TicketStatus::InProgress);
            $this->events->record(
                $ticketId,
                $actor->id,
                'WO_ACCEPTED',
                "{$actor->name} aceitou a OS e é o técnico principal",
                TicketStatus::AwaitingTechnician->value,
                TicketStatus::InProgress->value,
                $workOrderId,
            );

            return $this->tickets->find($ticketId) ?? throw new NotFoundException();
        });

        $this->notifier->notifyCompany($ticket->companyId, $ticket->id, 'work_order_accepted', "O técnico {$actor->name} vai atender o chamado {$ticket->code()}.");
        $this->notifier->notify([$ticket->assignedTo], $ticket->id, 'work_order_accepted', sprintf('OS-%05d aceita por %s.', $workOrderId, $actor->name));
    }

    public function addTechnician(User $actor, int $workOrderId, int $technicianId): void
    {
        $workOrder = $this->db->transaction(function () use ($actor, $workOrderId, $technicianId): WorkOrder {
            $this->workOrders->lock($workOrderId) ?? throw new NotFoundException('Ordem de serviço não encontrada.');
            $workOrder = $this->get($actor, $workOrderId);
            if (!$this->policy->addTechnician($actor, $workOrder)) {
                throw new AuthorizationException('Só o técnico principal ou a equipe de atendimento podem chamar apoio.');
            }
            $technician = $this->users->find($technicianId);
            if ($technician === null || $technician->role !== Role::Technician || !$technician->isActive) {
                throw new DomainException('Selecione um técnico ativo.');
            }
            if ($workOrder->member($technicianId) !== null) {
                throw new DomainException("{$technician->name} já está nesta OS.");
            }
            if (count($workOrder->team) >= self::MAX_TECHNICIANS) {
                throw new DomainException('Limite de ' . self::MAX_TECHNICIANS . ' técnicos por OS atingido.');
            }
            $this->workOrders->addMember($workOrderId, $technicianId, TechnicianRole::Support->value, $this->clock->sql());
            $this->events->record($workOrder->ticketId, $actor->id, 'TECHNICIAN_ADDED', "{$technician->name} entrou como apoio", null, null, $workOrderId);

            return $workOrder;
        });

        $this->notifier->notify(
            [$technicianId],
            $workOrder->ticketId,
            'technician_added',
            "Você foi chamado como apoio na {$workOrder->code()}: {$workOrder->ticketTitle}.",
        );
    }

    public function removeTechnician(User $actor, int $workOrderId, int $technicianId, string $reason): void
    {
        $reason = $this->requireReason($reason, 'O motivo da remoção');
        $workOrder = $this->get($actor, $workOrderId);
        if (!$this->policy->removeTechnician($actor, $workOrder)) {
            throw new AuthorizationException();
        }
        $this->departure($actor, $workOrderId, $technicianId, "removido por {$actor->name}: {$reason}");
        $this->notifier->notify(
            [$technicianId],
            $workOrder->ticketId,
            'technician_removed',
            "Você foi removido da {$workOrder->code()}. Motivo: {$reason}",
        );
    }

    /**
     * Técnico sai da OS no meio do atendimento (ex.: urgência pessoal) e a equipe de atendimento é avisada.
     */
    public function leave(User $actor, int $workOrderId, string $reason): void
    {
        $reason = $this->requireReason($reason, 'O motivo da saída');
        $workOrder = $this->get($actor, $workOrderId);
        if (!$this->policy->leaveWorkOrder($actor, $workOrder)) {
            throw new DomainException('Você não está atuando nesta OS.');
        }
        $this->departure($actor, $workOrderId, $actor->id, "saiu da OS: {$reason}");

        $ticket = $this->tickets->find($workOrder->ticketId);
        $message = "{$actor->name} saiu da {$workOrder->code()}. Motivo: {$reason}";
        if ($ticket?->assignedTo !== null) {
            $this->notifier->notify([$ticket->assignedTo], $workOrder->ticketId, 'technician_left', $message);
        } else {
            $this->notifier->notifyStaff($workOrder->ticketId, 'technician_left', $message);
        }
    }

    public function completePart(User $actor, int $workOrderId, string $notes): void
    {
        $notes = trim($notes);

        $result = $this->db->transaction(function () use ($actor, $workOrderId, $notes): array {
            $this->workOrders->lock($workOrderId) ?? throw new NotFoundException('Ordem de serviço não encontrada.');
            $workOrder = $this->get($actor, $workOrderId);
            if (!$this->policy->completeWorkOrderPart($actor, $workOrder)) {
                throw new DomainException('Você não tem uma parte pendente nesta OS.');
            }

            $overdue = $workOrder->isOverdue($this->clock->now());
            $v = new Validator(['notes' => $notes]);
            $v->required('notes', 'O relatório do atendimento')
                ->minLength('notes', $overdue ? 20 : 10, $overdue ? 'A justificativa do atraso' : 'O relatório do atendimento')
                ->maxLength('notes', 5000, 'O relatório do atendimento');
            $v->assertValid();

            $now = $this->clock->sql();
            $this->workOrders->completeMember($workOrderId, $actor->id, $notes, $now);
            $this->events->record(
                $workOrder->ticketId,
                $actor->id,
                'TECHNICIAN_COMPLETED',
                ($overdue ? 'Parte concluída fora do prazo: ' : 'Parte concluída: ') . $notes,
                null,
                null,
                $workOrderId,
            );

            $progress = $this->workOrders->memberProgress($workOrderId);
            if ($progress['completed'] < $progress['total']) {
                return ['finished' => false, 'workOrder' => $workOrder];
            }

            $this->finish($workOrder, $actor);

            return ['finished' => true, 'workOrder' => $workOrder];
        });

        /** @var WorkOrder $workOrder */
        $workOrder = $result['workOrder'];
        if ($result['finished'] === true) {
            $ticket = $this->tickets->find($workOrder->ticketId);
            if ($ticket !== null) {
                $this->notifier->notifyCompany($ticket->companyId, $ticket->id, 'ticket_resolved', "O atendimento do chamado {$ticket->code()} foi concluído. Confira e confirme o encerramento.");
                $this->notifier->notify([$ticket->assignedTo], $ticket->id, 'work_order_completed', "{$workOrder->code()} concluída.");
            }
        } else {
            $this->notifier->notify(
                array_map(static fn ($m): int => $m->technicianId, $workOrder->team),
                $workOrder->ticketId,
                'work_order_progress',
                "{$actor->name} concluiu a parte dele na {$workOrder->code()}.",
                $actor->id,
            );
        }
    }

    public function cancel(User $actor, int $workOrderId, string $reason): void
    {
        $reason = $this->requireReason($reason, 'O motivo do cancelamento');

        $workOrder = $this->db->transaction(function () use ($actor, $workOrderId, $reason): WorkOrder {
            $this->workOrders->lock($workOrderId) ?? throw new NotFoundException('Ordem de serviço não encontrada.');
            $workOrder = $this->get($actor, $workOrderId);
            if (!$this->policy->cancelWorkOrder($actor, $workOrder)) {
                throw new DomainException('Esta OS não pode mais ser cancelada.');
            }
            $this->tickets->lockStatus($workOrder->ticketId);
            $this->workOrders->changeStatus($workOrderId, WorkOrderStatus::Cancelled, [
                'cancelled_at' => $this->clock->sql(),
                'cancel_reason' => $reason,
            ]);
            // O chamado volta para a triagem: o atendente decide se cria outra OS ou resolve de outra forma.
            $this->tickets->changeStatus($workOrder->ticketId, TicketStatus::Assumed);
            $this->events->record($workOrder->ticketId, $actor->id, 'WO_CANCELLED', "{$workOrder->code()} cancelada: {$reason}", null, TicketStatus::Assumed->value, $workOrderId);

            return $workOrder;
        });

        $this->notifier->notify(
            array_map(static fn ($m): int => $m->technicianId, $workOrder->team),
            $workOrder->ticketId,
            'work_order_cancelled',
            "A {$workOrder->code()} foi cancelada. Motivo: {$reason}",
            $actor->id,
        );
    }

    /**
     * Saída de um técnico (removido ou por conta própria) com as regras de continuidade:
     * - se era o principal, o apoio mais antigo é promovido;
     * - se ninguém sobrou, a OS volta a ficar disponível para todos os técnicos;
     * - se todos os que ficaram já concluíram, a OS é finalizada.
     */
    private function departure(User $actor, int $workOrderId, int $technicianId, string $description): void
    {
        $outcome = $this->db->transaction(function () use ($actor, $workOrderId, $technicianId, $description): array {
            $this->workOrders->lock($workOrderId) ?? throw new NotFoundException('Ordem de serviço não encontrada.');
            $workOrder = $this->workOrders->find($workOrderId) ?? throw new NotFoundException();
            if ($workOrder->status !== WorkOrderStatus::InProgress) {
                throw new DomainException('A equipe só pode ser alterada com a OS em andamento.');
            }
            $member = $workOrder->member($technicianId) ?? throw new DomainException('Este técnico não está na OS.');
            if ($member->completed) {
                throw new DomainException('Este técnico já concluiu a parte dele e não pode sair.');
            }

            $this->workOrders->removeMember($workOrderId, $technicianId);
            $this->events->record($workOrder->ticketId, $actor->id, 'TECHNICIAN_LEFT', "{$member->name} {$description}", null, null, $workOrderId);

            $remaining = count($workOrder->team) - 1;
            if ($remaining === 0) {
                $this->tickets->lockStatus($workOrder->ticketId);
                $this->workOrders->changeStatus($workOrderId, WorkOrderStatus::Available, ['accepted_at' => null]);
                $this->workOrders->resetEscalation($workOrderId);
                $this->tickets->changeStatus($workOrder->ticketId, TicketStatus::AwaitingTechnician);
                $this->events->record($workOrder->ticketId, null, 'WO_REOPENED', "{$workOrder->code()} voltou a ficar disponível", TicketStatus::InProgress->value, TicketStatus::AwaitingTechnician->value, $workOrderId);

                return ['type' => 'available', 'workOrder' => $workOrder, 'promoted' => null];
            }

            $promoted = null;
            if ($member->role === TechnicianRole::Primary) {
                $promoted = $this->workOrders->promoteOldestSupport($workOrderId);
                if ($promoted !== null) {
                    $name = $this->users->find($promoted)?->name ?? 'Técnico';
                    $this->events->record($workOrder->ticketId, null, 'TECHNICIAN_PROMOTED', "{$name} passou a ser o técnico principal", null, null, $workOrderId);
                }
            }

            $progress = $this->workOrders->memberProgress($workOrderId);
            if ($progress['total'] > 0 && $progress['completed'] === $progress['total']) {
                $this->finish($workOrder, $actor);

                return ['type' => 'finished', 'workOrder' => $workOrder, 'promoted' => $promoted];
            }

            return ['type' => 'continues', 'workOrder' => $workOrder, 'promoted' => $promoted];
        });

        /** @var WorkOrder $workOrder */
        $workOrder = $outcome['workOrder'];
        if ($outcome['type'] === 'available') {
            $this->notifier->notifyTechnicians($workOrder->ticketId, 'work_order_available', "{$workOrder->code()} voltou a ficar disponível: {$workOrder->ticketTitle}.", $technicianId);
        }
        if (is_int($outcome['promoted'])) {
            $this->notifier->notify([$outcome['promoted']], $workOrder->ticketId, 'technician_promoted', "Você agora é o técnico principal da {$workOrder->code()}.");
        }
    }

    /** Todos os técnicos concluíram: fecha a OS e marca o chamado como resolvido. */
    private function finish(WorkOrder $workOrder, User $actor): void
    {
        $now = $this->clock->sql();
        $this->tickets->lockStatus($workOrder->ticketId);
        $summary = $this->db->fetchValue(
            "SELECT string_agg(u.name || ': ' || m.notes, E'\n' ORDER BY m.completed_at)
             FROM work_order_technicians m JOIN users u ON u.id = m.technician_id
             WHERE m.work_order_id = ? AND m.notes IS NOT NULL",
            [$workOrder->id],
        );
        $this->workOrders->changeStatus($workOrder->id, WorkOrderStatus::Completed, ['completed_at' => $now]);
        $this->tickets->changeStatus($workOrder->ticketId, TicketStatus::Resolved, [
            'resolved_at' => $now,
            'resolution' => is_string($summary) ? $summary : null,
        ]);
        $this->events->record(
            $workOrder->ticketId,
            $actor->id,
            'WO_COMPLETED',
            "{$workOrder->code()} concluída por toda a equipe",
            TicketStatus::InProgress->value,
            TicketStatus::Resolved->value,
            $workOrder->id,
        );
    }

    private function requireReason(string $reason, string $label): string
    {
        $reason = trim($reason);
        $v = new Validator(['reason' => $reason]);
        $v->required('reason', $label)->minLength('reason', 5, $label)->maxLength('reason', 1000, $label);
        $v->assertValid();

        return $reason;
    }
}

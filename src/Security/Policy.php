<?php

declare(strict_types=1);

namespace App\Security;

use App\Domain\Limits;
use App\Domain\Role;
use App\Domain\Ticket;
use App\Domain\TicketStatus;
use App\Domain\User;
use App\Domain\WorkOrder;
use App\Domain\WorkOrderStatus;
use App\Repository\TicketRepository;
use App\Support\Clock;

/**
 * Todas as regras de "quem pode fazer o quê". Os serviços chamam estes métodos antes de cada ação,
 * os controllers antes de montar páginas restritas, e as telas usam os mesmos métodos para decidir
 * quais botões mostrar. A rota ainda filtra o perfil (primeira barreira), mas a decisão final é daqui.
 */
final class Policy
{
    public function __construct(
        private readonly TicketRepository $tickets,
        private readonly Clock $clock,
    ) {
    }

    // ---- Chamados -------------------------------------------------------

    public function viewTicket(User $user, Ticket $ticket): bool
    {
        return match ($user->role) {
            Role::Admin, Role::Attendant => true,
            Role::Client => $this->ownsTicket($user, $ticket),
            Role::Technician => $this->tickets->technicianCanSee($ticket->id, $user->id),
        };
    }

    public function createTicket(User $user): bool
    {
        return $user->role === Role::Client || $user->role->isStaff();
    }

    public function editTicket(User $user, Ticket $ticket): bool
    {
        return $ticket->status->isEditable() && ($user->role->isStaff() || $this->ownsTicket($user, $ticket));
    }

    public function changePriority(User $user, Ticket $ticket): bool
    {
        return $user->role->isStaff() && $ticket->status->isEditable();
    }

    public function assumeTicket(User $user, Ticket $ticket): bool
    {
        return $user->role->isStaff() && in_array($ticket->status, TicketStatus::queueCases(), true);
    }

    public function createWorkOrder(User $user, Ticket $ticket): bool
    {
        return $user->role->isStaff() && $ticket->status === TicketStatus::Assumed && $ticket->activeWorkOrderId === null;
    }

    public function resolveRemotely(User $user, Ticket $ticket): bool
    {
        return $user->role->isStaff() && $ticket->status === TicketStatus::Assumed;
    }

    public function cancelTicket(User $user, Ticket $ticket): bool
    {
        return $ticket->status->canTransitionTo(TicketStatus::Cancelled)
            && ($user->role->isStaff() || $this->ownsTicket($user, $ticket));
    }

    public function closeTicket(User $user, Ticket $ticket): bool
    {
        return $ticket->status === TicketStatus::Resolved && ($user->role->isStaff() || $this->ownsTicket($user, $ticket));
    }

    /** O cliente reabre um chamado resolvido, ou encerrado há no máximo REOPEN_WINDOW_DAYS dias. */
    public function reopenTicket(User $user, Ticket $ticket): bool
    {
        if (!$this->ownsTicket($user, $ticket) || !$ticket->status->canTransitionTo(TicketStatus::Reopened)) {
            return false;
        }
        $limit = $this->clock->now()->modify('-' . Limits::REOPEN_WINDOW_DAYS . ' days');

        return $ticket->status !== TicketStatus::Closed || ($ticket->closedAt !== null && $ticket->closedAt >= $limit);
    }

    public function comment(User $user, Ticket $ticket): bool
    {
        return $ticket->status !== TicketStatus::Cancelled && $this->viewTicket($user, $ticket);
    }

    /** Equipe interna (inclui técnicos) escreve e lê notas internas e eventos de bastidor. */
    public function seeInternalDetails(User $user): bool
    {
        return $user->role->isInternal();
    }

    public function uploadAttachment(User $user, Ticket $ticket): bool
    {
        return $ticket->status->isActive() && $this->viewTicket($user, $ticket);
    }

    // ---- Ordens de serviço ---------------------------------------------

    public function listWorkOrders(User $user): bool
    {
        return $user->role->isInternal();
    }

    public function viewWorkOrder(User $user, WorkOrder $workOrder): bool
    {
        return match ($user->role) {
            Role::Admin, Role::Attendant => true,
            // O técnico vê as disponíveis (para decidir se aceita) e aquelas de que participa ou participou.
            Role::Technician => $workOrder->status === WorkOrderStatus::Available || $this->participated($user, $workOrder),
            Role::Client => false,
        };
    }

    public function acceptWorkOrder(User $user, WorkOrder $workOrder): bool
    {
        return $user->role === Role::Technician
            && $workOrder->status === WorkOrderStatus::Available
            && $workOrder->member($user->id) === null;
    }

    public function addTechnician(User $user, WorkOrder $workOrder): bool
    {
        return $workOrder->status === WorkOrderStatus::InProgress
            && ($user->role->isStaff() || $workOrder->member($user->id)?->isPrimary() === true);
    }

    public function removeTechnician(User $user, WorkOrder $workOrder): bool
    {
        return $user->role->isStaff() && $workOrder->status === WorkOrderStatus::InProgress;
    }

    /** Sair da OS e concluir a própria parte exigem a mesma condição: estar trabalhando nela. */
    public function leaveWorkOrder(User $user, WorkOrder $workOrder): bool
    {
        return $this->isWorkingOn($user, $workOrder);
    }

    public function completeWorkOrderPart(User $user, WorkOrder $workOrder): bool
    {
        return $this->isWorkingOn($user, $workOrder);
    }

    public function cancelWorkOrder(User $user, WorkOrder $workOrder): bool
    {
        return $user->role->isStaff() && $workOrder->status->isActive();
    }

    // ---- Administração --------------------------------------------------

    public function manageUsers(User $user): bool
    {
        return $user->role === Role::Admin;
    }

    public function manageCompanies(User $user): bool
    {
        return $user->role === Role::Admin;
    }

    public function viewReports(User $user): bool
    {
        return $user->role->isStaff();
    }

    public function viewAuditLog(User $user): bool
    {
        return $user->role === Role::Admin;
    }

    private function ownsTicket(User $user, Ticket $ticket): bool
    {
        return $user->role === Role::Client && $user->companyId === $ticket->companyId;
    }

    private function isWorkingOn(User $user, WorkOrder $workOrder): bool
    {
        $member = $workOrder->member($user->id);

        return $workOrder->status === WorkOrderStatus::InProgress && $member !== null && !$member->isCompleted();
    }

    private function participated(User $user, WorkOrder $workOrder): bool
    {
        foreach ($workOrder->team as $member) {
            if ($member->technicianId === $user->id) {
                return true;
            }
        }

        return false;
    }
}

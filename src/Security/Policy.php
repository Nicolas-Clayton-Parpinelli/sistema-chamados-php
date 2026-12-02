<?php

declare(strict_types=1);

namespace App\Security;

use App\Domain\Role;
use App\Domain\TechnicianRole;
use App\Domain\Ticket;
use App\Domain\TicketStatus;
use App\Domain\User;
use App\Domain\WorkOrder;
use App\Domain\WorkOrderStatus;
use App\Repository\TicketRepository;

/**
 * Regras de autorização em um só lugar. Os serviços chamam estes métodos antes de cada ação
 * e as telas usam os mesmos métodos para decidir quais botões mostrar.
 */
class Policy
{
    public function __construct(private readonly TicketRepository $tickets)
    {
    }

    // ---- Chamados -------------------------------------------------------

    public function viewTicket(User $user, Ticket $ticket): bool
    {
        return match ($user->role) {
            Role::Admin, Role::Attendant => true,
            Role::Client => $user->companyId === $ticket->companyId,
            Role::Technician => $this->tickets->technicianInvolved($ticket->id, $user->id),
        };
    }

    public function createTicket(User $user): bool
    {
        return $user->role === Role::Client || $user->role->isStaff();
    }

    public function editTicket(User $user, Ticket $ticket): bool
    {
        if (!$ticket->status->isEditable()) {
            return false;
        }

        return $user->role->isStaff() || ($user->role === Role::Client && $user->companyId === $ticket->companyId);
    }

    public function changePriority(User $user, Ticket $ticket): bool
    {
        return $user->role->isStaff() && $ticket->status->isActive();
    }

    public function assumeTicket(User $user, Ticket $ticket): bool
    {
        return $user->role->isStaff() && $ticket->status->canTransitionTo(TicketStatus::Assumed)
            && in_array($ticket->status, [TicketStatus::Open, TicketStatus::Reopened], true);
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
        if (!$ticket->status->canTransitionTo(TicketStatus::Cancelled)) {
            return false;
        }

        return $user->role->isStaff() || ($user->role === Role::Client && $user->companyId === $ticket->companyId);
    }

    public function closeTicket(User $user, Ticket $ticket): bool
    {
        if ($ticket->status !== TicketStatus::Resolved) {
            return false;
        }

        return $user->role->isStaff() || ($user->role === Role::Client && $user->companyId === $ticket->companyId);
    }

    public function reopenTicket(User $user, Ticket $ticket): bool
    {
        return $user->role === Role::Client
            && $user->companyId === $ticket->companyId
            && $ticket->status->canTransitionTo(TicketStatus::Reopened);
    }

    public function comment(User $user, Ticket $ticket): bool
    {
        return $ticket->status !== TicketStatus::Cancelled && $this->viewTicket($user, $ticket);
    }

    public function writeInternalNote(User $user): bool
    {
        return $user->role->isInternal();
    }

    public function viewInternalNotes(User $user): bool
    {
        return $user->role->isInternal();
    }

    public function uploadAttachment(User $user, Ticket $ticket): bool
    {
        return $ticket->status->isActive() && $this->viewTicket($user, $ticket);
    }

    // ---- Ordens de serviço ---------------------------------------------

    public function viewWorkOrders(User $user): bool
    {
        return $user->role->isInternal();
    }

    public function acceptWorkOrder(User $user, WorkOrder $workOrder): bool
    {
        return $user->role === Role::Technician
            && $workOrder->status === WorkOrderStatus::Available
            && $workOrder->member($user->id) === null;
    }

    public function addTechnician(User $user, WorkOrder $workOrder): bool
    {
        if ($workOrder->status !== WorkOrderStatus::InProgress) {
            return false;
        }
        if ($user->role->isStaff()) {
            return true;
        }

        return $workOrder->member($user->id)?->role === TechnicianRole::Primary;
    }

    public function removeTechnician(User $user, WorkOrder $workOrder): bool
    {
        return $user->role->isStaff() && $workOrder->status === WorkOrderStatus::InProgress;
    }

    public function leaveWorkOrder(User $user, WorkOrder $workOrder): bool
    {
        $member = $workOrder->member($user->id);

        return $workOrder->status === WorkOrderStatus::InProgress && $member !== null && !$member->completed;
    }

    public function completeWorkOrderPart(User $user, WorkOrder $workOrder): bool
    {
        $member = $workOrder->member($user->id);

        return $workOrder->status === WorkOrderStatus::InProgress && $member !== null && !$member->completed;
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
}

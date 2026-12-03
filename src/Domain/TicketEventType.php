<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Tipos de evento da linha do tempo do chamado.
 */
enum TicketEventType: string
{
    case Created = 'ticket.created';
    case Edited = 'ticket.edited';
    case PriorityChanged = 'ticket.priority_changed';
    case Assumed = 'ticket.assumed';
    case Resolved = 'ticket.resolved';
    case Closed = 'ticket.closed';
    case Cancelled = 'ticket.cancelled';
    case Reopened = 'ticket.reopened';
    case AttachmentAdded = 'ticket.attachment_added';
    case Transferred = 'ticket.transferred';
    case AutoClosed = 'ticket.auto_closed';
    case WorkOrderCreated = 'work_order.created';
    case WorkOrderAccepted = 'work_order.accepted';
    case WorkOrderCancelled = 'work_order.cancelled';
    case WorkOrderCompleted = 'work_order.completed';
    case WorkOrderReleased = 'work_order.released';
    case WorkOrderEscalated = 'work_order.escalated';
    case WorkOrderOverdue = 'work_order.overdue';
    case WorkOrderAwaitingDecision = 'work_order.awaiting_decision';
    case TechnicianAdded = 'technician.added';
    case TechnicianLeft = 'technician.left';
    case TechnicianRemoved = 'technician.removed';
    case TechnicianPromoted = 'technician.promoted';
    case TechnicianCompleted = 'technician.completed';

    public function icon(): string
    {
        return match ($this) {
            self::Cancelled, self::WorkOrderCancelled => 'x-circle',
            self::Resolved, self::Closed, self::AutoClosed, self::WorkOrderCompleted, self::TechnicianCompleted => 'check-circle',
            self::WorkOrderEscalated, self::WorkOrderOverdue, self::WorkOrderAwaitingDecision => 'alert',
            self::WorkOrderAccepted, self::TechnicianAdded, self::TechnicianLeft, self::TechnicianRemoved, self::TechnicianPromoted => 'users',
            self::WorkOrderCreated, self::WorkOrderReleased => 'clipboard',
            self::Reopened => 'rotate',
            self::AttachmentAdded => 'paperclip',
            self::Edited, self::PriorityChanged => 'edit',
            self::Created, self::Assumed, self::Transferred => 'dot',
        };
    }

    /**
     * Eventos de bastidor (equipe, alertas internos): a empresa cliente não vê.
     */
    public function isInternal(): bool
    {
        return in_array($this, [
            self::WorkOrderReleased, self::WorkOrderEscalated, self::WorkOrderOverdue, self::WorkOrderAwaitingDecision,
            self::TechnicianLeft, self::TechnicianRemoved, self::TechnicianPromoted,
        ], true);
    }

    /**
     * @return list<self>
     */
    public static function internalCases(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $type): bool => $type->isInternal()));
    }
}

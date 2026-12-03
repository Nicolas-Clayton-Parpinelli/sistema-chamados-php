<?php

declare(strict_types=1);

namespace App\Domain;

enum NotificationType: string
{
    case TicketCreated = 'ticket.created';
    case TicketUpdated = 'ticket.updated';
    case TicketAssumed = 'ticket.assumed';
    case TicketResolved = 'ticket.resolved';
    case TicketCancelled = 'ticket.cancelled';
    case TicketClosed = 'ticket.closed';
    case TicketReopened = 'ticket.reopened';
    case TicketCommented = 'ticket.commented';
    case TicketTransferred = 'ticket.transferred';
    case TicketAutoClosed = 'ticket.auto_closed';
    case WorkOrderAvailable = 'work_order.available';
    case WorkOrderCreated = 'work_order.created';
    case WorkOrderAccepted = 'work_order.accepted';
    case WorkOrderProgress = 'work_order.progress';
    case WorkOrderCompleted = 'work_order.completed';
    case WorkOrderCancelled = 'work_order.cancelled';
    case WorkOrderEscalated = 'work_order.escalated';
    case WorkOrderOverdue = 'work_order.overdue';
    case WorkOrderAwaitingDecision = 'work_order.awaiting_decision';
    case TechnicianAdded = 'technician.added';
    case TechnicianRemoved = 'technician.removed';
    case TechnicianLeft = 'technician.left';
    case TechnicianPromoted = 'technician.promoted';
}

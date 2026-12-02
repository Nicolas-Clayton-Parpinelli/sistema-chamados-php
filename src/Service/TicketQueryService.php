<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\Role;
use App\Domain\Ticket;
use App\Domain\User;
use App\Domain\WorkOrder;
use App\Repository\AttachmentRepository;
use App\Repository\CommentRepository;
use App\Repository\TicketEventRepository;
use App\Repository\TicketRepository;
use App\Repository\UserRepository;
use App\Repository\WorkOrderRepository;
use App\Security\Policy;
use App\Support\Paginator;

/**
 * Leituras das telas de chamado (listagem e detalhe). Fica separado de TicketService,
 * que só cuida das ações que mudam dados.
 */
final class TicketQueryService
{
    public const PER_PAGE = 15;

    public function __construct(
        private readonly TicketService $tickets,
        private readonly TicketRepository $ticketRepository,
        private readonly WorkOrderRepository $workOrders,
        private readonly CommentRepository $comments,
        private readonly AttachmentRepository $attachments,
        private readonly TicketEventRepository $events,
        private readonly UserRepository $users,
        private readonly Policy $policy,
    ) {
    }

    /**
     * @param array{status?: string, priority?: string, category?: string, search?: string, scope?: string, company_id?: int} $filters
     * @return array{tickets: list<Ticket>, paginator: Paginator, counts: array<string, int>}
     */
    public function list(User $viewer, array $filters, int $page): array
    {
        $paginator = new Paginator($this->ticketRepository->count($viewer, $filters), $page, self::PER_PAGE);

        return [
            'tickets' => $this->ticketRepository->list($viewer, $filters, $paginator->perPage, $paginator->offset()),
            'paginator' => $paginator,
            'counts' => $this->ticketRepository->countByStatus($viewer),
        ];
    }

    public function details(User $viewer, int $ticketId): TicketDetails
    {
        $ticket = $this->tickets->get($viewer, $ticketId);
        $internal = $this->policy->seeInternalDetails($viewer);

        // O técnico vê só as OS de que participa ou que estão disponíveis; equipe e cliente veem o histórico todo.
        $workOrders = array_values(array_filter(
            $this->workOrders->forTicket($ticket->id),
            fn (WorkOrder $w): bool => $viewer->role === Role::Client || $this->policy->viewWorkOrder($viewer, $w),
        ));
        $active = null;
        foreach ($workOrders as $workOrder) {
            if ($workOrder->status->isActive()) {
                $active = $workOrder;
            }
        }

        return new TicketDetails(
            ticket: $ticket,
            workOrders: $workOrders,
            activeWorkOrder: $active,
            comments: $this->comments->forTicket($ticket->id, $internal),
            attachments: $this->attachments->forTicket($ticket->id),
            events: $this->events->forTicket($ticket->id, $internal),
            technicians: $active !== null && $this->policy->addTechnician($viewer, $active)
                ? $this->users->activeByRole(Role::Technician)
                : [],
        );
    }
}

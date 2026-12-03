<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\Role;
use App\Domain\TicketFilters;
use App\Domain\TicketStatus;
use App\Domain\User;
use App\Exception\NotFoundException;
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
 * que só cuida das ações que mudam dados. O que sai daqui já está filtrado para quem vê:
 * o cliente não recebe notas internas, eventos de bastidor, orientações da OS nem telefones.
 */
final class TicketQueryService
{
    public const PER_PAGE = 15;

    /** Situações contadas nas abas e nos painéis. */
    private const COUNTED = [TicketStatus::Open, TicketStatus::Reopened, TicketStatus::AwaitingTechnician, TicketStatus::Resolved];

    public function __construct(
        private readonly TicketRepository $tickets,
        private readonly WorkOrderRepository $workOrders,
        private readonly CommentRepository $comments,
        private readonly AttachmentRepository $attachments,
        private readonly TicketEventRepository $events,
        private readonly UserRepository $users,
        private readonly Policy $policy,
    ) {
    }

    public function list(User $viewer, TicketFilters $filters, int $page): TicketList
    {
        $paginator = new Paginator($this->tickets->count($viewer, $filters, Paginator::countLimit(self::PER_PAGE)), $page, self::PER_PAGE);

        return new TicketList(
            tickets: $this->tickets->list($viewer, $filters, $paginator->perPage, $paginator->offset()),
            paginator: $paginator,
            counts: $this->counts($viewer),
        );
    }

    /**
     * @return array<string, int> situação => quantidade (aberto, reaberto, aguardando técnico, resolvido)
     */
    public function counts(User $viewer): array
    {
        return $this->tickets->countByStatus($viewer, self::COUNTED);
    }

    public function details(User $viewer, int $ticketId): TicketDetails
    {
        $ticket = $this->tickets->find($ticketId);
        if ($ticket === null || !$this->policy->viewTicket($viewer, $ticket)) {
            throw new NotFoundException('Chamado não encontrado.');
        }
        $internal = $this->policy->seeInternalDetails($viewer);

        $workOrders = [];
        foreach ($this->workOrders->forTicket($ticket->id) as $workOrder) {
            if ($this->policy->viewWorkOrderOnTicket($viewer, $ticket, $workOrder)) {
                $workOrders[] = $internal ? $workOrder : $workOrder->forClient();
            }
        }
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
            technicians: $active !== null && $this->policy->addTechnician($viewer, $active)->allowed
                ? array_values(array_filter(
                    $this->users->activeByRole(Role::Technician),
                    static fn (User $t): bool => $active->member($t->id) === null,
                ))
                : [],
            staff: $this->policy->transferTicket($viewer, $ticket)->allowed
                ? array_values(array_filter(
                    $this->users->activeByRole(Role::Admin, Role::Attendant),
                    static fn (User $u): bool => $u->id !== $ticket->assignedTo,
                ))
                : [],
        );
    }
}

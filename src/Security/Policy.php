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
 * Todas as regras de "quem pode fazer o quê, e quando".
 *
 * - Métodos view, manage e see: devolvem bool (visibilidade e áreas administrativas).
 * - Ações: devolvem uma Decision, que separa "seu perfil não pode" (403) de "a situação não permite"
 *   (422, com o motivo exato). Os serviços chamam ->authorize(); as telas usam ->allowed para
 *   decidir quais botões mostrar. A rota ainda filtra o perfil, mas a decisão final é daqui.
 */
final class Policy
{
    public function __construct(
        private readonly TicketRepository $tickets,
        private readonly Clock $clock,
    ) {
    }

    // ---- Visibilidade ----------------------------------------------------

    public function viewTicket(User $user, Ticket $ticket): bool
    {
        return match ($user->role) {
            Role::Admin, Role::Attendant => true,
            Role::Client => $this->ownsTicket($user, $ticket),
            Role::Technician => $this->tickets->technicianCanSee($ticket->id, $user->id),
        };
    }

    /**
     * OS vista sozinha (lista, ações). O cliente acompanha a OS só dentro do próprio chamado: viewWorkOrderOnTicket.
     */
    public function viewWorkOrder(User $user, WorkOrder $workOrder): bool
    {
        return match ($user->role) {
            Role::Admin, Role::Attendant => true,
            // O técnico vê as disponíveis (para decidir se aceita) e aquelas de que participa ou participou.
            Role::Technician => $workOrder->status === WorkOrderStatus::Available || $workOrder->hadMember($user->id),
            Role::Client => false,
        };
    }

    /** Dentro da página do chamado: o cliente vê as OS do próprio chamado (sem os detalhes internos). */
    public function viewWorkOrderOnTicket(User $user, Ticket $ticket, WorkOrder $workOrder): bool
    {
        return $workOrder->ticketId === $ticket->id
            && ($user->role === Role::Client ? $this->ownsTicket($user, $ticket) : $this->viewWorkOrder($user, $workOrder));
    }

    /** Equipe interna (inclui técnicos) lê notas internas, eventos de bastidor e telefones da equipe. */
    public function seeInternalDetails(User $user): bool
    {
        return $user->role->isInternal();
    }

    public function listWorkOrders(User $user): bool
    {
        return $user->role->isInternal();
    }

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

    // ---- Ações no chamado ------------------------------------------------

    public function createTicket(User $user): Decision
    {
        return $user->role === Role::Client || $user->role->isStaff()
            ? Decision::allow()
            : Decision::forbid('Técnicos não abrem chamados; registre as informações na OS.');
    }

    /**
     * O cliente edita enquanto ninguém começou o atendimento em campo. A equipe pode corrigir
     * também com a OS em andamento (e a equipe técnica é avisada).
     */
    public function editTicket(User $user, Ticket $ticket): Decision
    {
        if (!$user->role->isStaff() && !$this->ownsTicket($user, $ticket)) {
            return Decision::forbid();
        }
        if ($user->role->isStaff()) {
            return Decision::when(
                $ticket->status->isEditable() || $ticket->status === TicketStatus::InProgress,
                "Um chamado \"{$ticket->status->label()}\" não pode mais ser editado.",
            );
        }

        return Decision::when(
            $ticket->status->isEditable(),
            'O atendimento já começou. Para acrescentar informações, escreva na conversa do chamado.',
        );
    }

    public function changePriority(User $user, Ticket $ticket): Decision
    {
        return $this->staff($user)->then(fn (): Decision => Decision::when(
            $ticket->status->isEditable() || $ticket->status === TicketStatus::InProgress,
            "A prioridade de um chamado \"{$ticket->status->label()}\" não pode mais mudar.",
        ));
    }

    public function assumeTicket(User $user, Ticket $ticket): Decision
    {
        return $this->staff($user)->then(fn (): Decision => match (true) {
            in_array($ticket->status, TicketStatus::queueCases(), true) => Decision::allow(),
            $ticket->status->isActive() => Decision::invalid('Este chamado já está com ' . ($ticket->assignedToName ?? 'outra pessoa') . '.'),
            default => Decision::invalid("Este chamado está \"{$ticket->status->label()}\" e não pode ser assumido."),
        });
    }

    public function transferTicket(User $user, Ticket $ticket): Decision
    {
        return $this->staff($user)->then(fn (): Decision => Decision::when(
            in_array($ticket->status, TicketStatus::inServiceCases(), true),
            'Só chamados em atendimento têm responsável para transferir.',
        ));
    }

    public function createWorkOrder(User $user, Ticket $ticket): Decision
    {
        return $this->staff($user)->then(fn (): Decision => match (true) {
            $ticket->activeWorkOrderId !== null => Decision::invalid('Este chamado já tem uma OS ativa.'),
            $ticket->status !== TicketStatus::Assumed => Decision::invalid('Assuma o chamado antes de criar a OS.'),
            default => Decision::allow(),
        });
    }

    public function resolveRemotely(User $user, Ticket $ticket): Decision
    {
        return $this->staff($user)->then(fn (): Decision => Decision::when(
            $ticket->status === TicketStatus::Assumed,
            'Só dá para resolver sem visita um chamado em triagem, sem OS ativa.',
        ));
    }

    public function cancelTicket(User $user, Ticket $ticket): Decision
    {
        if (!$user->role->isStaff() && !$this->ownsTicket($user, $ticket)) {
            return Decision::forbid();
        }

        return Decision::when(
            $ticket->status->canTransitionTo(TicketStatus::Cancelled),
            "Um chamado \"{$ticket->status->label()}\" não pode ser cancelado.",
        );
    }

    public function closeTicket(User $user, Ticket $ticket): Decision
    {
        if (!$user->role->isStaff() && !$this->ownsTicket($user, $ticket)) {
            return Decision::forbid();
        }

        return Decision::when($ticket->status === TicketStatus::Resolved, 'Só chamados resolvidos podem ser encerrados.');
    }

    /** O cliente reabre um chamado resolvido, ou encerrado há no máximo REOPEN_WINDOW_DAYS dias. */
    public function reopenTicket(User $user, Ticket $ticket): Decision
    {
        if (!$this->ownsTicket($user, $ticket)) {
            return Decision::forbid('Só a empresa que abriu o chamado pode reabri-lo.');
        }
        if (!$ticket->status->canTransitionTo(TicketStatus::Reopened)) {
            return Decision::invalid('Só chamados resolvidos ou encerrados podem ser reabertos.');
        }
        $limit = $this->clock->now()->modify('-' . Limits::REOPEN_WINDOW_DAYS . ' days');

        return Decision::when(
            $ticket->status !== TicketStatus::Closed || ($ticket->closedAt !== null && $ticket->closedAt >= $limit),
            'Chamados encerrados há mais de ' . Limits::REOPEN_WINDOW_DAYS . ' dias não podem ser reabertos. Abra um novo chamado.',
        );
    }

    public function comment(User $user, Ticket $ticket): Decision
    {
        return Decision::when($ticket->status !== TicketStatus::Cancelled, 'Chamados cancelados não recebem novos comentários.');
    }

    public function uploadAttachment(User $user, Ticket $ticket): Decision
    {
        return Decision::when($ticket->status->isActive(), 'Este chamado já foi finalizado e não recebe mais anexos.');
    }

    // ---- Ações na OS -----------------------------------------------------

    public function acceptWorkOrder(User $user, WorkOrder $workOrder): Decision
    {
        if ($user->role !== Role::Technician) {
            return Decision::forbid('Só técnicos aceitam ordens de serviço.');
        }

        return match (true) {
            $workOrder->status === WorkOrderStatus::Available => Decision::allow(),
            $workOrder->member($user->id) !== null => Decision::invalid('Você já está nesta OS.'),
            $workOrder->status === WorkOrderStatus::InProgress => Decision::invalid('Esta OS já foi aceita por outro técnico.'),
            default => Decision::invalid("Esta OS está \"{$workOrder->status->label()}\" e não pode mais ser aceita."),
        };
    }

    public function addTechnician(User $user, WorkOrder $workOrder): Decision
    {
        if (!$user->role->isStaff() && $workOrder->member($user->id)?->isPrimary() !== true) {
            return Decision::forbid('Só o técnico principal ou a equipe de atendimento podem chamar apoio.');
        }

        return match (true) {
            $workOrder->status !== WorkOrderStatus::InProgress => Decision::invalid('Só dá para chamar apoio com a OS em andamento.'),
            count($workOrder->currentTeam()) >= Limits::MAX_TECHNICIANS_PER_WORK_ORDER => Decision::invalid(
                'Limite de ' . Limits::MAX_TECHNICIANS_PER_WORK_ORDER . ' técnicos por OS atingido.',
            ),
            default => Decision::allow(),
        };
    }

    public function removeTechnician(User $user, WorkOrder $workOrder): Decision
    {
        return $this->staff($user, 'Só a equipe de atendimento pode remover técnicos.')->then(fn (): Decision => Decision::when(
            $workOrder->status === WorkOrderStatus::InProgress,
            'A equipe só pode ser alterada com a OS em andamento.',
        ));
    }

    /** Sair da OS e concluir a própria parte exigem a mesma condição: estar trabalhando nela. */
    public function leaveWorkOrder(User $user, WorkOrder $workOrder): Decision
    {
        return $this->workingOn($user, $workOrder);
    }

    public function completeWorkOrderPart(User $user, WorkOrder $workOrder): Decision
    {
        return $this->workingOn($user, $workOrder);
    }

    /**
     * Quem ficou na equipe já concluiu, mas alguém saiu sem terminar: a equipe de atendimento
     * decide concluir a OS (com justificativa) em vez de chamar um substituto.
     */
    public function finishWorkOrder(User $user, WorkOrder $workOrder): Decision
    {
        return $this->staff($user)->then(fn (): Decision => Decision::when(
            $workOrder->status === WorkOrderStatus::InProgress && $workOrder->awaitingDecision(),
            'A OS só pode ser concluída pela equipe quando ninguém mais estiver trabalhando nela.',
        ));
    }

    public function cancelWorkOrder(User $user, WorkOrder $workOrder): Decision
    {
        return $this->staff($user)->then(fn (): Decision => Decision::when(
            $workOrder->status->isActive(),
            "Uma OS \"{$workOrder->status->label()}\" não pode ser cancelada.",
        ));
    }

    // ---- Apoio -------------------------------------------------------------

    private function staff(User $user, string $reason = 'Esta ação é da equipe de atendimento.'): Decision
    {
        return $user->role->isStaff() ? Decision::allow() : Decision::forbid($reason);
    }

    private function ownsTicket(User $user, Ticket $ticket): bool
    {
        return $user->role === Role::Client && $user->companyId === $ticket->companyId;
    }

    private function workingOn(User $user, WorkOrder $workOrder): Decision
    {
        $member = $workOrder->member($user->id);

        return match (true) {
            $member === null => Decision::forbid('Você não está na equipe desta OS.'),
            $workOrder->status !== WorkOrderStatus::InProgress => Decision::invalid("Esta OS está \"{$workOrder->status->label()}\"."),
            $member->isCompleted() => Decision::invalid('Você já concluiu a sua parte nesta OS.'),
            default => Decision::allow(),
        };
    }
}

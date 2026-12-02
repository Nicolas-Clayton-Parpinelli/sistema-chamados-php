<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\Database;
use App\Domain\AuthorizationException;
use App\Domain\Category;
use App\Domain\DomainException;
use App\Domain\NotFoundException;
use App\Domain\Priority;
use App\Domain\Role;
use App\Domain\Ticket;
use App\Domain\TicketStatus;
use App\Domain\User;
use App\Domain\WorkOrderStatus;
use App\Http\UploadedFile;
use App\Repository\CommentRepository;
use App\Repository\CompanyRepository;
use App\Repository\TicketEventRepository;
use App\Repository\TicketRepository;
use App\Repository\WorkOrderRepository;
use App\Security\Policy;
use App\Support\Clock;
use App\Support\Validator;

/**
 * Casos de uso do chamado. Cada método confere permissão, valida o estado atual
 * (com a linha travada na transação) e registra o evento na linha do tempo.
 */
class TicketService
{
    public function __construct(
        private readonly Database $db,
        private readonly TicketRepository $tickets,
        private readonly WorkOrderRepository $workOrders,
        private readonly CompanyRepository $companies,
        private readonly CommentRepository $comments,
        private readonly TicketEventRepository $events,
        private readonly AttachmentService $attachments,
        private readonly NotificationService $notifier,
        private readonly Policy $policy,
        private readonly Clock $clock,
    ) {
    }

    public function get(User $viewer, int $id): Ticket
    {
        $ticket = $this->tickets->find($id);
        if ($ticket === null || !$this->policy->viewTicket($viewer, $ticket)) {
            // Para quem não pode ver, o chamado simplesmente "não existe".
            throw new NotFoundException('Chamado não encontrado.');
        }

        return $ticket;
    }

    /**
     * @param array<string, mixed> $input
     * @param list<UploadedFile> $files
     */
    public function open(User $actor, array $input, array $files = []): int
    {
        if (!$this->policy->createTicket($actor)) {
            throw new AuthorizationException();
        }

        $v = $this->contentValidator($input);
        $v->required('priority', 'A prioridade')->in('priority', Priority::class);
        if ($actor->role->isStaff()) {
            $v->required('company_id', 'A empresa');
        }
        $v->assertValid();

        $companyId = $actor->role === Role::Client ? (int) $actor->companyId : (int) $v->get('company_id');
        $company = $this->companies->find($companyId);
        if ($company === null || !$company->isActive) {
            throw new DomainException('Empresa inválida ou desativada.');
        }

        $validatedFiles = $this->attachments->validate($files);

        $ticketId = $this->db->transaction(function () use ($actor, $v, $companyId, $validatedFiles): int {
            $id = $this->tickets->create([
                'company_id' => $companyId,
                'opened_by' => $actor->id,
                'title' => $v->get('title'),
                'description' => $v->get('description'),
                'category' => $v->get('category'),
                'priority' => $v->get('priority'),
                'address' => $v->nullable('address'),
            ]);
            $this->events->record($id, $actor->id, 'CREATED', 'Chamado aberto', null, TicketStatus::Open->value);
            $ticket = $this->tickets->find($id) ?? throw new NotFoundException();
            $this->attachments->store($ticket, $actor, $validatedFiles);

            return $id;
        });

        $ticket = $this->tickets->find($ticketId) ?? throw new NotFoundException();
        $this->notifier->notifyStaff(
            $ticketId,
            'ticket_created',
            "Novo chamado {$ticket->code()} de {$ticket->companyName}: {$ticket->title}",
            $actor->id,
        );

        return $ticketId;
    }

    /**
     * @param array<string, mixed> $input
     */
    public function update(User $actor, int $ticketId, array $input): void
    {
        $ticket = $this->get($actor, $ticketId);
        if (!$this->policy->editTicket($actor, $ticket)) {
            throw new AuthorizationException('Este chamado não pode mais ser editado.');
        }
        $v = $this->contentValidator($input);
        if ($this->policy->changePriority($actor, $ticket)) {
            $v->required('priority', 'A prioridade')->in('priority', Priority::class);
        }
        $v->assertValid();

        $this->db->transaction(function () use ($actor, $ticket, $v): void {
            $this->tickets->updateContent($ticket->id, [
                'title' => $v->get('title'),
                'description' => $v->get('description'),
                'category' => $v->get('category'),
                'address' => $v->nullable('address'),
            ]);
            $this->events->record($ticket->id, $actor->id, 'EDITED', 'Dados do chamado atualizados');

            $newPriority = Priority::tryFrom($v->get('priority'));
            if ($newPriority !== null && $newPriority !== $ticket->priority && $this->policy->changePriority($actor, $ticket)) {
                $this->tickets->updatePriority($ticket->id, $newPriority->value);
                $this->events->record(
                    $ticket->id,
                    $actor->id,
                    'PRIORITY_CHANGED',
                    "Prioridade alterada de {$ticket->priority->label()} para {$newPriority->label()}",
                );
            }
        });

        // Regra de negócio: chamado alterado depois da OS criada avisa a equipe técnica.
        if ($ticket->activeWorkOrderId !== null) {
            $this->notifier->notify(
                $this->workOrders->memberIds($ticket->activeWorkOrderId),
                $ticket->id,
                'ticket_updated',
                "O chamado {$ticket->code()} foi atualizado. Confira a descrição antes do atendimento.",
                $actor->id,
            );
        }
    }

    public function assume(User $actor, int $ticketId): void
    {
        $ticket = $this->db->transaction(function () use ($actor, $ticketId): Ticket {
            $status = $this->tickets->lockStatus($ticketId) ?? throw new NotFoundException('Chamado não encontrado.');
            $ticket = $this->get($actor, $ticketId);
            if (!$this->policy->assumeTicket($actor, $ticket)) {
                throw new DomainException('Este chamado já foi assumido por outra pessoa.');
            }
            $this->tickets->changeStatus($ticketId, TicketStatus::Assumed, [
                'assigned_to' => $actor->id,
                'assumed_at' => $this->clock->sql(),
            ]);
            $this->events->record($ticketId, $actor->id, 'ASSUMED', "Chamado assumido por {$actor->name}", $status->value, TicketStatus::Assumed->value);

            return $ticket;
        });

        $this->notifier->notifyCompany(
            $ticket->companyId,
            $ticket->id,
            'ticket_assumed',
            "{$actor->firstName()} está cuidando do seu chamado {$ticket->code()}.",
        );
    }

    public function resolveRemotely(User $actor, int $ticketId, string $resolution): void
    {
        $resolution = trim($resolution);
        $v = new Validator(['resolution' => $resolution]);
        $v->required('resolution', 'A solução')->minLength('resolution', 10, 'A solução')->maxLength('resolution', 5000, 'A solução');
        $v->assertValid();

        $ticket = $this->db->transaction(function () use ($actor, $ticketId, $resolution): Ticket {
            $this->tickets->lockStatus($ticketId) ?? throw new NotFoundException('Chamado não encontrado.');
            $ticket = $this->get($actor, $ticketId);
            if (!$this->policy->resolveRemotely($actor, $ticket)) {
                throw new DomainException('Só é possível resolver sem OS um chamado em triagem.');
            }
            $this->tickets->changeStatus($ticketId, TicketStatus::Resolved, [
                'resolution' => $resolution,
                'resolved_at' => $this->clock->sql(),
            ]);
            $this->events->record($ticketId, $actor->id, 'RESOLVED', 'Resolvido remotamente: ' . $resolution, $ticket->status->value, TicketStatus::Resolved->value);

            return $ticket;
        });

        $this->notifier->notifyCompany(
            $ticket->companyId,
            $ticket->id,
            'ticket_resolved',
            "Seu chamado {$ticket->code()} foi resolvido. Confira e confirme o encerramento.",
        );
    }

    public function cancel(User $actor, int $ticketId, string $reason): void
    {
        $reason = trim($reason);
        $v = new Validator(['reason' => $reason]);
        $v->required('reason', 'O motivo')->minLength('reason', 5, 'O motivo')->maxLength('reason', 1000, 'O motivo');
        $v->assertValid();

        [$ticket, $memberIds] = $this->db->transaction(function () use ($actor, $ticketId, $reason): array {
            $this->tickets->lockStatus($ticketId) ?? throw new NotFoundException('Chamado não encontrado.');
            $ticket = $this->get($actor, $ticketId);
            if (!$this->policy->cancelTicket($actor, $ticket)) {
                throw new DomainException('Este chamado não pode mais ser cancelado.');
            }

            $memberIds = [];
            $workOrderId = $this->workOrders->activeIdForTicket($ticketId);
            if ($workOrderId !== null) {
                $this->workOrders->lock($workOrderId);
                $memberIds = $this->workOrders->memberIds($workOrderId);
                $this->workOrders->changeStatus($workOrderId, WorkOrderStatus::Cancelled, [
                    'cancelled_at' => $this->clock->sql(),
                    'cancel_reason' => 'Chamado cancelado: ' . $reason,
                ]);
                $this->events->record($ticketId, $actor->id, 'WO_CANCELLED', 'OS cancelada junto com o chamado', null, null, $workOrderId);
            }

            $this->tickets->changeStatus($ticketId, TicketStatus::Cancelled, [
                'cancel_reason' => $reason,
                'cancelled_at' => $this->clock->sql(),
            ]);
            $this->events->record($ticketId, $actor->id, 'CANCELLED', 'Chamado cancelado: ' . $reason, $ticket->status->value, TicketStatus::Cancelled->value);

            return [$ticket, $memberIds];
        });

        $message = "O chamado {$ticket->code()} foi cancelado. Motivo: {$reason}";
        // Técnicos que já estavam na OS são avisados imediatamente (podem estar a caminho do cliente).
        $this->notifier->notify($memberIds, $ticket->id, 'ticket_cancelled', $message, $actor->id);
        if ($actor->role === Role::Client) {
            $this->notifier->notify([$ticket->assignedTo], $ticket->id, 'ticket_cancelled', $message, $actor->id);
            if ($ticket->assignedTo === null) {
                $this->notifier->notifyStaff($ticket->id, 'ticket_cancelled', $message);
            }
        } else {
            $this->notifier->notifyCompany($ticket->companyId, $ticket->id, 'ticket_cancelled', $message);
        }
    }

    public function close(User $actor, int $ticketId): void
    {
        $ticket = $this->db->transaction(function () use ($actor, $ticketId): Ticket {
            $this->tickets->lockStatus($ticketId) ?? throw new NotFoundException('Chamado não encontrado.');
            $ticket = $this->get($actor, $ticketId);
            if (!$this->policy->closeTicket($actor, $ticket)) {
                throw new DomainException('Só chamados resolvidos podem ser encerrados.');
            }
            $this->tickets->changeStatus($ticketId, TicketStatus::Closed, ['closed_at' => $this->clock->sql()]);
            $description = $actor->role === Role::Client ? 'Solução confirmada pelo cliente' : 'Chamado encerrado pela equipe';
            $this->events->record($ticketId, $actor->id, 'CLOSED', $description, TicketStatus::Resolved->value, TicketStatus::Closed->value);

            return $ticket;
        });

        if ($actor->role === Role::Client) {
            $this->notifier->notify([$ticket->assignedTo], $ticket->id, 'ticket_closed', "O cliente confirmou a solução do chamado {$ticket->code()}.");
        } else {
            $this->notifier->notifyCompany($ticket->companyId, $ticket->id, 'ticket_closed', "O chamado {$ticket->code()} foi encerrado.");
        }
    }

    public function reopen(User $actor, int $ticketId, string $reason): void
    {
        $reason = trim($reason);
        $v = new Validator(['reason' => $reason]);
        $v->required('reason', 'O motivo')->minLength('reason', 10, 'O motivo')->maxLength('reason', 2000, 'O motivo');
        $v->assertValid();

        $ticket = $this->db->transaction(function () use ($actor, $ticketId, $reason): Ticket {
            $this->tickets->lockStatus($ticketId) ?? throw new NotFoundException('Chamado não encontrado.');
            $ticket = $this->get($actor, $ticketId);
            if (!$this->policy->reopenTicket($actor, $ticket)) {
                throw new DomainException('Este chamado não pode ser reaberto.');
            }
            $this->tickets->changeStatus($ticketId, TicketStatus::Reopened, ['resolved_at' => null, 'closed_at' => null]);
            $this->tickets->incrementReopenCount($ticketId);
            $this->comments->create($ticketId, $actor->id, 'Chamado reaberto: ' . $reason, false);
            $this->events->record($ticketId, $actor->id, 'REOPENED', 'Chamado reaberto pelo cliente: ' . $reason, $ticket->status->value, TicketStatus::Reopened->value);

            return $ticket;
        });

        $message = "O chamado {$ticket->code()} foi reaberto pelo cliente.";
        if ($ticket->assignedTo !== null) {
            $this->notifier->notify([$ticket->assignedTo], $ticket->id, 'ticket_reopened', $message);
        } else {
            $this->notifier->notifyStaff($ticket->id, 'ticket_reopened', $message);
        }
    }

    public function comment(User $actor, int $ticketId, string $body, bool $internal): void
    {
        $body = trim($body);
        $v = new Validator(['body' => $body]);
        $v->required('body', 'O comentário')->maxLength('body', 5000, 'O comentário');
        $v->assertValid();

        $ticket = $this->get($actor, $ticketId);
        if (!$this->policy->comment($actor, $ticket)) {
            throw new AuthorizationException('Não é possível comentar neste chamado.');
        }
        $internal = $internal && $this->policy->writeInternalNote($actor);
        $this->comments->create($ticket->id, $actor->id, $body, $internal);

        $team = $ticket->activeWorkOrderId !== null ? $this->workOrders->memberIds($ticket->activeWorkOrderId) : [];
        $message = "{$actor->firstName()} comentou no chamado {$ticket->code()}.";
        $this->notifier->notify([$ticket->assignedTo, ...$team], $ticket->id, 'comment', $message, $actor->id);
        if (!$internal && $actor->role !== Role::Client) {
            $this->notifier->notifyCompany($ticket->companyId, $ticket->id, 'comment', $message, $actor->id);
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    private function contentValidator(array $input): Validator
    {
        $v = new Validator($input);
        $v->required('title', 'O título')->minLength('title', 5, 'O título')->maxLength('title', 160, 'O título')
            ->required('description', 'A descrição')->minLength('description', 15, 'A descrição')->maxLength('description', 5000, 'A descrição')
            ->required('category', 'A categoria')->in('category', Category::class)
            ->maxLength('address', 255, 'O endereço');

        return $v;
    }
}

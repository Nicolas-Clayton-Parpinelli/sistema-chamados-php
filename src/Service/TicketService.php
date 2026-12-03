<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\Database;
use App\Domain\Category;
use App\Domain\Limits;
use App\Domain\NotificationType;
use App\Domain\Priority;
use App\Domain\Role;
use App\Domain\Ticket;
use App\Domain\TicketEventType;
use App\Domain\TicketStatus;
use App\Domain\User;
use App\Domain\WorkOrderStatus;
use App\Exception\BusinessRuleException;
use App\Exception\NotFoundException;
use App\Repository\CommentRepository;
use App\Repository\CompanyRepository;
use App\Repository\TicketEventRepository;
use App\Repository\TicketRepository;
use App\Repository\UserRepository;
use App\Repository\WorkOrderRepository;
use App\Security\Policy;
use App\Support\Clock;
use App\Support\Config;
use App\Support\UploadedFile;
use App\Support\Validator;
use DateTimeImmutable;

/**
 * Casos de uso do chamado. As ações que mudam a situação seguem o mesmo roteiro, dentro de uma transação:
 *   1. trava o chamado (e só depois a OS, se houver: ordem fixa evita deadlock);
 *   2. relê o chamado travado e confere a permissão na Policy (perfil → 403; situação → 422 com o motivo);
 *   3. muda a situação por TicketRepository::transition() (máquina de estados);
 *   4. registra o evento na linha do tempo e cria as notificações.
 * Se qualquer passo falhar, nada fica gravado pela metade.
 */
final class TicketService
{
    public function __construct(
        private readonly Database $db,
        private readonly TicketRepository $tickets,
        private readonly WorkOrderRepository $workOrders,
        private readonly CompanyRepository $companies,
        private readonly UserRepository $users,
        private readonly CommentRepository $comments,
        private readonly TicketEventRepository $events,
        private readonly AttachmentService $attachments,
        private readonly NotificationService $notifier,
        private readonly Policy $policy,
        private readonly Clock $clock,
        private readonly Config $config,
    ) {
    }

    /**
     * Chamado visível para o usuário. Para quem não pode vê-lo, ele simplesmente "não existe" (404).
     */
    public function get(User $viewer, int $id): Ticket
    {
        $ticket = $this->tickets->find($id);
        if ($ticket === null || !$this->policy->viewTicket($viewer, $ticket)) {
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
        $this->policy->createTicket($actor)->authorize();

        $v = $this->contentValidator($input);
        $v->field('priority', 'a prioridade')->required()->oneOf(Priority::class);
        if ($actor->role->isStaff()) {
            $v->field('company_id', 'a empresa')->required();
        }
        $v->assertValid();

        $companyId = $actor->role === Role::Client ? (int) $actor->companyId : (int) $v->get('company_id');
        $company = $this->companies->find($companyId);
        if ($company === null || !$company->isActive) {
            throw new BusinessRuleException('Empresa inválida ou desativada.');
        }

        // Arquivos são conferidos antes de abrir a transação: um anexo inválido não cria chamado nenhum.
        $validatedFiles = $this->attachments->validate($files);

        return $this->db->transaction(function () use ($actor, $v, $company, $validatedFiles): int {
            // Contagem e gravação na mesma transação, com trava por usuário: dois envios simultâneos não furam o limite.
            $this->db->lockKey('tickets.hourly', $actor->id);
            $since = $this->clock->sql($this->clock->now()->modify('-1 hour'));
            if ($this->tickets->countOpenedBySince($actor->id, $since) >= $this->config->ticketsPerHour) {
                throw new BusinessRuleException('Você abriu muitos chamados na última hora. Aguarde um pouco ou complemente um chamado já aberto.');
            }
            $id = $this->tickets->create([
                'company_id' => $company->id,
                'opened_by' => $actor->id,
                'title' => $v->get('title'),
                'description' => $v->get('description'),
                'category' => Category::from($v->get('category')),
                'priority' => Priority::from($v->get('priority')),
                'address' => $v->nullable('address'),
            ]);
            $this->events->record($id, TicketEventType::Created, 'Chamado aberto', actorId: $actor->id, to: TicketStatus::Open);
            $ticket = $this->tickets->find($id) ?? throw new NotFoundException();
            $this->attachments->store($ticket, $actor, $validatedFiles);

            $this->notifier->notifyStaff(
                $id,
                NotificationType::TicketCreated,
                "Novo chamado {$ticket->code()} de {$company->name}: {$ticket->title}",
                $actor->id,
            );

            return $id;
        });
    }

    /**
     * @param array<string, mixed> $input
     */
    public function update(User $actor, int $ticketId, array $input): void
    {
        $v = $this->contentValidator($input);
        $v->field('priority', 'a prioridade')->oneOf(Priority::class);
        $v->assertValid();

        $this->db->transaction(function () use ($actor, $ticketId, $v): void {
            $ticket = $this->lockAndGet($actor, $ticketId);
            $this->policy->editTicket($actor, $ticket)->authorize();

            $this->tickets->updateContent($ticket->id, [
                'title' => $v->get('title'),
                'description' => $v->get('description'),
                'category' => Category::from($v->get('category')),
                'address' => $v->nullable('address'),
            ]);
            $this->events->record($ticket->id, TicketEventType::Edited, 'Dados do chamado atualizados', actorId: $actor->id);

            $newPriority = Priority::tryFrom($v->get('priority'));
            if ($newPriority !== null && $newPriority !== $ticket->priority && $this->policy->changePriority($actor, $ticket)->allowed) {
                $this->changePriority($actor, $ticket, $newPriority);
            }

            // Chamado alterado depois da OS criada: a equipe técnica precisa saber antes de sair para o atendimento.
            if ($ticket->activeWorkOrderId !== null) {
                $this->notifier->notify(
                    $this->workOrders->currentMemberIds($ticket->activeWorkOrderId),
                    $ticket->id,
                    NotificationType::TicketUpdated,
                    "O chamado {$ticket->code()} foi atualizado. Confira a descrição antes do atendimento.",
                    $actor->id,
                );
            }
        });
    }

    public function assume(User $actor, int $ticketId): void
    {
        $this->db->transaction(function () use ($actor, $ticketId): void {
            $ticket = $this->lockAndGet($actor, $ticketId);
            $this->policy->assumeTicket($actor, $ticket)->authorize();
            $this->tickets->transition($ticket->id, $ticket->status, TicketStatus::Assumed, [
                'assigned_to' => $actor->id,
                // O tempo de primeira resposta conta a partir da primeira vez que alguém assumiu.
                'assumed_at' => $this->clock->sql($ticket->assumedAt ?? $this->clock->now()),
            ]);
            $this->events->record(
                $ticket->id,
                TicketEventType::Assumed,
                "Chamado assumido por {$actor->name}",
                actorId: $actor->id,
                from: $ticket->status,
                to: TicketStatus::Assumed,
            );
            $this->notifier->notifyCompany(
                $ticket->companyId,
                $ticket->id,
                NotificationType::TicketAssumed,
                "{$actor->firstName()} está cuidando do seu chamado {$ticket->code()}.",
            );
        });
    }

    public function resolveRemotely(User $actor, int $ticketId, string $resolution): void
    {
        $resolution = Validator::text($resolution, 'a solução', Limits::RESOLUTION_MIN, Limits::TEXT_MAX, 'resolution');

        $this->db->transaction(function () use ($actor, $ticketId, $resolution): void {
            $ticket = $this->lockAndGet($actor, $ticketId);
            $this->policy->resolveRemotely($actor, $ticket)->authorize();
            $this->tickets->transition($ticket->id, $ticket->status, TicketStatus::Resolved, [
                'resolution' => $resolution,
                'resolved_at' => $this->clock->sql(),
            ]);
            $this->events->record(
                $ticket->id,
                TicketEventType::Resolved,
                'Resolvido remotamente: ' . $resolution,
                actorId: $actor->id,
                from: $ticket->status,
                to: TicketStatus::Resolved,
            );
            $this->notifier->notifyCompany(
                $ticket->companyId,
                $ticket->id,
                NotificationType::TicketResolved,
                "Seu chamado {$ticket->code()} foi resolvido. Confira e confirme o encerramento.",
            );
        });
    }

    public function cancel(User $actor, int $ticketId, string $reason): void
    {
        $reason = Validator::text($reason, 'o motivo', Limits::REASON_MIN);

        $this->db->transaction(function () use ($actor, $ticketId, $reason): void {
            $ticket = $this->lockAndGet($actor, $ticketId);
            $this->policy->cancelTicket($actor, $ticket)->authorize();

            $team = [];
            if ($ticket->activeWorkOrderId !== null) {
                $workOrderId = $ticket->activeWorkOrderId;
                $status = $this->workOrders->lock($workOrderId) ?? throw new NotFoundException();
                $team = $this->workOrders->currentMemberIds($workOrderId);
                $this->workOrders->transition($workOrderId, $status, WorkOrderStatus::Cancelled, [
                    'cancelled_at' => $this->clock->sql(),
                    'cancel_reason' => 'Chamado cancelado: ' . $reason,
                ]);
                $this->events->record(
                    $ticket->id,
                    TicketEventType::WorkOrderCancelled,
                    'OS cancelada junto com o chamado',
                    actorId: $actor->id,
                    workOrderId: $workOrderId,
                );
            }

            $this->tickets->transition($ticket->id, $ticket->status, TicketStatus::Cancelled, [
                'cancel_reason' => $reason,
                'cancelled_at' => $this->clock->sql(),
            ]);
            $this->events->record(
                $ticket->id,
                TicketEventType::Cancelled,
                'Chamado cancelado: ' . $reason,
                actorId: $actor->id,
                from: $ticket->status,
                to: TicketStatus::Cancelled,
            );

            $message = "O chamado {$ticket->code()} foi cancelado. Motivo: {$reason}";
            // Técnicos da OS são avisados na hora: podem estar a caminho do cliente.
            $this->notifier->notify($team, $ticket->id, NotificationType::TicketCancelled, $message, $actor->id);
            if ($actor->role === Role::Client) {
                $this->notifier->notifyOwnerOrStaff($ticket->assignedTo, $ticket->id, NotificationType::TicketCancelled, $message);
            } else {
                $this->notifier->notifyCompany($ticket->companyId, $ticket->id, NotificationType::TicketCancelled, $message);
                // Outra pessoa da equipe cancelou um chamado que tinha dono: o dono precisa saber.
                if ($ticket->assignedTo !== null && $ticket->assignedTo !== $actor->id) {
                    $this->notifier->notifyOwnerOrStaff($ticket->assignedTo, $ticket->id, NotificationType::TicketCancelled, $message, $actor->id);
                }
            }
        });
    }

    public function close(User $actor, int $ticketId): void
    {
        $this->db->transaction(function () use ($actor, $ticketId): void {
            $ticket = $this->lockAndGet($actor, $ticketId);
            $this->policy->closeTicket($actor, $ticket)->authorize();
            $this->tickets->transition($ticket->id, $ticket->status, TicketStatus::Closed, ['closed_at' => $this->clock->sql()]);
            $byClient = $actor->role === Role::Client;
            $this->events->record(
                $ticket->id,
                TicketEventType::Closed,
                $byClient ? 'Solução confirmada pelo cliente' : 'Chamado encerrado pela equipe',
                actorId: $actor->id,
                from: $ticket->status,
                to: TicketStatus::Closed,
            );

            if ($byClient) {
                $this->notifier->notifyOwnerOrStaff(
                    $ticket->assignedTo,
                    $ticket->id,
                    NotificationType::TicketClosed,
                    "O cliente confirmou a solução do chamado {$ticket->code()}.",
                );
            } else {
                $this->notifier->notifyCompany($ticket->companyId, $ticket->id, NotificationType::TicketClosed, "O chamado {$ticket->code()} foi encerrado.");
            }
        });
    }

    public function reopen(User $actor, int $ticketId, string $reason): void
    {
        $reason = Validator::text($reason, 'o motivo', Limits::REOPEN_REASON_MIN);

        $this->db->transaction(function () use ($actor, $ticketId, $reason): void {
            $ticket = $this->lockAndGet($actor, $ticketId);
            $this->policy->reopenTicket($actor, $ticket)->authorize();
            // Volta para a triagem sem dono: quem assumir de novo fica registrado no evento "assumido".
            $this->tickets->transition($ticket->id, $ticket->status, TicketStatus::Reopened, [
                'resolution' => null,
                'resolved_at' => null,
                'closed_at' => null,
                'assigned_to' => null,
                'assumed_at' => null,
            ]);
            $this->tickets->incrementReopenCount($ticket->id);
            $this->comments->create($ticket->id, $actor->id, 'Chamado reaberto: ' . $reason, false);
            $this->events->record(
                $ticket->id,
                TicketEventType::Reopened,
                'Chamado reaberto pelo cliente: ' . $reason,
                actorId: $actor->id,
                from: $ticket->status,
                to: TicketStatus::Reopened,
            );
            $this->notifier->notifyOwnerOrStaff(
                $ticket->assignedTo,
                $ticket->id,
                NotificationType::TicketReopened,
                "O chamado {$ticket->code()} foi reaberto pelo cliente.",
            );
        });
    }

    public function comment(User $actor, int $ticketId, string $body, bool $internal): void
    {
        $body = Validator::text($body, 'o comentário', 1, Limits::COMMENT_MAX, 'body');

        $this->db->transaction(function () use ($actor, $ticketId, $body, $internal): void {
            $ticket = $this->lockAndGet($actor, $ticketId);
            $this->policy->comment($actor, $ticket)->authorize();
            $internal = $internal && $this->policy->seeInternalDetails($actor);
            $this->comments->create($ticket->id, $actor->id, $body, $internal);

            $message = "{$actor->firstName()} comentou no chamado {$ticket->code()}.";
            $team = $ticket->activeWorkOrderId !== null ? $this->workOrders->currentMemberIds($ticket->activeWorkOrderId) : [];
            $this->notifier->notify($team, $ticket->id, NotificationType::TicketCommented, $message, $actor->id);

            if ($actor->role === Role::Client) {
                // Resposta pela conversa num chamado resolvido: a equipe confere se precisa reabrir
                // (e o encerramento automático volta a contar a partir desta mensagem).
                $clientMessage = $ticket->status === TicketStatus::Resolved
                    ? "{$actor->firstName()} respondeu no chamado resolvido {$ticket->code()}. Confira se é preciso reabrir."
                    : $message;
                $this->notifier->notifyOwnerOrStaff($ticket->assignedTo, $ticket->id, NotificationType::TicketCommented, $clientMessage);
            } else {
                // Só avisa o responsável se ele ainda for da equipe e estiver ativo (nunca um ex-atendente
                // que virou cliente de outra empresa); sem responsável, ninguém da equipe precisa do eco.
                if ($ticket->assignedTo !== null && $ticket->assignedTo !== $actor->id) {
                    $this->notifier->notifyOwnerOrStaff($ticket->assignedTo, $ticket->id, NotificationType::TicketCommented, $message, $actor->id);
                }
                if (!$internal) {
                    $this->notifier->notifyCompany($ticket->companyId, $ticket->id, NotificationType::TicketCommented, $message, $actor->id);
                }
            }
        });
    }

    /**
     * Passa o chamado para outra pessoa da equipe de atendimento (ex.: troca de turno ou férias).
     */
    public function transfer(User $actor, int $ticketId, int $newOwnerId): void
    {
        $this->db->transaction(function () use ($actor, $ticketId, $newOwnerId): void {
            $ticket = $this->lockAndGet($actor, $ticketId);
            $this->policy->transferTicket($actor, $ticket)->authorize();
            $owner = $this->users->find($newOwnerId);
            if ($owner === null || !$owner->isActive || !$owner->role->isStaff()) {
                throw new BusinessRuleException('Escolha uma pessoa ativa da equipe de atendimento.');
            }
            if ($owner->id === $ticket->assignedTo) {
                throw new BusinessRuleException("{$owner->name} já é o responsável por este chamado.");
            }
            $this->moveTo($actor, $ticket, $owner, "Chamado transferido de {$this->ownerName($ticket)} para {$owner->name}", TicketStatus::inServiceCases());
        });
    }

    /**
     * Antes de desativar alguém ou tirá-lo da equipe de atendimento: os chamados que ainda são
     * dele (em atendimento ou resolvidos esperando o cliente) passam para quem está fazendo a
     * mudança, dentro da transação de quem chama. Cada chamado é travado antes de mudar, na mesma
     * ordem de travas dos outros casos de uso (chamado antes de usuário).
     *
     * @return int quantos chamados foram transferidos
     */
    public function transferAllFrom(User $actor, User $from, string $reason): int
    {
        $moved = 0;
        foreach ($this->tickets->ownedBy($from->id) as $id) {
            $this->tickets->lock($id);
            $ticket = $this->tickets->find($id) ?? throw new NotFoundException();
            // Entre a lista e a trava o chamado pode ter sido encerrado ou transferido: só move o que ainda é dele.
            if ($ticket->assignedTo !== $from->id || !in_array($ticket->status, TicketStatus::ownedCases(), true)) {
                continue;
            }
            $this->moveTo($actor, $ticket, $actor, "Chamado transferido de {$from->name} para {$actor->name} ({$reason})", TicketStatus::ownedCases());
            $moved++;
        }

        return $moved;
    }

    /**
     * @param list<TicketStatus> $allowed
     */
    private function moveTo(User $actor, Ticket $ticket, User $owner, string $description, array $allowed): void
    {
        $this->tickets->reassign($ticket->id, $owner->id, $allowed);
        $this->events->record($ticket->id, TicketEventType::Transferred, $description, actorId: $actor->id);
        $this->notifier->notify(
            [$owner->id],
            $ticket->id,
            NotificationType::TicketTransferred,
            "O chamado {$ticket->code()} agora está com você.",
            $actor->id,
        );
    }

    private function ownerName(Ticket $ticket): string
    {
        return $ticket->assignedToName ?? 'ninguém';
    }

    /**
     * Prioridade nova: se a OS ainda não foi aceita, ela acompanha a mudança com prazo recalculado
     * a partir da criação da OS. Com técnico já em campo, o prazo combinado é mantido.
     */
    private function changePriority(User $actor, Ticket $ticket, Priority $priority): void
    {
        $this->tickets->updatePriority($ticket->id, $priority);
        $description = "Prioridade alterada de {$ticket->priority->label()} para {$priority->label()}";

        $workOrderStatus = $ticket->activeWorkOrderId !== null ? $this->workOrders->lock($ticket->activeWorkOrderId) : null;
        if ($ticket->activeWorkOrderId !== null && $workOrderStatus === WorkOrderStatus::Available) {
            $createdAt = $this->workOrders->createdAt($ticket->activeWorkOrderId) ?? $this->clock->sql();
            $deadline = $priority->deadlineFrom(new DateTimeImmutable($createdAt));
            // Um prazo que já teria vencido com a nova prioridade passa a contar de agora.
            if ($deadline <= $this->clock->now()) {
                $deadline = $priority->deadlineFrom($this->clock->now());
            }
            $this->workOrders->reprioritize($ticket->activeWorkOrderId, $priority, $this->clock->sql($deadline));
            $description .= ' (prazo da OS recalculado)';
        } elseif ($ticket->activeWorkOrderId !== null && $workOrderStatus === WorkOrderStatus::InProgress) {
            // Técnico já em campo: a OS acompanha a prioridade, mas o prazo combinado com ele não muda.
            $this->workOrders->reprioritize($ticket->activeWorkOrderId, $priority, null);
            $description .= ' (prazo da OS mantido: técnico já em atendimento)';
        }

        $this->events->record($ticket->id, TicketEventType::PriorityChanged, $description, actorId: $actor->id);
    }

    /**
     * Trava o chamado e devolve a versão travada, já conferindo se o usuário pode vê-lo
     * (quem não pode ver recebe 404: a resposta não confirma que o chamado existe).
     */
    private function lockAndGet(User $actor, int $ticketId): Ticket
    {
        $this->tickets->lock($ticketId) ?? throw new NotFoundException('Chamado não encontrado.');

        return $this->get($actor, $ticketId);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function contentValidator(array $input): Validator
    {
        $v = new Validator($input);
        $v->field('title', 'o título')->required()->length(Limits::TITLE_MIN, Limits::TITLE_MAX);
        $v->field('description', 'a descrição')->required()->length(Limits::DESCRIPTION_MIN, Limits::TEXT_MAX);
        $v->field('category', 'a categoria')->required()->oneOf(Category::class);
        $v->field('address', 'o endereço')->length(0, Limits::ADDRESS_MAX);

        return $v;
    }
}

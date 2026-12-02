<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\DomainException;
use App\Domain\NotFoundException;
use App\Domain\Role;
use App\Service\TicketService;
use App\Service\WorkOrderService;
use App\Support\ValidationException;

/**
 * Fluxo completo do chamado, do jeito que acontece na operação.
 */
final class TicketFlowTest extends IntegrationTestCase
{
    public function testFullLifecycleFromOpeningToClosing(): void
    {
        $client = $this->user(Role::Client);
        $attendant = $this->user(Role::Attendant);
        $technician = $this->user(Role::Technician);
        $tickets = $this->service(TicketService::class);
        $workOrders = $this->service(WorkOrderService::class);

        $ticketId = $tickets->open($client, $this->ticketInput());
        self::assertSame('open', $this->ticketStatus($ticketId));
        self::assertSame(1, $this->countRows('notifications', 'user_id = ?', [$attendant->id]), 'atendente avisado do novo chamado');

        $tickets->assume($attendant, $ticketId);
        self::assertSame('assumed', $this->ticketStatus($ticketId));

        $workOrderId = $workOrders->create($attendant, $ticketId, 'Levar fonte reserva');
        self::assertSame('awaiting_technician', $this->ticketStatus($ticketId));
        self::assertSame(
            '2026-03-10 17:00:00+00',
            $this->db->fetchValue("SELECT to_char(deadline_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') || '+00' FROM work_orders WHERE id = ?", [$workOrderId]),
            'prioridade alta: prazo de 4 horas',
        );
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'work_order_available'", [$technician->id]));

        $workOrders->accept($technician, $workOrderId);
        self::assertSame('in_progress', $this->ticketStatus($ticketId));
        self::assertSame('in_progress', $this->workOrderStatus($workOrderId));

        $workOrders->completePart($technician, $workOrderId, 'Cabo de energia trocado e impressora testada.');
        self::assertSame('completed', $this->workOrderStatus($workOrderId));
        self::assertSame('resolved', $this->ticketStatus($ticketId));
        self::assertStringContainsString('Cabo de energia trocado', (string) $this->db->fetchValue('SELECT resolution FROM tickets WHERE id = ?', [$ticketId]));

        $tickets->close($client, $ticketId);
        self::assertSame('closed', $this->ticketStatus($ticketId));

        $actions = array_column($this->db->fetchAll('SELECT action FROM ticket_events WHERE ticket_id = ? ORDER BY id', [$ticketId]), 'action');
        self::assertSame(['CREATED', 'ASSUMED', 'WO_CREATED', 'WO_ACCEPTED', 'TECHNICIAN_COMPLETED', 'WO_COMPLETED', 'CLOSED'], $actions);
    }

    public function testClientCanReopenResolvedTicketWithReason(): void
    {
        $client = $this->user(Role::Client);
        $attendant = $this->user(Role::Attendant);
        $tickets = $this->service(TicketService::class);

        $ticketId = $tickets->open($client, $this->ticketInput());
        $tickets->assume($attendant, $ticketId);
        $tickets->resolveRemotely($attendant, $ticketId, 'Driver reinstalado por acesso remoto.');

        try {
            $tickets->reopen($client, $ticketId, 'curto');
            self::fail('Motivo curto deveria ser recusado');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('reason', $e->errors);
        }

        $tickets->reopen($client, $ticketId, 'Voltou a falhar depois de reiniciar o computador.');
        self::assertSame('reopened', $this->ticketStatus($ticketId));
        self::assertSame(1, $this->db->fetchInt('SELECT reopen_count FROM tickets WHERE id = ?', [$ticketId]));
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'ticket_reopened'", [$attendant->id]));

        // Reaberto volta para a fila e pode ser assumido de novo.
        $tickets->assume($attendant, $ticketId);
        self::assertSame('assumed', $this->ticketStatus($ticketId));
    }

    public function testCancellingTicketCancelsActiveWorkOrderAndWarnsTechnicians(): void
    {
        $client = $this->user(Role::Client);
        $attendant = $this->user(Role::Attendant);
        $technician = $this->user(Role::Technician);
        $tickets = $this->service(TicketService::class);
        $workOrders = $this->service(WorkOrderService::class);

        $ticketId = $tickets->open($client, $this->ticketInput());
        $tickets->assume($attendant, $ticketId);
        $workOrderId = $workOrders->create($attendant, $ticketId, null);
        $workOrders->accept($technician, $workOrderId);

        $tickets->cancel($client, $ticketId, 'Problema resolvido pelo próprio fornecedor.');

        self::assertSame('cancelled', $this->ticketStatus($ticketId));
        self::assertSame('cancelled', $this->workOrderStatus($workOrderId));
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'ticket_cancelled'", [$technician->id]));
    }

    public function testCannotAssumeTicketTwice(): void
    {
        $client = $this->user(Role::Client);
        $first = $this->user(Role::Attendant);
        $second = $this->user(Role::Attendant);
        $tickets = $this->service(TicketService::class);

        $ticketId = $tickets->open($client, $this->ticketInput());
        $tickets->assume($first, $ticketId);

        $this->expectException(DomainException::class);
        $tickets->assume($second, $ticketId);
    }

    public function testValidationRejectsIncompleteTicket(): void
    {
        $client = $this->user(Role::Client);

        try {
            $this->service(TicketService::class)->open($client, ['title' => 'Oi', 'description' => '', 'category' => 'x', 'priority' => 'high']);
            self::fail('Deveria recusar');
        } catch (ValidationException $e) {
            self::assertEqualsCanonicalizing(['title', 'description', 'category'], array_keys($e->errors));
        }
        self::assertSame(0, $this->countRows('tickets'));
    }

    public function testStaffOpensTicketOnBehalfOfCompany(): void
    {
        $attendant = $this->user(Role::Attendant);
        $companyId = $this->company('Mercado Central', $this->cnpj(901));

        $ticketId = $this->service(TicketService::class)->open($attendant, $this->ticketInput(['company_id' => (string) $companyId]));

        self::assertSame($companyId, $this->db->fetchInt('SELECT company_id FROM tickets WHERE id = ?', [$ticketId]));
    }

    public function testClientCannotSeeAnotherCompanysTicket(): void
    {
        $owner = $this->user(Role::Client);
        $stranger = $this->user(Role::Client);
        $ticketId = $this->service(TicketService::class)->open($owner, $this->ticketInput());

        $this->expectException(NotFoundException::class);
        $this->service(TicketService::class)->get($stranger, $ticketId);
    }

    public function testEditingTicketWithActiveWorkOrderNotifiesTeam(): void
    {
        $client = $this->user(Role::Client);
        $attendant = $this->user(Role::Attendant);
        $technician = $this->user(Role::Technician);
        $tickets = $this->service(TicketService::class);
        $workOrders = $this->service(WorkOrderService::class);

        $ticketId = $tickets->open($client, $this->ticketInput());
        $tickets->assume($attendant, $ticketId);
        $workOrderId = $workOrders->create($attendant, $ticketId, null);

        // Ainda aguardando técnico: o cliente pode completar a descrição.
        $tickets->update($client, $ticketId, $this->ticketInput(['description' => 'Atualização: agora a impressora também faz barulho estranho.']));
        self::assertSame(1, $this->countRows('ticket_events', "ticket_id = ? AND action = 'EDITED'", [$ticketId]));

        $workOrders->accept($technician, $workOrderId);
        // Em atendimento o conteúdo fica travado.
        $this->expectException(\App\Domain\AuthorizationException::class);
        $tickets->update($client, $ticketId, $this->ticketInput());
    }

    public function testInternalNotesAreHiddenFromClients(): void
    {
        $client = $this->user(Role::Client);
        $attendant = $this->user(Role::Attendant);
        $tickets = $this->service(TicketService::class);

        $ticketId = $tickets->open($client, $this->ticketInput());
        $tickets->comment($attendant, $ticketId, 'Cliente com contrato vencido, avisar o comercial.', true);
        $tickets->comment($attendant, $ticketId, 'Olá! Já estamos verificando.', false);
        // Cliente tentando marcar como interna: vira comentário público.
        $tickets->comment($client, $ticketId, 'Obrigado!', true);

        $repo = $this->service(\App\Repository\CommentRepository::class);
        self::assertCount(2, $repo->forTicket($ticketId, includeInternal: false));
        self::assertCount(3, $repo->forTicket($ticketId, includeInternal: true));
        self::assertSame(0, $this->countRows('ticket_comments', 'user_id = ? AND is_internal', [$client->id]));
    }
}

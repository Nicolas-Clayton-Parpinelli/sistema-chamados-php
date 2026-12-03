<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Limits;
use App\Domain\Role;
use App\Domain\TicketEvent;
use App\Domain\TicketEventType;
use App\Exception\BusinessRuleException;
use App\Exception\NotFoundException;
use App\Exception\ValidationException;
use App\Service\MaintenanceService;
use App\Service\TicketQueryService;
use App\Service\TicketService;
use App\Service\WorkOrderService;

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
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'work_order.available'", [$technician->id]));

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
        self::assertSame(['ticket.created', 'ticket.assumed', 'work_order.created', 'work_order.accepted', 'technician.completed', 'work_order.completed', 'ticket.closed'], $actions);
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
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'ticket.reopened'", [$attendant->id]));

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
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'ticket.cancelled'", [$technician->id]));
    }

    public function testCannotAssumeTicketTwice(): void
    {
        $client = $this->user(Role::Client);
        $first = $this->user(Role::Attendant);
        $second = $this->user(Role::Attendant);
        $tickets = $this->service(TicketService::class);

        $ticketId = $tickets->open($client, $this->ticketInput());
        $tickets->assume($first, $ticketId);

        $this->expectException(BusinessRuleException::class);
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

    public function testClientEditsUntilTheTechnicianAcceptsAndThenTheContentIsLocked(): void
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
        self::assertSame(1, $this->countRows('ticket_events', "ticket_id = ? AND action = 'ticket.edited'", [$ticketId]));

        $workOrders->accept($technician, $workOrderId);
        // Em atendimento o conteúdo fica travado para o cliente.
        $this->expectException(BusinessRuleException::class);
        $this->expectExceptionMessage('O atendimento já começou');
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

    public function testClosedTicketCanOnlyBeReopenedWithinTheWindow(): void
    {
        $client = $this->user(Role::Client);
        $attendant = $this->user(Role::Attendant);
        $tickets = $this->service(TicketService::class);
        $ticketId = $tickets->open($client, $this->ticketInput());
        $tickets->assume($attendant, $ticketId);
        $tickets->resolveRemotely($attendant, $ticketId, 'Configuração corrigida por acesso remoto.');
        $tickets->close($client, $ticketId);

        $this->clock->travel('+' . (Limits::REOPEN_WINDOW_DAYS + 1) . ' days');

        try {
            $tickets->reopen($client, $ticketId, 'Voltou a dar problema depois de um mês.');
            self::fail('Fora da janela de reabertura');
        } catch (BusinessRuleException $e) {
            self::assertStringContainsString('Abra um novo chamado', $e->getMessage());
        }
        self::assertSame('closed', $this->ticketStatus($ticketId));
    }

    public function testClosedTicketReopensOnTheLastDayOfTheWindowAndGoesBackToTriageWithoutOwner(): void
    {
        $client = $this->user(Role::Client);
        $attendant = $this->user(Role::Attendant);
        $tickets = $this->service(TicketService::class);
        $ticketId = $tickets->open($client, $this->ticketInput());
        $tickets->assume($attendant, $ticketId);
        $tickets->resolveRemotely($attendant, $ticketId, 'Configuração corrigida por acesso remoto.');
        $tickets->close($client, $ticketId);

        $this->clock->travel('+' . (Limits::REOPEN_WINDOW_DAYS - 1) . ' days +23 hours');
        $tickets->reopen($client, $ticketId, 'Voltou a falhar depois de algumas semanas.');

        $row = $this->db->fetchOne('SELECT status, assigned_to, assumed_at, reopen_count FROM tickets WHERE id = ?', [$ticketId]);
        self::assertSame(['status' => 'reopened', 'assigned_to' => null, 'assumed_at' => null, 'reopen_count' => 1], $row);
    }

    public function testPriorityChangeRecalculatesDeadlineOfAvailableWorkOrder(): void
    {
        $client = $this->user(Role::Client);
        $attendant = $this->user(Role::Attendant);
        $tickets = $this->service(TicketService::class);
        $ticketId = $tickets->open($client, $this->ticketInput(['priority' => 'low']));
        $tickets->assume($attendant, $ticketId);
        $workOrderId = $this->service(WorkOrderService::class)->create($attendant, $ticketId, null);

        $tickets->update($attendant, $ticketId, $this->ticketInput(['priority' => 'high']));

        self::assertSame('high', $this->db->fetchValue('SELECT priority FROM work_orders WHERE id = ?', [$workOrderId]));
        self::assertSame(
            '2026-03-10 17:00',
            $this->db->fetchValue("SELECT to_char(deadline_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI') FROM work_orders WHERE id = ?", [$workOrderId]),
            'alta: 4 horas a partir da criação da OS',
        );
        self::assertSame(1, $this->countRows('ticket_events', "ticket_id = ? AND action = 'ticket.priority_changed'", [$ticketId]));
    }

    public function testClientsHaveAnHourlyLimitOfNewTickets(): void
    {
        $client = $this->user(Role::Client);
        $tickets = $this->service(TicketService::class);
        $limit = $this->config()->ticketsPerHour;
        for ($i = 0; $i < $limit; $i++) {
            $tickets->open($client, $this->ticketInput());
        }

        try {
            $tickets->open($client, $this->ticketInput());
            self::fail('Limite por hora deveria valer');
        } catch (BusinessRuleException $e) {
            self::assertStringStartsWith('Você abriu muitos chamados na última hora', $e->getMessage());
        }

        $this->clock->travel('+61 minutes');
        $tickets->open($client, $this->ticketInput());
        self::assertSame($limit + 1, $this->countRows('tickets'));
    }

    public function testClientTimelineHidesInternalEvents(): void
    {
        $client = $this->user(Role::Client);
        $attendant = $this->user(Role::Attendant);
        $tickets = $this->service(TicketService::class);
        $ticketId = $tickets->open($client, $this->ticketInput());
        $tickets->assume($attendant, $ticketId);
        $this->service(WorkOrderService::class)->create($attendant, $ticketId, null);
        $this->clock->travel('+40 minutes');
        $this->service(MaintenanceService::class)->run();

        $queries = $this->service(TicketQueryService::class);
        $type = static fn (TicketEvent $e): TicketEventType => $e->type;
        $forClient = array_map($type, $queries->details($client, $ticketId)->events);
        $forStaff = array_map($type, $queries->details($attendant, $ticketId)->events);

        self::assertContains(TicketEventType::WorkOrderEscalated, $forStaff);
        self::assertNotContains(TicketEventType::WorkOrderEscalated, $forClient);
    }
}

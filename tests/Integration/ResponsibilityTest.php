<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Role;
use App\Domain\User;
use App\Exception\AuthorizationException;
use App\Exception\BusinessRuleException;
use App\Service\TicketService;
use App\Service\UserService;
use App\Service\WorkOrderService;
use PDOException;

/**
 * Quem responde pelo chamado: transferência entre atendentes e liberação automática de
 * chamados e OS quando alguém é desativado ou muda de perfil (nada fica órfão).
 */
final class ResponsibilityTest extends IntegrationTestCase
{
    private const CHECK_VIOLATION = '23514';

    private TicketService $tickets;
    private WorkOrderService $workOrders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tickets = $this->service(TicketService::class);
        $this->workOrders = $this->service(WorkOrderService::class);
    }

    /** @return array{0: int, 1: User} chamado assumido e quem assumiu */
    private function assumedTicket(): array
    {
        $attendant = $this->user(Role::Attendant);
        $ticketId = $this->tickets->open($this->user(Role::Client), $this->ticketInput());
        $this->tickets->assume($attendant, $ticketId);

        return [$ticketId, $attendant];
    }

    private function owner(int $ticketId): ?int
    {
        $value = $this->db->fetchValue('SELECT assigned_to FROM tickets WHERE id = ?', [$ticketId]);

        return $value === null ? null : (int) $value;
    }

    public function testStaffTransfersTicketAndNewOwnerIsNotified(): void
    {
        [$ticketId, $from] = $this->assumedTicket();
        $to = $this->user(Role::Attendant);

        $this->tickets->transfer($from, $ticketId, $to->id);

        self::assertSame($to->id, $this->owner($ticketId));
        self::assertSame('assumed', $this->ticketStatus($ticketId), 'a transferência não muda a situação');
        self::assertSame(1, $this->countRows('ticket_events', "ticket_id = ? AND action = 'ticket.transferred'", [$ticketId]));
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'ticket.transferred'", [$to->id]));
    }

    public function testTransferOnlyToActiveStaffAndOnlyByStaff(): void
    {
        $client = $this->user(Role::Client);
        $from = $this->user(Role::Attendant);
        $ticketId = $this->tickets->open($client, $this->ticketInput());
        $this->tickets->assume($from, $ticketId);

        foreach ([$this->user(Role::Technician), $this->user(Role::Client)] as $notStaff) {
            try {
                $this->tickets->transfer($from, $ticketId, $notStaff->id);
                self::fail("Transferir para {$notStaff->role->value} deveria falhar");
            } catch (BusinessRuleException $e) {
                self::assertStringContainsString('equipe de atendimento', $e->getMessage());
            }
        }

        // O cliente vê o chamado, mas transferir é coisa da equipe: 403 (e não 404).
        $this->expectException(AuthorizationException::class);
        $this->tickets->transfer($client, $ticketId, $this->user(Role::Attendant)->id);
    }

    public function testTransferIsRefusedOutsideService(): void
    {
        $attendant = $this->user(Role::Attendant);
        $ticketId = $this->tickets->open($this->user(Role::Client), $this->ticketInput());

        $this->expectException(BusinessRuleException::class);
        $this->expectExceptionMessage('em atendimento');
        $this->tickets->transfer($attendant, $ticketId, $this->user(Role::Attendant)->id);
    }

    public function testDeactivatingAttendantMovesTicketsToTheAdmin(): void
    {
        [$ticketId, $attendant] = $this->assumedTicket();
        $admin = $this->user(Role::Admin);

        $this->service(UserService::class)->setActive($admin, $attendant->id, false);

        self::assertSame($admin->id, $this->owner($ticketId));
        self::assertSame(1, $this->countRows('ticket_events', "ticket_id = ? AND action = 'ticket.transferred' AND description LIKE '%desativado%'", [$ticketId]));
    }

    public function testDeactivatingAttendantAlsoPassesOnResolvedTicketsWaitingForTheClient(): void
    {
        [$ticketId, $attendant] = $this->assumedTicket();
        $this->tickets->resolveRemotely($attendant, $ticketId, 'Senha redefinida por acesso remoto.');
        $admin = $this->user(Role::Admin);

        $this->service(UserService::class)->setActive($admin, $attendant->id, false);

        self::assertSame($admin->id, $this->owner($ticketId), 'Se o cliente reabrir ou responder, alguém ativo recebe.');
        self::assertSame('resolved', $this->ticketStatus($ticketId));
        self::assertFalse((bool) $this->db->fetchValue('SELECT is_active FROM users WHERE id = ?', [$attendant->id]));
    }

    public function testDemotingTechnicianRemovesHimFromActiveWorkOrders(): void
    {
        [$ticketId, $attendant] = $this->assumedTicket();
        $workOrderId = $this->workOrders->create($attendant, $ticketId, null);
        $technician = $this->user(Role::Technician);
        $this->workOrders->accept($technician, $workOrderId);
        $admin = $this->user(Role::Admin);

        $this->service(UserService::class)->update($admin, $technician->id, [
            'name' => $technician->name, 'email' => $technician->email, 'role' => 'attendant', 'phone' => '',
        ]);

        // Ele era o único técnico: a OS volta para a fila e o chamado volta a aguardar técnico.
        self::assertSame('available', $this->workOrderStatus($workOrderId));
        self::assertSame('awaiting_technician', $this->ticketStatus($ticketId));
        self::assertSame('left', $this->db->fetchValue('SELECT status FROM work_order_technicians WHERE technician_id = ?', [$technician->id]));
    }

    public function testDatabaseRefusesDeactivatingSomeoneWhoStillOwnsTickets(): void
    {
        [, $attendant] = $this->assumedTicket();

        // Mesmo que algum código esqueça de liberar os chamados, o banco não deixa sobrar responsável inativo.
        try {
            $this->db->execute('UPDATE users SET is_active = FALSE WHERE id = ?', [$attendant->id]);
            self::fail('O gatilho deveria recusar');
        } catch (PDOException $e) {
            self::assertSame(self::CHECK_VIOLATION, (string) $e->getCode());
        }
    }

    public function testInactiveUsersAreNotNotified(): void
    {
        $active = $this->user(Role::Attendant);
        $inactive = $this->user(Role::Attendant);
        $this->db->execute('UPDATE users SET is_active = FALSE WHERE id = ?', [$inactive->id]);

        // Chamado novo avisa toda a equipe ativa; quem foi desativado não recebe nada.
        $this->tickets->open($this->user(Role::Client), $this->ticketInput());

        self::assertSame(1, $this->countRows('notifications', 'user_id = ?', [$active->id]));
        self::assertSame(0, $this->countRows('notifications', 'user_id = ?', [$inactive->id]));
    }

    public function testEditingTicketDuringServiceWarnsTheTechnicians(): void
    {
        [$ticketId, $attendant] = $this->assumedTicket();
        $workOrderId = $this->workOrders->create($attendant, $ticketId, null);
        $technician = $this->user(Role::Technician);
        $this->workOrders->accept($technician, $workOrderId);

        $this->tickets->update($attendant, $ticketId, $this->ticketInput(['address' => 'Sala 12, segundo andar']));

        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'ticket.updated'", [$technician->id]));
    }
}

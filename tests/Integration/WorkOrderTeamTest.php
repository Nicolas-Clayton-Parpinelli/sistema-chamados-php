<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\AuthorizationException;
use App\Domain\DomainException;
use App\Domain\Role;
use App\Domain\User;
use App\Service\TicketService;
use App\Service\WorkOrderService;
use App\Support\ValidationException;

/**
 * Regras de equipe da OS: aceite único, apoio, saída, promoção e conclusão por partes.
 */
final class WorkOrderTeamTest extends IntegrationTestCase
{
    private User $attendant;
    private WorkOrderService $workOrders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->attendant = $this->user(Role::Attendant);
        $this->workOrders = $this->service(WorkOrderService::class);
    }

    private function openWorkOrder(string $priority = 'medium'): int
    {
        $client = $this->user(Role::Client);
        $tickets = $this->service(TicketService::class);
        $ticketId = $tickets->open($client, $this->ticketInput(['priority' => $priority]));
        $tickets->assume($this->attendant, $ticketId);

        return $this->workOrders->create($this->attendant, $ticketId, null);
    }

    public function testOnlyFirstTechnicianCanAccept(): void
    {
        $id = $this->openWorkOrder();
        $first = $this->user(Role::Technician);
        $second = $this->user(Role::Technician);

        $this->workOrders->accept($first, $id);

        try {
            $this->workOrders->accept($second, $id);
            self::fail('Segundo aceite deveria falhar');
        } catch (DomainException $e) {
            self::assertStringContainsString('já foi aceita', $e->getMessage());
        }
        self::assertSame(1, $this->countRows('work_order_technicians', 'work_order_id = ?', [$id]));
        self::assertSame('primary', $this->db->fetchValue('SELECT role FROM work_order_technicians WHERE technician_id = ?', [$first->id]));
    }

    public function testDatabaseGuaranteesSingleActiveWorkOrderPerTicket(): void
    {
        $id = $this->openWorkOrder();
        $ticketId = $this->db->fetchInt('SELECT ticket_id FROM work_orders WHERE id = ?', [$id]);

        $this->expectException(\PDOException::class);
        $this->db->insert(
            "INSERT INTO work_orders (ticket_id, created_by, priority, deadline_at) VALUES (?, ?, 'low', now())",
            [$ticketId, $this->attendant->id],
        );
    }

    public function testPrimaryCanCallSupportButSupportCannot(): void
    {
        $id = $this->openWorkOrder();
        [$primary, $support, $third] = [$this->user(Role::Technician), $this->user(Role::Technician), $this->user(Role::Technician)];
        $this->workOrders->accept($primary, $id);

        $this->workOrders->addTechnician($primary, $id, $support->id);
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'technician_added'", [$support->id]));

        $this->expectException(AuthorizationException::class);
        $this->workOrders->addTechnician($support, $id, $third->id);
    }

    public function testCannotAddSameTechnicianTwiceOrNonTechnician(): void
    {
        $id = $this->openWorkOrder();
        $primary = $this->user(Role::Technician);
        $this->workOrders->accept($primary, $id);

        try {
            $this->workOrders->addTechnician($this->attendant, $id, $primary->id);
            self::fail('Técnico duplicado');
        } catch (DomainException $e) {
            self::assertStringContainsString('já está nesta OS', $e->getMessage());
        }

        $this->expectException(DomainException::class);
        $this->workOrders->addTechnician($this->attendant, $id, $this->attendant->id);
    }

    public function testWhenPrimaryLeavesOldestSupportIsPromoted(): void
    {
        $id = $this->openWorkOrder();
        [$primary, $supportA, $supportB] = [$this->user(Role::Technician), $this->user(Role::Technician), $this->user(Role::Technician)];
        $this->workOrders->accept($primary, $id);
        $this->workOrders->addTechnician($primary, $id, $supportA->id);
        $this->clock->travel('+5 minutes');
        $this->workOrders->addTechnician($primary, $id, $supportB->id);

        $this->workOrders->leave($primary, $id, 'Emergência familiar');

        self::assertSame('primary', $this->db->fetchValue('SELECT role FROM work_order_technicians WHERE technician_id = ?', [$supportA->id]));
        self::assertSame('support', $this->db->fetchValue('SELECT role FROM work_order_technicians WHERE technician_id = ?', [$supportB->id]));
        self::assertSame('in_progress', $this->workOrderStatus($id));
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'technician_left'", [$this->attendant->id]));
    }

    public function testWhenLastTechnicianLeavesWorkOrderBecomesAvailableAgain(): void
    {
        $id = $this->openWorkOrder();
        $technician = $this->user(Role::Technician);
        $other = $this->user(Role::Technician);
        $this->workOrders->accept($technician, $id);

        $this->workOrders->leave($technician, $id, 'Precisei atender outro cliente');

        self::assertSame('available', $this->workOrderStatus($id));
        $ticketId = $this->db->fetchInt('SELECT ticket_id FROM work_orders WHERE id = ?', [$id]);
        self::assertSame('awaiting_technician', $this->ticketStatus($ticketId));
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'work_order_available' AND message LIKE '%voltou%'", [$other->id]));

        // Outro técnico consegue aceitar normalmente.
        $this->workOrders->accept($other, $id);
        self::assertSame('in_progress', $this->workOrderStatus($id));
    }

    public function testWorkOrderCompletesOnlyWhenEveryoneFinishes(): void
    {
        $id = $this->openWorkOrder();
        [$primary, $support] = [$this->user(Role::Technician), $this->user(Role::Technician)];
        $this->workOrders->accept($primary, $id);
        $this->workOrders->addTechnician($primary, $id, $support->id);

        $this->workOrders->completePart($primary, $id, 'Servidor reiniciado e discos verificados.');
        self::assertSame('in_progress', $this->workOrderStatus($id));

        $this->workOrders->completePart($support, $id, 'Backup antigo movido para o NAS.');
        self::assertSame('completed', $this->workOrderStatus($id));
    }

    public function testRemovingPendingMemberWhenOthersFinishedCompletesWorkOrder(): void
    {
        $id = $this->openWorkOrder();
        [$primary, $support] = [$this->user(Role::Technician), $this->user(Role::Technician)];
        $this->workOrders->accept($primary, $id);
        $this->workOrders->addTechnician($primary, $id, $support->id);
        $this->workOrders->completePart($primary, $id, 'Toda a parte elétrica foi resolvida.');

        $this->workOrders->removeTechnician($this->attendant, $id, $support->id, 'Não foi mais necessário');

        self::assertSame('completed', $this->workOrderStatus($id));
    }

    public function testOverdueCompletionRequiresJustification(): void
    {
        $id = $this->openWorkOrder('high');
        $technician = $this->user(Role::Technician);
        $this->workOrders->accept($technician, $id);
        $this->clock->travel('+5 hours');

        try {
            $this->workOrders->completePart($technician, $id, 'Feito.');
            self::fail('Justificativa curta deveria ser recusada');
        } catch (ValidationException $e) {
            self::assertStringContainsString('justificativa', $e->errors['notes']);
        }

        $this->workOrders->completePart($technician, $id, 'Peça chegou atrasada do fornecedor; instalada e testada.');
        self::assertSame('completed', $this->workOrderStatus($id));
        self::assertSame(1, $this->countRows('ticket_events', "action = 'TECHNICIAN_COMPLETED' AND description LIKE '%fora do prazo%'"));
    }

    public function testCancellingWorkOrderSendsTicketBackToTriage(): void
    {
        $id = $this->openWorkOrder();
        $technician = $this->user(Role::Technician);
        $this->workOrders->accept($technician, $id);

        $this->workOrders->cancel($this->attendant, $id, 'Cliente vai trazer o equipamento até nós');

        $ticketId = $this->db->fetchInt('SELECT ticket_id FROM work_orders WHERE id = ?', [$id]);
        self::assertSame('cancelled', $this->workOrderStatus($id));
        self::assertSame('assumed', $this->ticketStatus($ticketId));
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'work_order_cancelled'", [$technician->id]));

        // Com a OS cancelada, é possível criar outra para o mesmo chamado.
        $newId = $this->workOrders->create($this->attendant, $ticketId, null);
        self::assertNotSame($id, $newId);
    }

    public function testTechnicianCannotSeeWorkOrderOfOthers(): void
    {
        $id = $this->openWorkOrder();
        $owner = $this->user(Role::Technician);
        $outsider = $this->user(Role::Technician);
        $this->workOrders->accept($owner, $id);

        $this->expectException(\App\Domain\NotFoundException::class);
        $this->workOrders->get($outsider, $id);
    }
}

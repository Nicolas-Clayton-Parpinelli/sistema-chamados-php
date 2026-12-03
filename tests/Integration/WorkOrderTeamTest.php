<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\DepartureOutcome;
use App\Domain\Role;
use App\Domain\User;
use App\Exception\AuthorizationException;
use App\Exception\BusinessRuleException;
use App\Exception\ValidationException;
use App\Service\TicketService;
use App\Service\WorkOrderService;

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
        } catch (BusinessRuleException $e) {
            // Quem perdeu a disputa recebe o motivo (e não um 404), mesmo sem poder ver a OS dos outros.
            self::assertSame('Esta OS já foi aceita por outro técnico.', $e->getMessage());
        }
        self::assertSame(1, $this->countRows('work_order_technicians', 'work_order_id = ?', [$id]));
        self::assertSame('primary', $this->db->fetchValue('SELECT role FROM work_order_technicians WHERE technician_id = ?', [$first->id]));
    }

    public function testTechnicianWhoArrivesAfterACancellationIsToldTheRealReason(): void
    {
        // O técnico abriu a lista com a OS disponível; antes do clique, o atendente cancelou.
        $id = $this->openWorkOrder();
        $this->workOrders->cancel($this->attendant, $id, 'Cliente resolveu por telefone');
        $technician = $this->user(Role::Technician);

        try {
            $this->workOrders->accept($technician, $id);
            self::fail('OS cancelada não pode ser aceita');
        } catch (BusinessRuleException $e) {
            self::assertSame('Esta OS está "Cancelada" e não pode mais ser aceita.', $e->getMessage());
        }
        self::assertSame(0, $this->countRows('work_order_technicians', 'work_order_id = ?', [$id]));
    }

    public function testAcceptTellsTheCompanyWhoIsComingAndTheTicketOwner(): void
    {
        $id = $this->openWorkOrder();
        $companyId = $this->db->fetchInt('SELECT t.company_id FROM work_orders w JOIN tickets t ON t.id = w.ticket_id WHERE w.id = ?', [$id]);
        $client = $this->db->fetchInt("SELECT id FROM users WHERE company_id = ? AND role = 'client'", [$companyId]);
        $technician = $this->user(Role::Technician, name: 'Rafael Campos');

        $this->workOrders->accept($technician, $id);

        $toClient = $this->db->fetchValue("SELECT message FROM notifications WHERE user_id = ? AND type = 'work_order.accepted'", [$client]);
        self::assertIsString($toClient);
        self::assertStringStartsWith('O técnico Rafael Campos vai atender o chamado', $toClient);
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'work_order.accepted'", [$this->attendant->id]));
        self::assertSame(0, $this->countRows('notifications', 'user_id = ?', [$technician->id]), 'quem aceitou não é avisado da própria ação');
    }

    public function testPrimaryCanCallSupportButSupportCannot(): void
    {
        $id = $this->openWorkOrder();
        [$primary, $support, $third] = [$this->user(Role::Technician), $this->user(Role::Technician), $this->user(Role::Technician)];
        $this->workOrders->accept($primary, $id);

        $this->workOrders->addTechnician($primary, $id, $support->id);
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'technician.added'", [$support->id]));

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
        } catch (BusinessRuleException $e) {
            self::assertStringContainsString('já está nesta OS', $e->getMessage());
        }

        $this->expectException(BusinessRuleException::class);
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
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'technician.left'", [$this->attendant->id]));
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
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'work_order.available' AND message LIKE '%voltou%'", [$other->id]));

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

    public function testRemovingPendingMemberAfterOthersFinishedWaitsForStaffDecision(): void
    {
        $id = $this->openWorkOrder();
        [$primary, $support] = [$this->user(Role::Technician), $this->user(Role::Technician)];
        $this->workOrders->accept($primary, $id);
        $this->workOrders->addTechnician($primary, $id, $support->id);
        $this->workOrders->completePart($primary, $id, 'Toda a parte elétrica foi resolvida.');

        // Um administrador remove o apoio: quem responde pelo chamado (o atendente) precisa decidir.
        $admin = $this->user(Role::Admin);
        $outcome = $this->workOrders->removeTechnician($admin, $id, $support->id, 'Não foi mais necessário');

        // A parte de quem saiu pode não ter sido feita: a OS não se conclui sozinha.
        self::assertSame(DepartureOutcome::AwaitingDecision, $outcome);
        self::assertSame('in_progress', $this->workOrderStatus($id));
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'work_order.awaiting_decision'", [$this->attendant->id]));
        self::assertSame(0, $this->countRows('notifications', 'user_id = ?', [$admin->id]), 'quem agiu não recebe aviso da própria ação');

        // O técnico não decide por ela; a equipe de atendimento conclui com justificativa.
        try {
            $this->workOrders->finishByStaff($primary, $id, 'O serviço do apoio não era necessário.');
            self::fail('Técnico não pode concluir pela equipe');
        } catch (AuthorizationException $e) {
            self::assertSame('Esta ação é da equipe de atendimento.', $e->getMessage());
        }
        $this->workOrders->finishByStaff($this->attendant, $id, 'O serviço do apoio não era necessário, tudo testado.');
        self::assertSame('completed', $this->workOrderStatus($id));
        $ticketId = $this->db->fetchInt('SELECT ticket_id FROM work_orders WHERE id = ?', [$id]);
        self::assertSame('resolved', $this->ticketStatus($ticketId));
    }

    public function testStaffCannotFinishWhileSomeoneIsStillWorking(): void
    {
        $id = $this->openWorkOrder();
        $technician = $this->user(Role::Technician);
        $this->workOrders->accept($technician, $id);

        $this->expectException(BusinessRuleException::class);
        $this->workOrders->finishByStaff($this->attendant, $id, 'Tentando concluir com técnico em campo.');
    }

    public function testOverdueCompletionRequiresJustification(): void
    {
        $id = $this->openWorkOrder('high');
        $technician = $this->user(Role::Technician);
        $this->workOrders->accept($technician, $id);
        $this->clock->travel('+5 hours');

        try {
            $this->workOrders->completePart($technician, $id, 'Fonte trocada e testada.', 'Atrasou.');
            self::fail('Motivo de atraso curto deveria ser recusado');
        } catch (ValidationException $e) {
            self::assertSame(['delay_reason'], array_keys($e->errors));
            self::assertStringContainsString('motivo do atraso', $e->errors['delay_reason']);
        }

        $this->workOrders->completePart($technician, $id, 'Fonte trocada e testada.', 'A peça chegou do fornecedor só no dia seguinte.');
        self::assertSame('completed', $this->workOrderStatus($id));
        // Relatório e motivo do atraso em campos separados (o relatório de prazos lê o motivo sozinho).
        self::assertSame(
            ['notes' => 'Fonte trocada e testada.', 'delay_reason' => 'A peça chegou do fornecedor só no dia seguinte.'],
            $this->db->fetchOne('SELECT notes, delay_reason FROM work_order_technicians WHERE work_order_id = ?', [$id]),
        );
        self::assertSame(1, $this->countRows('ticket_events', "action = 'technician.completed' AND description LIKE '%fora do prazo%Motivo do atraso%'"));
    }

    public function testOnTimeCompletionIgnoresADelayReason(): void
    {
        $id = $this->openWorkOrder('low');
        $technician = $this->user(Role::Technician);
        $this->workOrders->accept($technician, $id);

        $this->workOrders->completePart($technician, $id, 'Cabo trocado e testado.', 'texto que sobrou no formulário');

        self::assertNull($this->db->fetchValue('SELECT delay_reason FROM work_order_technicians WHERE work_order_id = ?', [$id]));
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
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'work_order.cancelled'", [$technician->id]));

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

        $this->expectException(\App\Exception\NotFoundException::class);
        $this->workOrders->get($outsider, $id);
    }

    public function testLeavingKeepsTheTechnicianInTheHistoryWithTheReason(): void
    {
        $id = $this->openWorkOrder();
        $technician = $this->user(Role::Technician);
        $this->workOrders->accept($technician, $id);

        $outcome = $this->workOrders->leave($technician, $id, 'Fui chamado para uma emergência');

        self::assertSame(DepartureOutcome::ReturnedToQueue, $outcome);
        $row = $this->db->fetchOne('SELECT status, leave_reason, left_at FROM work_order_technicians WHERE work_order_id = ? AND technician_id = ?', [$id, $technician->id]);
        self::assertSame('left', $row['status'] ?? null);
        self::assertSame('Fui chamado para uma emergência', $row['leave_reason'] ?? null);
        self::assertNotNull($row['left_at'] ?? null);

        // A mesma pessoa pode voltar e aceitar de novo: nova linha, e a saída anterior continua no histórico.
        $this->workOrders->accept($technician, $id);
        $rows = $this->db->fetchAll('SELECT status FROM work_order_technicians WHERE work_order_id = ? AND technician_id = ? ORDER BY id', [$id, $technician->id]);
        self::assertSame(['left', 'working'], array_column($rows, 'status'));
    }

    public function testRemovalReportsWhatHappenedToTheWorkOrder(): void
    {
        $id = $this->openWorkOrder();
        [$primary, $support] = [$this->user(Role::Technician), $this->user(Role::Technician)];
        $this->workOrders->accept($primary, $id);
        $this->workOrders->addTechnician($primary, $id, $support->id);

        self::assertSame(DepartureOutcome::Continues, $this->workOrders->removeTechnician($this->attendant, $id, $support->id, 'Apoio não foi necessário'));
        self::assertSame(1, $this->countRows('ticket_events', "action = 'technician.removed'"));
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'technician.removed'", [$support->id]));
    }

    public function testCompletingLastPartReturnsTrue(): void
    {
        $id = $this->openWorkOrder();
        [$primary, $support] = [$this->user(Role::Technician), $this->user(Role::Technician)];
        $this->workOrders->accept($primary, $id);
        $this->workOrders->addTechnician($primary, $id, $support->id);

        self::assertFalse($this->workOrders->completePart($primary, $id, 'Cabeamento refeito na sala.'));
        self::assertTrue($this->workOrders->completePart($support, $id, 'Switch substituído e testado.'));
    }
}

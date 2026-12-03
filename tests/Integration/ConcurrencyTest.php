<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Database\Database;
use App\Domain\Role;
use App\Domain\TicketStatus;
use App\Exception\BusinessRuleException;
use App\Repository\TicketRepository;
use App\Service\TicketService;
use App\Service\WorkOrderService;
use PDOException;

/**
 * Concorrência e integridade com duas conexões de verdade ao PostgreSQL: uma "outra pessoa"
 * segura a linha enquanto o sistema tenta agir, e o banco recusa estados inconsistentes
 * mesmo que algum código esqueça uma regra.
 */
final class ConcurrencyTest extends IntegrationTestCase
{
    private const LOCK_NOT_AVAILABLE = '55P03';
    private const CHECK_VIOLATION = '23514';
    private const UNIQUE_VIOLATION = '23505';

    private ?Database $other = null;

    protected function tearDown(): void
    {
        if ($this->other !== null && $this->other->pdo()->inTransaction()) {
            $this->other->pdo()->rollBack();
        }
        $this->db->pdo()->exec("SET lock_timeout = '5s'");
        parent::tearDown();
    }

    /** Segunda conexão, como se fosse outra requisição acontecendo ao mesmo tempo. */
    private function otherConnection(): Database
    {
        return $this->other ??= Database::fromUrl((string) getenv('TEST_DATABASE_URL'));
    }

    private function openTicket(): int
    {
        return $this->service(TicketService::class)->open($this->user(Role::Client), $this->ticketInput());
    }

    public function testActionWaitsWhileAnotherTransactionHoldsTheTicket(): void
    {
        $ticketId = $this->openTicket();
        $attendant = $this->user(Role::Attendant);

        $other = $this->otherConnection();
        $other->pdo()->beginTransaction();
        $other->fetchValue('SELECT id FROM tickets WHERE id = ? FOR UPDATE', [$ticketId]);
        $this->db->pdo()->exec("SET lock_timeout = '200ms'");

        try {
            $this->service(TicketService::class)->assume($attendant, $ticketId);
            self::fail('Deveria esperar a trava da outra transação');
        } catch (PDOException $e) {
            self::assertSame(self::LOCK_NOT_AVAILABLE, (string) $e->getCode());
        }
        self::assertSame('open', $this->ticketStatus($ticketId), 'nada foi gravado pela metade');
        self::assertSame(0, $this->countRows('ticket_events', "action = 'ticket.assumed'"));
    }

    public function testAttendantArrivingAfterAnotherCommitSeesTheTicketTaken(): void
    {
        $ticketId = $this->openTicket();
        $first = $this->user(Role::Attendant);
        $second = $this->user(Role::Attendant);

        // Outra conexão assume e confirma antes; a nossa relê a linha travada e recusa com o nome de quem pegou.
        $other = $this->otherConnection();
        $other->execute(
            "UPDATE tickets SET status = 'assumed', assigned_to = ?, assumed_at = now() WHERE id = ?",
            [$first->id, $ticketId],
        );

        try {
            $this->service(TicketService::class)->assume($second, $ticketId);
            self::fail('O segundo atendente deveria ser recusado');
        } catch (BusinessRuleException $e) {
            self::assertSame("Este chamado já está com {$first->name}.", $e->getMessage());
        }
    }

    /** @return array{int, int} chamado e OS disponível */
    private function availableWorkOrder(): array
    {
        $attendant = $this->user(Role::Attendant);
        $ticketId = $this->openTicket();
        $this->service(TicketService::class)->assume($attendant, $ticketId);

        return [$ticketId, $this->service(WorkOrderService::class)->create($attendant, $ticketId, null)];
    }

    public function testAcceptWaitsForTheTicketLockAndWritesNothing(): void
    {
        [$ticketId, $workOrderId] = $this->availableWorkOrder();
        $technician = $this->user(Role::Technician);

        // Ordem de travas: o aceite começa pelo chamado. Se outra transação o segura, ele espera.
        $other = $this->otherConnection();
        $other->pdo()->beginTransaction();
        $other->fetchValue('SELECT id FROM tickets WHERE id = ? FOR UPDATE', [$ticketId]);
        $this->db->pdo()->exec("SET lock_timeout = '200ms'");

        try {
            $this->service(WorkOrderService::class)->accept($technician, $workOrderId);
            self::fail('O aceite deveria esperar a trava do chamado');
        } catch (PDOException $e) {
            self::assertSame(self::LOCK_NOT_AVAILABLE, (string) $e->getCode());
        }
        self::assertSame(0, $this->countRows('work_order_technicians'));
        self::assertSame('available', $this->db->fetchValue('SELECT status FROM work_orders WHERE id = ?', [$workOrderId]));
    }

    public function testTwoTechniciansAcceptingTogetherOnlyTheFirstWins(): void
    {
        [, $workOrderId] = $this->availableWorkOrder();
        $first = $this->user(Role::Technician);
        $second = $this->user(Role::Technician);

        // O primeiro técnico está no meio do aceite (segura a OS); o segundo fica esperando.
        $other = $this->otherConnection();
        $other->pdo()->beginTransaction();
        $other->fetchValue('SELECT id FROM work_orders WHERE id = ? FOR UPDATE', [$workOrderId]);
        $this->db->pdo()->exec("SET lock_timeout = '200ms'");
        try {
            $this->service(WorkOrderService::class)->accept($second, $workOrderId);
            self::fail('O segundo técnico deveria esperar a OS');
        } catch (PDOException $e) {
            self::assertSame(self::LOCK_NOT_AVAILABLE, (string) $e->getCode());
        }

        // O primeiro termina; quando o segundo tenta de novo, a OS relida já tem dono.
        $other->pdo()->rollBack();
        $this->db->pdo()->exec("SET lock_timeout = '5s'");
        $this->service(WorkOrderService::class)->accept($first, $workOrderId);
        try {
            $this->service(WorkOrderService::class)->accept($second, $workOrderId);
            self::fail('O segundo técnico deveria ser recusado');
        } catch (BusinessRuleException $e) {
            self::assertSame('Esta OS já foi aceita por outro técnico.', $e->getMessage());
        }
        self::assertSame(
            [$first->id],
            array_map('intval', array_column($this->db->fetchAll('SELECT technician_id FROM work_order_technicians WHERE work_order_id = ?', [$workOrderId]), 'technician_id')),
        );
    }

    public function testTransitionRefusesStaleStatus(): void
    {
        $ticketId = $this->openTicket();
        $attendant = $this->user(Role::Attendant);
        $this->db->execute("UPDATE tickets SET status = 'assumed', assigned_to = ?, assumed_at = now() WHERE id = ?", [$attendant->id, $ticketId]);

        $this->expectException(BusinessRuleException::class);
        $this->service(TicketRepository::class)->transition($ticketId, TicketStatus::Open, TicketStatus::Cancelled, [
            'cancel_reason' => 'teste',
            'cancelled_at' => $this->clock->sql(),
        ]);
    }

    public function testStateMachineBlocksJumpsBetweenStates(): void
    {
        $ticketId = $this->openTicket();

        try {
            $this->service(TicketRepository::class)->transition($ticketId, TicketStatus::Open, TicketStatus::Closed);
            self::fail('Aberto não pode ir direto para encerrado');
        } catch (BusinessRuleException $e) {
            self::assertStringContainsString('Encerrado', $e->getMessage());
        }
        self::assertSame('open', $this->ticketStatus($ticketId));
    }

    public function testDatabaseRejectsTicketInServiceWithoutOwner(): void
    {
        $ticketId = $this->openTicket();

        try {
            $this->db->execute("UPDATE tickets SET status = 'assumed' WHERE id = ?", [$ticketId]);
            self::fail('CHECK deveria recusar');
        } catch (PDOException $e) {
            self::assertSame(self::CHECK_VIOLATION, (string) $e->getCode());
        }
    }

    public function testDatabaseRejectsCancellationWithoutReason(): void
    {
        $ticketId = $this->openTicket();

        try {
            $this->db->execute("UPDATE tickets SET status = 'cancelled', cancelled_at = now() WHERE id = ?", [$ticketId]);
            self::fail('CHECK deveria recusar');
        } catch (PDOException $e) {
            self::assertSame(self::CHECK_VIOLATION, (string) $e->getCode());
        }
    }

    public function testDatabaseRejectsWrongRolesInReferences(): void
    {
        $ticketId = $this->openTicket();
        $client = $this->user(Role::Client);

        try {
            $this->db->execute('UPDATE tickets SET assigned_to = ? WHERE id = ?', [$client->id, $ticketId]);
            self::fail('Cliente não pode ser responsável por chamado');
        } catch (PDOException $e) {
            self::assertSame(self::CHECK_VIOLATION, (string) $e->getCode());
        }
    }

    public function testDatabaseAllowsOnlyOneActiveWorkOrderPerTicket(): void
    {
        $attendant = $this->user(Role::Attendant);
        $ticketId = $this->openTicket();
        $this->service(TicketService::class)->assume($attendant, $ticketId);
        $this->service(WorkOrderService::class)->create($attendant, $ticketId, null);

        try {
            $this->db->execute(
                "INSERT INTO work_orders (ticket_id, created_by, priority, deadline_at, created_at, updated_at, available_since)
                 VALUES (?, ?, 'low', now() + interval '1 day', now(), now(), now())",
                [$ticketId, $attendant->id],
            );
            self::fail('Índice único parcial deveria recusar a segunda OS ativa');
        } catch (PDOException $e) {
            self::assertSame(self::UNIQUE_VIOLATION, (string) $e->getCode());
        }
    }
}

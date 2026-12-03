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

    public function testSecondAttendantSeesTheTicketAlreadyTakenAfterTheLockIsReleased(): void
    {
        $ticketId = $this->openTicket();
        $first = $this->user(Role::Attendant);
        $second = $this->user(Role::Attendant);

        // Outra conexão assume e confirma; a nossa relê a linha travada e recusa com mensagem clara.
        $other = $this->otherConnection();
        $other->pdo()->beginTransaction();
        $other->execute(
            "UPDATE tickets SET status = 'assumed', assigned_to = ?, assumed_at = now() WHERE id = ?",
            [$first->id, $ticketId],
        );
        $other->pdo()->commit();

        $this->expectException(BusinessRuleException::class);
        $this->service(TicketService::class)->assume($second, $ticketId);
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
        } catch (BusinessRuleException) {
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
